// Package component 负责安装、更新和移除客户站点使用的可选服务器
// 软件（面板的“软件管理”页面）：
// Apache、各 PHP 版本、数据库服务器、Redis、Memcached、Supervisor、
// Node.js、Composer、Python、Fail2ban、ModSecurity 和 ClamAV。
//
// 软件包来自 Ubuntu 的归档源（Ubuntu 不自带的 PHP 版本
// 来自 Ondřej Surý PPA），Node.js 与 Composer 来自其发布方
// （见 laravel 包）。每次操作都会把进度写入运行日志，
// 面板会实时显示：以 "▸ " 开头的行是步骤，"✓ " 表示
// 结果，"✗ " 表示失败，"↺ " 表示回滚。
//
// 中途失败的安装会被撤销：Cpx 的配置文件
// 会恢复原样，该安装新增的软件包会被清除。
// 移除操作会拒绝移除仍在被使用的软件（有站点使用 Apache、
// 有站点在用的 PHP 版本、某个 Redis 实例、Supervisor 程序），并
// 在清除前归档配置。面板自身的服务
// （cpx-web、cpx-php 和面板数据库）永远不会被触及。
//
// 布局：
//
//	/var/lib/cpx/components/runs/<run>.log   operation logs, kept 90 days → 操作日志，保留 90 天
//	/var/lib/cpx/components/latest.json      最新的 Node.js 与 Composer 版本，来自 component.check
//	/var/lib/cpx/backups/components/         移除前归档的配置
//	/etc/cpx/components.json                 设置（ModSecurity 模式与防护级别）
package component

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/aptcache"
	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/php"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	stateDir     = "/var/lib/cpx/components"
	runDir       = stateDir + "/runs"
	latestFile   = stateDir + "/latest.json"
	settingsFile = "/etc/cpx/components.json"
	// BackupDir 保存移除前归档的配置。
	BackupDir = database.ComponentBackups

	runKeep = 90 * 24 * time.Hour
)

// ValidationError 表示按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示在服务器上执行失败的有效请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// InUseError 表示拒绝移除仍被使用的软件。
type InUseError struct {
	ID     string
	UsedBy []string
}

func (e *InUseError) Error() string {
	return fmt.Sprintf("%s is in use: %s", e.ID, strings.Join(e.UsedBy, ", "))
}

// 当另一个操作正在运行时返回 ErrBusy：apt 同一时间
// 只允许一个操作。
var ErrBusy = errors.New("another software operation is running; try again when it has finished")

func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	var u *InUseError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) || errors.As(err, &u) || errors.Is(err, ErrBusy) {
		return err
	}
	return &OperationError{err}
}

// Manager 负责执行组件操作，且一次只执行一个。
type Manager struct {
	h       host.Host
	sim     bool
	sites   *site.Manager
	db      *database.Manager
	laravel *laravel.Manager

	op    sync.Mutex
	rmu   sync.Mutex
	mu    sync.Mutex
	busy  map[string]string
	comps map[string]*component

	// PHP 写入新安装 PHP 版本的 php.ini 默认值。
	PHP *php.Manager
	// Addresses 返回服务器自身的地址，Fail2ban 从不会
	// 封禁它们。
	Addresses func() []string
	// SSHPorts 返回 Cpx 为 SSH 设置的端口（安全 > 登录
	// 安全），若从未修改过则为 nil；sshd jail 监视
	// 这些端口而不是 22。
	SSHPorts func() []int
	// 若设置了 Fail，则在操作的每个步骤之前都会调用它；返回错误
	// 会让该步骤失败（用于测试以及真实主机测试的回滚检查）。
	Fail func(id, step string) error
	now  func() time.Time
	// demo 保存试运行中的 Fail2ban 封禁记录。
	demo map[string][]string
}

// NewManager 返回一个 Manager。在模拟器上，版本是虚构的，
// 服务一律视为正在运行。
func NewManager(h host.Host, sites *site.Manager, db *database.Manager, l *laravel.Manager) *Manager {
	_, sim := h.(*host.Simulator)
	m := &Manager{h: h, sim: sim, sites: sites, db: db, laravel: l, busy: map[string]string{}, now: time.Now}
	m.comps = map[string]*component{}
	for _, c := range catalog() {
		m.comps[c.id] = c
	}
	return m
}

