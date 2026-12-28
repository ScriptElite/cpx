package security

import (
	"context"
	"crypto/tls"
	"fmt"
	"net"
	"net/http"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/site"
)

// MaxProtected 是一个站点可拥有的受保护目录上限；MaxDenied
// 是可拦截路径的上限。
const (
	MaxProtected = 20
	MaxDenied    = 200
	MaxLogins    = 50
)

// ProtectSpec 是站点全部受密码保护目录的列表。
type ProtectSpec struct {
	Domain string         `json:"domain"`
	Dirs   []ProtectedDir `json:"dirs"`
}

// ProtectedDir 表示在 Path 下要求输入用户名和密码。
type ProtectedDir struct {
	// Path 是 URL 路径，例如 /admin/（目录，需带斜杠）。
	Path string `json:"path"`
	// Realm 会显示在浏览器的登录窗口中。
	Realm string `json:"realm"`
	// Users 是用户名及其 crypt(3) 哈希（$6$ 或 $2y$）。
	Users []Login `json:"users"`
}

// Login 是受保护目录中的一个用户。
type Login struct {
	Name string `json:"name"`
	Hash string `json:"hash"`
}

var (
	loginRe = regexp.MustCompile(`^[A-Za-z0-9._@-]{1,64}$`)
	hashRe  = regexp.MustCompile(`^\$(?:6|5|2[aby])\$[A-Za-z0-9./$=]{20,200}$`)
	realmRe = regexp.MustCompile(`^[\p{L}\p{N} ._,:()-]{0,60}$`)
)

func (s ProtectSpec) validate() error {
	if len(s.Dirs) > MaxProtected {
		return invalid("a site may have at most %d protected folders", MaxProtected)
	}
	seen := map[string]bool{}
	for _, d := range s.Dirs {
		if !validPath(d.Path) || !strings.HasSuffix(d.Path, "/") {
			return invalid("folder %q is not valid; write it as /folder/", d.Path)
		}
		if seen[d.Path] {
			return invalid("folder %s is listed twice", d.Path)
		}
		seen[d.Path] = true
		if !realmRe.MatchString(d.Realm) {
			return invalid("the title of %s may hold letters, digits, spaces and ._,:()- (at most 60)", d.Path)
		}
		if len(d.Users) == 0 || len(d.Users) > MaxLogins {
			return invalid("folder %s needs 1 to %d users", d.Path, MaxLogins)
		}
		names := map[string]bool{}
		for _, u := range d.Users {
			if !loginRe.MatchString(u.Name) || names[u.Name] {
				return invalid("user name %q of %s is not valid or listed twice", u.Name, d.Path)
			}
			names[u.Name] = true
			if !hashRe.MatchString(u.Hash) {
				return invalid("the password of %s is not a crypt hash", u.Name)
			}
		}
	}
	return nil
}

