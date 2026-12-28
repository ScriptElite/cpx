// Package cron 运行站点的计划任务（计划任务）。
//
// 系统的 cron 守护进程启动这些任务：每个站点在
// /etc/cron.d 中有一个文件，其行以 "cpx-agent cron-exec" 开头，以站点
// 用户身份运行。cron-exec（Exec）从站点状态中读取任务，以
// /bin/sh 在站点目录中用小型的固定环境执行其命令，
// 强制任务超时；当上一轮仍在进行时拒绝启动新的运行，
// 并在用户自己的 home 中保存每次运行的记录（退出码、
// 耗时、输出末尾 MaxOutput 字节），agent 会
// 谨慎地将其读回（Runs）。
//
// 布局（以用户 coffee 和站点 coffee.com 为例）：
//
//	/etc/cpx/cron/coffee.com.json             站点的任务，root:coffee 0640（cron-exec 以 coffee 身份读取）
//	/etc/cron.d/cpx-coffee_com                已启用的任务，以 crontab 行表示，root 0644
//	/var/lib/cpx/cron/php/<version>/php      站点的 PHP，位于任务 PATH 的最前面
//	/home/coffee/.cpx/cron/coffee.com/<id>/    锁、running.json 和 runs/<start>.json（最新的 RunsKept 条）
//
// 被暂停的站点保留其任务但不启用任何任务：其 crontab 文件
// 会被删除，其状态保留。
package cron

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/panel"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	// StateDir 保存每个站点一个状态文件。
	StateDir = "/etc/cpx/cron"
	// CronDir 是 cron 守护进程读取系统 crontab 的目录。
	CronDir = "/etc/cron.d"
	// ShimRoot 为每个 PHP 版本保存一个文件夹，其中包含指向它的 php 链接。
	ShimRoot = "/var/lib/cpx/cron/php"
	// InstalledExe 是已安装服务器上的 agent。它在更新之间
	// 位置不变；而 os.Executable 所指的发布文件夹则会变。
	InstalledExe = panel.CurrentLink + "/bin/cpx-agent"

	// MaxTasks 限制单个站点的任务数量。
	MaxTasks = 100
	// MaxCommand 限制任务命令的长度（字节）。
	MaxCommand = 2000
	// DefaultTimeout 是面板未指定时的任务超时。
	DefaultTimeout = 3600
	// MaxTimeout 限制任务超时（秒）。
	MaxTimeout = 86400
	// MaxOutput 是保留的运行输出量：末尾的字节。
	MaxOutput = 64 << 10
	// RunsKept 是每个任务保留的运行记录数量。
	RunsKept = 20
	// maxRecord 限制 agent 读取的记录文件大小。
	maxRecord = 256 << 10
	// basePath 是 PHP 文件夹之后任务的 PATH。
	basePath = "/usr/local/bin:/usr/bin:/bin"
)

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个有效请求在服务器上失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) {
		return err
	}
	return &OperationError{err}
}

// Task 是站点的一条计划命令。
type Task struct {
	// ID 是面板中任务的 id，在站点内唯一。
	ID int `json:"id"`
	// Schedule 具有 crontab(5) 的五个字段：分钟、小时、日、
	// 月、星期。
	Schedule string `json:"schedule"`
	// Command 在站点文件夹中以 /bin/sh -c 运行。
	Command string `json:"command"`
	Enabled bool   `json:"enabled"`
	// Timeout 是一次运行可用的时长（秒，0 时为
	// DefaultTimeout）；到达后运行会被停止。
	Timeout int `json:"timeout"`
}

// Spec 是站点的所有任务，即面板期望的内容。它也是
// 状态文件所保存的内容。
type Spec struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
	// PHP 是站点的 PHP 版本：命令中的 "php" 会运行它。
	PHP   string `json:"php"`
	Tasks []Task `json:"tasks"`
}

// Manager 应用站点的任务。
type Manager struct {
	h host.Host
	// Exe 是 crontab 行所启动的 agent 二进制文件（cron-exec）。
	Exe string
	// Demo 为新任务生成虚构的运行记录，使试运行的
	// 页面展示历史。
	Demo bool
	// Spawn 若设置，则替代启动手动运行（测试用）。
	Spawn func(ctx context.Context, user, domain string, id int) error
	now   func() time.Time
	mu    sync.Mutex
}