var (
	idRe  = regexp.MustCompile(`^[a-z0-9][a-z0-9.-]{0,31}$`)
	runRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)
)

func (m *Manager) get(id string) (*component, error) {
	if !idRe.MatchString(id) {
		return nil, invalid("component id %q is not valid", id)
	}
	c, ok := m.comps[id]
	if !ok {
		return nil, invalid("unknown component %q", id)
	}
	return c, nil
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

// Status 描述一个组件。
type Status struct {
	ID        string `json:"id"`
	Installed bool   `json:"installed"`
	Version   string `json:"version,omitempty"`
	// 当存在比 Version 更新的版本时设置 Latest。
	Latest string `json:"latest,omitempty"`
	// Candidate 是尚未安装时安装将带来的版本，
	// CandidateFrom 表示其来源：作为 host 和 path 的 apt 归档源、
	// nodejs.org 或 getcomposer.org。当尚不清楚时，
	// 两者都为空（由 component.check 查明）。
	Candidate     string `json:"candidate,omitempty"`
	CandidateFrom string `json:"candidate_from,omitempty"`
	// Choices 是数据库服务器可供安装的主版本，
	// 默认版本排在首位（database.Releases）。
	Choices []database.Release `json:"choices,omitempty"`
	// 当组件的所有服务都处于活动状态时 Running 为 true。
	Running bool     `json:"running"`
	Units   []string `json:"units,omitempty"`
	// Busy 表示该操作运行期间的安装、移除或更新。
	Busy string `json:"busy,omitempty"`
	// UsedBy 列出服务器自身对它的用途（使用 Apache 的站点、
	// webmail 所用的 PHP 版本）；此时它不能被移除。
	UsedBy []string `json:"used_by,omitempty"`
	// Required 说明它为何永远不能被移除。
	Required string         `json:"required,omitempty"`
	Settings map[string]any `json:"settings,omitempty"`
	// Default 标记构建所使用的 Node.js 发行线。
	Default bool `json:"default,omitempty"`
	// Upgrade 是已安装数据库服务器可升级到的主版本
	// （component.upgrade），Kept 是升级保留的旧版本，
	// 直到 component.remove-old 或保留期结束。
	Upgrade *database.UpgradeOffer `json:"upgrade,omitempty"`
	Kept    *database.Kept         `json:"kept,omitempty"`
}

// List 是每个组件的状态。
type List struct {
	Components []Status `json:"components"`
	// CheckedAt 是 component.check 上次刷新软件包列表的时间。
	CheckedAt string `json:"checked_at,omitempty"`
	// 当系统软件包升级运行时设置 PackagesBusy
	// （packages.upgrade）。
	PackagesBusy string `json:"packages_busy,omitempty"`
}

// List 报告每个组件。它读取软件包版本和服务
// 状态，不改变任何内容。
func (m *Manager) List(ctx context.Context) List {
	ids := make([]string, 0, len(m.comps))
	for id := range m.comps {
		ids = append(ids, id)
	}
	sort.Strings(ids)

	latest := m.loadLatest()
	var pkgs, all, units []string
	installed := map[string]bool{}
	for _, id := range ids {
		c := m.comps[id]
		installed[id] = c.isInstalled(m)
		if c.versionPkg != "" {
			all = append(all, c.pkg(m))
		}
		if installed[id] {
			if c.versionPkg != "" {
				pkgs = append(pkgs, c.pkg(m))
			}
			units = append(units, c.unitsOf(m)...)
		}
	}
	versions := m.versions(ctx, pkgs)
	candidates := m.candidates(ctx, all)
	active := m.active(ctx, units)

	m.mu.Lock()
	busy := map[string]string{}
	for k, v := range m.busy {
		busy[k] = v
	}
	m.mu.Unlock()

	out := List{Components: []Status{}, CheckedAt: latest.CheckedAt, PackagesBusy: busy[packagesBusy]}
	for _, id := range ids {
		c := m.comps[id]
		s := Status{ID: id, Installed: installed[id], Busy: busy[id], Required: c.required}
		if s.Installed {
			if c.versionPkg != "" {
				s.Version = versions[c.pkg(m)]
				if cand := candidates[c.pkg(m)].Version; cand != "" && cand != s.Version {
					s.Latest = cand
				}
			}
			if c.version != nil {
				s.Version = c.version(ctx, m)
				if l := latest.Versions[id]; l != "" && l != s.Version && s.Version != "" {
					s.Latest = l
				}
			}
			s.Units = c.unitsOf(m)
			s.Running = true
			for _, u := range s.Units {
				s.Running = s.Running && active[u]
			}
			if c.inUse != nil {
				s.UsedBy = c.inUse(m)
			}
			if c.isDefault != nil {
				s.Default = c.isDefault(m)
			}
			if c.choices != nil {
				s.Upgrade = m.db.Offer(id, s.Version)
				s.Kept = m.db.KeptVersion(id)
			}
		} else {
			var cand aptcache.Candidate
			switch {
			case c.choices != nil:
				// apt 未列出的归档源是上次检查时读取的。
				s.Choices = c.choices(ctx, m, false)
				for i, r := range s.Choices {
					if r.Version == "" {
						for _, l := range latest.Choices[id] {
							if l.Major == r.Major {
								s.Choices[i].Version, s.Choices[i].From = l.Version, l.From
							}
						}
					}
				}
				cand = aptcache.Candidate{Version: s.Choices[0].Version, From: s.Choices[0].From}
			case c.versionPkg != "":
				cand = candidates[c.pkg(m)]
			}
			if cand.Version == "" {
				cand = latest.Candidates[id]
			}
			s.Candidate, s.CandidateFrom = cand.Version, cand.From
		}
		if c.settings != nil {
			s.Settings = c.settings(m)
		}
		out.Components = append(out.Components, s)
	}
	return out
}

// Check 刷新软件包列表，并向 Node.js 和 Composer 询问
// 它们的最新版本，这样 List 就能判断有哪些可用更新以及
// 安装会带来什么。
func (m *Manager) Check(ctx context.Context) (List, error) {
	if !m.op.TryLock() {
		return List{}, ErrBusy
	}
	// 升级后保留的旧数据库服务器版本在保留期
	// 结束后删除。
	m.db.PruneKept(ctx, nil)
	if _, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv}); err != nil {
		m.op.Unlock()
		return List{}, opError(fmt.Errorf("apt-get update failed: %w", err))
	}
	m.refreshPackages(ctx)
	l := latestState{Versions: map[string]string{}, Candidates: map[string]aptcache.Candidate{}, Choices: map[string][]database.Release{}, CheckedAt: m.now().UTC().Format(time.RFC3339)}
	for id, c := range m.comps {
		switch {
		case c.isInstalled(m):
			if c.latest == nil {
				continue
			}
			if v, err := c.latest(ctx, m); err == nil {
				l.Versions[id] = v
			}
		case c.choices != nil:
			l.Choices[id] = c.choices(ctx, m, true)
		case c.latest != nil && c.from != "":
			if v, err := c.latest(ctx, m); err == nil && v != "" {
				l.Candidates[id] = aptcache.Candidate{Version: v, From: c.from}
			}
		}
	}
	err := m.saveLatest(l)
	m.op.Unlock()
	if err != nil {
		return List{}, opError(err)
	}
	return m.List(ctx), nil
}

