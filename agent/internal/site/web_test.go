package site

import (
	"context"
	"errors"
	"os"
	"strings"
	"testing"
)

func TestProxyAndWebSockets(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.WebRoot = "laravel/current/public"
	s.Proxy = &ProxySpec{Port: 20001}
	s.WebSockets = []WebSocketSpec{{Path: "/app/", Port: 20002}, {Path: "/apps/", Port: 20002}}
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	vhost := read(t, sim, res.NginxConfig)
	for _, want := range []string{
		"try_files $uri @app;",
		"proxy_pass http://127.0.0.1:20001;",
		"location ^~ /app/ {\n        proxy_pass http://127.0.0.1:20002;",
		"location ^~ /apps/ {",
		"proxy_set_header Connection $cpx_connection_upgrade;",
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("vhost lacks %q:\n%s", want, vhost)
		}
	}
	if strings.Contains(vhost, "fastcgi_pass") {
		t.Errorf("an Octane site must not pass PHP to PHP-FPM:\n%s", vhost)
	}
	if conf := read(t, sim, websocketConf); !strings.Contains(conf, "map $http_upgrade $cpx_connection_upgrade") {
		t.Errorf("websocket map:\n%s", conf)
	}

	// 没有 Octane 时，PHP-FPM 再次提供站点；Reverb 保留。
	s.Proxy = nil
	res, err = m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	vhost = read(t, sim, res.NginxConfig)
	if !strings.Contains(vhost, "fastcgi_pass unix:/run/php/cpx-coffeeworkshop.example.sock;") || strings.Contains(vhost, "@app") || !strings.Contains(vhost, "/app/") {
		t.Errorf("vhost:\n%s", vhost)
	}

	for _, bad := range []Spec{
		{Proxy: &ProxySpec{Port: 80}},
		{WebSockets: []WebSocketSpec{{Path: "/", Port: 20002}}},
		{WebSockets: []WebSocketSpec{{Path: "/app", Port: 20002}}},
		{WebSockets: []WebSocketSpec{{Path: "/a b/", Port: 20002}}},
		{WebSockets: []WebSocketSpec{{Path: "/app/", Port: 20002}, {Path: "/app/", Port: 20003}}},
	} {
		b := spec
		b.Proxy, b.WebSockets = bad.Proxy, bad.WebSockets
		var v *ValidationError
		if _, err := m.Apply(context.Background(), b); !errors.As(err, &v) {
			t.Errorf("%+v: %v", bad, err)
		}
	}
}

func TestMaintenance(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.Maintenance = &MaintenanceSpec{Allow: []string{"78.186.41.12", "10.0.0.7/24", "2001:db8::1"}, Secret: "weihu-a7f3k9x2", Retry: 60}
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	vhost := read(t, sim, res.NginxConfig)
	for _, want := range []string{
		"geo $cpx_maint_ip_coffeeworkshop_dexample {\n    default 1;\n    78.186.41.12/32 0;\n    10.0.0.0/24 0;\n    2001:db8::1/128 0;\n}",
		`"weihu-a7f3k9x2" 0;`,
		`"/weihu-a7f3k9x2" 0;`,
		`"~^/\.well-known/acme-challenge/" 0;`,
		"error_page 503 @cpx_maintenance;",
		"try_files /coffeeworkshop.example.html =503;",
		"add_header Retry-After 60 always;",
		"location = /weihu-a7f3k9x2 {",
		"if ($cpx_maint_coffeeworkshop_dexample) {\n        return 503;",
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("vhost lacks %q:\n%s", want, vhost)
		}
	}
	if strings.Contains(vhost, "; Secure") {
		t.Error("the bypass cookie of an HTTP-only site cannot be Secure")
	}
	page := read(t, sim, maintenancePage(s.Domain))
	if !strings.Contains(page, `<html lang="zh-CN">`) || !strings.Contains(page, "网站正在维护") || !strings.Contains(page, "<strong>coffeeworkshop.example</strong>") {
		t.Errorf("default page:\n%s", page)
	}

	s.Maintenance = &MaintenanceSpec{HTML: "<h1>即将上线</h1>"}
	if _, err := m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	if page := read(t, sim, maintenancePage(s.Domain)); !strings.HasSuffix(page, "<h1>即将上线</h1>") {
		t.Errorf("custom page:\n%s", page)
	}
	if vhost := read(t, sim, res.NginxConfig); strings.Contains(vhost, "location = /") || !strings.Contains(vhost, "geo $cpx_maint_ip_coffeeworkshop_dexample {\n    default 1;\n}") {
		t.Errorf("vhost without secret or addresses:\n%s", vhost)
	}

	s.Maintenance = nil
	if _, err := m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	if exists(sim, maintenancePage(s.Domain)) || strings.Contains(read(t, sim, res.NginxConfig), "cpx_maint") {
		t.Error("maintenance must be gone")
	}

	for _, bad := range []MaintenanceSpec{{Allow: []string{"bogus"}}, {Secret: "short"}, {Secret: "has space here"}, {Retry: -1}} {
		b := spec
		b.Maintenance = &bad
		var v *ValidationError
		if _, err := m.Apply(context.Background(), b); !errors.As(err, &v) {
			t.Errorf("%+v: %v", bad, err)
		}
	}
	if maintenanceVar("a-b.com") == maintenanceVar("a.b.com") {
		t.Error("variable names must differ")
	}
}

func TestSuspended(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.WebRoot = "laravel/current/public"
	s.Proxy = &ProxySpec{Port: 20001}
	s.Maintenance = &MaintenanceSpec{Secret: "weihu-a7f3k9x2"}
	s.Suspended = true
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	vhost := read(t, sim, res.NginxConfig)
	for _, want := range []string{
		"error_page 503 @cpx_suspended;",
		"root /var/lib/cpx/suspended;",
		"try_files /coffeeworkshop.example.html =503;",
		"location / {\n        return 503;\n    }",
		"location ^~ /.well-known/acme-challenge/ {",
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("vhost lacks %q:\n%s", want, vhost)
		}
	}
	for _, gone := range []string{"fastcgi_pass", "proxy_pass", "cpx_maint", "weihu-a7f3k9x2"} {
		if strings.Contains(vhost, gone) {
			t.Errorf("a suspended site must not have %q:\n%s", gone, vhost)
		}
	}
	page := read(t, sim, "/var/lib/cpx/suspended/coffeeworkshop.example.html")
	if !strings.Contains(page, `<html lang="zh-CN">`) || !strings.Contains(page, "网站暂时无法访问") || !strings.Contains(page, "coffeeworkshop.example") {
		t.Errorf("page:\n%s", page)
	}
	// 池会保留，因此解除暂停无需改动 PHP-FPM。
	if read(t, sim, res.FPMConfig) == "" {
		t.Error("pool removed")
	}

	// 解除暂停后站点恢复服务，并移除暂停页。
	s.Suspended = false
	if res, err = m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	vhost = read(t, sim, res.NginxConfig)
	if strings.Contains(vhost, "cpx_suspended") || !strings.Contains(vhost, "proxy_pass http://127.0.0.1:20001;") {
		t.Errorf("vhost:\n%s", vhost)
	}
	if _, err := os.Stat(sim.Path("/var/lib/cpx/suspended/coffeeworkshop.example.html")); err == nil {
		t.Error("suspension page left behind")
	}
}
