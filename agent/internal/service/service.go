// Package service 展示并控制服务器的系统服务（面板的“服务”页面）：
// 来自 systemd 的状态、运行时长和开机设置，先执行服务自身的配置
// 检查再启动、停止、重启和重载，最近的 journal 日志行，以及少数
// 值得从面板修改的设置（Nginx 和 Apache 的限制、数据库服务器的
// 连接与缓冲区、Postfix 的邮件大小、PowerDNS 的缓存、查询日志
// 和区域传送），应用时支持回滚。
//
// 只列出并控制 Cpx 已知的服务。面板自身的服务（cpx-web、cpx-php、
// 其 PostgreSQL 集群与 worker）、SSH 以及 agent 本身可以重启但
// 绝不能被停止，因此面板不会把自己或管理员锁在外面。
package service

import (
	"context"
	"encoding/json"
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
)

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个在服务器上执行失败的合法请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// 服务的分组。
const (
	// GroupHosting 是客户站点、邮件和数据库使用的服务。
	GroupHosting = "hosting"
	// GroupSystem 是操作系统的服务。
	GroupSystem = "system"
	// GroupCpx 是面板自身的服务。
	GroupCpx = "cpx"
)

// def 描述 Cpx 已知的一个服务。
type def struct {
	unit  string
	name  string
	group string
	// marker 是安装后才会存在的文件（用于试运行）。
	marker string
	// test 在重启或重载前检查配置。
	test []string
	// reload 对于无法重载设置的服务为 false。
	reload bool
	// protect 说明该服务为何不能停止。
	protect string
	// settings 指定面板可修改的设置（Settings）。
	settings string
	// logs 是 journal 作为该服务日志的单元（默认：
	// 该单元本身）。
	logs []string
}

// PHPVersions 是要查找其 PHP-FPM 的 PHP 版本。
var PHPVersions = []string{"8.1", "8.2", "8.3", "8.4", "8.5", "8.6"}

const (
	protectPanel = "The panel needs it to run"
	protectSSH   = "Stopping SSH would lock you out of the server"
	protectAgent = "The panel manages the server through it"
)

