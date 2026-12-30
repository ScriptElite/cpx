// Package update 让已安装的 Cpx 保持更新：它在 GitHub 上查找新版本，
// 安装一个（面板和 agent 一同更新），并回到上一个版本——当新版本未通过
// 健康检查时自动回退，或应请求回退。
//
// 一个发行版本是一个归档文件，cpx-<version>-linux-<arch>.tar.gz，列在
// 该版本的 SHA256SUMS 中。它解包到 /opt/cpx/releases 下自己的目录，
// 当 /opt/cpx/current 切换到它时便成为正在运行的版本（布局见 package
// panel）。面板的数据库、设置和文件位于各发行版本之外，因此上一个版本
// 始终保持就绪，随时可切回。
//
// 更新在 agent 之外运行，作为一个临时的 systemd 单元，由正在运行的 agent
// 二进制启动（"cpx-agent -update-run RUN"），因为它要重启 agent 以及它原本
// 运行所在的面板。它的各个步骤写入一份运行日志，面板会实时显示，所用标记
// 与组件操作相同："▸ " 一个步骤，"$ " 一条命令，"↺ " 回退路径，
// "✓ " 完成，"✗ " 失败。
//
// 布局：
//
//	/var/lib/cpx/updates/latest.json         上一次检查：比正在运行的版本更新的发行版
//	/var/lib/cpx/updates/state.json          上一个版本、迁移批次、正在运行的和上一次更新
//	/var/lib/cpx/updates/runs/<run>.json     一次运行做什么
//	/var/lib/cpx/updates/runs/<run>.log      它做了什么，保留 180 天
//	/var/lib/cpx/updates/downloads/<v>/      正在安装的归档文件
//	/var/lib/cpx/updates/snapshots/          上一次切换前取得的面板数据库
package update

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/panel"
)

const (
	stateDir    = "/var/lib/cpx/updates"
	runDir      = stateDir + "/runs"
	downloadDir = stateDir + "/downloads"
	snapshotDir = stateDir + "/snapshots"
	latestFile  = stateDir + "/latest.json"
	stateFile   = stateDir + "/state.json"
	lockFile    = stateDir + "/lock"

	// AgentUnit 是 agent 自身的 systemd 单元。
	AgentUnit = "cpx-agent"
	// SumsAsset 列出某发行版本各归档文件的 SHA-256 校验和。
	SumsAsset = "SHA256SUMS"

	runKeep = 180 * 24 * time.Hour
	// startGrace 是一次已启动的运行获取锁的最长时限。
	startGrace = 2 * time.Minute
)

// 渠道：stable 只看到正式发行版，beta 还包括预发行版。
const (
	Stable = "stable"
	Beta   = "beta"
)

// ValidationError 报告一个按给定内容永远不会成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 报告一个合法但在服务器上失败的请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) || errors.Is(err, ErrBusy) {
		return err
	}
	return &OperationError{err}
}

// ErrBusy 在有更新或回退正在运行时返回。
var ErrBusy = errors.New("an update is running; try again when it has finished")

