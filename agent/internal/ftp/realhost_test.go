//go:build realhost

// 该测试搭建一个真实站点，通过文件管理器的 helper 操作其文件，
// 并用真实 OpenSSH 通过 SFTP 登录。它需要
// root、Nginx、PHP-FPM、OpenSSH 和 curl，且会更改机器，因此
// 仅在 -tags realhost 下构建：
//
//	sudo go test -tags realhost -run TestRealHost ./internal/ftp
package ftp

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/files"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

const (
	domain = "cpx-ftp.example"
	owner  = "cpxf"
	acct   = "cpxf_deploy"
	pass   = "Sftp-Pass-2026"
)

func TestRealHost(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	ctx := context.Background()
	h := host.System{}

	// 文件 helper 就是 agent 二进制文件本身，以站点用户身份运行；
	// 它必须位于每个用户都可执行的位置。
	bin := "/usr/local/lib/cpx-test/cpx-agent"
	if out, err := exec.Command("go", "build", "-o", bin, "../../cmd/cpx-agent").CombinedOutput(); err != nil {
		t.Fatalf("building the agent: %v\n%s", err, out)
	}
	_ = os.Chmod(filepath.Dir(bin), 0o755)

	sites := site.NewManager(h, "www-data")
	versions, err := sites.PHPVersions()
	if err != nil || len(versions) == 0 {
		t.Fatalf("no PHP-FPM installed: %v", err)
	}
	m := NewManager(h)
	t.Cleanup(func() {
		_ = m.Delete(ctx, acct)
		_, _ = sites.Delete(ctx, site.DeleteSpec{Domain: domain, User: owner, RemoveFiles: true, RemoveUser: true})
	})
	res, err := sites.Apply(ctx, site.Spec{Domain: domain, User: owner, PHPVersion: versions[len(versions)-1]})
	if err != nil {
		t.Fatal(err)
	}
	ownerUser, err := h.LookupUser(owner)
	if err != nil {
		t.Fatal(err)
	}

	// --- 文件管理器，以站点用户身份 ---
	fm := files.NewManager(h, bin)
	call := func(r files.Request) map[string]any {
		t.Helper()
		out, err := fm.Do(ctx, files.Spec{User: owner, Domain: domain, Request: r})
		if err != nil {
			t.Fatalf("%s: %v", r.Op, err)
		}
		var m map[string]any
		b, _ := json.Marshal(out)
		_ = json.Unmarshal(b, &m)
		return m
	}
	call(files.Request{Op: "upload", Path: "public_html", Name: "hello.php", Upload: "up-realhost1", Data: []byte(`<?php echo "from ", posix_getpwuid(posix_geteuid())['name'];`), Final: true})
	expect(t, "/hello.php", "from "+owner)
	text := call(files.Request{Op: "text", Path: "public_html/hello.php"})
	call(files.Request{Op: "save", Path: "public_html/hello.php", Data: []byte(`<?php echo "edited";`), MTime: int64(text["mtime"].(float64))})
	expect(t, "/hello.php", "edited")
	assertOwner(t, filepath.Join(res.DocumentRoot, "hello.php"), ownerUser.UID)
	del := call(files.Request{Op: "delete", Paths: []string{"public_html/hello.php"}})
	call(files.Request{Op: "trash.restore", IDs: []string{del["ids"].([]any)[0].(string)}})
	expect(t, "/hello.php", "edited")
	// helper 无法读取站点用户无法读取的内容。
	if _, err := fm.Do(ctx, files.Spec{User: owner, Domain: domain, Request: files.Request{Op: "list", Path: "../../../../root"}}); err == nil {
		t.Fatal("the file manager left the site")
	}
	if err := os.Symlink("/root", filepath.Join(filepath.Dir(res.DocumentRoot), "rootlink")); err != nil {
		t.Fatal(err)
	}
	if _, err := fm.Do(ctx, files.Spec{User: owner, Domain: domain, Request: files.Request{Op: "list", Path: "rootlink"}}); err == nil {
		t.Fatal("the file manager followed a link out of the site")
	}
	_ = os.Remove(filepath.Join(filepath.Dir(res.DocumentRoot), "rootlink"))

	// --- SFTP ---
	if _, err := m.Apply(ctx, AccountSpec{Name: acct, User: owner, Domain: domain, Dir: "public_html", Password: pass}); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "SFTP sign-in", func() error {
		_, err := sftp(t, pass, "sftp://127.0.0.1/")
		return err
	})
	// chroot 只显示账户的文件夹。
	top, err := names(sftp(t, pass, "sftp://127.0.0.1/", "-l"))
	if err != nil || top != "public_html" {
		t.Fatalf("chroot lists %q (%v)", top, err)
	}
	if out, err := sftp(t, pass, "sftp://127.0.0.1/etc/passwd"); err == nil {
		t.Fatalf("read /etc/passwd through SFTP: %q", out)
	}
	// 上传内容属于站点用户，并会立即被提供。
	local := filepath.Join(t.TempDir(), "up.php")
	_ = os.WriteFile(local, []byte(`<?php echo "sftp";`), 0o644)
	if out, err := sftp(t, pass, "sftp://127.0.0.1/public_html/up.php", "-T", local); err != nil {
		t.Fatalf("upload: %v %s", err, out)
	}
	assertOwner(t, filepath.Join(res.DocumentRoot, "up.php"), ownerUser.UID)
	expect(t, "/up.php", "sftp")
	if fi, err := os.Stat(filepath.Join(res.DocumentRoot, "up.php")); err != nil || fi.Mode().Perm() != 0o644 {
		t.Fatalf("upload mode %v (%v)", fi.Mode(), err)
	}

	// 被暂停客户的账户会被锁定：密码不再有效。
	if _, err := m.Apply(ctx, AccountSpec{Name: acct, User: owner, Domain: domain, Dir: "public_html", Locked: true}); err != nil {
		t.Fatal(err)
	}
	if out, err := sftp(t, pass, "sftp://127.0.0.1/"); err == nil {
		t.Fatalf("locked account signed in: %q", out)
	}
	if _, err := m.Apply(ctx, AccountSpec{Name: acct, User: owner, Domain: domain, Dir: "public_html"}); err != nil {
		t.Fatal(err)
	}
	if _, err := sftp(t, pass, "sftp://127.0.0.1/"); err != nil {
		t.Fatalf("unlocked account: %v", err)
	}
	// 新密码会替换旧密码。
	if _, err := m.Apply(ctx, AccountSpec{Name: acct, User: owner, Domain: domain, Dir: "public_html", Password: pass + "-2"}); err != nil {
		t.Fatal(err)
	}
	if _, err := sftp(t, pass, "sftp://127.0.0.1/"); err == nil {
		t.Fatal("old password still works")
	}
	if _, err := sftp(t, pass+"-2", "sftp://127.0.0.1/"); err != nil {
		t.Fatalf("new password: %v", err)
	}

	// 使用整个站点文件夹而非 public_html。
	if _, err := m.Apply(ctx, AccountSpec{Name: acct, User: owner, Domain: domain}); err != nil {
		t.Fatal(err)
	}
	top, err = names(sftp(t, pass+"-2", "sftp://127.0.0.1/", "-l"))
	if err != nil || top != domain {
		t.Fatalf("after moving the folder the chroot lists %q (%v)", top, err)
	}

	// 删除账户会保留站点的文件。
	if err := m.Delete(ctx, acct); err != nil {
		t.Fatal(err)
	}
	if _, err := sftp(t, pass+"-2", "sftp://127.0.0.1/"); err == nil {
		t.Fatal("deleted account signed in")
	}
	if _, err := os.Stat(filepath.Join(res.DocumentRoot, "up.php")); err != nil {
		t.Fatal("deleting the account removed site files")
	}
	if _, err := os.Stat(JailRoot + "/" + acct); !os.IsNotExist(err) {
		t.Fatalf("chroot left: %v", err)
	}
}