// catalog 列出 Cpx 已知的所有服务，包括在服务器上找到的
// PostgreSQL 集群和 PHP 版本。
func (m *Manager) catalog() []def {
	// Apache 的设置位于 Cpx 自己的 Apache 配置中，只有
	// 从软件管理安装的 Apache 才有该配置。
	apacheSettings := ""
	if _, err := os.Stat(m.h.Path(apacheEnabled)); err == nil {
		apacheSettings = "apache"
	}
	defs := []def{
		{unit: "nginx", name: "Nginx", group: GroupHosting, marker: "/usr/sbin/nginx", test: []string{"nginx", "-t"}, reload: true, settings: "nginx"},
		{unit: "apache2", name: "Apache", group: GroupHosting, marker: "/usr/sbin/apache2", test: []string{"apache2ctl", "configtest"}, reload: true, settings: apacheSettings},
	}
	for _, v := range PHPVersions {
		defs = append(defs, def{unit: "php" + v + "-fpm", name: "PHP " + v + " (PHP-FPM)", group: GroupHosting, marker: "/usr/sbin/php-fpm" + v, test: []string{"php-fpm" + v, "-t"}, reload: true})
	}
	defs = append(defs,
		def{unit: "mysql", name: "MySQL", group: GroupHosting, marker: "/etc/mysql/mysql.conf.d/zz-cpx.cnf", settings: "database"},
		def{unit: "mariadb", name: "MariaDB", group: GroupHosting, marker: "/etc/mysql/mariadb.conf.d/90-cpx.cnf", settings: "database"},
	)
	for _, c := range m.clusters() {
		if c[1] == "main" {
			defs = append(defs, def{unit: "postgresql@" + c[0] + "-main", name: "PostgreSQL " + c[0], group: GroupHosting, reload: true, settings: "postgresql"})
		}
	}
	defs = append(defs,
		def{unit: "pdns@cpx", name: "PowerDNS (DNS server)", group: GroupHosting, marker: pdnsConf, test: []string{"pdns_server", "--config-name=cpx", "--config=check"}, settings: "powerdns"},
		def{unit: "postfix", name: "Postfix (sending and receiving mail)", group: GroupHosting, marker: "/usr/sbin/postfix", test: []string{"postfix", "check"}, reload: true, settings: "postfix", logs: []string{"postfix", "postfix@-"}},
		def{unit: "dovecot", name: "Dovecot (IMAP and POP3)", group: GroupHosting, marker: "/usr/sbin/dovecot", test: []string{"doveconf", "-n"}, reload: true},
		def{unit: "rspamd", name: "Rspamd (spam filter)", group: GroupHosting, marker: "/usr/bin/rspamd", test: []string{"rspamadm", "configtest"}, reload: true},
		def{unit: "redis-server@cpx-mail", name: "Redis (mail)", group: GroupHosting, marker: "/etc/redis/cpx-mail.conf"},
		def{unit: "memcached", name: "Memcached", group: GroupHosting, marker: "/usr/bin/memcached", settings: "memcached"},
		def{unit: "supervisor", name: "Supervisor", group: GroupHosting, marker: "/usr/bin/supervisord", reload: true},
		def{unit: "clamav-daemon", name: "ClamAV (virus scanner)", group: GroupHosting, marker: "/usr/sbin/clamd", reload: true},
		def{unit: "clamav-freshclam", name: "ClamAV signature updater", group: GroupHosting, marker: "/usr/bin/freshclam"},

		def{unit: "ssh", name: "SSH", group: GroupSystem, marker: "/usr/sbin/sshd", test: []string{"sshd", "-t"}, reload: true, protect: protectSSH},
		def{unit: "fail2ban", name: "Fail2ban", group: GroupSystem, marker: "/usr/bin/fail2ban-server", test: []string{"fail2ban-client", "--test"}, reload: true},
		def{unit: "cron", name: "Cron (scheduled tasks)", group: GroupSystem, marker: "/usr/sbin/cron"},

		def{unit: "cpx-agent", name: "Cpx Agent", group: GroupCpx, protect: protectAgent},
		def{unit: "cpx-web", name: "Panel web server (Nginx)", group: GroupCpx, marker: "/etc/cpx/web/nginx.conf", test: []string{"nginx", "-t", "-q", "-c", "/etc/cpx/web/nginx.conf"}, reload: true, protect: protectPanel},
		def{unit: "cpx-php", name: "Panel PHP", group: GroupCpx, marker: "/etc/cpx/web/php-fpm.conf", reload: true, protect: protectPanel},
	)
	for _, c := range m.clusters() {
		if c[1] == "cpx" {
			defs = append(defs, def{unit: "postgresql@" + c[0] + "-cpx", name: "Panel database (PostgreSQL " + c[0] + ")", group: GroupCpx, reload: true, protect: protectPanel})
		}
	}
	defs = append(defs,
		def{unit: "cpx-panel-queue", name: "Panel job queue", group: GroupCpx, marker: "/etc/systemd/system/cpx-panel-queue.service", protect: protectPanel},
		def{unit: "cpx-panel-scheduler", name: "Panel scheduler", group: GroupCpx, marker: "/etc/systemd/system/cpx-panel-scheduler.service", protect: protectPanel},
		def{unit: "cpx-panel-backups", name: "Panel backup queue", group: GroupCpx, marker: "/etc/systemd/system/cpx-panel-backups.service", protect: protectPanel},
	)
	return defs
}

var clusterRe = regexp.MustCompile(`^\d+$`)

