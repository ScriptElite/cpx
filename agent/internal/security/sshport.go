package security

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// SSH 端口（安全 > 登录安全）。修改分两步进行，以免任何人被锁在外面：
// 面板先把新端口加到旧端口旁边，管理员通过新端口登录，然后才移除旧端口。
// 每一步在报告成功前都会检查 sshd 是否在每个端口上响应，若不响应则
// 恢复旧配置。
//
// sshd 会累加它读到的每一行 Port（与大多数设置不同，后者取第一个值），
// 因此配置中其他位置的 Port 行会被改为注释，而 Cpx 的文件会列出每个端口。

// SSHPortsSpec 是 sshd 应当监听的端口。
type SSHPortsSpec struct {
	Ports []int `json:"ports"`
}

// MaxSSHPorts：变更校验期间的新端口与旧端口之和。
const MaxSSHPorts = 2

// SSHMainConfig 是发行版提供的 sshd 配置。
const SSHMainConfig = "/etc/ssh/sshd_config"

var (
	sshPortLineRe = regexp.MustCompile(`(?i)^\s*Port\s+(\d+)\s*(?:#.*)?$`)
	sshMatchRe    = regexp.MustCompile(`(?i)^\s*Match\s`)
)

// ValidSSHPort 为 22 或非特权端口（1024-65535）。低于 1024
// 且不是 22 的端口属于知名服务。
func ValidSSHPort(p int) bool {
	return p == 22 || p >= 1024 && p <= 65535
}

// managedSSH 读取 Cpx 的文件：其中的加固行和端口。
func (m *Manager) managedSSH() (hardening []string, ports []int, err error) {
	b, err := txn.New(m.h).ReadManaged(SSHConfig)
	if err != nil {
		return nil, nil, err
	}
	for _, line := range strings.Split(string(b), "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		if p := sshPortLineRe.FindStringSubmatch(line); p != nil {
			n, _ := strconv.Atoi(p[1])
			ports = append(ports, n)
			continue
		}
		hardening = append(hardening, line)
	}
	return hardening, ports, nil
}

// ManagedSSHPorts 是 Cpx 设置过的端口；从未设置过时为 nil
// （此时 Fail2ban 的 sshd jail 保持其默认端口）。
func (m *Manager) ManagedSSHPorts() []int {
	_, ports, err := m.managedSSH()
	if err != nil {
		return nil
	}
	return ports
}

func renderSSHConfig(hardening []string, ports []int) []byte {
	var b strings.Builder
	b.WriteString(header("SSH hardening and port (Security > Login security). Read first, so these values win."))
	for _, l := range hardening {
		b.WriteString(l + "\n")
	}
	if len(ports) > 0 {
		b.WriteString("# sshd listens on every Port line it reads; the ones elsewhere are comments.\n")
		for _, p := range ports {
			fmt.Fprintf(&b, "Port %d\n", p)
		}
	}
	return []byte(b.String())
}

// ApplySSHPorts 让 sshd 只监听这些端口。新加入的端口必须空闲。
// 若之后 sshd 没有在每个端口上响应，则恢复之前的配置并用其
// 重启 sshd。
func (m *Manager) ApplySSHPorts(ctx context.Context, spec SSHPortsSpec) (SSHStatus, error) {
	ports := spec.Ports
	if len(ports) == 0 || len(ports) > MaxSSHPorts {
		return SSHStatus{}, invalid("give one or two ports")
	}
	for i, p := range ports {
		if !ValidSSHPort(p) {
			return SSHStatus{}, invalid("port %d is not valid; use 22 or a port from 1024 to 65535", p)
		}
		if slices.Contains(ports[:i], p) {
			return SSHStatus{}, invalid("port %d is given twice", p)
		}
	}
	if !m.exists("/usr/sbin/sshd") {
		return SSHStatus{}, invalid("the SSH server is not installed")
	}
	before, err := m.SSH(ctx)
	if err != nil {
		return SSHStatus{}, err
	}
	for _, p := range ports {
		if !slices.Contains(before.Ports, p) && m.portInUse(p) {
			return SSHStatus{}, invalid("port %d is in use by another program", p)
		}
	}

	m.mu.Lock()
	defer m.mu.Unlock()
	t := txn.New(m.h)
	hardening, _, err := m.managedSSH()
	if err == nil {
		err = t.RootDir("/etc/ssh/sshd_config.d", 0o755, 0, 0)
	}
	if err == nil {
		err = t.WriteFile(SSHConfig, renderSSHConfig(hardening, ports))
	}
	if err == nil {
		err = m.commentOtherPorts(t)
	}
	if err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return SSHStatus{}, &OperationError{err}
	}
	if !t.Changed {
		return m.SSH(ctx)
	}
	m.privsepDir()
	if out, err := m.h.Run(ctx, host.Command{Name: "sshd", Args: []string{"-t"}}); err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return SSHStatus{}, &OperationError{fmt.Errorf("sshd rejected the configuration: %s", lastLines(out, 2))}
	}
	listen, err := m.sshListen(ctx)
	if err == nil {
		got := []int{}
		for _, a := range listen {
			if !slices.Contains(got, a.port) {
				got = append(got, a.port)
			}
		}
		want := slices.Clone(ports)
		slices.Sort(got)
		slices.Sort(want)
		if !slices.Equal(got, want) {
			err = fmt.Errorf("sshd would listen on %v; a ListenAddress line elsewhere names its own port, change it by hand", got)
		}
	}
	if err == nil {
		m.openInUFW(ctx, before.Ports, ports)
		err = m.restartSSH(ctx)
	}
	if err == nil {
		err = m.answers(ctx, listen, ports)
	}
	if err != nil {
		bg := context.WithoutCancel(ctx)
		_ = t.Rollback(bg)
		// 再次使用旧端口；这正是服务器保持可访问的关键。
		_ = m.restartSSH(bg)
		return SSHStatus{}, &OperationError{err}
	}
	return m.SSH(ctx)
}