// Manager 负责检查、安装和回退发行版本。
type Manager struct {
	h   host.Host
	sim bool
	// Arch 是本服务器采用的发行版架构（amd64、arm64）。
	Arch string
	// Agent 是正在运行的 agent 版本。
	Agent string
	// HTTP 用于获取发行版列表和归档文件。
	HTTP *http.Client

	// Spawn 在独立进程（一个 systemd 单元）中启动 Execute(run)；
	// 为 nil 时在 goroutine 中运行（试运行和测试）。
	Spawn func(ctx context.Context, run string) error
	// RestartAgent 重启 agent 并等待它以 version 响应；为 nil 时仅记录日志
	// （试运行时不会重启正在执行更新的 agent）。
	RestartAgent func(ctx context.Context, version string) error
	// ApplyPanel 在切换后应用正在运行的 agent 的面板设置（Setup：单元和
	// cpx-web）；为 nil 时跳过。
	ApplyPanel func(ctx context.Context) error
	// Web 在 cpx-web 上提供面板（database 包的 SetupPanelWeb），供 Setup 使用。
	Web func(ctx context.Context) (any, error)
	// DefaultSite 写入客户的 Nginx 默认服务器（site 包的），使在它存在之前
	// 就已建立的服务器也能得到它。
	DefaultSite func(ctx context.Context) (bool, error)
	// Mail 重写 Postfix 的配置和邮件服务器的 Nginx vhost（mail 包的 Refresh），
	// 使在某个发行版本之前建立的邮件服务器也能得到它的设置。
	Mail func(ctx context.Context) (bool, error)
	// Health 检查面板是否有响应；为 nil 时通过 WebPort 上的 HTTPS 检查，
	// 或在模拟器上跳过检查。
	Health func(ctx context.Context) error
	// WebPort 是 cpx-web 的端口。
	WebPort func() int
	// Fail 若设置，会在每个步骤前被询问；返回错误则该步骤失败
	// （用于测试和真实主机测试的回退检查）。
	Fail func(step string) error

	now  func() time.Time
	mu   sync.Mutex
	wait time.Duration
}

// NewManager 返回一个用于当前运行 agent 版本的 Manager。
func NewManager(h host.Host, agentVersion, arch string) *Manager {
	_, sim := h.(*host.Simulator)
	return &Manager{
		h: h, sim: sim, Arch: arch, Agent: agentVersion,
		HTTP: &http.Client{Timeout: 15 * time.Minute},
		now:  time.Now, wait: 2 * time.Second,
	}
}

var runRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)

// Release 是一个已发布的版本。
type Release struct {
	Version     string `json:"version"`
	Tag         string `json:"tag"`
	Name        string `json:"name"`
	Notes       string `json:"notes"`
	PublishedAt string `json:"published_at"`
	Prerelease  bool   `json:"prerelease"`
	URL         string `json:"url"`
	// Archive 和 Sums 是本服务器的下载地址。
	Archive string `json:"archive"`
	Size    int64  `json:"size"`
	Sums    string `json:"sums"`
	Sig     string `json:"sig,omitempty"`
}

// latest 是上一次检查的结果。
type latest struct {
	CheckedAt string    `json:"checked_at"`
	Channel   string    `json:"channel"`
	Current   string    `json:"current"`
	Releases  []Release `json:"releases"`
	Error     string    `json:"error,omitempty"`
}

// Outcome 描述一次更新或回退的最终结果。
type Outcome struct {
	Run        string `json:"run"`
	Kind       string `json:"kind"`
	From       string `json:"from"`
	To         string `json:"to"`
	Status     string `json:"status"` // 取值为 succeeded、failed、rolled_back
	Error      string `json:"error,omitempty"`
	FinishedAt string `json:"finished_at"`
}

type state struct {
	// Previous 是回退时返回到的发行版本。
	Previous string `json:"previous,omitempty"`
	// Batch 是正在运行的发行版所添加的迁移批次，回退会撤销它。
	Batch     int       `json:"batch,omitempty"`
	Running   string    `json:"running,omitempty"`
	StartedAt time.Time `json:"started_at,omitzero"`
	Last      *Outcome  `json:"last,omitempty"`
}

// Status 描述已安装的发行版本和上一次检查。
type Status struct {
	// Installed 在开发环境为 false，开发环境无法更新。
	Installed bool   `json:"installed"`
	Version   string `json:"version"`
	Agent     string `json:"agent"`
	Arch      string `json:"arch"`
	// Previous 是「回到上一个版本」所返回的发行版本。
	Previous string `json:"previous,omitempty"`
	// Running 是正在进行的运行。
	Running    string    `json:"running,omitempty"`
	Last       *Outcome  `json:"last,omitempty"`
	CheckedAt  string    `json:"checked_at,omitempty"`
	Channel    string    `json:"channel,omitempty"`
	CheckError string    `json:"check_error,omitempty"`
	Releases   []Release `json:"releases"`
}