// clusters 是服务器上已配置的 PostgreSQL 集群，形式为
// [版本, 名称]。
func (m *Manager) clusters() [][2]string {
	dirs, _ := filepath.Glob(m.h.Path("/etc/postgresql/*/*"))
	var out [][2]string
	for _, d := range dirs {
		v, name := filepath.Base(filepath.Dir(d)), filepath.Base(d)
		if !clusterRe.MatchString(v) || (name != "main" && name != "cpx") {
			continue
		}
		// 大版本升级后会保留一段时间的旧客户集群是故意停止的
		// （start.conf 为 "manual"）：不算服务。
		if b, err := os.ReadFile(filepath.Join(d, "start.conf")); name == "main" && err == nil && startsManually(string(b)) {
			continue
		}
		out = append(out, [2]string{v, name})
	}
	if m.sim && len(out) == 0 {
		// 试运行代表已安装的服务器，其上有面板自身的集群。
		out = append(out, [2]string{"16", "cpx"})
	}
	sort.Slice(out, func(i, j int) bool { return out[i][0]+out[i][1] < out[j][0]+out[j][1] })
	return out
}

// startsManually 读取集群的 start.conf："manual" 或 "disabled"。
func startsManually(conf string) bool {
	for _, line := range strings.Split(conf, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		return line == "manual" || line == "disabled"
	}
	return false
}

// Manager 读取并控制服务。
type Manager struct {
	h   host.Host
	sim bool
	mu  sync.Mutex
	now func() time.Time

	// Usage 若已设置，则返回监控组件为每个单元测得的 CPU
	// （单核百分比）和内存（包 monitor）。
	Usage func() map[string]Usage
	// SelfRestart 在应答发出后不久重启 agent。
	SelfRestart func(ctx context.Context) error
}

// Usage 是一个服务占用的资源。
type Usage struct {
	CPU    float64 `json:"cpu"`
	Memory uint64  `json:"memory"`
}

// NewManager 返回一个 Manager。在模拟器中，状态保存在模拟根目录
// 下的文件中。
func NewManager(h host.Host) *Manager {
	_, sim := h.(*host.Simulator)
	return &Manager{h: h, sim: sim, now: time.Now}
}

// Status 表示一个服务。
type Status struct {
	Unit  string `json:"unit"`
	Name  string `json:"name"`
	Group string `json:"group"`
	// State 是 systemd 的激活状态：active、reloading、inactive、
	// failed、activating 或 deactivating。
	State    string `json:"state"`
	SubState string `json:"sub_state"`
	// Enabled 是开机设置：enabled、disabled、static、masked 等。
	Enabled string `json:"enabled"`
	// Since 是服务进入当前状态的时间。
	Since    *time.Time `json:"since,omitempty"`
	PID      int        `json:"pid,omitempty"`
	Restarts int        `json:"restarts"`
	// 当设置无需重启即可重载时，CanReload 为 true。
	CanReload bool `json:"can_reload"`
	// Protected 说明它为何不能停止。
	Protected string `json:"protected,omitempty"`
	// Settings 指定面板可修改的设置。
	Settings string  `json:"settings,omitempty"`
	CPU      float64 `json:"cpu"`
	Memory   uint64  `json:"memory"`
	// Fragment 是 systemd 报告的该单元的 unit 文件。别名与其目标
	// 共享该文件，借此可以避免同一个运行中的服务被列出两次。
	Fragment string `json:"-"`
}

// List 报告每个已安装且已知的服务。
func (m *Manager) List(ctx context.Context) ([]Status, error) {
	defs := m.catalog()
	var out []Status
	var err error
	if m.sim {
		out = m.simList(defs)
	} else {
		out, err = m.show(ctx, defs)
		if err != nil {
			return nil, &OperationError{err}
		}
	}
	if m.Usage != nil {
		usage := m.Usage()
		for i := range out {
			if u, ok := usage[out[i].Unit]; ok && out[i].State != "inactive" && out[i].State != "failed" {
				out[i].CPU, out[i].Memory = u.CPU, u.Memory
			}
		}
	}
	return out, nil
}