// openInUFW 在 ufw 启用时也在其中放行新端口，否则新端口会被
// ufw 拦在 Cpx 自身防火墙之下。旧端口的规则留给管理员处理。
func (m *Manager) openInUFW(ctx context.Context, old, ports []int) {
	if !m.exists("/usr/sbin/ufw") {
		return
	}
	out, err := m.h.Run(ctx, host.Command{Name: "ufw", Args: []string{"status"}})
	if err != nil || !strings.Contains(out, "Status: active") {
		return
	}
	for _, p := range ports {
		if !slices.Contains(old, p) {
			_, _ = m.h.Run(ctx, host.Command{Name: "ufw", Args: []string{"allow", strconv.Itoa(p) + "/tcp", "comment", "SSH (Cpx)"}})
		}
	}
}

// commentOtherPorts 把 Cpx 文件之外的 Port 行改为注释
// （只在第一个 Match 块之前，那里允许 Port）。
func (m *Manager) commentOtherPorts(t *txn.Tx) error {
	files := []string{SSHMainConfig}
	if matches, err := filepath.Glob(m.h.Path("/etc/ssh/sshd_config.d/*.conf")); err == nil {
		for _, p := range matches {
			abs := "/etc/ssh/sshd_config.d/" + filepath.Base(p)
			if abs != SSHConfig {
				files = append(files, abs)
			}
		}
	}
	for _, abs := range files {
		p := m.h.Path(abs)
		fi, err := os.Stat(p)
		if err != nil {
			continue
		}
		b, err := os.ReadFile(p)
		if err != nil {
			return err
		}
		lines := strings.Split(string(b), "\n")
		changed := false
		for i, line := range lines {
			if sshMatchRe.MatchString(line) {
				break
			}
			if sshPortLineRe.MatchString(line) {
				lines[i] = "#" + line + "  # Cpx: the port is set in " + filepath.Base(SSHConfig)
				changed = true
			}
		}
		if changed {
			if err := t.WriteOwned(abs, []byte(strings.Join(lines, "\n")), fi.Mode().Perm(), 0, 0); err != nil {
				return err
			}
		}
	}
	return nil
}

type listenAddr struct {
	host string
	port int
}

// sshListen 从 sshd -T 读取 sshd 监听的地址。
func (m *Manager) sshListen(ctx context.Context) ([]listenAddr, error) {
	out, err := m.h.Run(ctx, host.Command{Name: "sshd", Args: []string{"-T"}})
	if err != nil {
		return nil, fmt.Errorf("sshd -T: %s", lastLines(out, 2))
	}
	if m.sim {
		out = m.simEffective()
	}
	var list []listenAddr
	sc := bufio.NewScanner(strings.NewReader(out))
	for sc.Scan() {
		k, v, _ := strings.Cut(strings.TrimSpace(sc.Text()), " ")
		if !strings.EqualFold(k, "listenaddress") {
			continue
		}
		h, p, err := net.SplitHostPort(strings.TrimSpace(v))
		if err != nil {
			continue
		}
		n, err := strconv.Atoi(p)
		if err != nil {
			continue
		}
		list = append(list, listenAddr{h, n})
	}
	return list, nil
}