type latestState struct {
	// Versions 是已安装组件中不来自 apt 的最新版本；
	// Candidates 是在 apt 自身列表无法判断时安装其余组件
	// 将会带来的版本。
	Versions   map[string]string             `json:"versions"`
	Candidates map[string]aptcache.Candidate `json:"candidates,omitempty"`
	Choices    map[string][]database.Release `json:"choices,omitempty"`
	CheckedAt  string                        `json:"checked_at"`
}

func (m *Manager) loadLatest() latestState {
	var l latestState
	data, err := os.ReadFile(m.h.Path(latestFile))
	if err == nil {
		_ = json.Unmarshal(data, &l)
	}
	if l.Versions == nil {
		l.Versions = map[string]string{}
	}
	if l.Candidates == nil {
		l.Candidates = map[string]aptcache.Candidate{}
	}
	if l.Choices == nil {
		l.Choices = map[string][]database.Release{}
	}
	return l
}

func (m *Manager) saveLatest(l latestState) error {
	if err := os.MkdirAll(m.h.Path(stateDir), 0o755); err != nil {
		return err
	}
	data, _ := json.MarshalIndent(l, "", "  ")
	return os.WriteFile(m.h.Path(latestFile), data, 0o644)
}

// OpSpec 请求对某个组件执行操作。
type OpSpec struct {
	ID string `json:"id"`
	// Run 指定进度写入的日志（component.run.read）。
	Run string `json:"run"`
	// 对于数据库服务器，Port 是 Web 数据库管理器的端口。
	Port int `json:"port,omitempty"`
	// Version 是数据库服务器安装所用的主版本
	// （其 Choices 之一；"" 表示默认版本），或升级到的版本。
	Version string `json:"version,omitempty"`
}