var showProps = "Id,LoadState,ActiveState,SubState,UnitFileState,ActiveEnterTimestamp,InactiveEnterTimestamp,MainPID,NRestarts,MemoryCurrent,FragmentPath"

// show 向 systemd 查询这些单元，并略过未安装的单元。
func (m *Manager) show(ctx context.Context, defs []def) ([]Status, error) {
	args := []string{"show", "--timestamp=unix", "-p", showProps}
	for _, d := range defs {
		args = append(args, d.unit+".service")
	}
	out, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: args})
	if err != nil {
		return nil, err
	}
	blocks := strings.Split(strings.TrimSpace(out), "\n\n")
	if len(blocks) != len(defs) {
		return nil, fmt.Errorf("systemctl show returned %d units for %d", len(blocks), len(defs))
	}
	var list []Status
	for i, b := range blocks {
		p := map[string]string{}
		for _, line := range strings.Split(b, "\n") {
			if k, v, ok := strings.Cut(line, "="); ok {
				p[k] = v
			}
		}
		if p["LoadState"] != "loaded" {
			continue
		}
		s := m.status(defs[i])
		s.Fragment = p["FragmentPath"]
		s.State, s.SubState, s.Enabled = p["ActiveState"], p["SubState"], p["UnitFileState"]
		s.PID, _ = strconv.Atoi(p["MainPID"])
		s.Restarts, _ = strconv.Atoi(p["NRestarts"])
		stamp := p["ActiveEnterTimestamp"]
		if s.State == "inactive" || s.State == "failed" {
			stamp = p["InactiveEnterTimestamp"]
		}
		if t, ok := unixStamp(stamp); ok {
			s.Since = &t
		}
		if mem, err := strconv.ParseUint(p["MemoryCurrent"], 10, 64); err == nil {
			s.Memory = mem
		}
		list = append(list, s)
	}
	return uniqueUnits(list), nil
}

// uniqueUnits 为每个 unit 文件保留一行。MariaDB 把 mysql.service 作为
// mariadb.service 的别名提供，因此同一个运行中的数据库会被分别列出
// 为 MySQL 和 MariaDB。保留以 unit 文件命名的那一行。
func uniqueUnits(list []Status) []Status {
	out := make([]Status, 0, len(list))
	at := map[string]int{}
	for _, s := range list {
		if s.Fragment == "" {
			out = append(out, s)
			continue
		}
		i, seen := at[s.Fragment]
		if !seen {
			at[s.Fragment] = len(out)
			out = append(out, s)
			continue
		}
		named := strings.Contains(filepath.Base(s.Fragment), s.Unit+".")
		kept := strings.Contains(filepath.Base(out[i].Fragment), out[i].Unit+".")
		if named && !kept {
			out[i] = s
		}
	}
	return out
}

func (m *Manager) status(d def) Status {
	return Status{Unit: d.unit, Name: d.name, Group: d.group, CanReload: d.reload, Protected: d.protect, Settings: d.settings}
}

func unixStamp(v string) (time.Time, bool) {
	sec, err := strconv.ParseInt(strings.TrimPrefix(v, "@"), 10, 64)
	if err != nil || sec <= 0 {
		return time.Time{}, false
	}
	return time.Unix(sec, 0).UTC(), true
}

// find 返回某个单元名对应的已知且已安装的服务。
func (m *Manager) find(ctx context.Context, unit string) (def, Status, error) {
	if !unitRe.MatchString(unit) {
		return def{}, Status{}, invalid("unit %q is not valid", unit)
	}
	list, err := m.List(ctx)
	if err != nil {
		return def{}, Status{}, err
	}
	for _, d := range m.catalog() {
		if d.unit != unit {
			continue
		}
		for _, s := range list {
			if s.Unit == unit {
				return d, s, nil
			}
		}
	}
	return def{}, Status{}, invalid("%s is not a service Cpx manages on this server", unit)
}