// ApplyProtect 写入站点的受保护目录。Nginx 会在访问该目录下的任何内容前
// 要求登录，无论内容由谁提供（PHP、Apache、静态文件）；它使用变量，
// 使站点的其他 location 保持不变：匹配最长的目录优先生效。
func (m *Manager) ApplyProtect(ctx context.Context, spec ProtectSpec) (WAFResult, error) {
	if err := spec.validate(); err != nil {
		return WAFResult{}, err
	}
	if err := m.checkSite(spec.Domain); err != nil {
		return WAFResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	dirs := append([]ProtectedDir{}, spec.Dirs...)
	// 短路径在前：后匹配的（更长、更具体的目录）会覆盖前面的。
	sort.SliceStable(dirs, func(i, j int) bool { return len(dirs[i].Path) < len(dirs[j].Path) })
	extra := site.ExtraDir(spec.Domain)
	snippets := []snippet{}
	var conf strings.Builder
	if len(dirs) > 0 {
		conf.WriteString(header("Password-protected folders of " + spec.Domain + "."))
		conf.WriteString("set $cpx_auth off;\nset $cpx_auth_file /dev/null;\n")
	}
	for i, d := range dirs {
		file := fmt.Sprintf("protect-%d.htpasswd", i+1)
		realm := d.Realm
		if realm == "" {
			realm = "Sandbox"
		}
		fmt.Fprintf(&conf, "if ($uri ~ \"^%s\") {\n    set $cpx_auth \"%s\";\n    set $cpx_auth_file %s/%s;\n}\n", regexp.QuoteMeta(d.Path), realm, extra, file)
		var pw strings.Builder
		pw.WriteString(header("Users of " + d.Path + " on " + spec.Domain + "."))
		for _, u := range d.Users {
			pw.WriteString(u.Name + ":" + u.Hash + "\n")
		}
		snippets = append(snippets, snippet{Name: file, Data: []byte(pw.String()), Secret: true})
	}
	var data []byte
	if len(dirs) > 0 {
		// 无论保护了什么，Let's Encrypt 都必须能访问该站点。
		conf.WriteString("if ($uri ~ \"^/\\.well-known/acme-challenge/\") {\n    set $cpx_auth off;\n}\n")
		conf.WriteString("auth_basic $cpx_auth;\nauth_basic_user_file $cpx_auth_file;\n")
		data = []byte(conf.String())
	}
	snippets = append(snippets, snippet{Name: "protect.conf", Data: data})
	changed, err := m.writeSnippets(ctx, spec.Domain, snippets, func(n string) bool {
		return strings.HasPrefix(n, "protect-") && strings.HasSuffix(n, ".htpasswd")
	})
	return WAFResult{Domain: spec.Domain, Changed: changed}, err
}

// DenySpec 是站点中禁止任何人访问的完整路径列表。
type DenySpec struct {
	Domain string   `json:"domain"`
	Paths  []string `json:"paths"`
}

// ApplyDeny 写入站点的拦截路径：文件（/backup.sql）或
// 带结尾斜杠的目录（/old/）。Nginx 返回 403。
func (m *Manager) ApplyDeny(ctx context.Context, spec DenySpec) (WAFResult, error) {
	if len(spec.Paths) > MaxDenied {
		return WAFResult{}, invalid("a site may block at most %d paths", MaxDenied)
	}
	paths := append([]string{}, spec.Paths...)
	sort.Strings(paths)
	for i, p := range paths {
		if !validPath(p) || p == "/" {
			return WAFResult{}, invalid("path %q is not valid", p)
		}
		if i > 0 && paths[i-1] == p {
			return WAFResult{}, invalid("path %s is listed twice", p)
		}
	}
	if err := m.checkSite(spec.Domain); err != nil {
		return WAFResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	var data []byte
	if len(paths) > 0 {
		var b strings.Builder
		b.WriteString(header("Paths of " + spec.Domain + " nobody may fetch (Security scan)."))
		for _, p := range paths {
			if strings.HasSuffix(p, "/") {
				fmt.Fprintf(&b, "location ^~ %s {\n    deny all;\n}\n", p)
			} else {
				fmt.Fprintf(&b, "location = %s {\n    deny all;\n}\n", p)
			}
		}
		data = []byte(b.String())
	}
	changed, err := m.writeSnippets(ctx, spec.Domain, []snippet{{Name: "deny.conf", Data: data}}, nil)
	return WAFResult{Domain: spec.Domain, Changed: changed}, err
}

// fetchLocal 通过 HTTP（若 HTTP 重定向则用 HTTPS）向本机
// Nginx 请求站点的某个路径；只读取状态码。
func fetchLocal(ctx context.Context, domain, path string) int {
	dial := func(ctx context.Context, network, addr string) (net.Conn, error) {
		_, port, _ := net.SplitHostPort(addr)
		var d net.Dialer
		return d.DialContext(ctx, network, net.JoinHostPort("127.0.0.1", port))
	}
	client := &http.Client{
		Timeout: 5 * time.Second,
		Transport: &http.Transport{
			DialContext:     dial,
			TLSClientConfig: &tls.Config{ServerName: domain, InsecureSkipVerify: true}, // 本机服务器，按名称
		},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	code := 0
	for _, scheme := range []string{"http", "https"} {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, scheme+"://"+domain+path, nil)
		if err != nil {
			return 0
		}
		req.Header.Set("User-Agent", "Cpx security scan")
		req.Header.Set("Range", "bytes=0-0")
		resp, err := client.Do(req)
		if err != nil {
			return code
		}
		resp.Body.Close()
		code = resp.StatusCode
		if code != http.StatusMovedPermanently && code != http.StatusFound && code != http.StatusPermanentRedirect {
			return code
		}
	}
	return code
}
