package database

import (
	"context"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/panel"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// MaxWebPorts 限定 cpx-web 的端口数量：面板的端口，以及变更等待
// 确认期间的新端口（再多留一个备用）。
const MaxWebPorts = 3

// webPID 是 cpx-web 的主进程（见 webUnitTmpl）。
const webPID = "/run/cpx-web.pid"

// reservedPorts 绝不能作为 cpx-web 的端口。
var reservedPorts = map[int]string{
	80:              "the sites' HTTP port",
	443:             "the sites' HTTPS port",
	site.ApachePort: "the port of Apache behind Nginx",
	8081:            "the DNS server's API port",
}

// WebPortsSpec 设置 cpx-web 监听的端口。
type WebPortsSpec struct {
	Ports []int `json:"ports"`
}

// WebPorts 是 cpx-web 监听的端口。
type WebPorts struct {
	Ports []int `json:"ports"`
	// Port 是主端口，即 Ports 中的第一个。
	Port int `json:"port"`
}

// WebPortsStatus 返回 cpx-web 的端口。
func (m *Manager) WebPortsStatus() (WebPorts, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	st, err := m.loadState()
	if err != nil {
		return WebPorts{}, opError(err)
	}
	ports := m.webPorts(st)
	return WebPorts{Ports: ports, Port: ports[0]}, nil
}

// SetWebPorts 让 cpx-web 监听 ports，第一个为主端口。
// 面板分两步迁移到新端口：先同时使用旧端口和新端口，
// 待确认新端口可用后，再只使用新端口（或只使用旧端口以回退）。
func (m *Manager) SetWebPorts(ctx context.Context, spec WebPortsSpec) (WebPorts, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	st, err := m.loadState()
	if err != nil {
		return WebPorts{}, opError(err)
	}
	current := m.webPorts(st)
	if err := validWebPorts(spec.Ports, current); err != nil {
		return WebPorts{}, err
	}
	busy, err := m.listening(ctx)
	if err != nil {
		return WebPorts{}, opError(err)
	}
	for _, p := range spec.Ports {
		if busy[p] {
			return WebPorts{}, invalid("port %d is already used by another program", p)
		}
	}
	ports := append([]int(nil), spec.Ports...)

	// cpx-web 的（重新）配置方式与 SetupPanelWeb 相同：
	// 仅在管理器设置完成后才配置数据库工具。没有 cpx-web 的开发
	// 环境只保留端口以备后用。
	if panel.Installed(m.h) || m.exists(webConf) {
		_, mysql := m.installedProduct(MySQL)
		_, pg := m.installedProduct(PostgreSQL)
		if st.Manager == nil {
			mysql, pg = false, false
		}
		if _, err := m.applyWeb(ctx, ports, mysql, pg); err != nil {
			return WebPorts{}, err
		}
	}
	st.WebPorts = ports
	if st.Manager != nil {
		st.Manager.Port = ports[0]
	}
	if err := m.saveState(st); err != nil {
		return WebPorts{}, opError(err)
	}
	return WebPorts{Ports: ports, Port: ports[0]}, nil
}

// validWebPorts 校验 1 到 MaxWebPorts 个互不相同的端口：非特权端口
// （1024-65535）或 cpx-web 已监听的端口，绝不能是 reservedPorts 中的。
func validWebPorts(ports, current []int) error {
	if len(ports) == 0 || len(ports) > MaxWebPorts {
		return invalid("give 1 to %d ports", MaxWebPorts)
	}
	seen := map[int]bool{}
	for _, p := range ports {
		if seen[p] {
			return invalid("port %d is listed twice", p)
		}
		seen[p] = true
		if what, ok := reservedPorts[p]; ok {
			return invalid("port %d is %s", p, what)
		}
		if (p < 1024 || p > 65535) && !slices.Contains(current, p) {
			return invalid("port %d must be between 1024 and 65535", p)
		}
	}
	return nil
}

// listening 返回 cpx-web 之外的程序在任何地址上
// 监听的 TCP 端口。
func (m *Manager) listening(ctx context.Context) (map[int]bool, error) {
	if m.Listening != nil {
		return m.Listening(ctx)
	}
	if _, sim := m.h.(*host.Simulator); sim {
		return map[int]bool{}, nil
	}
	out, err := m.h.Run(ctx, host.Command{Name: "ss", Args: []string{"-ltnHp"}})
	if err != nil {
		return nil, err
	}
	master := 0
	if data, err := os.ReadFile(m.h.Path(webPID)); err == nil {
		master, _ = strconv.Atoi(strings.TrimSpace(string(data)))
	}
	ours := func(pid int) bool {
		return master > 0 && (pid == master || m.parentPID(pid) == master)
	}
	return parseListeners(out, ours), nil
}

// parentPID 从 /proc 读取进程的父进程，未知时返回 0。
func (m *Manager) parentPID(pid int) int {
	data, err := os.ReadFile(m.h.Path("/proc/" + strconv.Itoa(pid) + "/stat"))
	if err != nil {
		return 0
	}
	// pid (comm) state ppid ...；comm 可能包含空格和括号。
	s := string(data)
	i := strings.LastIndex(s, ")")
	if i < 0 {
		return 0
	}
	f := strings.Fields(s[i+1:])
	if len(f) < 2 {
		return 0
	}
	ppid, _ := strconv.Atoi(f[1])
	return ppid
}

var ssPIDRe = regexp.MustCompile(`pid=(\d+)`)

// parseListeners 将 "ss -ltnHp" 的输出解析为被监听的端口，
// 略过进程全部属于我们的套接字。
func parseListeners(out string, ours func(pid int) bool) map[int]bool {
	res := map[int]bool{}
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		var local string
		switch {
		case len(f) >= 4 && f[0] == "LISTEN":
			local = f[3]
		case len(f) >= 5 && f[1] == "LISTEN":
			local = f[4]
		default:
			continue
		}
		i := strings.LastIndex(local, ":")
		if i < 0 {
			continue
		}
		port, err := strconv.Atoi(local[i+1:])
		if err != nil {
			continue
		}
		pids := ssPIDRe.FindAllStringSubmatch(line, -1)
		mine := len(pids) > 0
		for _, p := range pids {
			n, _ := strconv.Atoi(p[1])
			mine = mine && ours(n)
		}
		if !mine {
			res[port] = true
		}
	}
	return res
}
