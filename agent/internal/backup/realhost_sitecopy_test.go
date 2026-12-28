//go:build realhost

// 本测试按照站点复制的方式，将真实的 WordPress（WP-CLI、MySQL 或 MariaDB、
// Nginx、PHP-FPM）复制到预发布站点，检查副本（数据库中各处的地址、其独立
// 数据库、被屏蔽的邮件和 WP-Cron），修改它，再将其发布回正式站点。它需要
// root 并会改动机器：
//
//	sudo CPX_TEST_WP_TARBALL=/tmp/wordpress-6.8.3.tar.gz CPX_TEST_WP_VERSION=6.8.3 \
//	    go test -tags realhost -run TestRealHostWordPressCopy -timeout 15m ./internal/backup
//
// 未提供 CPX_TEST_WP_TARBALL 时会从 wordpress.org 下载 WordPress。
package backup

import (
	"context"
	"io"
	"net/http"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

const (
	copyLive    = "copy-live.example"
	copyStaging = "staging.copy-live.example"
	copyUser    = "wpcopy"
	copyDB      = "wpcopy_wp"
	copyDBUser  = "wpcopy_app"
	copyDBPass  = "Copy-password-42"
	wpCLI       = "/opt/cpx/wp-cli/wp-cli.phar"
)

func TestRealHostWordPressCopy(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	h := serviceHost{}
	ctx := context.Background()
	sites := site.NewManager(h, "www-data")
	versions, err := sites.PHPVersions()
	if err != nil || len(versions) == 0 {
		t.Fatalf("no PHP-FPM installed: %v", err)
	}
	php := versions[len(versions)-1]
	db := database.NewManager(h)
	product := database.MySQL
	if out, _ := exec.Command("mysqld", "--version").CombinedOutput(); strings.Contains(strings.ToLower(string(out)), "mariadb") {
		product = database.MariaDB
	}
	if _, err := db.Install(ctx, database.InstallSpec{Product: product}); err != nil {
		t.Fatal(err)
	}
	wpm := laravel.NewManager(h)
	// agent 中的 security.Manager.WriteSnippet。
	wpm.Snippet = func(ctx context.Context, domain, name string, data []byte) error {
		p := site.ExtraDir(domain) + "/" + name
		if data == nil {
			_ = os.Remove(p)
		} else if err := os.MkdirAll(site.ExtraDir(domain), 0o755); err != nil {
			return err
		} else if err := os.WriteFile(p, data, 0o644); err != nil {
			return err
		}
		_, err := h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}})
		return err
	}
	m := NewManager(h, db, wpm)

	t.Cleanup(func() {
		ctx := context.Background()
		for _, d := range []string{copyStaging, copyLive} {
			_, _ = sites.Delete(ctx, site.DeleteSpec{Domain: d, User: copyUser, RemoveFiles: true, RemoveUser: d == copyLive})
		}
		_, _ = db.DeleteUser(ctx, database.UserRef{Server: database.MySQL, Name: copyDBUser})
		for _, n := range []string{copyDB, copyDB + "_copy"} {
			_, _ = db.DeleteDatabase(ctx, database.DeleteSpec{Server: database.MySQL, Name: n})
		}
		_ = os.RemoveAll("/var/lib/cpx/wordpress/" + copyLive)
	})
	for _, d := range []string{copyLive, copyStaging} {
		if _, err := sites.Apply(ctx, site.Spec{Domain: d, User: copyUser, PHPVersion: php}); err != nil {
			t.Fatal(err)
		}
	}
	for d, s := range map[string]string{copyDB: copyLive, copyDB + "_copy": copyStaging} {
		if _, err := db.CreateDatabase(ctx, database.DatabaseSpec{Server: database.MySQL, Name: d, Site: s}); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := db.ApplyUser(ctx, database.UserSpec{Server: database.MySQL, Name: copyDBUser, Password: copyDBPass, Grants: []database.Grant{
		{Database: copyDB, Access: database.AccessAll}, {Database: copyDB + "_copy", Access: database.AccessAll},
	}}); err != nil {
		t.Fatal(err)
	}

	// 正式站点上的 WordPress，其地址出现在一篇文章和一个插件的序列化设置中。
	live := laravel.App{Target: laravel.Target{Domain: copyLive, User: copyUser, PHPVersion: php}, Path: "public_html"}
	spec := laravel.WPInstallSpec{
		App: live, Run: "install", URL: "http://" + copyLive, Title: "咖啡店",
		AdminUser: "aylin", AdminEmail: "aylin@example.com", AdminPassword: "Admin-password-42", Locale: "en_US", Harden: true,
		DB: laravel.WPDatabase{Name: copyDB, User: copyDBUser, Password: copyDBPass, Host: "localhost"},
	}
	if tarball := os.Getenv("CPX_TEST_WP_TARBALL"); tarball != "" {
		spec.Version = os.Getenv("CPX_TEST_WP_VERSION")
		cache := "/home/" + copyUser + "/.wp-cli/cache/core"
		run(t, "install", "-d", "-o", copyUser, "-g", copyUser, "/home/"+copyUser+"/.wp-cli", "/home/"+copyUser+"/.wp-cli/cache", cache)
		run(t, "install", "-o", copyUser, "-g", copyUser, "-m", "0644", tarball, cache+"/wordpress-"+spec.Version+"-en_US.tar.gz")
	}
	if _, err := wpm.InstallWordPress(ctx, spec); err != nil {
		logData, _ := wpm.ReadWordPressRun(copyLive, "install", 0)
		t.Fatalf("install: %v\n%s", err, logData.Data)
	}
	liveDir := "/home/" + copyUser + "/web/" + copyLive + "/public_html"
	stagingDir := "/home/" + copyUser + "/web/" + copyStaging + "/public_html"
	wp(t, liveDir, "post", "create", "--post_status=publish", "--post_title=About us", "--post_content=<a href=\"http://"+copyLive+"/contact\">Contact</a>")
	wp(t, liveDir, "option", "update", "cpx_test", `{"link":"http://`+copyLive+`/campaign"}`, "--format=json")

	// 复制。
	res, err := m.Copy(ctx, CopySpec{
		Run: "copy-1", Files: true,
		From:      CopySite{Domain: copyLive, User: copyUser, PHPVersion: php},
		To:        CopySite{Domain: copyStaging, User: copyUser, PHPVersion: php},
		Databases: []CopyDatabase{{Server: database.MySQL, From: copyDB, To: copyDB + "_copy"}},
		Hosts:     [][2]string{{copyLive, copyStaging}},
		WordPress: "public_html", Public: "0",
		Staging: &laravel.WPStaging{Mail: true, Cron: true},
	})
	if err != nil {
		logData, _ := m.ReadRun("copy-1", 0)
		t.Fatalf("copy: %v\n%s", err, logData.Data)
	}
	logData, _ := m.ReadRun("copy-1", 0)
	t.Logf("copied %d bytes in %d ms, notes %v\n%s", res.Bytes, res.Millis, res.Notes, logData.Data)

	if got := wp(t, stagingDir, "option", "get", "home"); got != "http://"+copyStaging {
		t.Errorf("staging home = %q", got)
	}
	if got := wp(t, stagingDir, "option", "get", "blog_public"); got != "0" {
		t.Errorf("staging blog_public = %q", got)
	}
	if got := wp(t, stagingDir, "config", "get", "DB_NAME"); got != copyDB+"_copy" {
		t.Errorf("staging DB_NAME = %q", got)
	}
	if got := wp(t, stagingDir, "post", "list", "--name=about-us", "--field=post_content"); !strings.Contains(got, "http://"+copyStaging+"/contact") {
		t.Errorf("staging post = %q", got)
	}
	if got := wp(t, stagingDir, "option", "get", "cpx_test", "--format=json"); !strings.Contains(got, copyStaging+`\/campaign`) && !strings.Contains(got, copyStaging+"/campaign") {
		t.Errorf("staging serialized option = %q", got)
	}
	if got := wp(t, liveDir, "option", "get", "home"); got != "http://"+copyLive {
		t.Errorf("the live home changed: %q", got)
	}

	// 在副本上不会发出邮件，也不会触发已就绪的定时事件；正式站点不受影响。
	const mailProbe = `var_dump(wp_mail("customer@example.com", "Your order", "Thanks"));`
	const cronProbe = `wp_schedule_single_event(time() - 60, "cpx_test_hook"); echo count(wp_get_ready_cron_jobs());`
	if got := wpAll(t, stagingDir, "eval", mailProbe); !strings.Contains(got, "bool(true)") || !strings.Contains(got, "e-mail not sent to customer@example.com") {
		t.Errorf("staging wp_mail: %q", got)
	}
	// 插件自行调用 wp_mail() 时，最终仍会在没有收件人的情况下进入 PHPMailer。
	if got := wpAll(t, stagingDir, "eval", `remove_all_filters("pre_wp_mail"); var_dump(wp_mail("customer@example.com", "x", "y"));`); !strings.Contains(got, "bool(false)") {
		t.Errorf("staging wp_mail through PHPMailer: %q", got)
	}
	if got := wp(t, stagingDir, "eval", cronProbe); got != "0" {
		t.Errorf("staging ready cron jobs = %q", got)
	}
	if got := wp(t, liveDir, "eval", cronProbe); got == "0" {
		t.Errorf("the live site's cron is held back too")
	}
	if got := wpAll(t, liveDir, "eval", mailProbe); strings.Contains(got, "e-mail not sent") {
		t.Errorf("the live site's mail is held back: %q", got)
	}
	// 仪表盘会说明这一点。
	if got := wpAll(t, stagingDir, "eval", `wp_set_current_user(1); do_action("admin_notices");`); !strings.Contains(got, "This is a staging copy") {
		t.Errorf("admin notice: %q", got)
	}
	// 预发布站点通过 Nginx 以自己的域名对外响应。
	if code, body := get(t, copyStaging, "/"); code != 200 || !strings.Contains(body, "http://"+copyStaging) || strings.Contains(body, "http://"+copyLive+"/") {
		t.Errorf("staging home page: %d %.300s", code, body)
	}

	// 在副本上做一处改动，然后发布到正式站点。
	wp(t, stagingDir, "option", "update", "blogname", "咖啡店（新）")
	if _, err := m.Copy(ctx, CopySpec{
		Run: "aktar-1", Files: true,
		From:      CopySite{Domain: copyStaging, User: copyUser, PHPVersion: php},
		To:        CopySite{Domain: copyLive, User: copyUser, PHPVersion: php},
		Databases: []CopyDatabase{{Server: database.MySQL, From: copyDB + "_copy", To: copyDB}},
		Hosts:     [][2]string{{copyStaging, copyLive}},
		WordPress: "public_html", Public: "keep",
	}); err != nil {
		logData, _ := m.ReadRun("aktar-1", 0)
		t.Fatalf("publish: %v\n%s", err, logData.Data)
	}
	if got := wp(t, liveDir, "option", "get", "blogname"); got != "咖啡店（新）" {
		t.Errorf("live blogname = %q", got)
	}
	if got := wp(t, liveDir, "option", "get", "home"); got != "http://"+copyLive {
		t.Errorf("live home = %q", got)
	}
	if got := wp(t, liveDir, "option", "get", "blog_public"); got != "1" {
		t.Errorf("live blog_public = %q", got)
	}
	if got := wp(t, liveDir, "config", "get", "DB_NAME"); got != copyDB {
		t.Errorf("live DB_NAME = %q", got)
	}
	if got := wp(t, liveDir, "post", "list", "--name=about-us", "--field=post_content"); !strings.Contains(got, "http://"+copyLive+"/contact") || strings.Contains(got, copyStaging) {
		t.Errorf("live post = %q", got)
	}
	if _, err := os.Stat(liveDir + "/wp-content/mu-plugins/cpx-staging.php"); !os.IsNotExist(err) {
		t.Errorf("the staging plugin reached the live site: %v", err)
	}
	if got := wp(t, liveDir, "eval", cronProbe); got == "0" {
		t.Error("the live site's cron is held back after the publish")
	}
	if code, body := get(t, copyLive, "/"); code != 200 || !strings.Contains(body, "咖啡店（新）") {
		t.Errorf("live home page: %d %.300s", code, body)
	}
}