// Status 报告已安装的发行版本、上一次检查发现的新版本以及上一次更新。
// 进程已消失的更新会在这里被标记为失败。
func (m *Manager) Status() (Status, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	st, err := m.loadState()
	if err != nil {
		return Status{}, opError(err)
	}
	if st.Running != "" && !m.lockHeld() && m.now().Sub(st.StartedAt) > startGrace {
		m.interrupted(st)
	}
	cur, _ := panel.CurrentVersion(m.h)
	l := m.loadLatest()
	out := Status{
		Installed: panel.Installed(m.h), Version: cur, Agent: m.Agent, Arch: m.Arch,
		Running: st.Running, Last: st.Last, CheckedAt: l.CheckedAt, Channel: l.Channel, CheckError: l.Error,
		Releases: newer(l.Releases, cur),
	}
	if st.Previous != "" && m.exists(panel.ReleasesDir+"/"+st.Previous+"/VERSION") {
		out.Previous = st.Previous
	}
	return out, nil
}

// interrupted 结束一次进程已消失的运行。调用时须持有 m.mu。
func (m *Manager) interrupted(st *state) {
	run := st.Running
	spec, _ := m.loadSpec(run)
	ctx := i18n.WithLocale(context.Background(), spec.Locale)
	if f, err := os.OpenFile(m.h.Path(runDir+"/"+run+".log"), os.O_WRONLY|os.O_APPEND, 0o600); err == nil {
		if chunk, _ := m.readRun(run, 0); !chunk.Done {
			fmt.Fprintln(f, "✗ "+i18n.T(ctx, "The update was interrupted; look on the server with journalctl -u %s.", "cpx-update-"+run))
		}
		f.Close()
	}
	st.Last = &Outcome{Run: run, Kind: spec.Kind, From: spec.From, To: spec.To, Status: "failed", Error: i18n.T(ctx, "The update was interrupted."), FinishedAt: m.now().UTC().Format(time.RFC3339)}
	st.Running = ""
	_ = m.saveState(st)
}

// CheckSpec 请求某个渠道的发行版本。
type CheckSpec struct {
	Channel string `json:"channel"`
}

// Check 向发行来源于请求 channel 上比正在运行的版本更新的发行版，
// 并将结果保留以供 Status 和 Start 使用。
func (m *Manager) Check(ctx context.Context, spec CheckSpec) (Status, error) {
	if spec.Channel == "" {
		spec.Channel = Stable
	}
	if spec.Channel != Stable && spec.Channel != Beta {
		return Status{}, invalid("channel must be %s or %s", Stable, Beta)
	}
	cfg, ok := panel.Load(m.h)
	if !ok {
		cfg.Source = panel.DefaultSource
	}
	cur, _ := panel.CurrentVersion(m.h)
	l := latest{CheckedAt: m.now().UTC().Format(time.RFC3339), Channel: spec.Channel, Current: cur, Releases: []Release{}}
	releases, err := m.fetchReleases(ctx, cfg, spec.Channel)
	if err != nil {
		l.Error = err.Error()
		// 之前找到的发行版本仍继续提供。
		l.Releases = m.loadLatest().Releases
	} else {
		l.Releases = newer(releases, cur)
	}
	if err := m.saveJSON(latestFile, l, 0o644); err != nil {
		return Status{}, opError(err)
	}
	st, err := m.Status()
	if err != nil {
		return Status{}, err
	}
	if l.Error != "" {
		return st, &OperationError{fmt.Errorf("checking %s: %s", cfg.Source, l.Error)}
	}
	return st, nil
}