func sftp(t *testing.T, password, url string, extra ...string) (string, error) {
	t.Helper()
	args := append([]string{"-sS", "--insecure", "--max-time", "20", "-u", acct + ":" + password}, extra...)
	args = append(args, url)
	out, err := exec.Command("curl", args...).CombinedOutput()
	if err != nil {
		return string(out), fmt.Errorf("curl %s: %w: %s", url, err, out)
	}
	return string(out), nil
}

// names 将列表转换为名称，去掉 . 和 ..，以逗号分隔。
func names(out string, err error) (string, error) {
	var keep []string
	for _, n := range strings.Fields(out) {
		if n != "." && n != ".." {
			keep = append(keep, n)
		}
	}
	return strings.Join(keep, ","), err
}

// expect 从本地 Nginx 获取 path 直到其应答为 want；
// 站点的 vhost 会在重载后异步加载。
func expect(t *testing.T, path, want string) {
	t.Helper()
	var got string
	for i := 0; i < 40; i++ {
		req, _ := http.NewRequest("GET", "http://127.0.0.1"+path, nil)
		req.Host = domain
		if resp, err := http.DefaultClient.Do(req); err == nil {
			b, _ := io.ReadAll(resp.Body)
			resp.Body.Close()
			if got = strings.TrimSpace(string(b)); got == want {
				return
			}
		} else {
			got = err.Error()
		}
		time.Sleep(250 * time.Millisecond)
	}
	t.Fatalf("%s answered %q, not %q", path, got, want)
}

func assertOwner(t *testing.T, p string, uid int) {
	t.Helper()
	fi, err := os.Stat(p)
	if err != nil {
		t.Fatal(err)
	}
	if st := fi.Sys().(*syscall.Stat_t); int(st.Uid) != uid {
		t.Fatalf("%s belongs to uid %d, not the site's %d", p, st.Uid, uid)
	}
}

func waitFor(t *testing.T, what string, f func() error) {
	t.Helper()
	var err error
	for i := 0; i < 20; i++ {
		if err = f(); err == nil {
			return
		}
		time.Sleep(500 * time.Millisecond)
	}
	t.Fatalf("%s: %v", what, err)
}
