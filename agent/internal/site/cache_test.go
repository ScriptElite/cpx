package site

import (
	"context"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func TestPageCache(t *testing.T) {
	m, sim := newTest(t)
	s := spec
	s.Cache = &CacheSpec{Page: true, PageMinutes: 10, Exclude: []string{"/shop/cart"}, Browser: true, BrowserDays: 30, Gzip: true}
	s.NoIndex = true
	res, err := m.Apply(context.Background(), s)
	if err != nil {
		t.Fatal(err)
	}
	vhost := read(t, sim, res.NginxConfig)
	for _, want := range []string{
		"fastcgi_cache_path /var/cache/cpx/nginx/coffeeworkshop.example levels=1:2 keys_zone=cpx_coffeeworkshop_dexample:10m max_size=256m inactive=1d use_temp_path=off;",
		"map $http_cookie $cpx_cache_cookie_coffeeworkshop_dexample {",
		`"~^/wp-admin/" 1;`,
		`"~^/shop/cart" 1;`,
		`"~^/wp-login\.php" 1;`,
		"fastcgi_cache cpx_coffeeworkshop_dexample;",
		"fastcgi_cache_valid 200 301 302 10m;",
		"fastcgi_no_cache $cpx_cache_skip_coffeeworkshop_dexample;",
		"add_header X-Cpx-Cache $upstream_cache_status;",
		`"~^image/" 30d;`,
		"expires $cpx_expires_coffeeworkshop_dexample;",
		"gzip_types text/plain text/css",
		`add_header X-Robots-Tag "noindex, nofollow" always;`,
	} {
		if !strings.Contains(vhost, want) {
			t.Errorf("vhost lacks %q:\n%s", want, vhost)
		}
	}
	fi, err := os.Stat(sim.Path(CacheDir(s.Domain)))
	if err != nil || fi.Mode().Perm() != 0o700 {
		t.Fatalf("cache dir: %v %v", fi, err)
	}
	nginxCheck(t, sim, vhost)

	// 在 Apache 之后，改为缓存经代理的请求。
	installApache(t, sim)
	s.WebServer = WebApache
	if res, err = m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	vhost = read(t, sim, res.NginxConfig)
	if !strings.Contains(vhost, "proxy_cache_path /var/cache/cpx/nginx/") || strings.Count(vhost, "proxy_cache cpx_coffeeworkshop_dexample;") != 2 || strings.Contains(vhost, "fastcgi_cache") {
		t.Errorf("apache vhost:\n%s", vhost)
	}
	nginxCheck(t, sim, vhost)

	// 缓存的页面可被统计和清除。
	if err := os.MkdirAll(sim.Path(CacheDir(s.Domain)+"/a/bc"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(sim.Path(CacheDir(s.Domain)+"/a/bc/0123"), []byte("cached page"), 0o600); err != nil {
		t.Fatal(err)
	}
	if u, err := m.CacheStatus(s.Domain); err != nil || u.Files != 1 || u.Bytes != 11 {
		t.Fatalf("status = %+v, %v", u, err)
	}
	if u, err := m.PurgeCache(s.Domain); err != nil || u.Files != 1 {
		t.Fatalf("purge = %+v, %v", u, err)
	}
	if u, _ := m.CacheStatus(s.Domain); u.Files != 0 || !exists(sim, CacheDir(s.Domain)) {
		t.Fatalf("after purge = %+v", u)
	}

	// 再次关闭：不再缓存任何内容，已保留的页面被移除。
	s.WebServer, s.Cache, s.NoIndex = "", &CacheSpec{Gzip: true}, false
	if res, err = m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	vhost = read(t, sim, res.NginxConfig)
	if strings.Contains(vhost, "cache") || strings.Contains(vhost, "X-Robots-Tag") || !strings.Contains(vhost, "gzip on;") {
		t.Errorf("vhost:\n%s", vhost)
	}
	if exists(sim, CacheDir(s.Domain)) {
		t.Error("the cache directory is still there")
	}

	// Octane 站点不保留页面；被暂停的站点同样如此。
	s.Cache = &CacheSpec{Page: true, PageMinutes: 5}
	s.WebRoot, s.Proxy = "laravel/current/public", &ProxySpec{Port: 20001}
	if res, err = m.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	if vhost = read(t, sim, res.NginxConfig); strings.Contains(vhost, "cache") {
		t.Errorf("octane vhost:\n%s", vhost)
	}

	for _, bad := range []*CacheSpec{
		{Page: true, PageMinutes: 0},
		{Browser: true, BrowserDays: 400},
		{Exclude: []string{"cart"}},
		{Exclude: []string{"/a b"}},
		{Exclude: []string{`/a"b`}},
		{Exclude: []string{"/../x"}},
	} {
		b := spec
		b.Cache = bad
		var v *ValidationError
		if _, err := m.Apply(context.Background(), b); !errors.As(err, &v) {
			t.Errorf("%+v: %v", bad, err)
		}
	}
}

// nginxCheck 在安装了 Nginx 时对 vhost 运行 nginx -t，
// 其中把服务器的路径移到临时目录，并把 80 端口改为高位端口
//（nginx -t 需要绑定端口，低于 1024 的端口需要 root）。
func nginxCheck(t *testing.T, sim interface{ Path(string) string }, vhost string) {
	t.Helper()
	bin, err := exec.LookPath("nginx")
	if err != nil {
		return
	}
	dir := t.TempDir()
	vhost = strings.NewReplacer(
		"/var/cache/cpx/", dir+"/cache/",
		"/var/log/cpx/", dir+"/log/",
		"/etc/cpx/", dir+"/etc/",
		"/var/lib/cpx/", dir+"/lib/",
		"/home/", dir+"/home/",
		"include fastcgi_params;", "include /etc/nginx/fastcgi_params;",
		"listen 80;", "listen 127.0.0.1:18080;",
		"listen [::]:80;", "",
	).Replace(vhost)
	for _, d := range []string{"cache/nginx", "log/sites/coffeeworkshop.example", "etc"} {
		if err := os.MkdirAll(filepath.Join(dir, d), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	conf := "pid " + dir + "/nginx.pid;\nerror_log " + dir + "/error.log;\nevents {}\nhttp {\n    access_log off;\n" +
		"    map $http_upgrade $cpx_connection_upgrade { default upgrade; '' close; }\n" + vhost + "\n}\n"
	file := filepath.Join(dir, "nginx.conf")
	if err := os.WriteFile(file, []byte(conf), 0o644); err != nil {
		t.Fatal(err)
	}
	if out, err := exec.Command(bin, "-t", "-c", file, "-p", dir+"/").CombinedOutput(); err != nil {
		t.Errorf("nginx -t: %v\n%s\n%s", err, out, vhost)
	}
}