// wp 以该账户身份运行 WP-CLI，并返回去掉首尾空白后的标准输出。
func wp(t *testing.T, dir string, args ...string) string {
	t.Helper()
	cmd := exec.Command("runuser", append([]string{"-u", copyUser, "--", "php", wpCLI, "--path=" + dir, "--skip-themes"}, args...)...)
	out, err := cmd.Output()
	if err != nil {
		var stderr []byte
		if ee, ok := err.(*exec.ExitError); ok {
			stderr = ee.Stderr
		}
		t.Fatalf("wp %s: %v\n%s%s", strings.Join(args, " "), err, out, stderr)
	}
	return strings.TrimSpace(string(out))
}

// wpAll 是同时收集标准错误的 wp（PHP 的 error_log 会写到那里）。
func wpAll(t *testing.T, dir string, args ...string) string {
	t.Helper()
	out, _ := exec.Command("runuser", append([]string{"-u", copyUser, "--", "php", wpCLI, "--path=" + dir, "--skip-themes"}, args...)...).CombinedOutput()
	return string(out)
}

// get 向本机的 Nginx 请求站点的某个路径。
func get(t *testing.T, host, path string) (int, string) {
	t.Helper()
	req, _ := http.NewRequest(http.MethodGet, "http://127.0.0.1"+path, nil)
	req.Host = host
	client := &http.Client{Timeout: 30 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	resp, err := client.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	return resp.StatusCode, string(b)
}
