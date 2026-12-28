package site

import (
	"context"
	"errors"
	"os"
	"strings"
	"testing"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/host"
)

func TestApplyServesSubdomainsFromTheirOwnRoots(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.Subdomains = []SubdomainSpec{
		{Name: "blog.coffeeworkshop.example", WebRoot: "subdomains/blog"},
		{Name: "shop.coffeeworkshop.example", WebRoot: "public_html/shop"},
	}
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	site := "/home/coffeeworkshop/web/coffeeworkshop.example"
	for _, f := range []string{site + "/subdomains/blog/index.html", site + "/public_html/shop/index.html"} {
		if !exists(sim, f) {
			t.Errorf("%s was not created", f)
		}
	}
	if page := read(t, sim, site+"/subdomains/blog/index.html"); !strings.Contains(page, `<span class="domain">blog.coffeeworkshop.example</span>`) {
		t.Errorf("placeholder names the subdomain:\n%s", page)
	}
	vhost := read(t, sim, res.NginxConfig)
	for _, want := range []string{
		"server_name blog.coffeeworkshop.example;\n\n    root " + site + "/subdomains/blog;",
		"server_name shop.coffeeworkshop.example;\n\n    root " + site + "/public_html/shop;",
		"server_name coffeeworkshop.example www.coffeeworkshop.example;\n\n    root " + site + "/public_html;",
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("vhost lacks %q:\n%s", want, vhost)
		}
	}
	// 每个 server 块都使用站点自己的 PHP 池和日志。
	if n := strings.Count(vhost, "fastcgi_pass unix:/run/php/cpx-coffeeworkshop.example.sock;"); n != 3 {
		t.Errorf("fastcgi_pass %d times, want 3:\n%s", n, vhost)
	}

	// 客户放进去的文件在下一次应用时保留。
	if err := os.WriteFile(sim.Path(site+"/subdomains/blog/index.html"), []byte("mine"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	if got := read(t, sim, site+"/subdomains/blog/index.html"); got != "mine" {
		t.Errorf("index.html overwritten: %q", got)
	}

	// 移除子域名会移除其 server 块，但不会移除其文件。
	if _, err := m.Apply(context.Background(), spec); err != nil {
		t.Fatal(err)
	}
	if vhost = read(t, sim, res.NginxConfig); strings.Contains(vhost, "blog.") {
		t.Errorf("subdomain left in vhost:\n%s", vhost)
	}
	if !exists(sim, site+"/subdomains/blog/index.html") {
		t.Error("subdomain files removed")
	}
}

func TestApplyRefusesBadDomains(t *testing.T) {
	m, _ := newTest(t)
	for name, s := range map[string]Spec{
		"subdomain equals alias": {Subdomains: []SubdomainSpec{{Name: "www.coffeeworkshop.example", WebRoot: "subdomains/www"}}},
		"escaping root":          {Subdomains: []SubdomainSpec{{Name: "a.coffeeworkshop.example", WebRoot: "../other"}}},
		"logs root":              {Subdomains: []SubdomainSpec{{Name: "a.coffeeworkshop.example", WebRoot: "logs"}}},
		"no source":              {Redirects: []RedirectSpec{{Target: "https://a.com", Code: 301}}},
		"both sources":           {Redirects: []RedirectSpec{{Hosts: []string{"a.com"}, Path: "/x", Target: "https://a.com", Code: 301}}},
		"bad code":               {Redirects: []RedirectSpec{{Path: "/x", Target: "/y", Code: 307}}},
		"variable in target":     {Redirects: []RedirectSpec{{Path: "/x", Target: "https://a.com/$host", Code: 301}}},
		"quote in target":        {Redirects: []RedirectSpec{{Path: "/x", Target: `https://a.com/"`, Code: 301}}},
		"javascript target":      {Redirects: []RedirectSpec{{Path: "/x", Target: "javascript:alert(1)", Code: 301}}},
		"relative host target":   {Redirects: []RedirectSpec{{Hosts: []string{"old.com"}, Target: "/new", Code: 301}}},
		"root path":              {Redirects: []RedirectSpec{{Path: "/", Target: "https://a.com", Code: 301}}},
		"acme path":              {Redirects: []RedirectSpec{{Path: "/.well-known/acme-challenge", Target: "https://a.com", Code: 301}}},
		"query and keep path":    {Redirects: []RedirectSpec{{Path: "/x", Target: "https://a.com/?a=1", Code: 301, KeepPath: true}}},
		"redirect host taken":    {Redirects: []RedirectSpec{{Hosts: []string{"coffeeworkshop.example"}, Target: "https://a.com", Code: 301}}},
		"unknown error page":     {ErrorPages: map[string]string{"401": "x"}},
		"open block":             {NginxDirectives: "location /a {\n  return 200;\n"},
		"closing block":          {NginxDirectives: "}\nserver {"},
		"apache open block":      {ApacheDirectives: "<Directory /x>\n{"},
		"preferred elsewhere":    {PreferredHost: "coffeeworkshop.com"},
		"preferred subdomain":    {PreferredHost: "blog.coffeeworkshop.example"},
	} {
		t.Run(name, func(t *testing.T) {
			s.Domain, s.User, s.PHPVersion, s.Aliases = spec.Domain, spec.User, spec.PHPVersion, spec.Aliases
			_, err := m.Apply(context.Background(), s)
			var v *ValidationError
			if !errors.As(err, &v) {
				t.Fatalf("err = %v, want a validation error", err)
			}
		})
	}
	// 首选主机的配对必须是站点名称之一。
	s := spec
	s.Aliases, s.PreferredHost = nil, spec.Domain
	if _, err := m.Apply(context.Background(), s); !errors.As(err, new(*ValidationError)) {
		t.Errorf("preferred host without www: err = %v, want a validation error", err)
	}
	// 引号内和注释中的花括号不计入。
	s = spec
	s.NginxDirectives = "# a } comment\nadd_header X-Test \"a{b\";"
	if _, err := m.Apply(context.Background(), s); err != nil {
		t.Fatalf("directives with quoted braces: %v", err)
	}
}

func TestApplyWritesRedirects(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.Redirects = []RedirectSpec{
		{Path: "/old-menu", Target: "/menu", Code: 301},
		{Path: "/blog", Target: "https://blog.coffeeworkshop.example/", Code: 302, KeepPath: true},
		{Hosts: []string{"oldcoffee.com", "www.oldcoffee.com"}, Target: "https://coffeeworkshop.example/", Code: 301, KeepPath: true},
		{Hosts: []string{"campaign.com"}, Target: "https://coffeeworkshop.example/campaign", Code: 302},
	}
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	vhost := read(t, sim, res.NginxConfig)
	for _, want := range []string{
		"location = /old-menu {\n        return 301 \"/menu\";",
		"location ~ \"^/old-menu(/.*)$\" {\n        return 301 \"/menu\";",
		"location = /blog {\n        return 302 \"https://blog.coffeeworkshop.example/$is_args$args\";",
		"location ~ \"^/blog(/.*)$\" {\n        return 302 \"https://blog.coffeeworkshop.example$1$is_args$args\";",
		"server_name oldcoffee.com www.oldcoffee.com;",
		"return 301 \"https://coffeeworkshop.example$request_uri\";",
		"server_name campaign.com;",
		"return 302 \"https://coffeeworkshop.example/campaign\";",
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("vhost lacks %q:\n%s", want, vhost)
		}
	}
	// 路径重定向位于 PHP location 之前，因此 /blog/x.php
	// 也会被重定向。
	if strings.Index(vhost, "^/blog(/.*)$") > strings.Index(vhost, "location ~ \\.php$") {
		t.Errorf("redirect after the PHP location:\n%s", vhost)
	}
	// 只做重定向的主机仍然应答 Let's Encrypt。
	block := vhost[strings.Index(vhost, "server_name campaign.com;"):]
	if !strings.Contains(block, "/.well-known/acme-challenge/") {
		t.Errorf("redirect host lacks ACME:\n%s", block)
	}
}

