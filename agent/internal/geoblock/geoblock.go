// Package geoblock 封锁整个国家（安全 > IP 封锁 >
// 国家）。
//
// 哪些地址属于某个国家来自站点统计已经维护的表
//（stats.Geo：区域注册机构的列表，
// 每月下载一次）。被封锁的国家在两处执行：
//
//	/etc/nginx/conf.d/cpx-countries.conf        这些国家的前缀作为 geo
//	                                               块，以及谁无论如何都能通过
//	/etc/cpx/nginx/sites/<domain>/countries.conf   每个站点中的 "return 403"，
//	                                               用于 geo 块列出的访客
//	table inet cpx，集合 country4 和 country6  仅当封锁覆盖整个
//	                                               服务器时：除 25、53、80 和 443
//	                                               之外的所有端口都关闭
//	/etc/cpx/firewall/countries.json            国家及其范围，root 0600
//
// 网站由 Nginx 拒绝而非防火墙，原因有二。
// 在 Cloudflare 的代理后面，防火墙看到的是 Cloudflare，Nginx 看到的是
// 访客。而 Let's Encrypt 会从多个国家验证：其路径
//（/.well-known/acme-challenge/）在此通过，因此证书无论
// 封锁了什么都会继续续签。
//
// 允许的地址、服务器自身地址和 Cloudflare 的网段
// 始终通过。没有封锁任何国家时，以上内容都不存在：
// 文件会被移除，集合为空。
package geoblock

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cloudflare"
	"github.com/ScriptElite/cpx/agent/internal/firewall"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/stats"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	// StateFile 保存被封锁的国家及其范围。
	StateFile = "/etc/cpx/firewall/countries.json"
	// Conf 是 http 级别的 Nginx 文件。
	Conf = "/etc/nginx/conf.d/cpx-countries.conf"
	// Snippet 是每个站点 site.ExtraDir 中的文件。
	Snippet = "countries.conf"

	// ScopeWeb 仅在网站上拒绝这些国家。
	ScopeWeb = "web"
	// ScopeServer 还会向其关闭服务器的其他端口。
	ScopeServer = "server"

	// MaxCountries 是可以封锁的国家数量上限。
	MaxCountries = 250
)

// ErrNoTable 是 Sync 在有国家被封锁、但国家表
// 尚未读取（agent 刚启动）时返回的内容。此时不会
// 更改任何内容；表就绪后 Sync 会再次运行。
var ErrNoTable = errors.New("the country table is not loaded yet")

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

// OperationError 包装更改服务器时的失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// Spec 是面板希望生效的完整列表。
type Spec struct {
	// Countries 是 ISO 3166 两位字母代码；为空表示关闭封锁。
	Countries []string `json:"countries"`
	// Scope 为 ScopeWeb（为空时也是它）或 ScopeServer。
	Scope string `json:"scope"`
}

// Status 说明当前生效的内容。
type Status struct {
	Countries []string `json:"countries"`
	Scope     string   `json:"scope"`
	// Ranges 是表为每个被封锁国家列出的地址块数量；
	// 0 表示表不认识该国家。
	Ranges map[string]int `json:"ranges"`
	// Loaded 表示国家表是否存在。
	Loaded bool `json:"loaded"`
	// Updated 是表的最后下载时间。
	Updated *time.Time `json:"updated"`
	// Sites 是拒绝这些国家的站点数量。
	Sites int `json:"sites"`
	// Nginx 表示服务器是否安装了 Nginx。
	Nginx bool `json:"nginx"`
}

type state struct {
	Countries []string `json:"countries"`
	Scope     string   `json:"scope"`
}

// Manager 应用封锁。操作会被串行化。
type Manager struct {
	h  host.Host
	fw *firewall.Manager
	mu sync.Mutex

	// Geo 返回国家表，加载前为 nil。
	Geo func() *stats.Geo
	// Updated 返回表的下载时间；未知时为零。
	Updated func() time.Time
	// Own 返回服务器自身地址，它们始终通过。
	Own func() []string

	// applied 是上次交给防火墙的内容，因此空闲的 Sync 不会
	// 运行 nft；在启动后的第一次 Sync 之前为空。
	applied string
}

// NewManager 返回一个 Manager；fw 保存国家集合和允许的
// 地址。
func NewManager(h host.Host, fw *firewall.Manager) *Manager {
	return &Manager{h: h, fw: fw}
}

var codeRe = regexp.MustCompile(`^[A-Z]{2}$`)

