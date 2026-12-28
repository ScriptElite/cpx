package security

import (
	"bufio"
	"context"
	"fmt"
	"os"
	"sort"
	"strconv"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// SSHConfig 是 Cpx 的 SSH 加固文件。sshd 对每项设置读取
// 它读到的第一个值，并按顺序读取 sshd_config.d/，因此该文件
// 优先于发行版和 cloud-init 的配置。SFTP 账户的 Match 块
// （包 ftp）为它们保留密码登录。
const SSHConfig = "/etc/ssh/sshd_config.d/00-cpx.conf"

// sshd PermitRootLogin 的 root 登录取值。
const (
	RootYes = "yes"
	RootKey = "prohibit-password"
	RootNo  = "no"
)

// SSHSettings 是面板可修改的设置。
type SSHSettings struct {
	RootLogin    string `json:"root_login"`
	PasswordAuth bool   `json:"password_auth"`
}

// SSHStatus 是 sshd 的实际生效配置。
type SSHStatus struct {
	Installed bool `json:"installed"`
	SSHSettings
	Ports []int `json:"ports"`
	// Managed 在 Cpx 写入其文件后为 true。
	Managed bool `json:"managed"`
	// KeyAccounts 是配置了 SSH 密钥的管理员账户；关闭密码登录后，
	// 他们仍可登录。
	KeyAccounts []string `json:"key_accounts"`
}

// SSH 使用 sshd -T 读取生效配置。
func (m *Manager) SSH(ctx context.Context) (SSHStatus, error) {
	st := SSHStatus{Ports: []int{}, KeyAccounts: m.keyAccounts()}
	if !m.exists("/usr/sbin/sshd") {
		return st, nil
	}
	st.Installed = true
	_, err := os.Stat(m.h.Path(SSHConfig))
	st.Managed = err == nil
	m.privsepDir()
	out, err := m.h.Run(ctx, host.Command{Name: "sshd", Args: []string{"-T"}})
	if err != nil {
		return st, &OperationError{fmt.Errorf("sshd -T: %s", lastLines(out, 2))}
	}
	if m.sim {
		out = m.simEffective()
	}
	st.RootLogin, st.PasswordAuth = RootYes, true
	sc := bufio.NewScanner(strings.NewReader(out))
	for sc.Scan() {
		k, v, _ := strings.Cut(strings.TrimSpace(sc.Text()), " ")
		switch strings.ToLower(k) {
		case "port":
			if n, err := strconv.Atoi(v); err == nil {
				st.Ports = append(st.Ports, n)
			}
		case "permitrootlogin":
			if v == "without-password" {
				v = RootKey
			}
			st.RootLogin = v
		case "passwordauthentication":
			st.PasswordAuth = v == "yes"
		}
	}
	return st, nil
}

// ApplySSH 写入加固文件，用 sshd -t 检查并重载 sshd。
// 若没有任何管理员账户配置了密钥，则拒绝关闭密码登录，
// 否则所有人都会被锁在外面。
func (m *Manager) ApplySSH(ctx context.Context, s SSHSettings) (SSHStatus, error) {
	switch s.RootLogin {
	case RootYes, RootKey, RootNo:
	default:
		return SSHStatus{}, invalid("root_login must be yes, prohibit-password or no")
	}
	if !m.exists("/usr/sbin/sshd") {
		return SSHStatus{}, invalid("the SSH server is not installed")
	}
	if !s.PasswordAuth {
		keys := m.keyAccounts()
		usable := false
		for _, a := range keys {
			usable = usable || a != "root" || s.RootLogin != RootNo
		}
		if !usable {
			return SSHStatus{}, invalid("no administrator account that may log in has an SSH key; add a key before turning password logins off")
		}
	}
	m.mu.Lock()
	t := txn.New(m.h)
	pw := "yes"
	if !s.PasswordAuth {
		pw = "no"
	}
	hardening := []string{"PermitRootLogin " + s.RootLogin, "PasswordAuthentication " + pw, "KbdInteractiveAuthentication " + pw}
	_, ports, err := m.managedSSH()
	if err == nil {
		err = t.RootDir("/etc/ssh/sshd_config.d", 0o755, 0, 0)
	}
	if err == nil {
		err = t.WriteFile(SSHConfig, renderSSHConfig(hardening, ports))
	}
	if err == nil && t.Changed {
		m.privsepDir()
		if out, cerr := m.h.Run(ctx, host.Command{Name: "sshd", Args: []string{"-t"}}); cerr != nil {
			err = fmt.Errorf("sshd rejected the configuration: %s", lastLines(out, 2))
		} else if _, rerr := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"try-reload-or-restart", "ssh"}}); rerr != nil {
			err = rerr
		}
	}
	if err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		m.mu.Unlock()
		return SSHStatus{}, &OperationError{err}
	}
	m.mu.Unlock()
	return m.SSH(ctx)
}

// privsepDir 创建 /run/sshd，sshd -t 和 -T 需要它；在
// 套接字激活（Ubuntu 24.04）下，首次登录前它并不存在。
func (m *Manager) privsepDir() {
	if !m.sim {
		_ = os.MkdirAll("/run/sshd", 0o755)
	}
}

// keyAccounts 列出 root 以及 sudo/admin 组中拥有非空
// authorized_keys 文件的成员。
func (m *Manager) keyAccounts() []string {
	accounts := map[string]bool{"root": true}
	if data, err := os.ReadFile(m.h.Path("/etc/group")); err == nil {
		for _, line := range strings.Split(string(data), "\n") {
			f := strings.Split(line, ":")
			if len(f) == 4 && (f[0] == "sudo" || f[0] == "admin" || f[0] == "wheel") {
				for _, u := range strings.Split(f[3], ",") {
					if u = strings.TrimSpace(u); u != "" {
						accounts[u] = true
					}
				}
			}
		}
	}
	out := []string{}
	for name := range accounts {
		home := "/root"
		if name != "root" {
			u, err := m.h.LookupUser(name)
			if err != nil {
				continue
			}
			home = u.Home
		}
		if hasKey(m.h.Path(home + "/.ssh/authorized_keys")) {
			out = append(out, name)
		}
	}
	sort.Strings(out)
	return out
}

func hasKey(path string) bool {
	data, err := os.ReadFile(path)
	if err != nil {
		return false
	}
	for _, line := range strings.Split(string(data), "\n") {
		line = strings.TrimSpace(line)
		if line != "" && !strings.HasPrefix(line, "#") && strings.Contains(line, " ") {
			return true
		}
	}
	return false
}