var unitRe = regexp.MustCompile(`^[a-z0-9][a-z0-9@.-]{0,63}$`)

// ActionSpec 请求对某个服务执行操作。
type ActionSpec struct {
	Unit string `json:"unit"`
	// Action 是 start、stop、restart、reload、enable 或 disable。
	Action string `json:"action"`
}

// Do 执行一个操作并返回服务的新状态。重启或重载前会先检查配置；
// 若配置会被服务拒绝，则让它保持原样运行。
func (m *Manager) Do(ctx context.Context, spec ActionSpec) (Status, error) {
	switch spec.Action {
	case "start", "stop", "restart", "reload", "enable", "disable":
	default:
		return Status{}, invalid("action must be start, stop, restart, reload, enable or disable")
	}
	d, _, err := m.find(ctx, spec.Unit)
	if err != nil {
		return Status{}, err
	}
	if (spec.Action == "stop" || spec.Action == "disable") && d.protect != "" {
		return Status{}, invalid("%s cannot be stopped: %s", d.name, d.protect)
	}
	if spec.Action == "reload" && !d.reload {
		return Status{}, invalid("%s cannot reload its settings; restart it", d.name)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if (spec.Action == "restart" || spec.Action == "reload") && len(d.test) > 0 {
		if out, err := m.h.Run(ctx, host.Command{Name: d.test[0], Args: d.test[1:]}); err != nil {
			return Status{}, invalid("configuration test failed, %s was left as it is: %s", d.name, tail(out, err))
		}
	}
	if d.unit == "cpx-agent" {
		if spec.Action != "restart" {
			return Status{}, invalid("the agent can only be restarted")
		}
		if m.SelfRestart != nil {
			if err := m.SelfRestart(ctx); err != nil {
				return Status{}, &OperationError{err}
			}
		}
		_, s, err := m.find(ctx, d.unit)
		return s, err
	}
	if m.sim {
		m.simDo(d, spec.Action)
	} else if out, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{spec.Action, d.unit + ".service"}}); err != nil {
		logs, _ := m.Logs(context.WithoutCancel(ctx), LogsSpec{Unit: d.unit, Lines: 5})
		msg := tail(out, err)
		if len(logs.Lines) > 0 {
			msg += " | " + strings.Join(logs.Lines, " | ")
		}
		return Status{}, &OperationError{fmt.Errorf("systemctl %s %s failed: %s", spec.Action, d.unit, msg)}
	}
	if spec.Action == "start" || spec.Action == "restart" {
		m.settle(ctx, d.unit)
	}
	_, s, err := m.find(ctx, d.unit)
	return s, err
}

// settle 短暂等待正在启动的服务完成启动。
func (m *Manager) settle(ctx context.Context, unit string) {
	if m.sim {
		return
	}
	for i := 0; i < 10; i++ {
		out, _ := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"is-active", unit + ".service"}})
		if s := strings.TrimSpace(out); s != "activating" && s != "reloading" {
			return
		}
		time.Sleep(500 * time.Millisecond)
	}
}

func tail(out string, err error) string {
	out = strings.TrimSpace(out)
	if out == "" {
		return err.Error()
	}
	lines := strings.Split(out, "\n")
	if len(lines) > 4 {
		lines = lines[len(lines)-4:]
	}
	return strings.Join(lines, " ")
}

// LogsSpec 请求某个服务最新的 journal 行。
type LogsSpec struct {
	Unit  string `json:"unit"`
	Lines int    `json:"lines"`
}

// Logs 是 journal 行，最早的在前。
type Logs struct {
	Lines []string `json:"lines"`
}