// Result 是操作后组件的状态。
type Result struct {
	Action string `json:"action"`
	Status Status `json:"status"`
}

// Install 安装组件，或修复已安装的组件。
func (m *Manager) Install(ctx context.Context, spec OpSpec) (Result, error) {
	return m.operate(ctx, spec, "install")
}

// Remove 卸载无人使用的组件。
func (m *Manager) Remove(ctx context.Context, spec OpSpec) (Result, error) {
	return m.operate(ctx, spec, "remove")
}

// Update 安装组件的最新版本。
func (m *Manager) Update(ctx context.Context, spec OpSpec) (Result, error) {
	return m.operate(ctx, spec, "update")
}

// Upgrade 将数据库服务器迁移到 Cpx 提供的下一个主版本，
// 并保留其数据（database.Manager.Upgrade）。
func (m *Manager) Upgrade(ctx context.Context, spec OpSpec) (Result, error) {
	return m.operate(ctx, spec, "upgrade")
}

// RemoveOld 删除升级保留的旧版本。
func (m *Manager) RemoveOld(ctx context.Context, spec OpSpec) (Result, error) {
	return m.operate(ctx, spec, "remove-old")
}

func (m *Manager) operate(ctx context.Context, spec OpSpec, action string) (Result, error) {
	c, err := m.get(spec.ID)
	if err != nil {
		return Result{}, err
	}
	if !runRe.MatchString(spec.Run) {
		return Result{}, invalid("run %q must be 1-64 letters, digits, - or _", spec.Run)
	}
	if !m.op.TryLock() {
		return Result{}, ErrBusy
	}
	defer m.op.Unlock()
	w, err := m.openRun(spec.Run)
	if err != nil {
		return Result{}, opError(err)
	}
	defer w.Close()

	m.mu.Lock()
	m.busy[c.id] = action
	m.mu.Unlock()
	defer func() {
		m.mu.Lock()
		delete(m.busy, c.id)
		m.mu.Unlock()
	}()

	o := &op{ctx: ctx, m: m, c: c, w: w, port: spec.Port, version: spec.Version}
	switch action {
	case "install":
		err = o.install()
	case "remove":
		err = o.remove()
	case "upgrade":
		err = o.upgrade()
	case "remove-old":
		err = o.removeOld()
	default:
		err = o.update()
	}
	if err != nil {
		fmt.Fprintf(w, "✗ %s\n", lastLine(err.Error()))
		return Result{}, opError(err)
	}
	fmt.Fprintln(w, "✓ "+i18n.T(ctx, map[string]string{"install": "Installed", "remove": "Removed", "update": "Updated", "upgrade": "Upgraded", "remove-old": "Old version removed"}[action]))
	for _, s := range m.List(ctx).Components {
		if s.ID == c.id {
			return Result{Action: action, Status: s}, nil
		}
	}
	return Result{Action: action}, nil
}

