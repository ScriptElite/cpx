package site

import (
	"context"
	"errors"
	"os"
	"strings"
	"testing"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// installApache 让模拟器看起来像是 Apache 已由 Cpx 设置完成。
func installApache(t *testing.T, sim *host.Simulator) {
	t.Helper()
	for file, data := range map[string]string{
		"/usr/sbin/apache2":                  "",
		ApachePorts:                          "# " + txn.Marker + "\nListen 127.0.0.1:7080\n",
		"/etc/apache2/sites-available/.keep": "",
		"/etc/apache2/sites-enabled/.keep":   "",
	} {
		if err := os.MkdirAll(sim.Path(file[:strings.LastIndex(file, "/")]), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(sim.Path(file), []byte(data), 0o644); err != nil {
			t.Fatal(err)
		}
	}
}

func TestApplyBehindApache(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.WebServer = WebApache

	var v *ValidationError
	if _, err := m.Apply(context.Background(), s); !errors.As(err, &v) || !strings.Contains(err.Error(), "Apache is not installed") {
		t.Fatalf("apache without Apache: %v", err)
	}

	installApache(t, sim)
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	if res.ApacheConfig != "/etc/apache2/sites-available/coffeeworkshop.example.conf" {
		t.Fatalf("apache config = %q", res.ApacheConfig)
	}
	vhost := read(t, sim, res.ApacheConfig)
	for _, want := range []string{
		"<VirtualHost 127.0.0.1:7080>",
		"ServerName coffeeworkshop.example",
		"ServerAlias www.coffeeworkshop.example",
		"DocumentRoot /home/coffeeworkshop/web/coffeeworkshop.example/public_html",
		"AllowOverride All",
		`SetHandler "proxy:unix:/run/php/cpx-coffeeworkshop.example.sock|fcgi://cpx-coffeeworkshop.example/"`,
		"RemoteIPHeader X-Real-IP",
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("apache vhost lacks %q:\n%s", want, vhost)
		}
	}
	if target, err := os.Readlink(sim.Path("/etc/apache2/sites-enabled/coffeeworkshop.example.conf")); err != nil || target != res.ApacheConfig {
		t.Errorf("apache site not enabled: %q %v", target, err)
	}
	nginx := read(t, sim, res.NginxConfig)
	for _, want := range []string{"proxy_pass http://127.0.0.1:7080;", "try_files $uri @apache;", "proxy_set_header X-Forwarded-Proto $scheme;"} {
		if !strings.Contains(nginx, want) {
			t.Errorf("nginx vhost lacks %q:\n%s", want, nginx)
		}
	}
	if strings.Contains(nginx, "fastcgi_pass") {
		t.Errorf("nginx still passes PHP itself:\n%s", nginx)
	}
	if !sim.Ran("apache2ctl configtest") || !sim.Ran("systemctl reload apache2") {
		t.Errorf("apache was not checked and reloaded: %v", sim.Commands())
	}

	// 回到仅使用 Nginx：Apache vhost 被移除。
	res, err = m.Apply(context.Background(), spec)
	if err != nil {
		t.Fatal(err)
	}
	if exists(sim, "/etc/apache2/sites-available/coffeeworkshop.example.conf") || exists(sim, "/etc/apache2/sites-enabled/coffeeworkshop.example.conf") {
		t.Error("apache vhost left behind")
	}
	if !strings.Contains(read(t, sim, res.NginxConfig), "fastcgi_pass unix:/run/php/cpx-coffeeworkshop.example.sock;") {
		t.Error("nginx does not pass PHP to PHP-FPM again")
	}
}

func TestApacheRejectionRollsBack(t *testing.T) {
	m, sim := newTest(t)
	installApache(t, sim)
	if _, err := m.Apply(context.Background(), spec); err != nil {
		t.Fatal(err)
	}
	before := read(t, sim, "/etc/nginx/sites-available/coffeeworkshop.example.conf")
	sim.Fail = func(c host.Command) error {
		if c.String() == "apache2ctl configtest" {
			return errors.New("AH00526: Syntax error")
		}
		return nil
	}
	s := spec
	s.WebServer = WebApache
	if _, err := m.Apply(context.Background(), s); err == nil || !strings.Contains(err.Error(), "apache rejected") {
		t.Fatalf("err = %v", err)
	}
	if exists(sim, "/etc/apache2/sites-available/coffeeworkshop.example.conf") {
		t.Error("apache vhost kept after a failed check")
	}
	if read(t, sim, "/etc/nginx/sites-available/coffeeworkshop.example.conf") != before {
		t.Error("nginx vhost not rolled back")
	}
}

func TestDeleteRemovesApacheSite(t *testing.T) {
	m, sim := newTest(t)
	installApache(t, sim)
	s := spec
	s.WebServer = WebApache
	if _, err := m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Delete(context.Background(), DeleteSpec{Domain: spec.Domain, User: spec.User}); err != nil {
		t.Fatal(err)
	}
	if exists(sim, "/etc/apache2/sites-available/coffeeworkshop.example.conf") || exists(sim, "/etc/apache2/sites-enabled/coffeeworkshop.example.conf") {
		t.Error("apache vhost left behind")
	}
}

func TestWebServerValidated(t *testing.T) {
	m, _ := newTest(t)
	s := spec
	s.WebServer = "lighttpd"
	var v *ValidationError
	if _, err := m.Apply(context.Background(), s); !errors.As(err, &v) {
		t.Fatalf("err = %v", err)
	}
}
