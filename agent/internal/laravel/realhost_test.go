//go:build realhost

// 本测试在一个真实的 Laravel 应用上执行安装与部署，运行于真实的
// Nginx 和 PHP-FPM 之后，并使用 Composer、Node.js、队列 worker 和
// 调度器。它需要 root 权限和网络，且会改动机器，因此仅在
// -tags realhost 下才会构建：
//
//	sudo go test -tags realhost -run TestRealHost -timeout 20m ./internal/laravel
//
// CI 在装有 nginx 和 php8.3-fpm 的一次性 runner 上运行它。
// 没有 systemd 时（在容器中），跳过队列和调度器部分。
package laravel

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// serviceHost 是真实的系统；没有 systemd 时，Nginx 和 PHP-FPM 的
// 重载通过信号完成。
type serviceHost struct{ host.System }

func hasSystemd() bool {
	_, err := os.Stat("/run/systemd/system")
	return err == nil
}

func (h serviceHost) Run(ctx context.Context, c host.Command) (string, error) {
	if !hasSystemd() && c.Name == "systemctl" && len(c.Args) == 2 && c.Args[0] == "reload" {
		unit := c.Args[1]
		if unit == "nginx" {
			return h.System.Run(ctx, host.Command{Name: "nginx", Args: []string{"-s", "reload"}})
		}
		ver := strings.TrimSuffix(strings.TrimPrefix(unit, "php"), "-fpm")
		return h.System.Run(ctx, host.Command{Name: "sh", Args: []string{"-c", fmt.Sprintf("kill -USR2 $(cat /run/php/php%s-fpm.pid)", ver)}})
	}
	return h.System.Run(ctx, c)
}

const realDomain = "cpx-laravel.example"

