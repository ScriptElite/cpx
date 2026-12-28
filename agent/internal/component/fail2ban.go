package component

import (
	"bufio"
	"context"
	"net/netip"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// Fail2banStatus 是 Fail2ban 当前封禁的内容，按 jail 分组。
type Fail2banStatus struct {
	Installed bool   `json:"installed"`
	Running   bool   `json:"running"`
	Jails     []Jail `json:"jails"`
	// 当 Cpx 写入的 jail 已过时（邮件服务器是之后才
	// 搭建的，或面板端口此后发生变更）时 Current 为 false；
	// Fail2banRefresh 可修复这一点。
	Current bool `json:"current"`
}

// Jail 是一个 Fail2ban jail 及其封禁记录。
type Jail struct {
	Name   string `json:"name"`
	Banned []Ban  `json:"banned"`
}

// Ban 是某个 jail 拒绝的地址。
type Ban struct {
	Address string     `json:"address"`
	Since   time.Time  `json:"since"`
	Until   *time.Time `json:"until"`
}

// BanSpec 在某个 jail 中指定一个地址。
type BanSpec struct {
	Jail    string `json:"jail"`
	Address string `json:"address"`
}

var jailRe = regexp.MustCompile(`^[a-z0-9][a-z0-9_.-]{0,40}$`)

func (m *Manager) fail2banInstalled() bool { return m.exists("/usr/bin/fail2ban-server") }

func (m *Manager) panelPort() int {
	if m.db == nil {
		return database.DefaultPort
	}
	return m.db.WebPort()
}

// Fail2ban 列出每个 jail 及其封禁记录。
func (m *Manager) Fail2ban(ctx context.Context) (Fail2banStatus, error) {
	st := Fail2banStatus{Jails: []Jail{}}
	if !m.fail2banInstalled() {
		return st, nil
	}
	st.Installed = true
	cur, _ := m.readManaged(jailConf)
	st.Current = cur == string(renderJails(m))
	if m.sim {
		st.Running = true
		st.Jails = m.demoJails()
		return st, nil
	}
	out, err := m.h.Run(ctx, host.Command{Name: "fail2ban-client", Args: []string{"status"}})
	if err != nil {
		return st, nil // 未运行
	}
	st.Running = true
	for _, name := range parseJailList(out) {
		j := Jail{Name: name, Banned: []Ban{}}
		out, err := m.h.Run(ctx, host.Command{Name: "fail2ban-client", Args: []string{"get", name, "banip", "--with-time"}})
		if err == nil {
			j.Banned = parseBans(out, time.Local)
		}
		st.Jails = append(st.Jails, j)
	}
	return st, nil
}

func (m *Manager) readManaged(abs string) (string, error) {
	b, err := txn.New(m.h).ReadManaged(abs)
	return string(b), err
}

// Fail2banRefresh 重写 Cpx 的 jail 以匹配服务器（邮件
// jail 随邮件服务器增删，面板的 jail 跟随
// 面板端口），并在它们变化时重载 Fail2ban。当软件操作
// 正在运行时返回 ErrBusy；面板会在一分钟后再询问。
func (m *Manager) Fail2banRefresh(ctx context.Context) (bool, error) {
	if !m.fail2banInstalled() {
		return false, invalid("Fail2ban is not installed")
	}
	if !m.op.TryLock() {
		return false, ErrBusy
	}
	defer m.op.Unlock()
	t := txn.New(m.h)
	if err := writeJails(t, m); err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return false, &OperationError{err}
	}
	if !t.Changed {
		return false, nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "fail2ban-client", Args: []string{"--test"}}); err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return false, &OperationError{err}
	}
	// 被人主动停止的 Fail2ban 保持停止；它在启动时
	// 会读取新的 jail。
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"try-reload-or-restart", "fail2ban"}}); err != nil {
		return false, &OperationError{err}
	}
	return true, nil
}

// Fail2banSync 是供改变了 jail 依赖项（邮件服务器已搭建）的
// 调用方使用的 Fail2banRefresh：没有 Fail2ban 时不做任何事。
func (m *Manager) Fail2banSync(ctx context.Context) (bool, error) {
	if !m.fail2banInstalled() {
		return false, nil
	}
	return m.Fail2banRefresh(ctx)
}

// Fail2banUnban 提前解除封禁。
func (m *Manager) Fail2banUnban(ctx context.Context, spec BanSpec) error {
	return m.banCmd(ctx, spec, "unbanip")
}