// Logs 读取某个服务最新的 journal 行。
func (m *Manager) Logs(ctx context.Context, spec LogsSpec) (Logs, error) {
	if !unitRe.MatchString(spec.Unit) {
		return Logs{}, invalid("unit %q is not valid", spec.Unit)
	}
	var units []string
	for _, d := range m.catalog() {
		if d.unit == spec.Unit {
			units = d.logs
			if units == nil {
				units = []string{d.unit}
			}
		}
	}
	if units == nil {
		return Logs{}, invalid("%s is not a service Cpx manages", spec.Unit)
	}
	n := spec.Lines
	if n <= 0 {
		n = 50
	}
	n = min(n, 500)
	if m.sim {
		return m.simLogs(spec.Unit, n), nil
	}
	args := []string{"--no-pager", "-q", "-o", "short-iso", "-n", strconv.Itoa(n)}
	for _, u := range units {
		args = append(args, "-u", u+".service")
	}
	out, err := m.h.Run(ctx, host.Command{Name: "journalctl", Args: args})
	if err != nil && strings.TrimSpace(out) == "" {
		return Logs{}, &OperationError{err}
	}
	lines := []string{}
	for _, l := range strings.Split(strings.TrimRight(out, "\n"), "\n") {
		if l != "" {
			if len(l) > 2000 {
				l = l[:2000] + "…"
			}
			lines = append(lines, l)
		}
	}
	return Logs{Lines: lines}, nil
}

// simState 是试运行中各服务的状态。
type simState struct {
	Units map[string]simUnit `json:"units"`
}

type simUnit struct {
	State   string    `json:"state"`
	Enabled string    `json:"enabled"`
	Since   time.Time `json:"since"`
	Log     []string  `json:"log"`
}

const simFile = "/var/lib/cpx/services/simulated.json"

func (m *Manager) simLoad() simState {
	st := simState{Units: map[string]simUnit{}}
	if b, err := os.ReadFile(m.h.Path(simFile)); err == nil {
		_ = json.Unmarshal(b, &st)
	}
	if st.Units == nil {
		st.Units = map[string]simUnit{}
	}
	return st
}

func (m *Manager) simSave(st simState) {
	_ = os.MkdirAll(filepath.Dir(m.h.Path(simFile)), 0o755)
	b, _ := json.MarshalIndent(st, "", "  ")
	_ = os.WriteFile(m.h.Path(simFile), b, 0o644)
}

func (m *Manager) simInstalled(d def) bool {
	// 试运行代表已安装的服务器，其上运行着面板自身的服务。
	if d.marker == "" || d.group == GroupCpx {
		return true
	}
	_, err := os.Stat(m.h.Path(d.marker))
	return err == nil
}

// simUnit 返回试运行中的一个单元，其启动时间为虚构的。
func (m *Manager) simUnit(st simState, d def) simUnit {
	u, ok := st.Units[d.unit]
	if !ok {
		// 在服务器几天前启动时启动；面板自身的服务则随最近一次更新
		// 启动。
		u = simUnit{State: "active", Enabled: "enabled", Since: m.now().Add(-(76*time.Hour + time.Duration(len(d.unit))*time.Minute)).UTC().Truncate(time.Second)}
		if d.group == GroupCpx {
			u.Since = m.now().Add(-5 * time.Hour).UTC().Truncate(time.Second)
		}
	}
	return u
}

func (m *Manager) simList(defs []def) []Status {
	st := m.simLoad()
	var out []Status
	for i, d := range defs {
		if !m.simInstalled(d) {
			continue
		}
		u := m.simUnit(st, d)
		s := m.status(d)
		s.State, s.Enabled = u.State, u.Enabled
		s.SubState = map[string]string{"active": "running", "inactive": "dead", "failed": "failed"}[u.State]
		since := u.Since
		s.Since = &since
		if u.State == "active" {
			s.PID = 900 + i*37
			s.Memory = uint64(20+i*7) << 20
		}
		out = append(out, s)
	}
	return out
}