// fetchReleases 读取 cfg.Source 的发行版列表。
func (m *Manager) fetchReleases(ctx context.Context, cfg panel.Config, channel string) ([]Release, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, cfg.Source, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "cpx-agent/"+m.Agent)
	cctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	resp, err := m.HTTP.Do(req.WithContext(cctx))
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 300))
		return nil, fmt.Errorf("HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}
	var list []struct {
		Tag         string `json:"tag_name"`
		Name        string `json:"name"`
		Body        string `json:"body"`
		Draft       bool   `json:"draft"`
		Prerelease  bool   `json:"prerelease"`
		PublishedAt string `json:"published_at"`
		URL         string `json:"html_url"`
		Assets      []struct {
			Name string `json:"name"`
			URL  string `json:"browser_download_url"`
			Size int64  `json:"size"`
		} `json:"assets"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 16<<20)).Decode(&list); err != nil {
		return nil, fmt.Errorf("unreadable release list: %w", err)
	}
	var out []Release
	for _, r := range list {
		v := strings.TrimPrefix(r.Tag, "v")
		if r.Draft || (r.Prerelease && channel != Beta) || !validVersion(v) {
			continue
		}
		rel := Release{Version: v, Tag: r.Tag, Name: r.Name, Notes: r.Body, PublishedAt: r.PublishedAt, Prerelease: r.Prerelease, URL: r.URL}
		for _, a := range r.Assets {
			switch a.Name {
			case ArchiveName(v, m.Arch):
				rel.Archive, rel.Size = a.URL, a.Size
			case SumsAsset:
				rel.Sums = a.URL
			case SigAsset:
				rel.Sig = a.URL
			}
		}
		if rel.Archive != "" && rel.Sums != "" {
			out = append(out, rel)
		}
	}
	return out, nil
}

// ArchiveName 返回 arch 对应的发行版归档文件名。
func ArchiveName(version, arch string) string {
	return "cpx-" + version + "-linux-" + arch + ".tar.gz"
}

// newer 返回比 cur 更新的发行版本，最新的在前。
func newer(releases []Release, cur string) []Release {
	out := []Release{}
	for _, r := range releases {
		if cur == "" || Compare(r.Version, cur) > 0 {
			out = append(out, r)
		}
	}
	sort.SliceStable(out, func(i, j int) bool { return Compare(out[i].Version, out[j].Version) > 0 })
	return out
}

// StartSpec 请求安装上一次检查发现的某个发行版本。
type StartSpec struct {
	Version string `json:"version"`
	Run     string `json:"run"`
}

// RollbackSpec 请求返回到上一个发行版本。
type RollbackSpec struct {
	Run string `json:"run"`
}

// Started 指出已启动的运行。
type Started struct {
	Run  string `json:"run"`
	From string `json:"from"`
	To   string `json:"to"`
}

// Start 开始安装一个发行版本；进度写入运行日志。
func (m *Manager) Start(ctx context.Context, spec StartSpec) (Started, error) {
	if !runRe.MatchString(spec.Run) {
		return Started{}, invalid("run %q must be 1-64 letters, digits, - or _", spec.Run)
	}
	if !panel.Installed(m.h) {
		return Started{}, invalid("Cpx was not installed from a release here, so it cannot update itself")
	}
	cur, err := panel.CurrentVersion(m.h)
	if err != nil {
		return Started{}, opError(err)
	}
	var rel *Release
	for _, r := range m.loadLatest().Releases {
		if r.Version == spec.Version {
			rel = &r
			break
		}
	}
	if rel == nil {
		return Started{}, invalid("release %s was not found by the last check", spec.Version)
	}
	if Compare(rel.Version, cur) <= 0 {
		return Started{}, invalid("%s is not newer than the running %s", rel.Version, cur)
	}
	return m.begin(ctx, runSpec{Kind: "upgrade", Run: spec.Run, From: cur, To: rel.Version, Archive: rel.Archive, Sums: rel.Sums, Sig: rel.Sig})
}

// Rollback 开始返回到上一个发行版本。
func (m *Manager) Rollback(ctx context.Context, spec RollbackSpec) (Started, error) {
	if !runRe.MatchString(spec.Run) {
		return Started{}, invalid("run %q must be 1-64 letters, digits, - or _", spec.Run)
	}
	st, err := m.Status()
	if err != nil {
		return Started{}, err
	}
	if st.Previous == "" {
		return Started{}, invalid("there is no previous release to return to")
	}
	raw, _ := m.loadState()
	return m.begin(ctx, runSpec{Kind: "rollback", Run: spec.Run, From: st.Version, To: st.Previous, Batch: raw.Batch})
}

func (m *Manager) begin(ctx context.Context, spec runSpec) (Started, error) {
	spec.Locale = i18n.Locale(ctx)
	m.mu.Lock()
	st, err := m.loadState()
	if err != nil {
		m.mu.Unlock()
		return Started{}, opError(err)
	}
	if m.lockHeld() || (st.Running != "" && m.now().Sub(st.StartedAt) <= startGrace) {
		m.mu.Unlock()
		return Started{}, ErrBusy
	}
	if err := os.MkdirAll(m.h.Path(runDir), 0o700); err != nil {
		m.mu.Unlock()
		return Started{}, opError(err)
	}
	m.pruneRuns()
	if err := m.saveJSON(runDir+"/"+spec.Run+".json", spec, 0o600); err != nil {
		m.mu.Unlock()
		return Started{}, opError(err)
	}
	st.Running, st.StartedAt = spec.Run, m.now()
	if err := m.saveState(st); err != nil {
		m.mu.Unlock()
		return Started{}, opError(err)
	}
	m.mu.Unlock()

	if m.Spawn == nil {
		go func() { _ = m.Execute(context.WithoutCancel(ctx), spec.Run) }()
	} else if err := m.Spawn(ctx, spec.Run); err != nil {
		m.mu.Lock()
		if st, e := m.loadState(); e == nil && st.Running == spec.Run {
			st.Running = ""
			_ = m.saveState(st)
		}
		m.mu.Unlock()
		return Started{}, opError(fmt.Errorf("starting the update: %w", err))
	}
	return Started{Run: spec.Run, From: spec.From, To: spec.To}, nil
}

// RunChunk 是运行日志的一部分。
type RunChunk struct {
	Data   string `json:"data"`
	Offset int64  `json:"offset"`
	Size   int64  `json:"size"`
	// Done 在运行结束后为 true。
	Done bool `json:"done"`
}

const maxChunk = 128 << 10

// ReadRun 从 offset 起返回一次运行的日志，在一个换行处截断。
func (m *Manager) ReadRun(run string, offset int64) (RunChunk, error) {
	if !runRe.MatchString(run) {
		return RunChunk{}, invalid("run %q must be 1-64 letters, digits, - or _", run)
	}
	return m.readRun(run, offset)
}

func (m *Manager) readRun(run string, offset int64) (RunChunk, error) {
	f, err := os.Open(m.h.Path(runDir + "/" + run + ".log"))
	if errors.Is(err, os.ErrNotExist) {
		return RunChunk{}, nil
	}
	if err != nil {
		return RunChunk{}, opError(err)
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return RunChunk{}, opError(err)
	}
	if offset < 0 || offset > fi.Size() {
		offset = 0
	}
	buf := make([]byte, maxChunk)
	n, err := f.ReadAt(buf, offset)
	if err != nil && !errors.Is(err, io.EOF) {
		return RunChunk{}, opError(err)
	}
	buf = buf[:n]
	if i := strings.LastIndexByte(string(buf), '\n'); i >= 0 {
		buf = buf[:i+1]
	} else {
		buf = buf[:0]
	}
	end := offset + int64(len(buf))
	done := false
	if end == fi.Size() && len(buf) > 0 {
		lines := strings.Split(strings.TrimRight(string(buf), "\n"), "\n")
		last := lines[len(lines)-1]
		done = strings.HasPrefix(last, "✓ ") || strings.HasPrefix(last, "✗ ")
	}
	return RunChunk{Data: string(buf), Offset: end, Size: fi.Size(), Done: done}, nil
}

func (m *Manager) pruneRuns() {
	dir := m.h.Path(runDir)
	entries, _ := os.ReadDir(dir)
	for _, e := range entries {
		if fi, err := e.Info(); err == nil && m.now().Sub(fi.ModTime()) > runKeep {
			_ = os.Remove(dir + "/" + e.Name())
		}
	}
}

// lockHeld 报告是否有某次运行持有更新锁。
func (m *Manager) lockHeld() bool {
	unlock, err := m.lock()
	if err != nil {
		return true
	}
	unlock()
	return false
}

// lock 获取更新锁，正在运行的更新会持有它；该进程退出时由内核释放。
func (m *Manager) lock() (func(), error) {
	if err := os.MkdirAll(m.h.Path(stateDir), 0o755); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(m.h.Path(lockFile), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		return nil, ErrBusy
	}
	return func() {
		_ = syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, nil
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

func (m *Manager) loadState() (*state, error) {
	st := &state{}
	data, err := os.ReadFile(m.h.Path(stateFile))
	if errors.Is(err, os.ErrNotExist) {
		return st, nil
	}
	if err != nil {
		return nil, err
	}
	return st, json.Unmarshal(data, st)
}

func (m *Manager) saveState(st *state) error { return m.saveJSON(stateFile, st, 0o600) }

func (m *Manager) loadLatest() latest {
	var l latest
	if data, err := os.ReadFile(m.h.Path(latestFile)); err == nil {
		_ = json.Unmarshal(data, &l)
	}
	return l
}

func (m *Manager) loadSpec(run string) (runSpec, error) {
	var s runSpec
	data, err := os.ReadFile(m.h.Path(runDir + "/" + run + ".json"))
	if err != nil {
		return s, err
	}
	return s, json.Unmarshal(data, &s)
}

// saveJSON 原子地写入 v。
func (m *Manager) saveJSON(abs string, v any, mode os.FileMode) error {
	data, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	p := m.h.Path(abs)
	if err := os.MkdirAll(p[:strings.LastIndexByte(p, '/')], 0o755); err != nil {
		return err
	}
	tmp := p + ".tmp"
	if err := os.WriteFile(tmp, append(data, '\n'), mode); err != nil {
		return err
	}
	return os.Rename(tmp, p)
}

// 版本比较遵循语义化版本：1.2.3 < 1.2.4-beta.1 <
// 1.2.4。构建元数据（+...）被忽略。

var versionRe = regexp.MustCompile(`^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$`)

func validVersion(v string) bool { return len(v) <= 64 && versionRe.MatchString(v) }

// Compare 返回 -1、0 或 1，表示 a 比 b 更旧、相同或更新。
// 无法解析的版本比任何可解析的版本都更旧。
func Compare(a, b string) int {
	pa, pb := versionRe.FindStringSubmatch(a), versionRe.FindStringSubmatch(b)
	switch {
	case pa == nil && pb == nil:
		return strings.Compare(a, b)
	case pa == nil:
		return -1
	case pb == nil:
		return 1
	}
	for i := 1; i <= 3; i++ {
		x, _ := strconv.Atoi(pa[i])
		y, _ := strconv.Atoi(pb[i])
		if x != y {
			if x < y {
				return -1
			}
			return 1
		}
	}
	ra, rb := strings.TrimPrefix(pa[4], "-"), strings.TrimPrefix(pb[4], "-")
	switch {
	case ra == rb:
		return 0
	case ra == "":
		return 1
	case rb == "":
		return -1
	}
	fa, fb := strings.Split(ra, "."), strings.Split(rb, ".")
	for i := 0; i < len(fa) && i < len(fb); i++ {
		if fa[i] == fb[i] {
			continue
		}
		na, ea := strconv.Atoi(fa[i])
		nb, eb := strconv.Atoi(fb[i])
		switch {
		case ea == nil && eb == nil:
			if na < nb {
				return -1
			}
			return 1
		case ea == nil:
			return -1
		case eb == nil:
			return 1
		}
		return strings.Compare(fa[i], fb[i])
	}
	switch {
	case len(fa) < len(fb):
		return -1
	case len(fa) > len(fb):
		return 1
	}
	return 0
}