func (s Spec) normalise() (state, error) {
	st := state{Countries: []string{}, Scope: s.Scope}
	if st.Scope == "" {
		st.Scope = ScopeWeb
	}
	if st.Scope != ScopeWeb && st.Scope != ScopeServer {
		return st, &ValidationError{fmt.Sprintf("scope %q is not known; it is %q or %q", s.Scope, ScopeWeb, ScopeServer)}
	}
	seen := map[string]bool{}
	for _, c := range s.Countries {
		code := strings.ToUpper(strings.TrimSpace(c))
		if !codeRe.MatchString(code) {
			return st, &ValidationError{fmt.Sprintf("%q is not a two-letter country code", c)}
		}
		if !seen[code] {
			seen[code] = true
			st.Countries = append(st.Countries, code)
		}
	}
	if len(st.Countries) > MaxCountries {
		return st, &ValidationError{fmt.Sprintf("at most %d countries can be blocked", MaxCountries)}
	}
	sort.Strings(st.Countries)
	return st, nil
}

// Apply 使 spec 生效：先是 Nginx 的文件，然后是防火墙的
// 集合。任一方拒绝时，先前生效的内容会被恢复，
// 并返回错误，因此面板永远不会显示服务器
// 并不持有的封锁。
func (m *Manager) Apply(ctx context.Context, spec Spec) (Status, error) {
	next, err := spec.normalise()
	if err != nil {
		return Status{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if len(next.Countries) > 0 && m.geo().Size() == 0 {
		return Status{}, &ValidationError{"the country table has not been downloaded yet; try again in a few minutes"}
	}
	prev, err := m.load()
	if err != nil {
		return Status{}, &OperationError{err}
	}
	if err := m.save(next); err != nil {
		return Status{}, &OperationError{err}
	}
	if err := m.sync(ctx, next); err != nil {
		// 回到先前生效的状态。国家表也可能已不适用于
		// 先前的列表；那样的话，其文件就保持不变。
		back := context.WithoutCancel(ctx)
		if serr := m.save(prev); serr != nil {
			return Status{}, &OperationError{errors.Join(err, serr)}
		}
		if rerr := m.sync(back, prev); rerr != nil && !errors.Is(rerr, ErrNoTable) {
			err = errors.Join(err, fmt.Errorf("putting the previous countries back: %w", rerr))
		}
		return Status{}, typed(err)
	}
	return m.status(next), nil
}

// Sync 依据存储的列表重新写入文件和集合：在
// 国家表被替换、添加了站点，或允许的
// 地址、Cloudflare 的网段发生变化之后。不封锁任何
// 国家的服务器不会被触碰。
func (m *Manager) Sync(ctx context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	st, err := m.load()
	if err != nil {
		return &OperationError{err}
	}
	if len(st.Countries) == 0 && !m.exists(Conf) && !m.leftover() {
		// 没有封锁任何内容，也没有留下任何东西。
		return nil
	}
	return typed(m.sync(ctx, st))
}

// leftover 表示某站点仍持有片段：在解除最后一个国家时
// 死亡的 agent 会留下一些，而没有
// http 级别文件时，它们会让 Nginx 无法加载其配置。
func (m *Manager) leftover() bool {
	dirs, _ := os.ReadDir(m.h.Path(site.ExtraRoot))
	for _, d := range dirs {
		if m.exists(site.ExtraRoot + "/" + d.Name() + "/" + Snippet) {
			return true
		}
	}
	return false
}

// Status 说明当前生效的内容。
func (m *Manager) Status() (Status, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	st, err := m.load()
	if err != nil {
		return Status{}, &OperationError{err}
	}
	return m.status(st), nil
}

func (m *Manager) status(st state) Status {
	geo := m.geo()
	out := Status{Countries: st.Countries, Scope: st.Scope, Ranges: map[string]int{}, Loaded: geo.Size() > 0, Nginx: m.nginx()}
	for _, c := range st.Countries {
		out.Ranges[c] = geo.Blocks(c)
	}
	if m.Updated != nil {
		if at := m.Updated(); !at.IsZero() {
			at = at.UTC()
			out.Updated = &at
		}
	}
	if out.Nginx && len(st.Countries) > 0 {
		for _, d := range site.Domains(m.h) {
			if m.exists(site.ExtraDir(d) + "/" + Snippet) {
				out.Sites++
			}
		}
	}
	return out
}

func (m *Manager) geo() *stats.Geo {
	if m.Geo == nil {
		return nil
	}
	return m.Geo()
}

func (m *Manager) nginx() bool {
	fi, err := os.Stat(m.h.Path("/etc/nginx"))
	return err == nil && fi.IsDir()
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Lstat(m.h.Path(abs))
	return err == nil
}

// sync 执行 st。先处理 Nginx，使用一个事务，当 Nginx 或
// 之后的防火墙拒绝时回滚。
func (m *Manager) sync(ctx context.Context, st state) error {
	var v4, v6 []netip.Prefix
	if len(st.Countries) > 0 {
		geo := m.geo()
		if geo.Size() == 0 {
			return ErrNoTable
		}
		v4, v6 = geo.Prefixes(st.Countries)
	}
	t := txn.New(m.h)
	reloaded, err := m.writeNginx(ctx, t, st, v4, v6)
	if err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return err
	}
	var pass []netip.Prefix
	if st.Scope != ScopeServer {
		v4, v6 = nil, nil
	} else if len(v4)+len(v6) > 0 {
		pass = m.passes()
	}
	mark := fingerprint(v4, v6, pass)
	if mark != m.applied {
		if err := m.fw.SetCountries(ctx, v4, v6, pass); err != nil {
			back := context.WithoutCancel(ctx)
			rerr := t.Rollback(back)
			if rerr == nil && reloaded {
				rerr = m.reload(back)
			}
			return errors.Join(&OperationError{err}, rerr)
		}
		m.applied = mark
	}
	return nil
}

// writeNginx 写入或移除 http 级别文件以及每个站点的
// 片段，并在有变化时重载 Nginx。它报告是否
// 执行了重载。
func (m *Manager) writeNginx(ctx context.Context, t *txn.Tx, st state, v4, v6 []netip.Prefix) (bool, error) {
	if !m.nginx() {
		return false, nil
	}
	if len(st.Countries) == 0 {
		if err := t.RemoveFile(Conf); err != nil {
			return false, &OperationError{err}
		}
		// 每个目录，也包括其站点已不存在的目录。
		dirs, _ := os.ReadDir(m.h.Path(site.ExtraRoot))
		for _, d := range dirs {
			if err := t.RemoveFile(site.ExtraRoot + "/" + d.Name() + "/" + Snippet); err != nil {
				return false, &OperationError{err}
			}
		}
	} else {
		if err := t.RootDir("/etc/nginx/conf.d", 0o755, 0, 0); err != nil {
			return false, &OperationError{err}
		}
		if err := t.WriteFile(Conf, Content(st.Countries, append(v4, v6...), m.exempt())); err != nil {
			return false, &OperationError{err}
		}
		for _, domain := range site.Domains(m.h) {
			dir := site.ExtraDir(domain)
			for _, d := range []string{"/etc/cpx", "/etc/cpx/nginx", site.ExtraRoot, dir} {
				if err := t.RootDir(d, 0o755, 0, 0); err != nil {
					return false, &OperationError{err}
				}
			}
			if err := t.WriteFile(dir+"/"+Snippet, SiteContent()); err != nil {
				return false, &OperationError{err}
			}
		}
	}
	if !t.Changed {
		return false, nil
	}
	if out, err := m.h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t"}}); err != nil {
		return false, &ValidationError{"Nginx refused the configuration, nothing was changed: " + strings.TrimSpace(out)}
	}
	if err := m.reload(ctx); err != nil {
		return false, err
	}
	return true, nil
}