// Fail2banBan 再次在某个 jail 中封禁一个地址（撤销解封）。
func (m *Manager) Fail2banBan(ctx context.Context, spec BanSpec) error {
	return m.banCmd(ctx, spec, "banip")
}

func (m *Manager) banCmd(ctx context.Context, spec BanSpec, verb string) error {
	if !jailRe.MatchString(spec.Jail) {
		return invalid("jail %q is not valid", spec.Jail)
	}
	a, err := netip.ParseAddr(strings.TrimSpace(spec.Address))
	if err != nil {
		return invalid("%q is not an IP address", spec.Address)
	}
	if !m.fail2banInstalled() {
		return invalid("Fail2ban is not installed")
	}
	if m.sim {
		m.demoBan(spec.Jail, a.String(), verb == "banip")
		return nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "fail2ban-client", Args: []string{"set", spec.Jail, verb, a.String()}}); err != nil {
		return &OperationError{err}
	}
	return nil
}

// parseJailList 读取 "`- Jail list:	sshd, recidive"，取自 fail2ban-client status。
func parseJailList(out string) []string {
	for _, line := range strings.Split(out, "\n") {
		_, rest, ok := strings.Cut(line, "Jail list:")
		if !ok {
			continue
		}
		var names []string
		for _, n := range strings.Split(rest, ",") {
			if n = strings.TrimSpace(n); jailRe.MatchString(n) {
				names = append(names, n)
			}
		}
		sort.Strings(names)
		return names
	}
	return nil
}

// parseBans 读取 "get JAIL banip --with-time" 这样的行，例如
// "203.0.113.5 	2026-10-19 13:00:00 + 3600 = 2026-10-19 14:00:00".
func parseBans(out string, loc *time.Location) []Ban {
	bans := []Ban{}
	sc := bufio.NewScanner(strings.NewReader(out))
	for sc.Scan() {
		f := strings.Fields(sc.Text())
		if len(f) < 1 {
			continue
		}
		a, err := netip.ParseAddr(f[0])
		if err != nil {
			continue
		}
		b := Ban{Address: a.String()}
		if len(f) >= 3 {
			if t, err := time.ParseInLocation("2006-01-02 15:04:05", f[1]+" "+f[2], loc); err == nil {
				b.Since = t.UTC()
			}
		}
		if len(f) >= 8 && f[3] == "+" && f[5] == "=" && f[4] != "-1" {
			if t, err := time.ParseInLocation("2006-01-02 15:04:05", f[6]+" "+f[7], loc); err == nil && t.Year() < 9000 {
				u := t.UTC()
				b.Until = &u
			}
		}
		bans = append(bans, b)
	}
	return bans
}

// 试运行会显示少量封禁，以便面板有内容可展示。
var demoBans = map[string][]string{
	"sshd":         {"92.118.39.73", "218.92.0.112"},
	"postfix-sasl": {"141.98.11.62"},
	"cpx-panel": {},
	"recidive":     {"80.82.77.139"},
}

func (m *Manager) demoState() map[string][]string {
	if m.demo == nil {
		m.demo = map[string][]string{}
		for k, v := range demoBans {
			m.demo[k] = append([]string{}, v...)
		}
	}
	return m.demo
}

func (m *Manager) demoJails() []Jail {
	m.mu.Lock()
	defer m.mu.Unlock()
	now := m.now().UTC().Truncate(time.Minute)
	var jails []Jail
	for name, ips := range m.demoState() {
		j := Jail{Name: name, Banned: []Ban{}}
		for i, ip := range ips {
			until := now.Add(time.Duration(40-i*15) * time.Minute)
			if name == "recidive" {
				until = now.Add(6 * 24 * time.Hour)
			}
			j.Banned = append(j.Banned, Ban{Address: ip, Since: until.Add(-time.Hour), Until: &until})
		}
		jails = append(jails, j)
	}
	sort.Slice(jails, func(i, k int) bool { return jails[i].Name < jails[k].Name })
	return jails
}

func (m *Manager) demoBan(jail, ip string, ban bool) {
	m.mu.Lock()
	defer m.mu.Unlock()
	list := m.demoState()[jail]
	out := []string{}
	for _, a := range list {
		if a != ip {
			out = append(out, a)
		}
	}
	if ban {
		out = append(out, ip)
	}
	m.demo[jail] = out
}