func lastLine(s string) string {
	s = strings.TrimSpace(s)
	if len(s) > 600 {
		s = "..." + s[len(s)-600:]
	}
	return strings.ReplaceAll(s, "\n", " ")
}

// openRun 创建一次运行的日志，仅 root 可读。
func (m *Manager) openRun(run string) (*os.File, error) {
	dir := m.h.Path(runDir)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	if entries, err := os.ReadDir(dir); err == nil {
		for _, e := range entries {
			if fi, err := e.Info(); err == nil && time.Since(fi.ModTime()) > runKeep {
				_ = os.Remove(dir + "/" + e.Name())
			}
		}
	}
	return os.OpenFile(dir+"/"+run+".log", os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
}

// RunChunk 是运行日志的一部分。
type RunChunk struct {
	Data   string `json:"data"`
	Offset int64  `json:"offset"`
	Size   int64  `json:"size"`
	// 操作完成后 Done 为 true。
	Done bool `json:"done"`
}

const maxChunk = 128 << 10

// ReadRun 返回从 offset 开始的运行日志，并在换行处截断。
func (m *Manager) ReadRun(run string, offset int64) (RunChunk, error) {
	if !runRe.MatchString(run) {
		return RunChunk{}, invalid("run %q must be 1-64 letters, digits, - or _", run)
	}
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
		// 最后一行说明操作是否已完成。
		lines := strings.Split(strings.TrimRight(string(buf), "\n"), "\n")
		last := lines[len(lines)-1]
		done = strings.HasPrefix(last, "✓ ") || strings.HasPrefix(last, "✗ ")
	}
	return RunChunk{Data: string(buf), Offset: end, Size: fi.Size(), Done: done}, nil
}

// Settings 是面板可以更改的组件设置。
type Settings struct {
	// ModSecurity："detect" 记录攻击，"block" 还会拒绝攻击。
	ModSecurityMode string `json:"modsecurity_mode"`
	// ModSecurityParanoia 是 CRS 防护级别，1（误报少）
	// 到 4。
	ModSecurityParanoia int `json:"modsecurity_paranoia"`
}

func (m *Manager) loadSettings() Settings {
	s := Settings{ModSecurityMode: "detect", ModSecurityParanoia: 1}
	if data, err := os.ReadFile(m.h.Path(settingsFile)); err == nil {
		_ = json.Unmarshal(data, &s)
	}
	return s
}

// ConfigureSpec 更改组件的设置。
type ConfigureSpec struct {
	ID       string   `json:"id"`
	Settings Settings `json:"settings"`
}

// Configure 将新设置应用到已安装组件；若服务
// 拒绝这些设置，则恢复之前的设置。
func (m *Manager) Configure(ctx context.Context, spec ConfigureSpec) (Status, error) {
	c, err := m.get(spec.ID)
	if err != nil {
		return Status{}, err
	}
	if c.applySettings == nil {
		return Status{}, invalid("%s has no settings", c.id)
	}
	if !m.op.TryLock() {
		return Status{}, ErrBusy
	}
	defer m.op.Unlock()
	if !c.isInstalled(m) {
		return Status{}, invalid("%s is not installed", c.id)
	}
	o := &op{ctx: ctx, m: m, c: c, w: io.Discard}
	if err := c.applySettings(o, spec.Settings); err != nil {
		return Status{}, opError(err)
	}
	for _, s := range m.List(ctx).Components {
		if s.ID == c.id {
			return s, nil
		}
	}
	return Status{}, nil
}

// writeSettings 以事务方式保存设置，因此应用失败时
// 会恢复之前的设置。
func (m *Manager) writeSettings(t *txn.Tx, s Settings) error {
	data, _ := json.MarshalIndent(s, "", "  ")
	if err := t.RootDir("/etc/cpx", 0o755, 0, 0); err != nil {
		return err
	}
	return t.WriteOwned(settingsFile, append(data, '\n'), 0o644, 0, 0)
}
