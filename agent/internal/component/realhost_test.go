//go:build realhost

// 此测试会安装并移除真实软件包：Nginx 后端的 Apache，并带一个
// 通过它提供服务的站点、带站点自有实例的 Redis，以及
// 注入故障以检查回滚的 Memcached。它需要 root、systemd
// 和 apt，因此只在 -tags realhost 下编译：
//
//	sudo go test -tags realhost -run TestRealHost ./internal/component
//
// CI 会在安装了 Nginx 和 PHP-FPM 的一次性 runner 上运行它。
package component

import (
	"context"
	"errors"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

func TestRealHost(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	h := host.System{}
	sites := site.NewManager(h, "www-data")
	m := NewManager(h, sites, database.NewManager(h), laravel.NewManager(h))
	ctx := context.Background()
	versions, err := sites.PHPVersions()
	if err != nil || len(versions) == 0 {
		t.Fatalf("no PHP-FPM installed: %v", err)
	}
	php := versions[len(versions)-1]

	spec := site.Spec{Domain: "cpx-comp.example", User: "cpxc", PHPVersion: php}
	t.Cleanup(func() {
		_, _ = m.RemoveRedis(ctx, spec.Domain)
		_, _ = sites.Delete(ctx, site.DeleteSpec{Domain: spec.Domain, User: spec.User, RemoveFiles: true, RemoveUser: true})
	})

	// Apache：安装在 Nginx 之后，仅监听 127.0.0.1。
	if s := status(t, m, "apache"); s.Installed {
		t.Fatal("apache2 is already installed; the job removes it first")
	}
	if _, err := m.Install(ctx, OpSpec{ID: "apache", Run: "rh-apache"}); err != nil {
		t.Fatalf("install apache: %v\n%s", err, runLog("rh-apache"))
	}
	if s := status(t, m, "apache"); !s.Installed || !s.Running || s.Version == "" {
		t.Fatalf("apache after install: %+v", s)
	}
	if !strings.Contains(runLog("rh-apache"), "✓ Installed") {
		t.Fatalf("run log does not end with success:\n%s", runLog("rh-apache"))
	}

	// Apache 后端的站点：.htaccess 重写生效，且 PHP 在
	// 站点自己的池中以其用户身份运行。
	spec.WebServer = site.WebApache
	res, err := sites.Apply(ctx, spec)
	if err != nil {
		t.Fatal(err)
	}
	writeAs(t, h, "cpxc", res.DocumentRoot+"/.htaccess", "RewriteEngine On\nRewriteRule ^pretty$ info.php [L]\n")
	writeAs(t, h, "cpxc", res.DocumentRoot+"/info.php", `<?php echo $_SERVER['SERVER_SOFTWARE'], '|', get_current_user(), '|', $_SERVER['REMOTE_ADDR'];`)
	writeAs(t, h, "cpxc", res.DocumentRoot+"/style.css", "body{}\n")
	body := get(t, spec.Domain, "/pretty", "Apache")
	if !strings.Contains(body, "|cpxc|127.0.0.1") {
		t.Fatalf("PHP through Apache: %q", body)
	}
	// 静态文件由 Nginx 提供。
	get(t, spec.Domain, "/style.css", "body{}")

	// 子域名也通过 Apache 处理，使用同一个池；站点
	// 自身的 Apache 指令会被测试并使用。
	withSub := spec
	withSub.Subdomains = []site.SubdomainSpec{{Name: "blog." + spec.Domain, WebRoot: "subdomains/blog"}}
	withSub.ApacheDirectives = "SetEnv CPX_DOMAIN yes"
	if _, err := sites.Apply(ctx, withSub); err != nil {
		t.Fatal(err)
	}
	writeAs(t, h, "cpxc", filepath.Dir(res.DocumentRoot)+"/subdomains/blog/who.php", `<?php echo $_SERVER['SERVER_SOFTWARE'], '|', get_current_user();`)
	writeAs(t, h, "cpxc", res.DocumentRoot+"/env.php", `<?php echo 'domain=', $_SERVER['CPX_DOMAIN'] ?? '';`)
	get(t, "blog."+spec.Domain, "/who.php", "Apache")
	get(t, spec.Domain, "/env.php", "domain=yes")
	bad := withSub
	bad.ApacheDirectives = "CpxBilinmeyen on"
	var ce *site.ConfigError
	if _, err := sites.Apply(ctx, bad); !errors.As(err, &ce) || ce.Server != "apache" {
		t.Fatalf("apply with a directive Apache refuses: %v", err)
	}
	get(t, spec.Domain, "/env.php", "domain=yes")

	// 站点仍在用 Apache 时无法移除 Apache。
	var inUse *InUseError
	if _, err := m.Remove(ctx, OpSpec{ID: "apache", Run: "rh-apache-used"}); !errors.As(err, &inUse) || inUse.UsedBy[0] != spec.Domain {
		t.Fatalf("remove apache in use: %v", err)
	}

	// 切回 Nginx + PHP-FPM；然后带备份移除 Apache。
	spec.WebServer = site.WebNginx
	if _, err := sites.Apply(ctx, spec); err != nil {
		t.Fatal(err)
	}
	get(t, spec.Domain, "/info.php", "|cpxc|")
	if _, err := m.Remove(ctx, OpSpec{ID: "apache", Run: "rh-apache-rm"}); err != nil {
		t.Fatalf("remove apache: %v\n%s", err, runLog("rh-apache-rm"))
	}
	if m.packageInstalled(ctx, "apache2") {
		t.Fatal("apache2 still installed")
	}
	if backups, _ := filepath.Glob(BackupDir + "/apache-*.tar.gz"); len(backups) == 0 {
		t.Fatal("no backup of the Apache configuration")
	}
	get(t, spec.Domain, "/info.php", "|cpxc|")

	// 安装失败会让服务器恢复到原状。
	m.Fail = func(id, step string) error {
		if id == "memcached" && step == "configure" {
			return errors.New("injected failure")
		}
		return nil
	}
	if _, err := m.Install(ctx, OpSpec{ID: "memcached", Run: "rh-memcached"}); err == nil {
		t.Fatal("memcached install did not fail")
	}
	m.Fail = nil
	if m.packageInstalled(ctx, "memcached") {
		t.Fatalf("memcached was not rolled back:\n%s", runLog("rh-memcached"))
	}
	if log := runLog("rh-memcached"); !strings.Contains(log, "↺ ") || !strings.Contains(log, "✗ ") {
		t.Fatalf("run log does not show the rollback:\n%s", log)
	}

	// Redis：站点自有的实例，带密码，以其用户身份运行。
	if _, err := m.Install(ctx, OpSpec{ID: "redis", Run: "rh-redis"}); err != nil {
		t.Fatalf("install redis: %v\n%s", err, runLog("rh-redis"))
	}
	password := "Rh" + strings.Repeat("x7", 12)
	if _, err := m.ApplyRedis(ctx, RedisSpec{Domain: spec.Domain, User: "cpxc", Port: 26379, Password: password}); err != nil {
		t.Fatal(err)
	}
	out, err := h.Run(ctx, host.Command{Name: "redis-cli", Args: []string{"-p", "26379", "--no-auth-warning", "set", "k", "v"}, Env: []string{"REDISCLI_AUTH=" + password}})
	if err != nil || strings.TrimSpace(out) != "OK" {
		t.Fatalf("redis set: %q %v", out, err)
	}
	if out, _ := h.Run(ctx, host.Command{Name: "redis-cli", Args: []string{"-p", "26379", "ping"}}); strings.Contains(out, "PONG") {
		t.Fatal("redis answered without a password")
	}
	if out, _ := h.Run(ctx, host.Command{Name: "ps", Args: []string{"-o", "user=", "-C", "redis-server"}}); !strings.Contains(out, "cpxc") {
		t.Fatalf("redis does not run as the site user: %q", out)
	}
	var redisUsed *InUseError
	if _, err := m.Remove(ctx, OpSpec{ID: "redis", Run: "rh-redis-used"}); !errors.As(err, &redisUsed) {
		t.Fatalf("remove redis in use: %v", err)
	}
	if removed, err := m.RemoveRedis(ctx, spec.Domain); err != nil || !removed {
		t.Fatalf("remove instance: %v %v", removed, err)
	}
	if _, err := m.Remove(ctx, OpSpec{ID: "redis", Run: "rh-redis-rm"}); err != nil {
		t.Fatalf("remove redis: %v\n%s", err, runLog("rh-redis-rm"))
	}
}

func runLog(run string) string {
	b, _ := os.ReadFile(runDir + "/" + run + ".log")
	return string(b)
}

func writeAs(t *testing.T, h host.Host, user, path, content string) {
	t.Helper()
	if _, err := h.Run(context.Background(), host.AsUser(user, host.Command{Name: "tee", Args: []string{path}, Stdin: []byte(content)})); err != nil {
		t.Fatal(err)
	}
}

// get 从本地 Nginx 获取 path，直到应答中包含 want。
func get(t *testing.T, hostname, path, want string) string {
	t.Helper()
	var body string
	var code int
	for i := 0; i < 100; i++ {
		req, _ := http.NewRequest("GET", "http://127.0.0.1"+path, nil)
		req.Host = hostname
		if resp, err := http.DefaultClient.Do(req); err == nil {
			b, _ := io.ReadAll(resp.Body)
			resp.Body.Close()
			body, code = string(b), resp.StatusCode
			if code == 200 && strings.Contains(body, want) {
				return body
			}
		}
		time.Sleep(100 * time.Millisecond)
	}
	t.Fatalf("GET %s%s: %d %q, want %q", hostname, path, code, body, want)
	return ""
}