// NewManager 返回一个管理器。在已安装服务器上，crontab 行
// 启动 InstalledExe，否则启动本二进制文件。
func NewManager(h host.Host) *Manager {
	m := &Manager{h: h, now: time.Now}
	if _, err := os.Stat(h.Path(InstalledExe)); err == nil {
		m.Exe = InstalledExe
	} else if exe, err := os.Executable(); err == nil {
		if real, err := filepath.EvalSymlinks(exe); err == nil {
			exe = real
		}
		m.Exe = exe
	}
	return m
}

func (m *Manager) sim() bool {
	_, ok := m.h.(*host.Simulator)
	return ok
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

// StateFile 是站点任务的状态。
func StateFile(domain string) string { return StateDir + "/" + domain + ".json" }

// CronFile 是站点的 crontab。cron 守护进程会忽略名称含点号的文件，
// 因此 [a-zA-Z0-9_-] 之外的每个字符都变成 _。
func CronFile(domain string) string {
	b := []byte(domain)
	for i, c := range b {
		if !(c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || c >= '0' && c <= '9' || c == '_' || c == '-') {
			b[i] = '_'
		}
	}
	return CronDir + "/cpx-" + string(b)
}

// ShimDir 是某 PHP 版本下位于任务 PATH 最前面的文件夹。
func ShimDir(php string) string { return ShimRoot + "/" + php }

// TaskDir 保存任务的锁、运行标记和运行记录。
func TaskDir(user, domain string, id int) string {
	return SitesDir(user, domain) + "/" + strconv.Itoa(id)
}

// SitesDir 保存站点任务的运行记录。
func SitesDir(user, domain string) string { return "/home/" + user + "/.cpx/cron/" + domain }

func siteDir(user, domain string) string { return "/home/" + user + "/web/" + domain }

// exeRe 表示可在 crontab 行中不加引号的路径。
var exeRe = regexp.MustCompile(`^/[A-Za-z0-9._/+-]+$`)

// validate 检查 spec 并填充默认值。调度会被
// 规范化。
func (spec *Spec) validate() error {
	if err := site.ValidateDomain(spec.Domain); err != nil {
		return invalid("%s", err.Error())
	}
	if err := site.ValidateUser(spec.User); err != nil {
		return invalid("%s", err.Error())
	}
	if spec.PHP != "" {
		if err := site.ValidatePHPVersion(spec.PHP); err != nil {
			return invalid("%s", err.Error())
		}
	}
	if len(spec.Tasks) > MaxTasks {
		return invalid("a site can have at most %d scheduled tasks", MaxTasks)
	}
	if spec.Tasks == nil {
		spec.Tasks = []Task{}
	}
	seen := map[int]bool{}
	for i := range spec.Tasks {
		t := &spec.Tasks[i]
		if t.ID < 1 {
			return invalid("task ids must be positive, not %d", t.ID)
		}
		if seen[t.ID] {
			return invalid("task %d is listed twice", t.ID)
		}
		seen[t.ID] = true
		s, err := NormalizeSchedule(t.Schedule)
		if err != nil {
			return err
		}
		t.Schedule = s
		if strings.TrimSpace(t.Command) == "" {
			return invalid("task %d has no command", t.ID)
		}
		if len(t.Command) > MaxCommand {
			return invalid("the command of task %d is longer than %d bytes", t.ID, MaxCommand)
		}
		if strings.ContainsAny(t.Command, "\n\r\x00") {
			return invalid("the command of task %d must be a single line", t.ID)
		}
		if t.Timeout == 0 {
			t.Timeout = DefaultTimeout
		}
		if t.Timeout < 1 || t.Timeout > MaxTimeout {
			return invalid("the timeout of task %d must be from 1 to %d seconds", t.ID, MaxTimeout)
		}
	}
	return nil
}

// owner 在确认后返回站点的用户：一个存在且非 root 的
// 账户，具有站点布局的 home 和站点文件夹。
func (m *Manager) owner(user, domain string) (host.User, error) {
	u, err := m.h.LookupUser(user)
	if err != nil {
		return host.User{}, invalid("site user %s: %v", user, err)
	}
	if u.UID == 0 || filepath.Clean(u.Home) != "/home/"+user {
		return host.User{}, invalid("%s is not a site user", user)
	}
	if !m.exists(siteDir(user, domain)) {
		return host.User{}, invalid("the site folder %s is missing", siteDir(user, domain))
	}
	return u, nil
}

func (m *Manager) load(domain string) (*Spec, error) {
	data, err := os.ReadFile(m.h.Path(StateFile(domain)))
	if err != nil {
		return nil, err
	}
	var st Spec
	if err := json.Unmarshal(data, &st); err != nil {
		return nil, fmt.Errorf("%s: %w", StateFile(domain), err)
	}
	return &st, nil
}

// loadSite 返回站点状态，拒绝没有状态的站点。
func (m *Manager) loadSite(domain string) (*Spec, error) {
	if err := site.ValidateDomain(domain); err != nil {
		return nil, invalid("%s", err.Error())
	}
	st, err := m.load(domain)
	if errors.Is(err, os.ErrNotExist) {
		return nil, invalid("%s has no scheduled tasks", domain)
	}
	return st, err
}

// Applied 是 Apply 的结果。
type Applied struct {
	Tasks   int `json:"tasks"`
	Enabled int `json:"enabled"`
}

// Apply 替换站点的任务。失败时保留原有的
// 任务。
func (m *Manager) Apply(ctx context.Context, spec Spec) (Applied, error) {
	if err := spec.validate(); err != nil {
		return Applied{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	res, err := m.apply(ctx, spec)
	return res, opError(err)
}

func (m *Manager) apply(ctx context.Context, spec Spec) (res Applied, err error) {
	owner, err := m.owner(spec.User, spec.Domain)
	if err != nil {
		return Applied{}, err
	}
	prev, err := m.load(spec.Domain)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return Applied{}, err
	}
	if prev != nil && prev.User != spec.User {
		return Applied{}, invalid("the tasks of %s belong to %s", spec.Domain, prev.User)
	}
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
				err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
			}
		}
	}()
	if err := m.write(t, &spec, owner); err != nil {
		return Applied{}, err
	}

	// 被删除的任务会一并删除其历史。
	if prev != nil {
		keep := map[int]bool{}
		for _, task := range spec.Tasks {
			keep[task.ID] = true
		}
		for _, task := range prev.Tasks {
			if !keep[task.ID] {
				m.removeHistory(ctx, spec.User, TaskDir(spec.User, spec.Domain, task.ID))
			}
		}
	}
	if m.Demo {
		m.seed(spec)
	}
	res.Tasks = len(spec.Tasks)
	for _, task := range spec.Tasks {
		if task.Enabled {
			res.Enabled++
		}
	}
	return res, nil
}

