//go:build realhost

// 此测试会安装真实的数据库服务器、创建数据库和用户、
// 用它们连接、通过 cpx-web 打开 phpMyAdmin 和 Adminer，并
// 带备份地删除一个数据库。它需要 root 权限并会更改
// 机器，因此只在 -tags realhost 下编译：
//
//	sudo CPX_DB_PRODUCT=mysql go test -tags realhost -run TestRealHost ./internal/database
//
// CPX_DB_PRODUCT 为 mysql（默认）、mariadb 或 postgresql。CI 会在
// 移除预装服务器后，在临时 runner 上运行它。
package database

import (
	"compress/gzip"
	"context"
	"crypto/tls"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/cookiejar"
	"os"
	"os/exec"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

const realPassword = "Secret-password-42"

func hasSystemd() bool {
	b, err := os.ReadFile("/proc/1/comm")
	return err == nil && strings.TrimSpace(string(b)) == "systemd"
}

// serviceHost 是真实系统。在 systemd 不是 PID 1 的地方
// （容器），它自己启动和重载守护进程。
type serviceHost struct {
	host.System
}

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
	switch verb {
	case "start", "restart", "reload", "reload-or-restart", "is-active", "stop":
	default:
		return "", nil
	}
	if verb == "reload-or-restart" {
		verb = "reload"
	}
	if v, ok := strings.CutPrefix(unit, "postgresql@"); ok {
		v = strings.TrimSuffix(v, "-main")
		if verb == "is-active" {
			verb = "status"
		}
		if verb == "start" {
			if _, err := h.sh(ctx, "pg_ctlcluster "+v+" main status"); err == nil {
				return "", nil
			}
		}
		return h.sh(ctx, "pg_ctlcluster "+v+" main "+verb)
	}
	switch unit {
	case "mysql", "mariadb":
		if verb == "is-active" {
			verb = "status"
		}
		return h.sh(ctx, "service "+unit+" "+verb)
	case WebUnit:
		running := "test -f /run/cpx-web.pid && kill -0 $(cat /run/cpx-web.pid)"
		switch verb {
		case "is-active":
			return h.sh(ctx, running)
		case "reload", "restart":
			if _, err := h.sh(ctx, running); err == nil {
				return h.sh(ctx, "nginx -c "+webConf+" -s reload && sleep 1")
			}
		case "stop":
			return h.sh(ctx, "nginx -c "+webConf+" -s quit")
		case "start":
			if _, err := h.sh(ctx, running); err == nil {
				return "", nil
			}
		}
		return h.sh(ctx, "nginx -c "+webConf)
	case PHPUnit:
		pid := "/run/cpx-php/php-fpm.pid"
		running := "test -f " + pid + " && kill -0 $(cat " + pid + ")"
		switch verb {
		case "is-active":
			return h.sh(ctx, running)
		case "reload":
			if _, err := h.sh(ctx, running); err == nil {
				return h.sh(ctx, "kill -USR2 $(cat "+pid+")")
			}
		case "stop", "restart":
			_, _ = h.sh(ctx, "kill $(cat "+pid+") && sleep 1")
			if verb == "stop" {
				return "", nil
			}
		case "start":
			if _, err := h.sh(ctx, running); err == nil {
				return "", nil
			}
		}
		unitFile, err := os.ReadFile(phpUnitFile)
		if err != nil {
			return "", err
		}
		start := regexp.MustCompile(`(?m)^ExecStart=(.*)$`).FindSubmatch(unitFile)
		return h.sh(ctx, "install -d -m 0755 /run/cpx-php && ("+string(start[1])+" </dev/null >/dev/null 2>&1 &) && sleep 1")
	}
	return "", nil
}

// client 以数据库用户身份通过 TCP 运行查询。
func client(server, addr, user, password, db, query string) (string, error) {
	var cmd *exec.Cmd
	if server == MySQL {
		cmd = exec.Command("mysql", "--batch", "--skip-column-names", "-h", addr, "-u", user, db, "-e", query)
		cmd.Env = append(os.Environ(), "MYSQL_PWD="+password)
	} else {
		cmd = exec.Command("psql", "-X", "-q", "-A", "-t", "-v", "ON_ERROR_STOP=1",
			"host="+addr+" user="+user+" dbname="+db+" connect_timeout=5", "-c", query)
		cmd.Env = append(os.Environ(), "PGPASSWORD="+password)
	}
	out, err := cmd.CombinedOutput()
	if err != nil {
		return string(out), errors.New(strings.TrimSpace(string(out)))
	}
	return strings.TrimSpace(string(out)), nil
}

