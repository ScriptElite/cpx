//go:build realhost

package site

import (
	"context"
	"errors"
	"io"
	"net/http"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// TestDomainsRealHost 用真实的 Nginx 和 PHP-FPM 提供站点的子域名、别名、
// 重定向、错误页和指令：
//
//	sudo go test -tags realhost -run TestDomainsRealHost ./internal/site
func TestDomainsRealHost(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	h := serviceHost{}
	m := NewManager(h, "www-data")
	versions, err := m.PHPVersions()
	if err != nil || len(versions) == 0 {
		t.Fatalf("no PHP-FPM installed: %v", err)
	}
	php := versions[len(versions)-1]
	startIfStopped(t, "/run/nginx.pid", "nginx")
	startIfStopped(t, "/run/php/php"+php+"-fpm.pid", "php-fpm"+php)

	ctx := context.Background()
	base := Spec{Domain: "cpx-domain.example", User: "cpxa", PHPVersion: php, Aliases: []string{"www.cpx-domain.example", "cpx-extra.example"}}
	t.Cleanup(func() {
		_, _ = m.Delete(ctx, DeleteSpec{Domain: base.Domain, User: base.User, RemoveFiles: true, RemoveUser: true})
	})
	full := base
	full.Subdomains = []SubdomainSpec{
		{Name: "blog.cpx-domain.example", WebRoot: "subdomains/blog"},
		{Name: "shop.cpx-domain.example", WebRoot: "public_html/shop"},
	}
	full.Redirects = []RedirectSpec{
		{Path: "/old", Target: "/new", Code: 301, KeepPath: true},
		{Path: "/campaign", Target: "https://example.org/discount", Code: 302},
		{Hosts: []string{"cpx-old.example"}, Target: "https://cpx-domain.example/", Code: 301, KeepPath: true},
	}
	full.ErrorPages = map[string]string{"404": "<h1>Cpx: page not found</h1>", "50x": "<h1>Cpx: outage</h1>"}
	full.NginxDirectives = "add_header X-Cpx-Domain yes always;"
	res, err := m.Apply(ctx, full)
	if err != nil {
		t.Fatal(err)
	}

	// 别名提供主站；每个子域名使用自己的根目录，其中一个
	// 位于主站内部。
	get(t, "cpx-extra.example", "/", "<h1>cpx-domain.example</h1>")
	get(t, "blog.cpx-domain.example", "/", "<h1>blog.cpx-domain.example</h1>")
	get(t, "shop.cpx-domain.example", "/", "<h1>shop.cpx-domain.example</h1>")
	get(t, "cpx-domain.example", "/shop/", "<h1>shop.cpx-domain.example</h1>")

	// 子域名中的 PHP 以站点用户身份运行。
	script := host.AsUser("cpxa", host.Command{Name: "tee", Args: []string{"/home/cpxa/web/cpx-domain.example/subdomains/blog/who.php"},
		Stdin: []byte(`<?php echo 'blog:', posix_getpwuid(posix_geteuid())['name'];`)})
	if _, err := h.Run(ctx, script); err != nil {
		t.Fatal(err)
	}
	get(t, "blog.cpx-domain.example", "/who.php", "blog:cpxa")

	// 重定向：保留其余部分的路径、指向固定地址的路径、
	// 以及整个主机名。
	// Nginx 会把路径目标作为所请求主机上的地址发送。
	expectRedirect(t, "cpx-domain.example", "/old/menu?x=1", 301, "http://cpx-domain.example/new/menu?x=1")
	expectRedirect(t, "cpx-domain.example", "/old", 301, "http://cpx-domain.example/new")
	expectRedirect(t, "www.cpx-domain.example", "/campaign/a", 302, "https://example.org/discount")
	expectRedirect(t, "cpx-old.example", "/product/1?r=2", 301, "https://cpx-domain.example/product/1?r=2")
	// Let's Encrypt 仍能到达被重定向的主机。
	if err := os.WriteFile("/var/lib/cpx/acme/.well-known/acme-challenge/cpx-domain-test", []byte("token"), 0o644); err != nil {
		t.Fatal(err)
	}
	defer os.Remove("/var/lib/cpx/acme/.well-known/acme-challenge/cpx-domain-test")
	get(t, "cpx-old.example", "/.well-known/acme-challenge/cpx-domain-test", "token")

	// 站点自己的 404 页面和指令。
	getStatus(t, "cpx-domain.example", "/missing.php", 404, "Cpx: page not found")
	if got := header(t, "cpx-domain.example", "/", "X-Cpx-Domain"); got != "yes" {
		t.Fatalf("directive header = %q", got)
	}

	// Nginx 拒绝的指令不会被使用；站点继续正常工作。
	bad := full
	bad.NginxDirectives = "cpx_unknown_directive on;"
	_, err = m.Apply(ctx, bad)
	var ce *ConfigError
	if !errors.As(err, &ce) || !strings.Contains(ce.Output, "cpx_unknown_directive") {
		t.Fatalf("err = %v, want nginx's refusal", err)
	}
	if vhost, _ := os.ReadFile(res.NginxConfig); strings.Contains(string(vhost), "cpx_unknown_directive") {
		t.Fatal("refused directive left in the vhost")
	}
	if got := header(t, "cpx-domain.example", "/", "X-Cpx-Domain"); got != "yes" {
		t.Fatalf("site changed after a refused apply: %q", got)
	}

	// 日志查看器能看到这些请求，包括子域名的请求。
	log, err := m.Logs(LogsSpec{Domain: base.Domain, User: base.User, Kind: "access"})
	if err != nil || !strings.Contains(log.Content, "/who.php") || !strings.Contains(log.Content, "/old/menu") {
		t.Fatalf("access log: %v\n%s", err, log.Content)
	}

	// 再次把一切移除。
	if _, err := m.Apply(ctx, base); err != nil {
		t.Fatal(err)
	}
	getStatus(t, "cpx-domain.example", "/missing.php", 404, "nginx")
	if _, err := os.Stat("/var/lib/cpx/errors/cpx-domain.example/cpx-error-404.html"); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("error page left behind")
	}
}

// fresh 是不启用 keep-alive（重载后旧工作进程仍会服务已打开的连接）
// 且不跟随重定向的客户端。
var fresh = &http.Client{
	Transport:     &http.Transport{DisableKeepAlives: true},
	CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
}

func expectRedirect(t *testing.T, hostname, path string, code int, location string) {
	t.Helper()
	var got string
	for i := 0; i < 50; i++ {
		req, _ := http.NewRequest("GET", "http://127.0.0.1"+path, nil)
		req.Host = hostname
		resp, err := fresh.Do(req)
		if err != nil {
			got = err.Error()
		} else {
			_, _ = io.Copy(io.Discard, resp.Body)
			resp.Body.Close()
			got = resp.Status + " " + resp.Header.Get("Location")
			if resp.StatusCode == code && resp.Header.Get("Location") == location {
				return
			}
		}
		time.Sleep(100 * time.Millisecond)
	}
	t.Fatalf("%s%s: got %s, want %d %s", hostname, path, got, code, location)
}

func header(t *testing.T, hostname, path, name string) string {
	t.Helper()
	req, _ := http.NewRequest("GET", "http://127.0.0.1"+path, nil)
	req.Host = hostname
	resp, err := fresh.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	_, _ = io.Copy(io.Discard, resp.Body)
	return resp.Header.Get(name)
}