func TestRealHost(t *testing.T) {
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
	m := NewManager(h)
	// 在无法访问 getcomposer.org 的地方，可以用本地的 composer.phar 代替它。
	if phar := os.Getenv("CPX_TEST_COMPOSER_PHAR"); phar != "" {
		download := m.Download
		m.Download = func(ctx context.Context, url string) ([]byte, error) {
			if strings.HasPrefix(url, composerURL) {
				data, err := os.ReadFile(phar)
				if err != nil || url == composerURL {
					return data, err
				}
				sum := sha256.Sum256(data)
				return []byte(hex.EncodeToString(sum[:])), nil
			}
			return download(ctx, url)
		}
	}
	tg := Target{Domain: realDomain, User: "cpxl", PHPVersion: php}
	siteSpec := site.Spec{Domain: realDomain, User: tg.User, PHPVersion: php}
	t.Cleanup(func() {
		_, _ = m.Remove(ctx, RemoveSpec{Target: tg, RemoveFiles: true})
		_, _ = sites.Delete(ctx, site.DeleteSpec{Domain: realDomain, User: tg.User, RemoveFiles: true, RemoveUser: true})
	})
	if _, err := sites.Apply(ctx, siteSpec); err != nil {
		t.Fatal(err)
	}
	base := baseDir(tg)

	// 1. 一个新应用，构建好前端，使用 SQLite。当构建无法获取其 Web 字体时
	// （受限网络），可以省略前端。
	frontend := os.Getenv("CPX_TEST_NO_FRONTEND") == ""
	first := DeploySpec{
		Target: tg, Run: "install", Release: "1",
		Source: Source{Type: "create", Package: "laravel/laravel"},
		Build:  Build{Frontend: frontend, Migrate: true},
		Env: map[string]string{
			"APP_ENV": "production", "APP_DEBUG": "false", "APP_URL": "http://" + realDomain,
			"APP_KEY": "base64:c2VydmlrLXJlYWxob3N0LXRlc3Qta2V5LTMyLWJ5dGU=", "DB_CONNECTION": "sqlite",
			"DB_DATABASE": base + "/shared/database/database.sqlite",
		},
	}
	res := deployOK(t, m, first)
	if res.Laravel == "" || res.Current != "1" {
		t.Fatalf("first deploy: %+v", res)
	}
	t.Logf("Laravel %s (PHP %s)", res.Laravel, res.PHPRequirement)
	// 与面板在首次安装时的做法一样：一旦有版本，站点就提供该版本，
	// 然后运行健康检查。
	siteSpec.WebRoot = CurrentPath + "/public"
	if _, err := sites.Apply(ctx, siteSpec); err != nil {
		t.Fatal(err)
	}
	if h, err := m.CheckHealth(ctx, realDomain, "/up"); err != nil || !h.OK || h.Status != 200 {
		t.Fatalf("health: %+v %v", h, err)
	}
	if body := get(t, "/", 200); !strings.Contains(body, "Laravel") {
		t.Fatalf("welcome page not served: %.300s", body)
	}
	// Vite 将资源构建进了该版本。
	if ents, err := os.ReadDir(base + "/releases/1/public/build/assets"); frontend && (err != nil || len(ents) == 0) {
		t.Fatalf("no built assets: %v", err)
	}
	// 该版本中的所有内容都属于站点账户。
	assertOwner(t, base+"/releases/1/vendor", tg.User)
	assertOwner(t, base+"/shared/database/database.sqlite", tg.User)

	app := App{Target: tg, Path: CurrentPath}
	about, err := m.Probe(ctx, ProbeSpec{App: app, Kind: "about"})
	if err != nil || !strings.Contains(string(about), `"environment":"production"`) {
		t.Fatalf("probe: %s %v", about, err)
	}

	// 2. after-activate 钩子失败的 Git 部署会回退到版本 1。
	repo, ref := "https://github.com/laravel/laravel.git", newestBranch(t, "https://github.com/laravel/laravel.git")
	bad := DeploySpec{Target: tg, Run: "deploy-2", Release: "2",
		Source: Source{Type: "git", Repository: repo, Ref: ref}, Build: Build{Migrate: true},
		Hooks: Hooks{AfterActivate: "echo checking; exit 3"}, Health: &HealthSpec{Path: "/up"}, Rollback: true}
	res = deployOK(t, m, bad)
	if !res.RolledBack || m.currentRelease(tg) != "1" {
		t.Fatalf("not rolled back: %+v", res)
	}
	get(t, "/up", 200)

	// 3. 一次成功的 Git 部署。
	good := bad
	good.Run, good.Release, good.Hooks = "deploy-3", "3", Hooks{BeforeActivate: "php artisan about --only=environment"}
	res = deployOK(t, m, good)
	if res.RolledBack || res.Current != "3" || len(res.Commit) != 40 {
		t.Fatalf("git deploy: %+v", res)
	}
	get(t, "/up", 200)

	// .env 是共享的：一次更改会作用到上线版本。
	files, err := m.GetEnv(ctx, app)
	if err != nil || files.Env == nil {
		t.Fatal(err)
	}
	if _, err := m.SetEnv(ctx, EnvSpec{App: app, Content: setEnv(*files.Env, map[string]string{"APP_NAME": "Cpx Test"})}); err != nil {
		t.Fatal(err)
	}
	if out, _ := m.Run(ctx, RunSpec{App: app, Tool: "artisan", Args: []string{"tinker", "--execute=echo config('app.name');"}}); !strings.Contains(out.Output, "Cpx Test") {
		t.Fatalf("config not updated: %+v", out)
	}

	// 带绕过链接的维护模式。
	if _, err := m.Maintenance(ctx, MaintenanceSpec{App: app, Down: true, Secret: "cpx-bypass", Retry: 30}); err != nil {
		t.Fatal(err)
	}
	get(t, "/", 503)
	if st, _ := m.Status(ctx, app); st.Maintenance == nil || st.Maintenance.Secret != "cpx-bypass" {
		t.Fatalf("status: %+v", st.Maintenance)
	}
	get(t, "/cpx-bypass", 302)
	if _, err := m.Maintenance(ctx, MaintenanceSpec{App: app}); err != nil {
		t.Fatal(err)
	}
	get(t, "/", 200)

	logs, err := m.Logs(ctx, LogsSpec{App: app})
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("log files: %+v", logs.Files)

	// Nginx 层面的维护：所有人看到维护页面，列出的地址和持有绕过 cookie 者
	// 看到站点。
	siteSpec.Maintenance = &site.MaintenanceSpec{Secret: "cpx-nginx-bypass", Retry: 30}
	if _, err := sites.Apply(ctx, siteSpec); err != nil {
		t.Fatal(err)
	}
	if body := get(t, "/", 503); !strings.Contains(body, "maintenance") {
		t.Fatalf("maintenance page: %.300s", body)
	}
	get(t, "/cpx-nginx-bypass", 302)
	siteSpec.Maintenance.Allow = []string{"127.0.0.1"}
	if _, err := sites.Apply(ctx, siteSpec); err != nil {
		t.Fatal(err)
	}
	get(t, "/up", 200)
	siteSpec.Maintenance = nil
	if _, err := sites.Apply(ctx, siteSpec); err != nil {
		t.Fatal(err)
	}

	// 4. Tinker 在多次输入之间保持其状态。
	if _, err := m.StartTinker(ctx, TinkerSpec{App: app, Session: "tinker-real"}); err != nil {
		t.Fatal(err)
	}
	for _, code := range []string{"$name = config('app.name');", "strtoupper($name)"} {
		if st, err := m.TinkerSend(TinkerInput{Domain: realDomain, Session: "tinker-real", Code: code}); err != nil || !st.Running {
			t.Fatalf("tinker input: %+v %v", st, err)
		}
	}
	waitFor(t, 60*time.Second, func() bool {
		chunk, _ := m.ReadRun(realDomain, "tinker-real", 0)
		return strings.Contains(chunk.Data, "CPX TEST")
	})
	if _, err := m.StopTinker(TinkerInput{Domain: realDomain, Session: "tinker-real"}); err != nil {
		t.Fatal(err)
	}
	waitFor(t, 10*time.Second, func() bool { return !m.TinkerRunning(realDomain, "tinker-real") })
	if out, _ := exec.Command("pgrep", "-u", tg.User, "-f", "artisan tinker").Output(); len(out) > 0 {
		t.Fatalf("tinker still running: %s", out)
	}

	// 5. 一次备份会恢复 storage、.env 和数据库。
	db := base + "/shared/database/database.sqlite"
	if out, err := m.Run(ctx, RunSpec{App: app, Tool: "artisan", Args: []string{"tinker", "--execute=DB::table('cache')->insert(['key' => 'cpx', 'value' => 'v1', 'expiration' => 0]); echo 'ok';"}}); err != nil || !strings.Contains(out.Output, "ok") {
		t.Fatalf("insert: %+v %v", out, err)
	}
	if err := os.WriteFile(base+"/shared/storage/app/cpx.txt", []byte("v1"), 0o644); err != nil {
		t.Fatal(err)
	}
	b, err := m.Backup(ctx, BackupSpec{App: app, ID: "real", Parts: []string{"code", "env", "storage", "database"}, Run: "backup-real"})
	if err != nil {
		chunk, _ := m.ReadRun(realDomain, "backup-real", 0)
		t.Fatalf("backup: %v\n%s", err, chunk.Data)
	}
	t.Logf("backup: %d bytes, parts %v", b.Size, b.Parts)
	_ = os.WriteFile(base+"/shared/storage/app/cpx.txt", []byte("v2"), 0o644)
	if out, err := m.Run(ctx, RunSpec{App: app, Tool: "artisan", Args: []string{"tinker", "--execute=DB::table('cache')->delete(); echo 'ok';"}}); err != nil || !strings.Contains(out.Output, "ok") {
		t.Fatalf("delete: %+v %v", out, err)
	}
	if _, err := m.Restore(ctx, RestoreSpec{App: app, ID: "real", Parts: []string{"code", "env", "storage", "database"}, Run: "restore-real"}); err != nil {
		chunk, _ := m.ReadRun(realDomain, "restore-real", 0)
		t.Fatalf("restore: %v\n%s", err, chunk.Data)
	}
	if got, _ := os.ReadFile(base + "/shared/storage/app/cpx.txt"); string(got) != "v1" {
		t.Fatalf("storage after restore: %q", got)
	}
	if out, _ := m.Run(ctx, RunSpec{App: app, Tool: "artisan", Args: []string{"tinker", "--execute=echo DB::table('cache')->value('value');"}}); !strings.Contains(out.Output, "v1") {
		t.Fatalf("database after restore: %+v", out)
	}
	assertOwner(t, db, tg.User)
	assertOwner(t, base+"/shared/storage/app/cpx.txt", tg.User)
	get(t, "/up", 200)

	if !hasSystemd() {
		t.Log("no systemd: skipping queue workers and the scheduler")
		return
	}

	// 6. 一个队列 worker 运行一个任务。
	states, err := m.ApplyQueues(ctx, QueueSpec{App: app, Workers: []Worker{{Name: "default", Processes: 1, Timeout: 30}}})
	if err != nil {
		t.Fatal(err)
	}
	waitFor(t, 30*time.Second, func() bool { return activeState(ctx, h, states[0].Unit) == "active" })
	// 在 tinker 中定义的闭包无法被序列化（它没有源文件），
	// 因此任务使用带可见效果的排队 Artisan 命令。
	job := "Illuminate\\Support\\Facades\\Artisan::queue('down', ['--secret' => 'cpx-queued']); echo 'queued';"
	if out, err := m.Run(ctx, RunSpec{App: app, Tool: "artisan", Args: []string{"tinker", "--execute=" + job}}); err != nil || out.ExitCode != 0 || !strings.Contains(out.Output, "queued") {
		t.Fatalf("dispatch: %+v %v", out, err)
	}
	deadline := time.Now().Add(60 * time.Second)
	for {
		if st, _ := m.Status(ctx, app); st.Maintenance != nil && st.Maintenance.Secret == "cpx-queued" {
			break
		}
		if time.Now().After(deadline) {
			failed, _ := m.Probe(ctx, ProbeSpec{App: app, Kind: "failed"})
			qlog, _ := os.ReadFile(queueLog(realDomain))
			t.Fatalf("the worker did not run the job\nfailed jobs: %s\nqueue.log:\n%s", failed, qlog)
		}
		time.Sleep(500 * time.Millisecond)
	}
	if _, err := m.Maintenance(ctx, MaintenanceSpec{App: app}); err != nil {
		t.Fatal(err)
	}

	// 7. 调度器定时器运行 schedule:run。
	sched, err := m.ApplySchedule(ctx, ScheduleSpec{App: app, Enabled: true})
	if err != nil || !sched.Enabled {
		t.Fatalf("schedule: %+v %v", sched, err)
	}
	if out, err := h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"start", scheduleUnit(realDomain) + ".service"}}); err != nil {
		t.Fatalf("schedule:run: %v %s", err, out)
	}
	if st := m.scheduleState(realDomain); st.LastRun == nil {
		t.Fatal("the scheduler wrote no log")
	}

	// 8. 站点背后的一个长期运行的进程：PHP 自带的 Web 服务器代替 Octane，
	// 由 Nginx 反向代理到它。
	procs, err := m.ApplyProcesses(ctx, ProcessSpec{App: app, Processes: []Process{
		{Name: "web", Kind: "custom", Enabled: true, Command: []string{"php", "-S", "127.0.0.1:20080", "-t", "public"}},
	}})
	if err != nil {
		t.Fatal(err)
	}
	waitFor(t, 30*time.Second, func() bool { return activeState(ctx, h, procs[0].Unit) == "active" })
	siteSpec.Proxy = &site.ProxySpec{Port: 20080}
	siteSpec.WebSockets = []site.WebSocketSpec{{Path: "/app/", Port: 20081}}
	if _, err := sites.Apply(ctx, siteSpec); err != nil {
		t.Fatal(err)
	}
	// Nginx 重载会在后台移交给新的 worker，而 PHP 的服务器在响应后
	// 才记录请求：反复请求，直到该请求出现在进程日志中。
	var plog RunChunk
	logDeadline := time.Now().Add(15 * time.Second)
	for {
		get(t, "/up", 200)
		time.Sleep(300 * time.Millisecond)
		plog, _ = m.ReadProcessLog(ProcessAction{Domain: realDomain, Name: "web"}, -1)
		if strings.Contains(plog.Data, "GET /up") {
			break
		}
		if time.Now().After(logDeadline) {
			vhost, _ := os.ReadFile("/etc/nginx/sites-available/" + realDomain + ".conf")
			t.Fatalf("the request did not reach the process:\n%s\nvhost:\n%s", plog.Data, vhost)
		}
	}
	siteSpec.Proxy, siteSpec.WebSockets = nil, nil
	if _, err := sites.Apply(ctx, siteSpec); err != nil {
		t.Fatal(err)
	}

	// 9. 移除应用会停止其 worker 和进程。
	if _, err := m.Remove(ctx, RemoveSpec{Target: tg, RemoveFiles: true}); err != nil {
		t.Fatal(err)
	}
	if s := activeState(ctx, h, states[0].Unit); s == "active" {
		t.Fatalf("worker still %s", s)
	}
	if s := activeState(ctx, h, procs[0].Unit); s == "active" {
		t.Fatalf("process still %s", s)
	}
	if _, err := os.Stat(base); !os.IsNotExist(err) {
		t.Fatal("laravel/ still exists")
	}
}

