// Package security 是 agent 中 Security 功能的实现：每个站点的 WAF 模式
// 与规则排除、受密码保护的目录和被拦截的路径（均为站点 site.ExtraDir
// 中的 Nginx 片段）、带修复措施的安全扫描，以及 SSH 加固。
//
//	/etc/cpx/nginx/sites/<domain>/waf.conf        modsecurity on|off，规则文件
//	/etc/cpx/nginx/sites/<domain>/waf.rules       SecRuleEngine，规则排除
//	/etc/cpx/nginx/sites/<domain>/protect.conf    受保护目录的 auth_basic
//	/etc/cpx/nginx/sites/<domain>/protect-<n>.htpasswd
//	/etc/cpx/nginx/sites/<domain>/deny.conf       禁止任何人访问的路径
//	/etc/ssh/sshd_config.d/00-cpx.conf            SSH 加固
//
// 面板是唯一数据源：它每次发送站点完整的 WAF、目录或路径列表，
// 由 agent 写入、检查 Nginx 并重载，或恢复旧文件。
package security

import (
	"context"
	"errors"
	"fmt"
	"os"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/files"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 包装修改服务器时的失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// ErrWAFNotInstalled 表示未安装 ModSecurity（软件管理）。
var ErrWAFNotInstalled = errors.New("ModSecurity is not installed; install it from Software Management first")

// Manager 应用安全设置。片段变更串行执行。
type Manager struct {
	h   host.Host
	sim bool
	mu  sync.Mutex
	// scan 保证同一时间只进行一次扫描。
	scan sync.Mutex

	// Files 把文件隔离到站点的回收站。
	Files *files.Manager
	// Fetch 向本地 Web 服务器请求站点的某个路径并返回状态码
	// （无法请求时为 0）。扫描用它区分暴露的文件与 Nginx
	// 拒绝发送的文件。
	Fetch func(ctx context.Context, domain, path string) int
	// Now 是时钟；测试中会替换它。
	Now func() time.Time
	// WebUser 是 Nginx 运行所用的账户；它读取密码文件。
	WebUser string

	// dialSSH 检查 sshd 是否在某个地址上响应，inUse 检查
	// 端口是否被占用；测试中会替换它们。
	dialSSH func(ctx context.Context, addr string) error
	inUse   func(port int) bool
}

// NewManager 返回一个在 h 上操作的 Manager。
func NewManager(h host.Host, f *files.Manager) *Manager {
	_, sim := h.(*host.Simulator)
	m := &Manager{h: h, sim: sim, Files: f, Now: time.Now, WebUser: "www-data"}
	if !sim {
		m.Fetch = fetchLocal
	}
	return m
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

// wafInstalled：模块已加载且 Cpx 的服务器级文件存在。
func (m *Manager) wafInstalled() bool {
	return m.exists("/usr/lib/nginx/modules/ngx_http_modsecurity_module.so") && m.exists("/etc/nginx/conf.d/cpx-modsecurity.conf")
}

func (m *Manager) checkSite(domain string) error {
	if err := site.ValidateDomain(domain); err != nil {
		return err
	}
	if !m.exists("/etc/nginx/sites-available/" + domain + ".conf") {
		return invalid("site %s does not exist", domain)
	}
	return nil
}

// WriteSnippet 为 Cpx 的其他部分（WordPress 工具集的加固规则）
// 替换站点 ExtraDir 中的一个文件；data 为 nil 时删除它。
// Nginx 拒绝结果时不做任何改动。
func (m *Manager) WriteSnippet(ctx context.Context, domain, name string, data []byte) error {
	if err := m.checkSite(domain); err != nil {
		return err
	}
	if !snippetNameRe.MatchString(name) {
		return invalid("snippet name %q is not valid", name)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	_, err := m.writeSnippets(ctx, domain, []snippet{{Name: name, Data: data}}, nil)
	return err
}

var snippetNameRe = regexp.MustCompile(`^[a-z][a-z0-9-]*\.conf$`)

// snippet 是站点 ExtraDir 中的一个文件；Data 为 nil 时删除它。
type snippet struct {
	Name   string
	Data   []byte
	Secret bool // 仅 Web 服务器可读
}

// writeSnippets 替换站点 ExtraDir 中的文件，删除名称匹配 prune
// 但本次未写入的受管文件，然后检查 Nginx 并重载。
// Nginx 拒绝时不做任何改动。
func (m *Manager) writeSnippets(ctx context.Context, domain string, snippets []snippet, prune func(name string) bool) (changed bool, err error) {
	dir := site.ExtraDir(domain)
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			if rb := t.Rollback(context.WithoutCancel(ctx)); rb != nil {
				err = errors.Join(err, rb)
			}
			var v *ValidationError
			if !errors.As(err, &v) {
				err = &OperationError{err}
			}
		}
	}()
	for _, d := range []string{"/etc/cpx", "/etc/cpx/nginx", site.ExtraRoot, dir} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return false, err
		}
	}
	keep := map[string]bool{}
	web, werr := m.h.LookupUser(m.WebUser)
	for _, s := range snippets {
		keep[s.Name] = true
		switch {
		case s.Data == nil:
			err = t.RemoveFile(dir + "/" + s.Name)
		case s.Secret:
			if werr != nil {
				return false, fmt.Errorf("web server user %s: %w", m.WebUser, werr)
			}
			err = t.WriteFileMode(dir+"/"+s.Name, s.Data, 0o640, 0, web.GID)
		default:
			err = t.WriteFile(dir+"/"+s.Name, s.Data)
		}
		if err != nil {
			return false, err
		}
	}
	if prune != nil {
		entries, _ := os.ReadDir(m.h.Path(dir))
		names := []string{}
		for _, e := range entries {
			names = append(names, e.Name())
		}
		sort.Strings(names)
		for _, n := range names {
			if !keep[n] && prune(n) {
				if err := t.RemoveFile(dir + "/" + n); err != nil {
					return false, err
				}
			}
		}
	}
	if !t.Changed {
		return false, nil
	}
	if out, err := m.h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t"}}); err != nil {
		return false, fmt.Errorf("nginx rejected the configuration: %s", lastLines(out, 3))
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}}); err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		_, _ = m.h.Run(context.WithoutCancel(ctx), host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}})
		return false, err
	}
	return true, nil
}

func lastLines(s string, n int) string {
	lines := strings.Split(strings.TrimSpace(s), "\n")
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	return strings.Join(lines, " | ")
}

func header(what string) string {
	return "# " + txn.Marker + ". Manual changes are overwritten.\n# " + what + "\n"
}