func (m *Manager) simDo(d def, action string) {
	st := m.simLoad()
	u := m.simUnit(st, d)
	at := m.now().UTC()
	stamp := at.Local().Format("2006-01-02T15:04:05-0700") + " cpx "
	switch action {
	case "start", "restart":
		if action == "restart" && u.State == "active" {
			u.Log = append(u.Log, stamp+"systemd[1]: Stopping "+d.unit+".service - "+d.name+"...", stamp+"systemd[1]: "+d.unit+".service: Deactivated successfully.")
		}
		u.State, u.Since = "active", at.Truncate(time.Second)
		u.Log = append(u.Log, stamp+"systemd[1]: Starting "+d.unit+".service - "+d.name+"...", stamp+"systemd[1]: Started "+d.unit+".service - "+d.name+".")
	case "stop":
		u.State, u.Since = "inactive", at.Truncate(time.Second)
		u.Log = append(u.Log, stamp+"systemd[1]: Stopping "+d.unit+".service - "+d.name+"...", stamp+"systemd[1]: "+d.unit+".service: Deactivated successfully.", stamp+"systemd[1]: Stopped "+d.unit+".service - "+d.name+".")
	case "reload":
		u.Log = append(u.Log, stamp+"systemd[1]: Reloading "+d.unit+".service - "+d.name+"...", stamp+"systemd[1]: Reloaded "+d.unit+".service - "+d.name+".")
	case "enable":
		u.Enabled = "enabled"
	case "disable":
		u.Enabled = "disabled"
	}
	if len(u.Log) > 200 {
		u.Log = u.Log[len(u.Log)-200:]
	}
	st.Units[d.unit] = u
	m.simSave(st)
}

func (m *Manager) simLogs(unit string, n int) Logs {
	st := m.simLoad()
	var d def
	for _, c := range m.catalog() {
		if c.unit == unit {
			d = c
		}
	}
	u := m.simUnit(st, d)
	start := u.Since
	if _, ok := st.Units[unit]; ok {
		start = m.now().Add(-76 * time.Hour)
	}
	stamp := func(t time.Time) string { return t.Local().Format("2006-01-02T15:04:05-0700") + " cpx " }
	lines := []string{
		stamp(start) + "systemd[1]: Starting " + unit + ".service - " + d.name + "...",
		stamp(start.Add(time.Second)) + "systemd[1]: Started " + unit + ".service - " + d.name + ".",
	}
	lines = append(lines, simExtra(unit, start, stamp)...)
	lines = append(lines, u.Log...)
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	return Logs{Lines: lines}
}

// simExtra 是试运行中为某些服务显示的典型日志行。
func simExtra(unit string, start time.Time, stamp func(time.Time) string) []string {
	switch {
	case strings.HasPrefix(unit, "php") && strings.HasSuffix(unit, "-fpm"):
		v := strings.TrimSuffix(strings.TrimPrefix(unit, "php"), "-fpm")
		return []string{
			stamp(start.Add(2*time.Hour)) + "php-fpm" + v + "[1042]: [WARNING] [pool example.com] server reached pm.max_children setting (10), consider raising it",
			stamp(start.Add(26*time.Hour)) + "systemd[1]: Reloading " + unit + ".service - The PHP " + v + " FastCGI Process Manager...",
			stamp(start.Add(26*time.Hour)) + "systemd[1]: Reloaded " + unit + ".service - The PHP " + v + " FastCGI Process Manager.",
		}
	case unit == "nginx":
		return []string{
			stamp(start.Add(26*time.Hour)) + "systemd[1]: Reloading nginx.service - A high performance web server and a reverse proxy server...",
			stamp(start.Add(26*time.Hour)) + "systemd[1]: Reloaded nginx.service - A high performance web server and a reverse proxy server.",
		}
	case unit == "postfix":
		return []string{stamp(start.Add(3*time.Hour)) + "postfix/postfix-script[2210]: refreshing the Postfix mail system"}
	}
	return nil
}