// write 将站点的状态、PHP 文件夹和 crontab 写入到位。
func (m *Manager) write(t *txn.Tx, spec *Spec, owner host.User) error {
	if err := t.RootDir(StateDir, 0o711, 0, 0); err != nil {
		return err
	}
	data, err := json.MarshalIndent(spec, "", "  ")
	if err != nil {
		return err
	}
	// 站点的用户会读取它（cron-exec）；其他人不可以：命令
	// 可能包含机密。
	if err := t.WriteOwned(StateFile(spec.Domain), append(data, '\n'), 0o640, 0, owner.GID); err != nil {
		return err
	}
	if err := m.shim(t, spec.PHP); err != nil {
		return err
	}
	return m.writeCrontab(t, spec)
}

// shim 在该版本已安装时，将 php 链接到位于任务 PATH
// 最前面文件夹中的站点 PHP 版本。
func (m *Manager) shim(t *txn.Tx, php string) error {
	if php == "" || !m.exists("/usr/bin/php"+php) {
		return nil
	}
	for _, d := range []string{"/var/lib/cpx", "/var/lib/cpx/cron", ShimRoot, ShimDir(php)} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return err
		}
	}
	return t.ReplaceSymlink("/usr/bin/php"+php, ShimDir(php)+"/php")
}

