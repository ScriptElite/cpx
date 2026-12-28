//go:build realhost

// 本测试使用 WP-CLI 在真实的 Nginx、PHP-FPM 和 MySQL 或 MariaDB 之后
// 安装一个真实的 WordPress，然后通过一次性链接登录、对其加固、
// 切换维护模式并回滚一个还原点。它需要 root 权限、一个正在运行且可
// 通过 socket 以 root 访问的数据库服务器，并会改动机器：
//
//	sudo go test -tags realhost -run TestRealHostWordPress -timeout 10m ./internal/laravel
//
// 在无法访问 wordpress.org 的地方，CPX_TEST_WP_TARBALL 指定一个
// WordPress 压缩包（其顶层为 wordpress/），CPX_TEST_WP_VERSION 指定其版本；
// 它会被放入 WP-CLI 的缓存，供 "core download" 使用。
package laravel

import (
	"context"
	"io"
	"net/http"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

const wpRealDomain = "cpx-wp.example"

func TestRealHostWordPress(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	h := serviceHost{}
	sites := site.NewManager(h, "www-data")
	versions, err := sites.PHPVersions()
	if err != nil || len(versions) == 0 {
		t.Fatalf("no PHP-FPM installed: %v", err)
	}
	php := versions[len(versions)-1]
	if !hasSystemd() {
		startIfStopped(t, "/run/nginx.pid", "nginx")
		startIfStopped(t, "/run/php/php"+php+"-fpm.pid", "php-fpm"+php)
	}
	ctx := context.Background()
	user := "cpxwp"
	tg := Target{Domain: wpRealDomain, User: user, PHPVersion: php}
	if _, err := sites.Apply(ctx, site.Spec{Domain: wpRealDomain, User: user, PHPVersion: php}); err != nil {
		t.Fatal(err)
	}
	m := NewManager(h)
	// 在 agent 中由 security.Manager.WriteSnippet 完成；本包导入的是这个，
	// 因此测试自行写入片段。
	m.Snippet = func(ctx context.Context, domain, name string, data []byte) error {
		p := site.ExtraDir(domain) + "/" + name
		if data == nil {
			_ = os.Remove(p)
		} else {
			if err := os.MkdirAll(site.ExtraDir(domain), 0o755); err != nil {
				return err
			}
			if err := os.WriteFile(p, data, 0o644); err != nil {
				return err
			}
		}
		if _, err := h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t"}}); err != nil {
			return err
		}
		_, err := h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}})
		return err
	}
	db := "cpxwp_test"
	mysql(t, "CREATE DATABASE IF NOT EXISTS "+db+"; CREATE USER IF NOT EXISTS 'cpxwp'@'localhost' IDENTIFIED BY 'wp-test-Password1'; GRANT ALL ON "+db+".* TO 'cpxwp'@'localhost';")
	t.Cleanup(func() {
		_, _ = sites.Delete(context.Background(), site.DeleteSpec{Domain: wpRealDomain, User: user, RemoveFiles: true, RemoveUser: true})
		_ = os.RemoveAll(wpStateDir + "/" + wpRealDomain)
		mysql(t, "DROP DATABASE IF EXISTS "+db+"; DROP USER IF EXISTS 'cpxwp'@'localhost';")
	})

	spec := WPInstallSpec{
		App: App{Target: tg, Path: "public_html"}, Run: "install", URL: "http://" + wpRealDomain, Title: "Cpx WordPress",
		AdminUser: "aylin", AdminEmail: "aylin@example.com", AdminPassword: "Admin-password-42", Locale: "en_US", Harden: true,
		DB: WPDatabase{Name: db, User: "cpxwp", Password: "wp-test-Password1", Host: "localhost"},
	}
	if tarball := os.Getenv("CPX_TEST_WP_TARBALL"); tarball != "" {
		spec.Version = os.Getenv("CPX_TEST_WP_VERSION")
		cache := "/home/" + user + "/.wp-cli/cache/core"
		run(t, "install", "-d", "-o", user, "-g", user, "/home/"+user+"/.wp-cli", "/home/"+user+"/.wp-cli/cache", cache)
		run(t, "install", "-o", user, "-g", user, "-m", "0644", tarball, cache+"/wordpress-"+spec.Version+"-en_US.tar.gz")
	}
	res, err := m.InstallWordPress(ctx, spec)
	if err != nil {
		logData, _ := m.ReadWordPressRun(wpRealDomain, "install", 0)
		t.Fatalf("install: %v\n%s", err, logData.Data)
	}
	t.Logf("WordPress %s installed in %d ms", res.Version, res.Millis)
	a := spec.App

	code, body, _ := fetch(t, "/", "")
	if code != 200 || !strings.Contains(body, "Cpx WordPress") {
		t.Fatalf("home page: %d %.300s", code, body)
	}
	// 加固：上传的内容都不会作为 PHP 运行；设置文件和版本文件不会被提供。
	run(t, "runuser", "-u", user, "--", "sh", "-c", "mkdir -p "+a.dir()+"/wp-content/uploads && echo '<?php echo 1;' > "+a.dir()+"/wp-content/uploads/x.php")
	for _, p := range []string{"/wp-content/uploads/x.php", "/readme.html", "/wp-config.php"} {
		if code, _, _ := fetch(t, p, ""); code != 403 {
			t.Errorf("%s: HTTP %d, want 403", p, code)
		}
	}

	st, err := m.WordPressStatus(ctx, a)
	if err != nil {
		t.Fatal(err)
	}
	if st.Version != res.Version || len(st.Plugins) == 0 || len(st.Admins) != 1 || !st.Hardening["file_edit"] || !st.Hardening["config_perms"] || !st.Hardening["sensitive_files"] {
		t.Fatalf("status %+v", st)
	}

	// 登录链接只能打开后台一次。
	login, err := m.WordPressLogin(ctx, WPLoginSpec{App: a})
	if err != nil {
		t.Fatal(err)
	}
	path := strings.TrimPrefix(login.URL, "http://"+wpRealDomain)
	code, _, hdr := fetch(t, path, "")
	if code != 302 || !strings.HasSuffix(hdr.Get("Location"), "/wp-admin/") || !strings.Contains(strings.Join(hdr.Values("Set-Cookie"), " "), "wordpress_logged_in_") {
		t.Fatalf("sign-in: %d %v", code, hdr)
	}
	if code, _, _ := fetch(t, path, ""); code != 403 {
		t.Fatalf("second use of the link: HTTP %d", code)
	}

	if _, err := m.WordPressMaintenance(ctx, WPMaintenanceSpec{App: a, On: true}); err != nil {
		t.Fatal(err)
	}
	if code, _, _ := fetch(t, "/", ""); code != 503 {
		t.Errorf("maintenance: HTTP %d", code)
	}
	if _, err := m.WordPressMaintenance(ctx, WPMaintenanceSpec{App: a, On: false}); err != nil {
		t.Fatal(err)
	}

	// 为插件和数据库取一个还原点，然后做更改，再回滚：
	// 插件的文件和站点标题都会恢复。
	plugin := a.dir() + "/wp-content/plugins/cpx-test"
	run(t, "runuser", "-u", user, "--", "sh", "-c", "mkdir -p "+plugin+" && echo '<?php /* Plugin Name: Cpx test */' > "+plugin+"/cpx-test.php && echo hi > "+plugin+"/readme.txt")
	plan := []WPChange{{Kind: "plugin", Name: "cpx-test", From: "1", To: "2"}}
	if err := m.wpTakePoint(ctx, WPUpdateSpec{App: a, Run: "point1", Check: "/"}, plan); err != nil {
		t.Fatal(err)
	}
	if _, err := m.wp(ctx, a, true, "option", "update", "blogname", "Changed"); err != nil {
		t.Fatal(err)
	}
	run(t, "runuser", "-u", user, "--", "sh", "-c", "echo extra > "+plugin+"/new-file.txt && rm "+plugin+"/readme.txt")
	if err := m.RestoreWordPress(ctx, WPRestoreSpec{App: a, Run: "restore1", Point: "point1"}); err != nil {
		logData, _ := m.ReadWordPressRun(wpRealDomain, "restore1", 0)
		t.Fatalf("restore: %v\n%s", err, logData.Data)
	}
	if out, _ := m.wp(ctx, a, true, "option", "get", "blogname"); strings.TrimSpace(out) != "Cpx WordPress" {
		t.Errorf("blogname after restore: %q", out)
	}
	if _, err := os.Stat(plugin + "/readme.txt"); err != nil {
		t.Error("readme.txt did not come back")
	}
	if _, err := os.Stat(plugin + "/new-file.txt"); err == nil {
		t.Error("new-file.txt stayed")
	}

	if err := m.WordPressDetach(ctx, a); err != nil {
		t.Fatal(err)
	}
	// Nginx 在后台重载。
	code = 0
	for i := 0; i < 10 && code != 200; i++ {
		time.Sleep(300 * time.Millisecond)
		code, _, _ = fetch(t, "/readme.html", "")
	}
	if code != 200 {
		t.Errorf("readme.html after detach: HTTP %d", code)
	}
}

// fetch 向本服务器的 Nginx 请求测试站点的一个路径。
func fetch(t *testing.T, path, cookie string) (int, string, http.Header) {
	t.Helper()
	req, _ := http.NewRequest(http.MethodGet, "http://127.0.0.1"+path, nil)
	req.Host = wpRealDomain
	if cookie != "" {
		req.Header.Set("Cookie", cookie)
	}
	client := &http.Client{Timeout: 30 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	resp, err := client.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	return resp.StatusCode, string(b), resp.Header
}

func mysql(t *testing.T, sql string) {
	t.Helper()
	if out, err := exec.Command("mysql", "-uroot", "-e", sql).CombinedOutput(); err != nil {
		t.Fatalf("mysql: %v %s", err, out)
	}
}

func run(t *testing.T, name string, args ...string) {
	t.Helper()
	if out, err := exec.Command(name, args...).CombinedOutput(); err != nil {
		t.Fatalf("%s %v: %v %s", name, args, err, out)
	}
}