func deployOK(t *testing.T, m *Manager, spec DeploySpec) DeployResult {
	t.Helper()
	res, err := m.Deploy(context.Background(), spec)
	log, _ := m.ReadRun(spec.Domain, spec.Run, 0)
	t.Logf("deploy %s log:\n%s", spec.Release, log.Data)
	if err != nil {
		t.Fatal(err)
	}
	return res
}

func activeState(ctx context.Context, h host.Host, unit string) string {
	out, _ := h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"is-active", unit}})
	return strings.TrimSpace(out)
}

func assertOwner(t *testing.T, path, user string) {
	t.Helper()
	out, err := exec.Command("stat", "-c", "%U", path).Output()
	if err != nil || strings.TrimSpace(string(out)) != user {
		t.Fatalf("%s owned by %q (%v), want %s", path, out, err, user)
	}
}

// newestBranch 返回仓库最新的 "N.x" 分支。
func newestBranch(t *testing.T, repo string) string {
	t.Helper()
	out, err := exec.Command("git", "ls-remote", "--heads", repo).Output()
	if err != nil {
		t.Fatal(err)
	}
	re := regexp.MustCompile(`refs/heads/(\d+)\.x$`)
	var majors []int
	for _, line := range strings.Split(string(out), "\n") {
		if g := re.FindStringSubmatch(strings.TrimSpace(line)); g != nil {
			n, _ := strconv.Atoi(g[1])
			majors = append(majors, n)
		}
	}
	if len(majors) == 0 {
		t.Fatalf("no N.x branches in %s", repo)
	}
	sort.Ints(majors)
	return fmt.Sprintf("%d.x", majors[len(majors)-1])
}

func get(t *testing.T, path string, want int) string {
	t.Helper()
	client := &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	var body string
	var got int
	for i := 0; i < 50; i++ {
		req, _ := http.NewRequest("GET", "http://127.0.0.1"+path, nil)
		req.Host = realDomain
		resp, err := client.Do(req)
		if err == nil {
			b, _ := io.ReadAll(resp.Body)
			resp.Body.Close()
			body, got = string(b), resp.StatusCode
			if got == want {
				return body
			}
		}
		time.Sleep(200 * time.Millisecond)
	}
	t.Fatalf("GET %s = %d, want %d: %.500s", path, got, want, body)
	return ""
}

func waitFor(t *testing.T, d time.Duration, ok func() bool) {
	t.Helper()
	deadline := time.Now().Add(d)
	for time.Now().Before(deadline) {
		if ok() {
			return
		}
		time.Sleep(500 * time.Millisecond)
	}
	t.Fatal("timed out")
}

func startIfStopped(t *testing.T, pidFile, bin string) {
	t.Helper()
	if _, err := os.Stat(pidFile); err == nil {
		return
	}
	if out, err := exec.Command(bin).CombinedOutput(); err != nil {
		t.Fatalf("start %s: %v: %s", bin, err, out)
	}
}