func (m *Manager) reload(ctx context.Context) error {
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx.service"}}); err != nil {
		return &OperationError{fmt.Errorf("reloading Nginx: %w", err)}
	}
	return nil
}

// exempt 列出无论封锁什么都通过的对象：回环、允许的
// 地址、服务器自身地址和 Cloudflare 的网段，各一次。
func (m *Manager) exempt() []string {
	list := []string{"127.0.0.0/8", "::1"}
	if allowed, err := m.fw.Allowed(); err == nil {
		list = append(list, allowed...)
	}
	if m.Own != nil {
		list = append(list, m.Own()...)
	}
	for _, r := range cloudflare.Ranges(m.h) {
		list = append(list, r.String())
	}
	seen := map[netip.Prefix]bool{}
	out := make([]string, 0, len(list))
	for _, a := range list {
		p, err := firewall.Normalize(a)
		if err != nil || seen[p] {
			continue
		}
		seen[p] = true
		if p.IsSingleIP() {
			out = append(out, p.Addr().String())
		} else {
			out = append(out, p.String())
		}
	}
	return out
}

// passes 列出防火墙的国家规则永不拦截的对象：服务器
// 自身地址和 Cloudflare 的网段，各一次。允许的地址
// 不在其中：防火墙会在任何封锁之前接受它们。
func (m *Manager) passes() []netip.Prefix {
	var list []string
	if m.Own != nil {
		list = append(list, m.Own()...)
	}
	for _, r := range cloudflare.Ranges(m.h) {
		list = append(list, r.String())
	}
	seen := map[netip.Prefix]bool{}
	out := make([]netip.Prefix, 0, len(list))
	for _, a := range list {
		p, err := firewall.Normalize(a)
		if err != nil || seen[p] {
			continue
		}
		seen[p] = true
		out = append(out, p)
	}
	return out
}