func TestApplyWritesErrorPagesAndDirectives(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.ErrorPages = map[string]string{"404": "<h1>Not found</h1>", "50x": "<h1>Outage</h1>"}
	s.NginxDirectives = "location /status {\n    return 200 \"ok\";\n}"
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	vhost := read(t, sim, res.NginxConfig)
	for _, want := range []string{
		"error_page 404 /cpx-error-404.html;\n    location = /cpx-error-404.html {\n        root /var/lib/cpx/errors/coffeeworkshop.example;\n        internal;",
		"error_page 500 502 504 /cpx-error-50x.html;",
		"    location /status {\n        return 200 \"ok\";\n    }",
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("vhost lacks %q:\n%s", want, vhost)
		}
	}
	if strings.Contains(vhost, "error_page 403") {
		t.Error("403 page written without being asked for")
	}
	page := read(t, sim, "/var/lib/cpx/errors/coffeeworkshop.example/cpx-error-404.html")
	if !strings.HasSuffix(page, "<h1>Not found</h1>") || !strings.Contains(page, "Cpx") {
		t.Errorf("404 page:\n%s", page)
	}

	// 移除某个页面会同时删除其文件。
	delete(s.ErrorPages, "50x")
	if _, err := m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	if exists(sim, "/var/lib/cpx/errors/coffeeworkshop.example/cpx-error-50x.html") {
		t.Error("50x page left behind")
	}

	// Nginx 拒绝的指令不会产生任何改动；测试输出会返回给调用方。
	sim.Fail = func(c host.Command) error {
		if c.Name == "nginx" && strings.Contains(read(t, sim, res.NginxConfig), "unknown_directive") {
			return errors.New(`nginx: [emerg] unknown directive "unknown_directive" in /etc/nginx/sites-enabled/coffeeworkshop.example.conf:40`)
		}
		return nil
	}
	before := read(t, sim, res.NginxConfig)
	bad := s
	bad.NginxDirectives = "unknown_directive on;"
	_, err = m.Apply(context.Background(), bad)
	var ce *ConfigError
	if !errors.As(err, &ce) || ce.Server != "nginx" || !strings.Contains(ce.Output, `unknown directive "unknown_directive"`) {
		t.Fatalf("err = %v, want a config error", err)
	}
	if read(t, sim, res.NginxConfig) != before {
		t.Error("refused directives left in the vhost")
	}

	// 删除站点会移除其错误页。
	sim.Fail = nil
	if _, err := m.Delete(context.Background(), DeleteSpec{Domain: spec.Domain, User: spec.User}); err != nil {
		t.Fatal(err)
	}
	if exists(sim, "/var/lib/cpx/errors/coffeeworkshop.example") {
		t.Error("error pages left after delete")
	}
}