// Crontab 渲染站点的 crontab 文件；没有启用任务时返回 ""。
func Crontab(spec Spec, exe string) string {
	var b strings.Builder
	n := 0
	for _, task := range spec.Tasks {
		if !task.Enabled {
			continue
		}
		if n == 0 {
			fmt.Fprintf(&b, "# %s. Manual changes are overwritten.\n", txn.Marker)
			fmt.Fprintf(&b, "# Scheduled tasks of %s: each runs as %s through cpx-agent cron-exec.\n", spec.Domain, spec.User)
			b.WriteString("SHELL=/bin/sh\nMAILTO=\"\"\n\n")
		}
		n++
		fmt.Fprintf(&b, "%s %s %s cron-exec %s %d\n", task.Schedule, spec.User, exe, spec.Domain, task.ID)
	}
	return b.String()
}

func (m *Manager) writeCrontab(t *txn.Tx, spec *Spec) error {
	exe := m.Exe
	if !exeRe.MatchString(exe) && m.Demo {
		// 试运行的二进制文件可以位于任意位置（go run）；
		// 无论如何都不会运行其 crontab。
		exe = InstalledExe
	}
	content := Crontab(*spec, exe)
	if content == "" {
		return t.RemoveFile(CronFile(spec.Domain))
	}
	if !exeRe.MatchString(exe) {
		return fmt.Errorf("the agent's path %q cannot go into a crontab", exe)
	}
	if err := t.RootDir(CronDir, 0o755, 0, 0); err != nil {
		return err
	}
	return t.WriteFileMode(CronFile(spec.Domain), []byte(content), 0o644, 0, 0)
}

// removeHistory 以站点用户身份删除运行记录（这是
// 该用户的文件夹），前提是该用户仍然存在。
func (m *Manager) removeHistory(ctx context.Context, user, dir string) {
	if _, err := m.h.LookupUser(user); err != nil {
		return
	}
	if _, err := os.Lstat(m.h.Path(dir)); err != nil {
		return
	}
	_, _ = m.h.Run(ctx, host.AsUser(user, host.Command{Name: "rm", Args: []string{"-rf", "--one-file-system", dir}}))
}