// restartSSH 让 sshd 监听已配置的端口。Ubuntu 24.04 通过
// ssh.socket 启动 sshd，其端口由生成器在 daemon-reload 时从
// sshd 的配置中写出。无论哪种方式，已打开的会话都会保留
// （KillMode=process）。
func (m *Manager) restartSSH(ctx context.Context) error {
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"is-active", "--quiet", "ssh.socket"}}); err == nil {
		for _, args := range [][]string{{"daemon-reload"}, {"restart", "ssh.socket"}, {"try-restart", "ssh.service"}} {
			if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: args}); err != nil {
				return err
			}
		}
		return nil
	}
	_, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"try-reload-or-restart", "ssh"}})
	return err
}

// sshAnswerWait 是重启后 sshd 在端口上应答的等待时长。
var sshAnswerWait = 15 * time.Second

// answers 等待直到 sshd 在每个端口上应答。
func (m *Manager) answers(ctx context.Context, listen []listenAddr, ports []int) error {
	if m.sim && m.dialSSH == nil {
		return nil
	}
	dial := m.dialSSH
	if dial == nil {
		dial = greets
	}
	deadline := time.Now().Add(sshAnswerWait)
	for _, p := range ports {
		targets := []string{}
		for _, a := range listen {
			if a.port != p {
				continue
			}
			h := a.host
			switch h {
			case "0.0.0.0", "":
				h = "127.0.0.1"
			case "::":
				h = "::1"
			}
			targets = append(targets, net.JoinHostPort(h, strconv.Itoa(p)))
		}
		if len(targets) == 0 {
			targets = []string{net.JoinHostPort("127.0.0.1", strconv.Itoa(p))}
		}
		for {
			var err error
			for _, addr := range targets {
				if err = dial(ctx, addr); err == nil {
					break
				}
			}
			if err == nil {
				break
			}
			if time.Now().After(deadline) || ctx.Err() != nil {
				return fmt.Errorf("sshd does not answer on port %d: %v", p, err)
			}
			time.Sleep(500 * time.Millisecond)
		}
	}
	return nil
}

// greets 建立连接并读取 sshd 的 "SSH-2.0-..." 问候消息。
func greets(ctx context.Context, addr string) error {
	d := net.Dialer{Timeout: 3 * time.Second}
	c, err := d.DialContext(ctx, "tcp", addr)
	if err != nil {
		return err
	}
	defer c.Close()
	_ = c.SetReadDeadline(time.Now().Add(5 * time.Second))
	line, err := bufio.NewReader(c).ReadString('\n')
	if err != nil {
		return err
	}
	if !strings.HasPrefix(line, "SSH-") {
		return errors.New("something other than SSH answered")
	}
	return nil
}

// portInUse：已有程序监听该 TCP 端口。
func (m *Manager) portInUse(p int) bool {
	if m.inUse != nil {
		return m.inUse(p)
	}
	l, err := net.Listen("tcp", ":"+strconv.Itoa(p))
	if err != nil {
		// 只把“已被占用”视为占用；试运行可能根本无法绑定低端口。
		return errors.Is(err, syscall.EADDRINUSE)
	}
	_ = l.Close()
	return false
}

// simEffective 在模拟器中代替 sshd -T：使用 OpenSSH 的默认值、
// 主配置文件和 Cpx 文件中的端口，以及 Cpx 的设置。
func (m *Manager) simEffective() string {
	var ports []string
	var settings strings.Builder
	for _, abs := range []string{SSHConfig, SSHMainConfig} {
		b, err := os.ReadFile(m.h.Path(abs))
		if err != nil {
			continue
		}
		for _, line := range strings.Split(string(b), "\n") {
			if sshMatchRe.MatchString(line) {
				break
			}
			if p := sshPortLineRe.FindStringSubmatch(line); p != nil {
				ports = append(ports, p[1])
			} else if abs == SSHConfig && !strings.HasPrefix(strings.TrimSpace(line), "#") {
				settings.WriteString(strings.ToLower(line) + "\n")
			}
		}
	}
	if len(ports) == 0 {
		ports = []string{"22"}
	}
	var b strings.Builder
	for _, p := range ports {
		b.WriteString("port " + p + "\n")
	}
	b.WriteString(settings.String())
	if !strings.Contains(settings.String(), "permitrootlogin") {
		b.WriteString("permitrootlogin yes\npasswordauthentication yes\n")
	}
	for _, p := range ports {
		b.WriteString("listenaddress [::]:" + p + "\nlistenaddress 0.0.0.0:" + p + "\n")
	}
	return b.String()
}