// Content 是 http 级别文件：列出了谁、谁被豁免，以及
// 站点测试的变量。
func Content(countries []string, listed []netip.Prefix, exempt []string) []byte {
	var b strings.Builder
	fmt.Fprintf(&b, "# %s. Manual changes are overwritten.\n", txn.Marker)
	fmt.Fprintf(&b, "# Blocked countries (Security > IP blocks > Countries): %s.\n", strings.Join(countries, ", "))
	b.WriteString("# A visitor whose address is registered in one of them gets 403 from every\n")
	b.WriteString("# site, also behind Cloudflare's proxy. Allowed addresses, the server's own\n")
	b.WriteString("# addresses and Cloudflare's ranges pass, and so does Let's Encrypt's\n")
	b.WriteString("# validation.\n")
	b.WriteString("geo $cpx_country_listed {\n    default 0;\n")
	for _, p := range listed {
		fmt.Fprintf(&b, "    %s 1;\n", p)
	}
	b.WriteString("}\ngeo $cpx_country_exempt {\n    default 0;\n")
	for _, a := range exempt {
		fmt.Fprintf(&b, "    %s 1;\n", a)
	}
	b.WriteString("}\n")
	// "01"：未被豁免，已列出。会先尝试验证路径。
	b.WriteString("map \"$cpx_country_exempt$cpx_country_listed:$uri\" $cpx_country_refused {\n")
	b.WriteString("    default 0;\n")
	b.WriteString("    \"~^01:/\\.well-known/acme-challenge/\" 0;\n")
	b.WriteString("    \"~^01:\" 1;\n")
	b.WriteString("}\n")
	return []byte(b.String())
}

// SiteContent 是每个站点在 server 级别包含的片段。
func SiteContent() []byte {
	var b strings.Builder
	fmt.Fprintf(&b, "# %s. Manual changes are overwritten.\n", txn.Marker)
	b.WriteString("# Blocked countries (Security > IP blocks > Countries); the list is in\n")
	b.WriteString("# " + Conf + ".\n")
	b.WriteString("if ($cpx_country_refused) {\n    return 403;\n}\n")
	return []byte(b.String())
}

func fingerprint(v4, v6, pass []netip.Prefix) string {
	var b strings.Builder
	for _, part := range []struct {
		name string
		list []netip.Prefix
	}{{"v4", v4}, {"v6", v6}, {"pass", pass}} {
		b.WriteString(part.name + ":")
		for _, p := range part.list {
			b.WriteString(p.String())
			b.WriteByte(' ')
		}
	}
	return b.String()
}

func typed(err error) error {
	if err == nil || errors.Is(err, ErrNoTable) {
		return err
	}
	var v *ValidationError
	var o *OperationError
	if errors.As(err, &v) || errors.As(err, &o) {
		return err
	}
	return &OperationError{err}
}

func (m *Manager) load() (state, error) {
	st := state{Countries: []string{}, Scope: ScopeWeb}
	data, err := os.ReadFile(m.h.Path(StateFile))
	if errors.Is(err, os.ErrNotExist) {
		return st, nil
	}
	if err != nil {
		return st, err
	}
	if err := json.Unmarshal(data, &st); err != nil {
		return st, fmt.Errorf("%s: %w", StateFile, err)
	}
	// 手工编辑的文件会被尽可能宽松地读取。
	next, err := Spec{Countries: st.Countries, Scope: st.Scope}.normalise()
	if err != nil {
		return state{Countries: []string{}, Scope: ScopeWeb}, fmt.Errorf("%s: %w", StateFile, err)
	}
	return next, nil
}

func (m *Manager) save(st state) error {
	dir := m.h.Path("/etc/cpx/firewall")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	data, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return err
	}
	tmp := m.h.Path(StateFile + ".tmp")
	if err := os.WriteFile(tmp, append(data, '\n'), 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, m.h.Path(StateFile))
}