// Remove 删除站点的任务：其 crontab、状态和运行记录。
// 删除没有任务的站点会成功。
func (m *Manager) Remove(ctx context.Context, domain string) (map[string]bool, error) {
	if err := site.ValidateDomain(domain); err != nil {
		return nil, invalid("%s", err.Error())
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if err := m.remove(ctx, domain); err != nil {
		return nil, opError(err)
	}
	return map[string]bool{"removed": true}, nil
}

func (m *Manager) remove(ctx context.Context, domain string) error {
	st, err := m.load(domain)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	t := txn.New(m.h)
	if err := t.RemoveFile(CronFile(domain)); err != nil {
		return err
	}
	if err := os.Remove(m.h.Path(StateFile(domain))); err != nil && !errors.Is(err, os.ErrNotExist) {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return err
	}
	if st != nil && site.ValidateUser(st.User) == nil {
		m.removeHistory(ctx, st.User, SitesDir(st.User, domain))
	}
	return nil
}

// Reconcile 依据每个站点的状态重新写入其 crontab 和 PHP 文件夹，
// 使用当前的 Exe（更新后 agent 的路径可能
// 已改变），并删除 Cpx 为没有状态的站点写入的
// crontab。agent 在启动时调用它。
func (m *Manager) Reconcile(ctx context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	entries, err := os.ReadDir(m.h.Path(StateDir))
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	var errs []error
	want := map[string]bool{}
	for _, e := range entries {
		domain, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok || !e.Type().IsRegular() || site.ValidateDomain(domain) != nil {
			continue
		}
		want[CronFile(domain)] = true
		if err := m.reconcile(ctx, domain); err != nil {
			errs = append(errs, fmt.Errorf("%s: %w", domain, err))
		}
	}
	files, _ := os.ReadDir(m.h.Path(CronDir))
	for _, f := range files {
		abs := CronDir + "/" + f.Name()
		if !strings.HasPrefix(f.Name(), "cpx-") || want[abs] {
			continue
		}
		// 没有该标记的文件属于其他人。
		if data, err := os.ReadFile(m.h.Path(abs)); err != nil || !txn.HasMarker(data) {
			continue
		}
		t := txn.New(m.h)
		if err := t.RemoveFile(abs); err != nil {
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

func (m *Manager) reconcile(ctx context.Context, domain string) error {
	st, err := m.load(domain)
	if err != nil {
		return err
	}
	t := txn.New(m.h)
	owner, err := m.h.LookupUser(st.User)
	if err != nil || st.Domain != domain || site.ValidateUser(st.User) != nil {
		// 用户已不存在时无法运行任何东西。
		return t.RemoveFile(CronFile(domain))
	}
	if err := m.write(t, st, owner); err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return err
	}
	return nil
}

// RunSpec 指定一个任务。
type RunSpec struct {
	Domain string `json:"domain"`
	ID     int    `json:"id"`
}

// Started 是 Run 的结果。
type Started struct {
	Started bool `json:"started"`
	// Running 为真表示任务仍在运行，因此没有启动
	// 新的运行。
	Running bool `json:"running,omitempty"`
}

// Run 立即以站点用户在后台启动任务（触发方式为
// "manual" 的运行）。仍在运行的任务不会
// 再次启动。
func (m *Manager) Run(ctx context.Context, spec RunSpec) (Started, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	st, err := m.loadSite(spec.Domain)
	if err != nil {
		return Started{}, opError(err)
	}
	if find(st.Tasks, spec.ID) == nil {
		return Started{}, invalid("%s has no task %d", spec.Domain, spec.ID)
	}
	owner, err := m.owner(st.User, st.Domain)
	if err != nil {
		return Started{}, err
	}
	if running, _ := m.running(owner, spec.Domain, spec.ID); running != nil {
		return Started{Running: true}, nil
	}
	if m.sim() {
		if err := m.simulateRun(st.User, spec.Domain, spec.ID); err != nil {
			return Started{}, opError(err)
		}
		return Started{Started: true}, nil
	}
	if err := m.spawn(ctx, st.User, spec.Domain, spec.ID); err != nil {
		return Started{}, opError(fmt.Errorf("starting the task failed: %w", err))
	}
	return Started{Started: true}, nil
}

func find(tasks []Task, id int) *Task {
	for i := range tasks {
		if tasks[i].ID == id {
			return &tasks[i]
		}
	}
	return nil
}

// RunsSpec 请求任务最新的运行记录。
type RunsSpec struct {
	Domain string `json:"domain"`
	ID     int    `json:"id"`
	// Limit 是要返回的记录数（默认值也是上限：RunsKept）。
	Limit int `json:"limit"`
}

// Runs 是任务的历史。
type Runs struct {
	// 运行记录按最新在前排列。
	Runs    []Record `json:"runs"`
	Running bool     `json:"running"`
	// RunningSince 是当前运行的开始时间。
	RunningSince *time.Time `json:"running_since,omitempty"`
}

// Runs 读取任务的运行记录，最新在前。它们位于站点
// 用户的 home 中，该用户可更改，因此读取时不
// 跟随符号链接并有大小限制；无法解析的文件
// 会被跳过。
func (m *Manager) Runs(_ context.Context, spec RunsSpec) (Runs, error) {
	if spec.Limit == 0 {
		spec.Limit = RunsKept
	}
	if spec.Limit < 1 || spec.Limit > RunsKept {
		return Runs{}, invalid("limit must be from 1 to %d", RunsKept)
	}
	st, err := m.loadSite(spec.Domain)
	if err != nil {
		return Runs{}, opError(err)
	}
	if spec.ID < 1 {
		return Runs{}, invalid("task ids must be positive, not %d", spec.ID)
	}
	owner, err := m.h.LookupUser(st.User)
	if err != nil {
		return Runs{}, invalid("site user %s: %v", st.User, err)
	}
	res := Runs{Runs: m.records(owner, spec.Domain, spec.ID, spec.Limit)}
	if r, _ := m.running(owner, spec.Domain, spec.ID); r != nil {
		res.Running = true
		since := r.StartedAt
		res.RunningSince = &since
	}
	return res, nil
}

// sortRecords 将记录文件名按最新在前排序。
func sortRecords(names []string) []string {
	var out []string
	for _, n := range names {
		if stem, ok := strings.CutSuffix(n, ".json"); ok && digits(stem, 20) {
			out = append(out, n)
		}
	}
	sort.Slice(out, func(i, j int) bool {
		a, _ := strconv.ParseInt(strings.TrimSuffix(out[i], ".json"), 10, 64)
		b, _ := strconv.ParseInt(strings.TrimSuffix(out[j], ".json"), 10, 64)
		return a > b
	})
	return out
}
