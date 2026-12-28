//go:build realhost

// 本测试将真实站点（文件、MySQL 数据库和邮箱）备份到本地磁盘、兼容 S3 的
// 存储和 SFTP 服务器，销毁该站点，再从每一处恢复它。它需要 root 并会改动
// 机器，因此仅在 -tags realhost 下编译：
//
//	sudo CPX_S3_ENDPOINT=http://127.0.0.1:9000 CPX_S3_ACCESS_KEY=... CPX_S3_SECRET_KEY=... \
//	    go test -tags realhost -run TestRealHost ./internal/backup
//
// 未设置 CPX_S3_ENDPOINT 时，S3 副本会发送到进程内的模拟服务；CI 运行
// moto 的 S3 服务器。SFTP 目标是本机自带的 sshd，以本地 "cpxbak" 账户登录。
package backup

import (
	"context"
	"errors"
	"fmt"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

const (
	realDomain   = "backup-test.example"
	realUser     = "backup"
	realDB       = "backup_shop"
	realDBUser   = "backup_app"
	realPassword = "Secret-password-42"
	sftpAccount  = "cpxbak"
)

func hasSystemd() bool {
	b, err := os.ReadFile("/proc/1/comm")
	return err == nil && strings.TrimSpace(string(b)) == "systemd"
}

// serviceHost 是真实的系统。当 systemd 不是 PID 1（容器中）时，它自行
// 启动并重载 Nginx、PHP-FPM 和 MySQL。
type serviceHost struct{ host.System }

func (h serviceHost) sh(ctx context.Context, script string) (string, error) {
	return h.System.Run(ctx, host.Command{Name: "sh", Args: []string{"-c", script}})
}

func (h serviceHost) Run(ctx context.Context, c host.Command) (string, error) {
	if c.Name != "systemctl" || hasSystemd() {
		return h.System.Run(ctx, c)
	}
	if len(c.Args) < 2 {
		return "", nil
	}
	verb, unit := c.Args[0], c.Args[len(c.Args)-1]
	switch {
	case unit == "nginx":
		if verb == "is-active" || verb == "start" {
			return h.sh(ctx, "test -f /run/nginx.pid && kill -0 $(cat /run/nginx.pid) || nginx")
		}
		return h.sh(ctx, "nginx -s reload")
	case strings.HasPrefix(unit, "php") && strings.HasSuffix(unit, "-fpm"):
		ver := strings.TrimSuffix(strings.TrimPrefix(unit, "php"), "-fpm")
		pid := "/run/php/php" + ver + "-fpm.pid"
		return h.sh(ctx, "if test -f "+pid+" && kill -0 $(cat "+pid+"); then kill -USR2 $(cat "+pid+"); else php-fpm"+ver+"; fi")
	case unit == "mysql" || unit == "mariadb":
		switch verb {
		case "is-active":
			verb = "status"
		case "reload-or-restart":
			verb = "restart"
		case "start", "restart", "reload", "stop":
		default:
			return "", nil
		}
		return h.sh(ctx, "service "+unit+" "+verb)
	}
	return "", nil
}

func run(t *testing.T, name string, args ...string) string {
	t.Helper()
	out, err := exec.Command(name, args...).CombinedOutput()
	if err != nil {
		t.Fatalf("%s %s: %v\n%s", name, strings.Join(args, " "), err, out)
	}
	return strings.TrimSpace(string(out))
}

// asUser 以某个账户身份写入文件，与该账户自身的进程所做的相同。
func asUser(t *testing.T, user, file, content string) {
	t.Helper()
	cmd := exec.Command("runuser", "-u", user, "--", "sh", "-c", `mkdir -p "$(dirname "$1")" && cat > "$1"`, "sh", file)
	cmd.Stdin = strings.NewReader(content)
	if out, err := cmd.CombinedOutput(); err != nil {
		t.Fatalf("writing %s as %s: %v\n%s", file, user, err, out)
	}
}

func sqlAs(user, password, query string) (string, error) {
	cmd := exec.Command("mysql", "--batch", "--skip-column-names", "-h", "127.0.0.1", "-u", user, realDB, "-e", query)
	cmd.Env = append(os.Environ(), "MYSQL_PWD="+password)
	out, err := cmd.CombinedOutput()
	if err != nil {
		return "", errors.New(strings.TrimSpace(string(out)))
	}
	return strings.TrimSpace(string(out)), nil
}

// s3Spec 设置时指向 CPX_S3_ENDPOINT 处的服务器，否则指向模拟服务。
func s3Spec(t *testing.T) TargetSpec {
	t.Helper()
	spec := TargetSpec{Type: "s3", Prefix: "cpx/realhost", Bucket: "cpx-backup", Region: "us-east-1", PathStyle: true,
		Endpoint: os.Getenv("CPX_S3_ENDPOINT"), AccessKey: os.Getenv("CPX_S3_ACCESS_KEY"), SecretKey: os.Getenv("CPX_S3_SECRET_KEY")}
	if spec.Endpoint == "" {
		t.Log("CPX_S3_ENDPOINT is not set; using an in-process S3")
		srv := httptest.NewServer(&fakeS3{objects: map[string][]byte{}, parts: map[string]map[string][]byte{}})
		t.Cleanup(srv.Close)
		spec.Endpoint, spec.Bucket, spec.AccessKey, spec.SecretKey = srv.URL, "backup", "AK", "SK"
		return spec
	}
	// 服务器初始为空：创建 bucket。
	s, err := newS3(spec, nil)
	if err != nil {
		t.Fatal(err)
	}
	resp, err := s.do(context.Background(), "PUT", "", nil, nil, 0, "", nil)
	var se *s3Error
	if err != nil && !(errors.As(err, &se) && se.Status == 409) {
		t.Fatalf("creating the bucket: %v", err)
	}
	if resp != nil {
		resp.Body.Close()
	}
	return spec
}

// sftpSpec 以拥有 agent 密钥的本地账户登录本机的 sshd。
func sftpSpec(t *testing.T, m *Manager) TargetSpec {
	t.Helper()
	if _, err := os.Stat("/usr/sbin/sshd"); err != nil {
		t.Fatal("openssh-server is not installed")
	}
	if err := exec.Command("id", sftpAccount).Run(); err != nil {
		run(t, "useradd", "--create-home", "--shell", "/bin/sh", sftpAccount)
		// 被锁定的账户（没有密码）无法使用密钥登录。
		run(t, "usermod", "-p", "*", sftpAccount)
	}
	if exec.Command("sh", "-c", "ss -ltn | grep -q ':22 '").Run() != nil {
		run(t, "sh", "-c", "mkdir -p /run/sshd && ssh-keygen -A >/dev/null && /usr/sbin/sshd")
		time.Sleep(time.Second)
	}
	key, err := m.PublicKey()
	if err != nil {
		t.Fatal(err)
	}
	home := "/home/" + sftpAccount
	asUser(t, sftpAccount, home+"/.ssh/authorized_keys", key+"\n")
	run(t, "chmod", "700", home+"/.ssh")
	run(t, "chmod", "600", home+"/.ssh/authorized_keys")
	return TargetSpec{Type: "sftp", Prefix: "backupler/realhost", Host: "127.0.0.1", Port: 22, User: sftpAccount}
}

// destroy 删除站点、其账户、数据库、数据库用户和邮箱，与在面板中删除站点
// 的做法相同。
func destroy(t *testing.T, sites *site.Manager, db *database.Manager) {
	t.Helper()
	ctx := context.Background()
	if _, err := sites.Delete(ctx, site.DeleteSpec{Domain: realDomain, User: realUser, RemoveFiles: true, RemoveUser: true}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.DeleteUser(ctx, database.UserRef{Server: database.MySQL, Name: realDBUser}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.DeleteDatabase(ctx, database.DeleteSpec{Server: database.MySQL, Name: realDB}); err != nil {
		t.Fatal(err)
	}
	if err := os.RemoveAll(vmailDir + "/" + realDomain); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat("/home/" + realUser); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("the account's home survived deleting the site")
	}
	if _, err := sqlAs(realDBUser, realPassword, "SELECT 1"); err == nil {
		t.Fatal("the database user survived")
	}
}

// verify 检查每个部分都已恢复，内容与所有者均正确。
func verify(t *testing.T, web string) {
	t.Helper()
	b, err := os.ReadFile(web + "/public_html/index.php")
	if err != nil || string(b) != "<?php echo '备份 v1';" {
		t.Fatalf("index.php = %q, %v", b, err)
	}
	if _, err := os.Stat(web + "/public_html/after-backup.php"); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("a file added after the backup survived the restore")
	}
	if owner := run(t, "stat", "-c", "%U", web+"/public_html/uploads/logo.png"); owner != realUser {
		t.Fatalf("logo.png is owned by %s", owner)
	}
	if b, err := os.ReadFile("/home/" + realUser + "/笔记.txt"); err != nil || string(b) != "账户自己的文件" {
		t.Fatalf("home file = %q, %v", b, err)
	}
	// 用户使用旧密码登录并看到这些行。
	out, err := sqlAs(realDBUser, realPassword, "SELECT 名称 FROM 产品 ORDER BY id")
	if err != nil || out != "铅笔\n笔记本" {
		t.Fatalf("database rows = %q, %v", out, err)
	}
	mail := vmailDir + "/" + realDomain + "/info/Maildir/cur/1700000000.M1.eml"
	if b, err := os.ReadFile(mail); err != nil || !strings.Contains(string(b), "Subject: 你好") {
		t.Fatalf("mail = %q, %v", b, err)
	}
	if owner := run(t, "stat", "-c", "%U", mail); owner != vmailUser {
		t.Fatalf("the message is owned by %s", owner)
	}
}

func TestRealHost(t *testing.T) {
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
	if _, err := db.Install(ctx, database.InstallSpec{Product: database.MySQL}); err != nil {
		t.Fatal(err)
	}
	m := NewManager(h, db, laravel.NewManager(h))

	// 邮件服务器将邮箱保存在 /var/vmail 下，所有者为 vmail。
	if err := exec.Command("id", vmailUser).Run(); err != nil {
		run(t, "useradd", "--system", "--home-dir", vmailDir, "--shell", "/usr/sbin/nologin", vmailUser)
	}
	run(t, "install", "-d", "-o", vmailUser, "-g", vmailUser, "-m", "0750", vmailDir)

	setup := func() string {
		res, err := sites.Apply(ctx, site.Spec{Domain: realDomain, User: realUser, PHPVersion: php})
		if err != nil {
			t.Fatal(err)
		}
		return filepath.Dir(res.DocumentRoot)
	}
	t.Cleanup(func() {
		_, _ = sites.Delete(context.Background(), site.DeleteSpec{Domain: realDomain, User: realUser, RemoveFiles: true, RemoveUser: true})
		_, _ = db.DeleteUser(context.Background(), database.UserRef{Server: database.MySQL, Name: realDBUser})
		_, _ = db.DeleteDatabase(context.Background(), database.DeleteSpec{Server: database.MySQL, Name: realDB})
		_ = os.RemoveAll(vmailDir + "/" + realDomain)
	})
	web := setup()
	asUser(t, realUser, web+"/public_html/index.php", "<?php echo '备份 v1';")
	asUser(t, realUser, web+"/public_html/uploads/logo.png", "图片数据")
	asUser(t, realUser, "/home/"+realUser+"/笔记.txt", "账户自己的文件")
	if _, err := db.CreateDatabase(ctx, database.DatabaseSpec{Server: database.MySQL, Name: realDB, Site: realDomain}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.ApplyUser(ctx, database.UserSpec{Server: database.MySQL, Name: realDBUser, Password: realPassword, Grants: []database.Grant{{Database: realDB, Access: database.AccessAll}}}); err != nil {
		t.Fatal(err)
	}
	if _, err := sqlAs(realDBUser, realPassword, "CREATE TABLE 产品 (id INT PRIMARY KEY, 名称 VARCHAR(40)); INSERT INTO 产品 VALUES (1, '铅笔'), (2, '笔记本')"); err != nil {
		t.Fatal(err)
	}
	maildir := vmailDir + "/" + realDomain + "/info/Maildir"
	run(t, "install", "-d", "-o", vmailUser, "-g", vmailUser, "-m", "0700", vmailDir+"/"+realDomain, vmailDir+"/"+realDomain+"/info", maildir, maildir+"/cur", maildir+"/new", maildir+"/tmp")
	asUser(t, vmailUser, maildir+"/cur/1700000000.M1.eml", "From: a@example.com\nSubject: 你好\n\n这封邮件应从备份中恢复。\n")

	targets := map[string]*TargetSpec{"local": nil}
	s3 := s3Spec(t)
	targets["s3"] = &s3
	sftp := sftpSpec(t, m)
	targets["sftp"] = &sftp
	for name, tg := range targets {
		if tg == nil {
			continue
		}
		res, err := m.TestTarget(ctx, *tg)
		if err != nil || !res.OK {
			t.Fatalf("testing the %s target: %+v %v", name, res, err)
		}
		if tg.Type == "sftp" {
			if !strings.HasPrefix(res.HostKey, "ssh-") {
				t.Fatalf("the SFTP host key was not learned: %+v", res)
			}
			tg.HostKey = res.HostKey
		}
	}

	item := ItemSpec{
		Name:          realDomain,
		Site:          &SiteRef{Domain: realDomain, User: realUser},
		Home:          true,
		Databases:     []DatabaseRef{{Server: database.MySQL, Name: realDB}},
		DatabaseUsers: []database.UserRef{{Server: database.MySQL, Name: realDBUser}},
		Mail:          true,
		Meta:          []byte(`{"version":1}`),
	}
	const passphrase = "realhost-backup-password"
	for _, name := range []string{"local", "s3", "sftp"} {
		t.Run(name, func(t *testing.T) {
			key := "real-" + name
			spec := CreateSpec{Key: key, Run: "run-" + key, Scope: "site", Server: "realhost", Items: []ItemSpec{item}, Target: targets[name]}
			if spec.Target != nil {
				spec.Passphrase = passphrase
			}
			res, err := m.Create(ctx, spec)
			if err != nil {
				t.Fatal(err)
			}
			if ir := res.Items[0]; ir.Error != "" || res.RemoteError != "" || ir.Parts["files"] == 0 || ir.Parts["home"] == 0 || ir.Parts["databases"] == 0 || ir.Parts["mail"] == 0 {
				t.Fatalf("backup to %s: %+v", name, res)
			}
			if spec.Target != nil {
				if res.Local || !res.Remote || !res.Encrypted {
					t.Fatalf("the %s backup should be remote and encrypted only: %+v", name, res)
				}
				if m.exists(setDir(key)) {
					t.Fatal("the local copy was kept")
				}
				// 目标上的内容在没有口令时无法读取。
				found, err := m.Scan(ctx, spec.Target)
				if err != nil || !slices.ContainsFunc(found, func(f Found) bool { return f.Descriptor != nil && f.Descriptor.Key == key && f.Encrypted }) {
					t.Fatalf("scan of %s: %+v %v", name, found, err)
				}
			}

			// 备份之后再做改动，然后删除站点。
			asUser(t, realUser, web+"/public_html/after-backup.php", "<?php evil();")
			if _, err := sqlAs(realDBUser, realPassword, "DELETE FROM 产品"); err != nil {
				t.Fatal(err)
			}
			destroy(t, sites, db)

			// 与面板的做法一致：先重新创建站点，再恢复。
			if got := setup(); got != web {
				t.Fatalf("web dir %s, want %s", got, web)
			}
			rr, err := m.Restore(ctx, RestoreSpec{
				Run:           "restore-" + key,
				Chain:         []ChainRef{{Key: key, Name: realDomain, Target: spec.Target}},
				Passphrase:    spec.Passphrase,
				Parts:         []string{"files", "home", "databases", "mail"},
				Site:          SiteRef{Domain: realDomain, User: realUser},
				Databases:     item.Databases,
				DatabaseUsers: []database.UserSpec{{Server: database.MySQL, Name: realDBUser, Grants: []database.Grant{{Database: realDB, Access: database.AccessAll}}}},
			})
			if err != nil {
				log, _ := m.ReadRun("restore-"+key, 0)
				t.Fatalf("restore from %s: %v\n%s", name, err, log.Data)
			}
			if !slices.Equal(rr.Restored, []string{"files", "home", "databases", "mail"}) {
				t.Fatalf("restored %v, skipped %v", rr.Restored, rr.Skipped)
			}
			verify(t, web)

			// 恢复后的站点会再次对外提供服务。
			out, err := exec.Command("curl", "-sS", "-H", "Host: "+realDomain, "http://127.0.0.1/").CombinedOutput()
			if err != nil || !regexp.MustCompile(`备份 v1`).Match(out) {
				t.Fatalf("site after restore: %s %v", out, err)
			}

			// 错误的口令会被拒绝，而不会被当作垃圾数据恢复。
			if spec.Target != nil {
				if err := os.RemoveAll(setDir(key)); err != nil {
					t.Fatal(err)
				}
				_, err := m.Restore(ctx, RestoreSpec{Chain: []ChainRef{{Key: key, Name: realDomain, Target: spec.Target}}, Passphrase: "wrong-password-123", Parts: []string{"files"}, Site: SiteRef{Domain: realDomain, User: realUser}})
				if err == nil {
					t.Fatal("a wrong passphrase restored the backup")
				}
				verify(t, web)
			}
			if _, err := m.Delete(ctx, DeleteSpec{Key: key, Local: true, Target: spec.Target}); err != nil {
				t.Fatal(err)
			}
			if spec.Target != nil {
				found, _ := m.Scan(ctx, spec.Target)
				if slices.ContainsFunc(found, func(f Found) bool { return f.Descriptor != nil && f.Descriptor.Key == key }) {
					t.Fatalf("deleting left %s on the target", key)
				}
			}
			fmt.Fprintf(os.Stderr, "✓ %s: backed up, destroyed and restored\n", name)
		})
	}
}