func TestApplyKeepsNamesWithoutCertificateOnHTTP(t *testing.T) {
	m, sim := newTest(t)
	ctx := context.Background()
	s := spec
	s.Aliases = []string{"www.coffeeworkshop.example", "coffeeworkshop.com"}
	s.Subdomains = []SubdomainSpec{
		{Name: "blog.coffeeworkshop.example", WebRoot: "subdomains/blog"},
		{Name: "new.coffeeworkshop.example", WebRoot: "subdomains/new"},
	}
	// 证书包含域名、www 和 blog；新别名和新子域名
	// 尚未指向这里。
	certs := cert.NewManager(sim, nil, &cert.Simulated{})
	if _, err := certs.Issue(ctx, cert.IssueSpec{Name: spec.Domain, Names: []string{spec.Domain, "www.coffeeworkshop.example", "blog.coffeeworkshop.example"}}); err != nil {
		t.Fatal(err)
	}
	s.TLS = &TLSSpec{Certificate: spec.Domain, Redirect: true}
	res, err := m.Apply(ctx, s)
	if err != nil {
		t.Fatal(err)
	}
	vhost := read(t, sim, res.NginxConfig)
	// 已覆盖的名称重定向到 HTTPS；其余仍走 HTTP。
	redirect := "server_name coffeeworkshop.example www.coffeeworkshop.example;\n\n    access_log"
	if !strings.Contains(vhost, redirect) {
		t.Errorf("redirect block for the covered names missing:\n%s", vhost)
	}
	plain := vhost[strings.Index(vhost, "server_name coffeeworkshop.com;"):]
	if strings.Contains(plain[:strings.Index(plain, "\n}")], "443") || strings.Contains(plain[:strings.Index(plain, "\n}")], "return 301 https") {
		t.Errorf("uncovered alias must stay on HTTP:\n%s", vhost)
	}
	blog := vhost[strings.Index(vhost, "# Subdomain blog."):]
	if !strings.Contains(blog, "listen 443 ssl http2;") || !strings.Contains(blog, "return 301 https://$host$request_uri;") {
		t.Errorf("covered subdomain should serve HTTPS:\n%s", blog)
	}
	sub := vhost[strings.Index(vhost, "# Subdomain new."):]
	if strings.Contains(sub, "443") || strings.Contains(sub, "return 301") {
		t.Errorf("uncovered subdomain must stay on HTTP:\n%s", sub)
	}
	if strings.Count(vhost, "server_name coffeeworkshop.example ") != 2 {
		t.Errorf("covered names must be in the redirect and the HTTPS block only:\n%s", vhost)
	}
}