// publicIP 是本机的一个非回环地址。
func publicIP(t *testing.T) string {
	addrs, err := net.InterfaceAddrs()
	if err != nil {
		t.Fatal(err)
	}
	for _, a := range addrs {
		if n, ok := a.(*net.IPNet); ok && n.IP.To4() != nil && !n.IP.IsLoopback() {
			return n.IP.String()
		}
	}
	t.Skip("no non-loopback IPv4 address")
	return ""
}

func TestRealHost(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	product := os.Getenv("CPX_DB_PRODUCT")
	if product == "" {
		product = MySQL
	}
	h := serviceHost{}
	m := NewManager(h)
	ctx := context.Background()

	res, err := m.Install(ctx, InstallSpec{Product: product})
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("install: %+v", res)
	server := res.Server
	if st := m.Status(ctx).Servers[server]; !st.Running || st.Product != product {
		t.Fatalf("status = %+v", st)
	}
	// 再次安装会修复问题，且不做任何更改。
	if _, err := m.Install(ctx, InstallSpec{Product: product}); err != nil {
		t.Fatal(err)
	}
	if server == MySQL {
		other := MariaDB
		if product == MariaDB {
			other = MySQL
		}
		var verr *ValidationError
		if _, err := m.Install(ctx, InstallSpec{Product: other}); !errors.As(err, &verr) {
			t.Fatalf("installing %s next to %s: %v", other, product, err)
		}
	}

	const (
		shop    = "acme_shop"
		blog    = "acme_blog"
		app     = "acme_app"
		reader  = "acme_reader"
		outside = "acme_remote"
	)
	if os.Getenv("CPX_KEEP") == "" {
		t.Cleanup(func() {
			ctx := context.Background()
			for _, u := range []string{app, reader, outside} {
				_, _ = m.DeleteUser(ctx, UserRef{Server: server, Name: u})
			}
			for _, d := range []string{shop, blog} {
				_, _ = m.DeleteDatabase(ctx, DeleteSpec{Server: server, Name: d})
			}
		})
	}
	for _, d := range []string{shop, blog} {
		if _, err := m.CreateDatabase(ctx, DatabaseSpec{Server: server, Name: d, Site: "acme.test"}); err != nil {
			t.Fatal(err)
		}
	}
	// 再次创建也可以。
	if _, err := m.CreateDatabase(ctx, DatabaseSpec{Server: server, Name: shop, Site: "acme.test"}); err != nil {
		t.Fatal(err)
	}
	if got := m.Sites()[shop]; got != "acme.test" {
		t.Fatalf("site of %s = %q", shop, got)
	}

	users := []UserSpec{
		{Server: server, Name: app, Password: realPassword, Grants: []Grant{{shop, AccessAll}, {blog, AccessAll}}},
		{Server: server, Name: reader, Password: realPassword, Grants: []Grant{{shop, AccessReadOnly}}},
	}
	for _, u := range users {
		if _, err := m.ApplyUser(ctx, u); err != nil {
			t.Fatal(err)
		}
	}

	// owner 创建一张表；只读用户可读取但不能
	// 写入；任何人都无法访问未被授予的数据库。
	for _, addr := range []string{"127.0.0.1", "localhost"} {
		if server == PostgreSQL && addr == "localhost" {
			continue
		}
		if _, err := client(server, addr, app, realPassword, shop, "SELECT 1"); err != nil {
			t.Fatalf("%s via %s: %v", app, addr, err)
		}
	}
	if _, err := client(server, "127.0.0.1", app, realPassword, shop,
		"CREATE TABLE 产品 (id INT PRIMARY KEY, 名称 VARCHAR(40)); INSERT INTO 产品 VALUES (1, '铅笔'), (2, '笔记本');"); err != nil {
		t.Fatal(err)
	}
	if out, err := client(server, "127.0.0.1", reader, realPassword, shop, "SELECT 名称 FROM 产品 WHERE id = 2"); err != nil || out != "笔记本" {
		t.Fatalf("read-only select: %q %v", out, err)
	}
	if _, err := client(server, "127.0.0.1", reader, realPassword, shop, "INSERT INTO 产品 VALUES (3, '橡皮')"); err == nil {
		t.Fatal("read-only user could insert")
	}
	if _, err := client(server, "127.0.0.1", reader, realPassword, blog, "SELECT 1"); err == nil {
		t.Fatal("read-only user reached a database it was not given")
	}
	if _, err := client(server, "127.0.0.1", app, "wrong-password", shop, "SELECT 1"); err == nil {
		t.Fatal("wrong password accepted")
	}

	// 新密码可用，旧密码停止可用。
	users[0].Password = realPassword + "-new"
	if _, err := m.ApplyUser(ctx, users[0]); err != nil {
		t.Fatal(err)
	}
	if _, err := client(server, "127.0.0.1", app, realPassword, shop, "SELECT 1"); err == nil {
		t.Fatal("old password still works")
	}
	if _, err := client(server, "127.0.0.1", app, users[0].Password, shop, "SELECT COUNT(*) FROM 产品"); err != nil {
		t.Fatal(err)
	}

	// 列表包含带大小的数据库以及用户。
	l, err := m.List(ctx, server)
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("list: %+v", l)
	var found bool
	for _, d := range l.Databases {
		if d.Name == shop {
			found = d.Size > 0 && d.Tables == 1
		}
	}
	if !found {
		t.Fatalf("%s missing or empty in %+v", shop, l.Databases)
	}
	for _, u := range []string{app, reader} {
		if !slices.ContainsFunc(l.Users, func(i UserInfo) bool { return i.Name == u }) {
			t.Fatalf("user %s missing in %+v", u, l.Users)
		}
	}

	// 远程访问：只有当某个用户可以从别处连接时，
	// 服务器才对外监听。
	ip := publicIP(t)
	if _, err := client(server, ip, app, users[0].Password, shop, "SELECT 1"); err == nil {
		t.Fatal("reachable from outside before remote access")
	}
	remote := UserSpec{Server: server, Name: outside, Password: realPassword, Hosts: []string{AnyHost}, Grants: []Grant{{shop, AccessReadWrite}}}
	if _, err := m.ApplyUser(ctx, remote); err != nil {
		t.Fatal(err)
	}
	// 不指定密码而添加另一个主机时，保留该用户的密码。
	remote.Password, remote.Hosts = "", []string{AnyHost, "10.8.0.0/24"}
	if _, err := m.ApplyUser(ctx, remote); err != nil {
		t.Fatal(err)
	}
	if !m.Status(ctx).Servers[server].Remote {
		t.Fatal("status does not show remote access")
	}
	if out, err := client(server, ip, outside, realPassword, shop, "SELECT COUNT(*) FROM 产品"); err != nil || out != "2" {
		p, _ := m.installedProduct(server)
		conf, _ := os.ReadFile(p.conf)
		listen, _ := exec.Command("ss", "-ltnp").CombinedOutput()
		t.Fatalf("remote connection: %q %v\nconfig:\n%s\nlistening:\n%s", out, err, conf, listen)
	}
	if _, err := client(server, ip, app, users[0].Password, shop, "SELECT 1"); err == nil {
		t.Fatal("a local-only user connected from outside")
	}
	remote.Hosts = nil
	if _, err := m.ApplyUser(ctx, remote); err != nil {
		t.Fatal(err)
	}
	if _, err := client(server, ip, outside, realPassword, shop, "SELECT 1"); err == nil {
		t.Fatal("still reachable from outside after remote access was turned off")
	}
	if _, err := client(server, "127.0.0.1", outside, realPassword, shop, "SELECT 1"); err != nil {
		t.Fatal(err)
	}

	// 一次性登录到 Web 管理器。
	ms, err := m.SetupManager(ctx, ManagerSpec{Port: DefaultPort})
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("manager: %+v", ms)
	login, err := m.Login(ctx, LoginSpec{Server: server, Database: shop})
	if err != nil {
		t.Fatal(err)
	}
	link := "https://127.0.0.1:" + strconv.Itoa(login.Port) + login.Path
	jar, _ := cookiejar.New(nil)
	hc := &http.Client{Jar: jar, Timeout: 30 * time.Second, Transport: &http.Transport{TLSClientConfig: &tls.Config{InsecureSkipVerify: true}}}
	get := func(u string) (int, string) {
		t.Helper()
		var resp *http.Response
		var err error
		for i := 0; i < 20; i++ {
			if resp, err = hc.Get(u); err == nil {
				break
			}
			time.Sleep(500 * time.Millisecond)
		}
		if err != nil {
			t.Fatal(err)
		}
		defer resp.Body.Close()
		b, _ := io.ReadAll(resp.Body)
		return resp.StatusCode, string(b)
	}
	code, body := get(link)
	if code != http.StatusOK || !strings.Contains(body, "产品") {
		t.Fatalf("%s sign-in: %d\n%s", login.Tool, code, body)
	}
	// 该链接只能使用一次。
	jar2, _ := cookiejar.New(nil)
	hc.Jar = jar2
	if code, body := get(link); code != http.StatusForbidden || !strings.Contains(body, "会话无效") {
		t.Fatalf("second use of the link: %d\n%s", code, body)
	}
	hc.Jar = jar

	// 面板端口分两步迁移：先同时监听新旧端口，
	// 再只监听新端口；登录仍然可用。
	dial := func(port int) bool {
		for i := 0; i < 20; i++ {
			c, err := net.DialTimeout("tcp", "127.0.0.1:"+strconv.Itoa(port), time.Second)
			if err == nil {
				c.Close()
				return true
			}
			time.Sleep(250 * time.Millisecond)
		}
		return false
	}
	if _, err := m.SetWebPorts(ctx, WebPortsSpec{Ports: []int{9443, DefaultPort}}); err != nil {
		t.Fatal(err)
	}
	if !dial(9443) || !dial(DefaultPort) {
		t.Fatal("cpx-web does not listen on both ports during a port change")
	}
	if _, err := m.SetWebPorts(ctx, WebPortsSpec{Ports: []int{9443}}); err != nil {
		t.Fatal(err)
	}
	if !dial(9443) {
		t.Fatal("cpx-web does not listen on the new port")
	}
	time.Sleep(time.Second)
	if c, err := net.DialTimeout("tcp", "127.0.0.1:"+strconv.Itoa(DefaultPort), time.Second); err == nil {
		c.Close()
		t.Fatal("cpx-web still listens on the old port")
	}
	login2, err := m.Login(ctx, LoginSpec{Server: server, Database: shop})
	if err != nil || login2.Port != 9443 {
		t.Fatalf("sign-in after the port change: %+v, %v", login2, err)
	}
	if code, _ := get("https://127.0.0.1:9443" + login2.Path); code != http.StatusOK {
		t.Fatalf("sign-in on the new port: %d", code)
	}
	if _, err := m.SetWebPorts(ctx, WebPortsSpec{Ports: []int{DefaultPort}}); err != nil {
		t.Fatal(err)
	}

	// 带备份的删除会保留一份转储、移除数据库，并保留
	// 用户的其他授权。
	del, err := m.DeleteDatabase(ctx, DeleteSpec{Server: server, Name: shop, Backup: true})
	if err != nil {
		t.Fatal(err)
	}
	f, err := os.Open(del.Backup)
	if err != nil {
		t.Fatal(err)
	}
	zr, err := gzip.NewReader(f)
	if err != nil {
		t.Fatal(err)
	}
	dump, _ := io.ReadAll(zr)
	f.Close()
	if !strings.Contains(string(dump), "产品") || !strings.Contains(string(dump), "笔记本") {
		t.Fatalf("backup %s does not hold the data:\n%.2000s", del.Backup, dump)
	}
	if _, err := client(server, "127.0.0.1", app, users[0].Password, shop, "SELECT 1"); err == nil {
		t.Fatal("deleted database still reachable")
	}
	if _, err := client(server, "127.0.0.1", app, users[0].Password, blog, "SELECT 1"); err != nil {
		t.Fatalf("other grant lost: %v", err)
	}
	if _, ok := m.Sites()[shop]; ok {
		t.Fatal("deleted database still mapped to its site")
	}

	// 已删除的用户无法登录。
	if _, err := m.DeleteUser(ctx, UserRef{Server: server, Name: reader}); err != nil {
		t.Fatal(err)
	}
	if _, err := client(server, "127.0.0.1", reader, realPassword, blog, "SELECT 1"); err == nil {
		t.Fatal("deleted user still connects")
	}

	// 登录用户会过期。
	if _, err := m.Login(ctx, LoginSpec{Server: server, Database: blog}); err != nil {
		t.Fatal(err)
	}
	m.now = func() time.Time { return time.Now().Add(SessionTTL + time.Minute) }
	m.Sweep(ctx)
	st, err := m.loadState()
	if err != nil {
		t.Fatal(err)
	}
	if len(st.Sessions) != 0 {
		t.Fatalf("sessions after sweep: %+v", st.Sessions)
	}
}
