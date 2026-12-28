//go:build realhost

// 该测试会用真实的 Nginx 和 PHP-FPM 开通一个真实站点。它需要
// root 权限并会改动机器，因此只有带 -tags realhost 时才构建：
//
//	sudo go test -tags realhost -run TestRealHost ./internal/site
//
// CI 会在安装了 nginx 和 php-fpm 的一次性运行器上运行它。
package site

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// serviceHost 是真实系统，只是 "systemctl reload" 改为通过信号完成，
// 这样测试在 systemd 不是 PID 1 的环境中也能运行。
type serviceHost struct{ host.System }

func (h serviceHost) Run(ctx context.Context, c host.Command) (string, error) {
	if c.Name == "systemctl" && len(c.Args) == 2 && c.Args[0] == "reload" {
		unit := c.Args[1]
		if unit == "nginx" {
			return h.System.Run(ctx, host.Command{Name: "nginx", Args: []string{"-s", "reload"}})
		}
		ver := strings.TrimSuffix(strings.TrimPrefix(unit, "php"), "-fpm")
		return h.System.Run(ctx, host.Command{Name: "sh", Args: []string{"-c", fmt.Sprintf("kill -USR2 $(cat /run/php/php%s-fpm.pid)", ver)}})
	}
	return h.System.Run(ctx, c)
}

func TestRealHost(t *testing.T) {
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
	spec := Spec{Domain: "cpx-test.example", User: "cpxt", PHPVersion: php, Aliases: []string{"www.cpx-test.example"}}
	t.Cleanup(func() {
		_, _ = m.Delete(ctx, DeleteSpec{Domain: spec.Domain, User: spec.User, RemoveFiles: true, RemoveUser: true})
	})

	res, err := m.Apply(ctx, spec)
	if err != nil {
		t.Fatal(err)
	}
	if !res.UserCreated {
		t.Fatal("user was not created")
	}

	// 静态占位页由 Nginx 提供。
	if body := get(t, "www.cpx-test.example", "/", "cpx-test.example"); !strings.Contains(body, "cpx-test.example") {
		t.Fatalf("placeholder not served: %q", body)
	}

	// PHP 以站点自己的用户运行，并被限制在其主目录内。
	script := host.AsUser("cpxt", host.Command{Name: "tee", Args: []string{res.DocumentRoot + "/whoami.php"},
		Stdin: []byte(`<?php echo get_current_user(), ':', trim(shell_exec('id -un') ?? posix_getpwuid(posix_geteuid())['name']), ':', ini_get('open_basedir');`)})
	if _, err := h.Run(ctx, script); err != nil {
		t.Fatal(err)
	}
	waitFor(t, func() bool { return fileExists(res.PHPSocket) })
	body := get(t, "cpx-test.example", "/whoami.php", "cpxt")
	if !strings.HasPrefix(body, "cpxt:cpxt:/home/cpxt/") {
		t.Fatalf("PHP did not run as the site user: %q", body)
	}

	// 账户主目录会被统计，包括一个 3 MB 的文件。
	blob := host.AsUser("cpxt", host.Command{Name: "dd", Args: []string{"if=/dev/zero", "of=" + res.DocumentRoot + "/blob.bin", "bs=1M", "count=3"}})
	if _, err := h.Run(ctx, blob); err != nil {
		t.Fatal(err)
	}
	disk, err := m.DiskUsage(ctx, DiskSpec{Users: []string{"cpxt"}})
	if err != nil || disk["cpxt"].Bytes < 3<<20 || disk["cpxt"].Files < 3 {
		t.Fatalf("disk usage = %+v, %v", disk, err)
	}

	// 被暂停的站点以暂停页应答 503（包括 PHP 请求），
	// 解除暂停后恢复服务。
	suspended := spec
	suspended.Suspended = true
	if _, err := m.Apply(ctx, suspended); err != nil {
		t.Fatal(err)
	}
	if body := getStatus(t, "cpx-test.example", "/whoami.php", 503, "available"); strings.Contains(body, "cpxt:") {
		t.Fatalf("PHP ran on a suspended site: %q", body)
	}
	if _, err := m.Apply(ctx, spec); err != nil {
		t.Fatal(err)
	}
	get(t, "cpx-test.example", "/whoami.php", "cpxt")

	// 再次应用不会产生任何变化。
	again, err := m.Apply(ctx, spec)
	if err != nil || again.Changed {
		t.Fatalf("second apply: changed=%v err=%v", again.Changed, err)
	}

	// 其他客户无法读取站点的文件。
	if fi, err := os.Stat("/home/cpxt"); err != nil || fi.Mode().Perm() != 0o710 {
		t.Fatalf("home mode: %v %v", fi.Mode(), err)
	}

	del, err := m.Delete(ctx, DeleteSpec{Domain: spec.Domain, User: spec.User, RemoveFiles: true, RemoveUser: true})
	if err != nil {
		t.Fatal(err)
	}
	if !del.UserRemoved || fileExists("/home/cpxt") {
		t.Fatalf("site not fully removed: %+v", del)
	}
	if _, err := h.LookupUser("cpxt"); !errors.Is(err, host.ErrUserNotFound) {
		t.Fatal("account still exists")
	}
}

func startIfStopped(t *testing.T, pidFile, bin string) {
	t.Helper()
	if fileExists(pidFile) {
		return
	}
	if out, err := exec.Command(bin).CombinedOutput(); err != nil {
		t.Fatalf("start %s: %v: %s", bin, err, out)
	}
	waitFor(t, func() bool { return fileExists(pidFile) })
}

// get 从本地 Nginx 获取 path，并重试直到响应包含 want
//（重载是异步生效的）。
func get(t *testing.T, hostname, path, want string) string {
	t.Helper()
	var body string
	waitFor(t, func() bool {
		req, _ := http.NewRequest("GET", "http://127.0.0.1"+path, nil)
		req.Host = hostname
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			return false
		}
		defer resp.Body.Close()
		b, _ := io.ReadAll(resp.Body)
		body = string(b)
		return resp.StatusCode == 200 && strings.Contains(body, want)
	})
	return body
}

// getStatus 是 get 的非 200 应答版本。
func getStatus(t *testing.T, hostname, path string, status int, want string) string {
	t.Helper()
	var body string
	waitFor(t, func() bool {
		req, _ := http.NewRequest("GET", "http://127.0.0.1"+path, nil)
		req.Host = hostname
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			return false
		}
		defer resp.Body.Close()
		b, _ := io.ReadAll(resp.Body)
		body = string(b)
		return resp.StatusCode == status && strings.Contains(body, want)
	})
	return body
}

func waitFor(t *testing.T, ok func() bool) {
	t.Helper()
	for i := 0; i < 50; i++ {
		if ok() {
			return
		}
		time.Sleep(100 * time.Millisecond)
	}
	t.Helper()
	t.Fatal("timed out")
}

func fileExists(p string) bool {
	_, err := os.Stat(p)
	return err == nil
}