func TestApplyRedirectsToThePreferredHost(t *testing.T) {
	m, sim := newTest(t)
	ctx := context.Background()
	const www = "www.coffeeworkshop.example"
	certs := cert.NewManager(sim, nil, &cert.Simulated{})
	issue := func(names ...string) {
		t.Helper()
		if _, err := certs.Issue(ctx, cert.IssueSpec{Name: spec.Domain, Names: names}); err != nil {
			t.Fatal(err)
		}
	}
	apply := func(s Spec) string {
		t.Helper()
		res, err := m.Apply(ctx, s)
		if err != nil {
			t.Fatal(err)
		}
		return read(t, sim, res.NginxConfig)
	}
	// block 是单独提供 name 的 server 块。
	block := func(vhost, name string) string {
		t.Helper()
		i := strings.LastIndex(vhost, "server_name "+name+";")
		if i < 0 {
			t.Fatalf("no server block for %s alone:\n%s", name, vhost)
		}
		start := strings.LastIndex(vhost[:i], "server {")
		return vhost[start : i+strings.Index(vhost[i:], "\n}")]
	}

	// 没有证书时，另一个名称被发送到 http://。
	s := spec
	s.PreferredHost = spec.Domain
	vhost := apply(s)
	if strings.Contains(vhost, "server_name coffeeworkshop.example www.") {
		t.Errorf("www still served by the site:\n%s", vhost)
	}
	if b := block(vhost, www); !strings.Contains(b, `return 301 "http://coffeeworkshop.example$request_uri";`) || strings.Contains(b, "443") {
		t.Errorf("www redirect without a certificate:\n%s", b)
	}

	// 证书同时覆盖两者：两者都走 HTTPS，只需一跳到达首选名称。
	issue(spec.Domain, www)
	s.TLS = &TLSSpec{Certificate: spec.Domain, Redirect: true}
	vhost = apply(s)
	b := block(vhost, www)
	for _, want := range []string{"listen 80;", "listen 443 ssl http2;", `return 301 "https://coffeeworkshop.example$request_uri";`, "/.well-known/acme-challenge/"} {
		if !strings.Contains(b, want) {
			t.Errorf("www redirect lacks %q:\n%s", want, b)
		}
	}
	if strings.Count(vhost, "server_name coffeeworkshop.example;") != 2 {
		t.Errorf("the domain should have its HTTP redirect and HTTPS blocks:\n%s", vhost)
	}

	// 反过来也一样。
	s.PreferredHost = www
	vhost = apply(s)
	if b := block(vhost, spec.Domain); !strings.Contains(b, `return 301 "https://www.coffeeworkshop.example$request_uri";`) || !strings.Contains(b, "listen 443 ssl http2;") {
		t.Errorf("domain redirect:\n%s", b)
	}
	if !strings.Contains(vhost, "server_name "+www+";\n\n    root ") {
		t.Errorf("www should serve the site:\n%s", vhost)
	}

	if !strings.Contains(vhost, "}\n\n# Preferred address: coffeeworkshop.example goes to www.coffeeworkshop.example\nserver {") {
		t.Errorf("redirect block not explained:\n%s", vhost)
	}

	// 证书不含首选名称：两个名称都按原样提供。
	issue(spec.Domain)
	vhost = apply(s)
	if strings.Contains(vhost, `return 301 "https://www.`) || strings.Contains(vhost, `return 301 "http://www.`) {
		t.Errorf("redirected to a name the certificate does not cover:\n%s", vhost)
	}
	if !strings.Contains(vhost, "server_name "+www+";\n\n    root ") || !strings.Contains(vhost, "server_name coffeeworkshop.example;\n\n    root ") {
		t.Errorf("both names should be served:\n%s", vhost)
	}
}

func TestLogsReadsFromAnOffset(t *testing.T) {
	m, sim := newTest(t)
	if _, err := m.Apply(context.Background(), spec); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(sim.Path(AccessLog(spec.Domain)), []byte("0123456789"), 0o644); err != nil {
		t.Fatal(err)
	}
	off := int64(3)
	got, err := m.Logs(LogsSpec{Domain: spec.Domain, User: spec.User, Kind: "access", Bytes: 4, Offset: &off})
	if err != nil || got.Content != "3456" || got.Size != 10 || got.Next != 7 {
		t.Fatalf("got %+v, %v", got, err)
	}
	off = 20
	if got, err = m.Logs(LogsSpec{Domain: spec.Domain, User: spec.User, Kind: "access", Bytes: 4, Offset: &off}); err != nil || got.Content != "" {
		t.Fatalf("past the end: %+v, %v", got, err)
	}
	if _, err := m.Logs(LogsSpec{Domain: spec.Domain, User: spec.User, Kind: "apache"}); err != nil {
		t.Fatalf("apache log: %v", err)
	}
}
