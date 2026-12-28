package mail

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

const hash = "{SHA512-CRYPT}$6$abcdefgh$0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijklmnopqrstuv"

type dovecotVersionHost struct {
	*host.Simulator
	version string
}

func (h *dovecotVersionHost) Run(ctx context.Context, c host.Command) (string, error) {
	out, err := h.Simulator.Run(ctx, c)
	if c.String() == "dovecot --version" && err == nil {
		return h.version, nil
	}
	return out, err
}

func newTestDovecot(t *testing.T, version string) (*Manager, *host.Simulator) {
	t.Helper()
	sim, err := host.NewSimulator(t.TempDir(), "8.3")
	if err != nil {
		t.Fatal(err)
	}
	h := &dovecotVersionHost{Simulator: sim, version: version}
	m := NewManager(h, "www-data")
	m.sim = true
	return m, sim
}

func newTest(t *testing.T) (*Manager, *host.Simulator) {
	t.Helper()
	return newTestDovecot(t, "2.3.19.1 (7d74c76d6)\n")
}

func setUp(t *testing.T, m *Manager) {
	t.Helper()
	if _, err := m.Setup(context.Background(), SetupSpec{Hostname: "mail.example.net", HourlyLimit: 500, Webmail: true}); err != nil {
		t.Fatal(err)
	}
}

func read(t *testing.T, sim *host.Simulator, abs string) string {
	t.Helper()
	b, err := os.ReadFile(sim.Path(abs))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func contains(t *testing.T, what, got string, want ...string) {
	t.Helper()
	for _, w := range want {
		if !strings.Contains(got, w) {
			t.Errorf("%s does not contain %q:\n%s", what, w, got)
		}
	}
}

func domainSpec() DomainSpec {
	return DomainSpec{
		Domain:     "example.com",
		SpamFilter: true,
		Mailboxes: []Mailbox{
			{Name: "info", PasswordHash: hash, QuotaMB: 1024},
			{Name: "ali", PasswordHash: hash, ForwardTo: []string{"ali@gmail.com"}, KeepCopy: true},
		},
		Aliases:  []Alias{{Name: "sales", To: []string{"info@example.com", "ali@example.com"}}},
		CatchAll: []string{"info@example.com"},
	}
}

func TestDomainOperationsNeedSetup(t *testing.T) {
	m, _ := newTest(t)
	if _, err := m.ApplyDomain(context.Background(), domainSpec()); !errors.Is(err, ErrNotSetUp) {
		t.Fatalf("err = %v, want ErrNotSetUp", err)
	}
	if st := m.Status(context.Background()); st.Installed || st.Configured || st.Running {
		t.Fatalf("status before setup = %+v", st)
	}
}

func TestSetupInstallsConfiguresAndStarts(t *testing.T) {
	m, sim := newTest(t)
	ctx := context.Background()
	res, err := m.Setup(ctx, SetupSpec{Hostname: "mail.example.net", HourlyLimit: 500, Webmail: true})
	if err != nil {
		t.Fatal(err)
	}
	if !res.Installed || !res.Changed || res.Webmail != "https://mail.example.net/" {
		t.Fatalf("result = %+v", res)
	}
	for _, c := range []string{
		"debconf-set-selections",
		"apt-get install -y -q --no-install-recommends postfix dovecot-core",
		"useradd --system --user-group --no-create-home --home-dir /var/vmail",
		"useradd --system --user-group --no-create-home --home-dir /var/lib/cpx/webmail",
		"postfix check", "doveconf -n", "rspamadm configtest",
		"sievec /etc/dovecot/cpx/sieve/spam.sieve",
		"runuser -u cpx-webmail -- sqlite3 /var/lib/cpx/webmail/data/roundcube.db",
		"apt-get install -y -q --no-install-recommends php8.3-fpm php8.3-cli php8.3-intl php8.3-mbstring php8.3-xml",
		"runuser -u cpx-webmail -- env ROUNDCUBE_CONFIG_DIR=/etc/cpx/webmail /usr/bin/php8.3 /usr/share/roundcube/bin/updatedb.sh",
		"php-fpm8.3 -t", "nginx -t",
		"systemctl daemon-reload",
		"systemctl enable redis-server@cpx-mail rspamd dovecot postfix",
		"systemctl restart redis-server@cpx-mail", "systemctl restart postfix",
		"systemctl reload php8.3-fpm", "systemctl reload nginx",
	} {
		if !sim.Ran(c) {
			t.Errorf("did not run %q", c)
		}
	}

	// 软件包自带的文件会被另存，而不是被覆盖。
	if _, err := os.Stat(sim.Path("/etc/postfix/master.cf.before-cpx")); err != nil {
		t.Error("stock master.cf was not kept")
	}
	contains(t, "main.cf", read(t, sim, postfixMain),
		"Managed by Cpx", "myhostname = mail.example.net", "virtual_transport = lmtp:unix:private/dovecot-lmtp",
		"smtpd_tls_chain_files = /etc/cpx/mail/tls/privkey.pem, /etc/cpx/mail/tls/fullchain.pem",
		"smtpd_milters = inet:127.0.0.1:11332", "inet_protocols = ipv4")
	contains(t, "master.cf", read(t, sim, postfixMaster), "submission inet", "submissions inet", "smtpd_tls_wrappermode=yes", "reject_sender_login_mismatch")
	contains(t, "dovecot.conf", read(t, sim, dovecotConf), "ssl = required", "first_valid_uid = ", "auth_master_user_separator = *", "quota = count:User quota")
	contains(t, "master users", read(t, sim, dovecotMasters), "cpx-webmail:{SSHA512}", "allow_nets=127.0.0.1,::1")
	contains(t, "ratelimit", read(t, sim, rspamdLocal+"/ratelimit.conf"), `rate = "500 / 1h"`)
	contains(t, "redis", read(t, sim, redisConf), "port 0", "unixsocket /run/redis-cpx-mail/redis-server.sock")
	contains(t, "vhost", read(t, sim, mailVhost), "server_name mail.example.net ~^autoconfig", "listen 443 ssl http2", "fastcgi_pass unix:/run/php/cpx-webmail.sock", "autodiscover")
	contains(t, "roundcube", read(t, sim, webmailConfig+"/config.inc.php"), "'cpx_sso'", "sqlite:////var/lib/cpx/webmail/data/roundcube.db",
		"'ssl://localhost:993'", "'ssl://localhost'", "'zh_CN'")
	contains(t, "pool", read(t, sim, webmailPool("8.3")), "env[ROUNDCUBE_CONFIG_DIR] = /etc/cpx/webmail", "user = cpx-webmail")
	contains(t, "gc job", read(t, sim, roundcubeJobDropIn("roundcube-gc")), "User=cpx-webmail", "Environment=ROUNDCUBE_CONFIG_DIR=/etc/cpx/webmail", "ExecStart=\nExecStart=/usr/bin/php8.3 /usr/share/roundcube/bin/gc.sh")
	contains(t, "cleandb job", read(t, sim, roundcubeJobDropIn("roundcube-cleandb")), "ExecStart=/usr/bin/php8.3 /usr/share/roundcube/bin/cleandb.sh")
	if names, err := certNames([]byte(read(t, sim, selfCert))); err != nil || names[0] != "mail.example.net" {
		t.Fatalf("self-signed certificate names = %v, %v", names, err)
	}
	if target, err := os.Readlink(sim.Path(roundcubeRoot + "/plugins/cpx_sso")); err != nil || target != webmailPlugin {
		t.Fatalf("plugin link = %q, %v", target, err)
	}

	st := m.Status(ctx)
	if !st.Installed || !st.Configured || !st.Running || st.Hostname != "mail.example.net" {
		t.Fatalf("status = %+v", st)
	}

	// 再次运行不会有任何变化，也不会重启任何服务。
	before := len(sim.Commands())
	res, err = m.Setup(ctx, SetupSpec{Hostname: "mail.example.net", HourlyLimit: 500, Webmail: true})
	if err != nil {
		t.Fatal(err)
	}
	if res.Changed || res.Installed {
		t.Fatalf("second setup = %+v", res)
	}
	for _, c := range sim.Commands()[before:] {
		if strings.HasPrefix(c.String(), "systemctl restart") || strings.HasPrefix(c.String(), "apt-get") {
			t.Errorf("second setup ran %q", c)
		}
	}
}

func TestParseDovecotConfigVersion(t *testing.T) {
	for _, tc := range []struct {
		name, out, want string
	}{
		{name: "2.4", out: "2.4.2 (0123456789ab)\n", want: "2.4.0"},
		{name: "legacy", out: "2.3.19.1 (7d74c76d6)\n", want: ""},
		{name: "future", out: "3.0.5\n", want: "3.0.0"},
		{name: "minor is numeric", out: "2.10.1\n", want: "2.10.0"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			got, err := parseDovecotConfigVersion(tc.out)
			if err != nil || got != tc.want {
				t.Fatalf("parseDovecotConfigVersion(%q) = %q, %v; want %q", tc.out, got, err, tc.want)
			}
		})
	}
	for _, out := range []string{"", "unknown\n", "2.x\n"} {
		if _, err := parseDovecotConfigVersion(out); err == nil {
			t.Errorf("parseDovecotConfigVersion(%q) succeeded", out)
		}
	}
}

func TestSetupDovecotVersions(t *testing.T) {
	for _, tc := range []struct {
		name, version, first string
	}{
		{name: "2.4", version: "2.4.2 (0123456789ab)\n", first: "dovecot_config_version = 2.4.0"},
		{name: "legacy", version: "2.3.19.1 (7d74c76d6)\n", first: "protocols = imap pop3 lmtp sieve"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			m, sim := newTestDovecot(t, tc.version)
			res, err := m.Setup(context.Background(), SetupSpec{Hostname: "mail.example.net"})
			if err != nil {
				t.Fatal(err)
			}
			if !res.Installed {
				t.Fatalf("result = %+v", res)
			}
			conf := read(t, sim, dovecotConf)
			var first string
			for _, line := range strings.Split(conf, "\n") {
				line = strings.TrimSpace(line)
				if line != "" && !strings.HasPrefix(line, "#") {
					first = line
					break
				}
			}
			if first != tc.first {
				t.Fatalf("first setting = %q, want %q:\n%s", first, tc.first, conf)
			}
			if tc.name == "legacy" && strings.Contains(conf, "dovecot_config_version") {
				t.Fatalf("legacy configuration contains an unknown setting:\n%s", conf)
			}
			if tc.name == "2.4" {
				for _, want := range []string{
					"dovecot_storage_version = 2.4.0",
					"mail_driver = maildir", "mail_path = ~/Maildir",
					"auth_allow_cleartext = no", "auth_username_format = %{user | lower}",
					"ssl_server_cert_file =", "ssl_server_key_file =",
					"passdb webmail-master {", "passdb mailboxes {", "master = yes", "result_success = continue",
					"passwd_file_path = " + dovecotDir + "/master-users", "passwd_file_path = " + dovecotDir + "/users",
					`quota "User quota" {`, "sieve_script personal {", "sieve_script before {",
					"path = %{userdb:sieve_before}", "mail_plugins {\n    imap_quota = yes",
				} {
					if !strings.Contains(conf, want) {
						t.Errorf("2.4 configuration lacks %q:\n%s", want, conf)
					}
				}
				for _, gone := range []string{"mail_location", "ssl_cert =", "ssl_key =", "disable_plaintext_auth", "plugin {", "$mail_plugins", "address = 127.0.0.1"} {
					if strings.Contains(conf, gone) {
						t.Errorf("2.4 configuration still has %q:\n%s", gone, conf)
					}
				}
			}
			contains(t, "main.cf", read(t, sim, postfixMain), "myhostname = mail.example.net")
			for _, command := range []string{"dovecot --version", "doveconf -n", "systemctl restart postfix"} {
				if !sim.Ran(command) {
					t.Errorf("did not run %q", command)
				}
			}
		})
	}
}

func TestSetupDovecotCheckRestoresPostfix(t *testing.T) {
	m, sim := newTestDovecot(t, "2.4.2 (0123456789ab)\n")
	ctx := context.Background()
	if _, err := m.Setup(ctx, SetupSpec{Hostname: "mail.example.net"}); err != nil {
		t.Fatal(err)
	}
	mainBefore := read(t, sim, postfixMain)
	dovecotBefore := read(t, sim, dovecotConf)
	commandsBefore := len(sim.Commands())
	sim.Fail = func(c host.Command) error {
		if c.String() == "doveconf -n" {
			return errors.New("the first setting must be dovecot_config_version")
		}
		return nil
	}
	_, err := m.Setup(ctx, SetupSpec{Hostname: "mx.example.net"})
	if err == nil || !strings.Contains(err.Error(), "doveconf rejected the configuration") {
		t.Fatalf("err = %v", err)
	}
	if got := read(t, sim, postfixMain); got != mainBefore {
		t.Fatalf("main.cf was not restored:\n%s", got)
	}
	if got := read(t, sim, dovecotConf); got != dovecotBefore {
		t.Fatalf("dovecot.conf was not restored:\n%s", got)
	}
	for _, c := range sim.Commands()[commandsBefore:] {
		if strings.HasPrefix(c.String(), "systemctl restart") {
			t.Errorf("failed configuration check ran %q", c)
		}
	}
}

func TestAFailedSetupLeavesPostfixWithAMainCf(t *testing.T) {
	// 这些软件包以 "No configuration" 方式安装，因此全新服务器没有
	// main.cf，Postfix 的 unit 会拒绝启动；失败的配置不能让服务器
	// 停留在这种状态。
	m, sim := newTestDovecot(t, "2.4.2 (0123456789ab)\n")
	sim.Fail = func(c host.Command) error {
		if c.String() == "postfix check" {
			return errors.New("bad configuration")
		}
		return nil
	}
	_, err := m.Setup(context.Background(), SetupSpec{Hostname: "mail.example.net"})
	if err == nil || !strings.Contains(err.Error(), "postfix rejected the configuration") {
		t.Fatalf("err = %v", err)
	}
	got := read(t, sim, postfixMain)
	contains(t, "main.cf", got, "Managed by Cpx", "myhostname = mail.example.net", "inet_interfaces = loopback-only")
	if strings.Contains(got, "virtual_mailbox_domains") {
		t.Fatalf("the rolled-back configuration stayed:\n%s", got)
	}
	if _, err := os.Stat(sim.Path(postfixMain)); err != nil {
		t.Fatalf("main.cf is missing: %v", err)
	}
}

func TestSetupChangesHostnameAndCertificate(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	ctx := context.Background()

	if _, err := m.Setup(ctx, SetupSpec{Hostname: "mx.example.net", Certificate: "mail"}); err == nil {
		t.Fatal("setup with a missing certificate succeeded")
	}
	// 失败的尝试保留了之前的配置。
	contains(t, "main.cf", read(t, sim, postfixMain), "myhostname = mail.example.net")

	for _, f := range []string{"/etc/cpx/ssl/certs/mail/fullchain.pem", "/etc/cpx/ssl/certs/mail/privkey.pem"} {
		if err := os.MkdirAll(filepath.Dir(sim.Path(f)), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(sim.Path(f), []byte("pem"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := m.Setup(ctx, SetupSpec{Hostname: "mx.example.net", Certificate: "mail"}); err != nil {
		t.Fatal(err)
	}
	contains(t, "main.cf", read(t, sim, postfixMain), "myhostname = mx.example.net", "/etc/cpx/ssl/certs/mail/fullchain.pem")
	contains(t, "dovecot.conf", read(t, sim, dovecotConf), "ssl_cert = </etc/cpx/ssl/certs/mail/fullchain.pem")
	contains(t, "ratelimit", read(t, sim, rspamdLocal+"/ratelimit.conf"), "No limit is set")
	if !m.UsesCertificate("mail") || m.UsesCertificate("example.com") {
		t.Fatal("UsesCertificate does not follow the setup")
	}
	// 关闭网页邮箱：没有 HTTPS 服务器、没有进程池、没有插件链接。
	vhost := read(t, sim, mailVhost)
	if strings.Contains(vhost, "listen 443") || !strings.Contains(vhost, "return 404") {
		t.Fatalf("vhost without webmail:\n%s", vhost)
	}
	if _, err := os.Stat(sim.Path(webmailPool("8.3"))); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("webmail pool still exists")
	}
	if _, err := os.Lstat(sim.Path(roundcubeRoot + "/plugins/cpx_sso")); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("plugin link still exists")
	}
	if _, err := os.Stat(sim.Path(roundcubeJobDropIn("roundcube-gc"))); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("Roundcube's job drop-in still exists")
	}
}

// writeFiles 在模拟器中创建空文件。
func writeFiles(t *testing.T, sim *host.Simulator, files ...string) {
	t.Helper()
	for _, f := range files {
		if err := os.MkdirAll(filepath.Dir(sim.Path(f)), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(sim.Path(f), nil, 0o644); err != nil {
			t.Fatal(err)
		}
	}
}

// completePHP 为模拟器提供网页邮箱所需全部组件的 PHP 版本 v。
func completePHP(t *testing.T, sim *host.Simulator, v string) {
	t.Helper()
	writeFiles(t, sim, "/etc/php/"+v+"/fpm/pool.d/www.conf", "/usr/sbin/php-fpm"+v, "/usr/bin/php"+v)
	for _, ext := range []string{"pdo_sqlite", "intl", "mbstring", "xml"} {
		writeFiles(t, sim, "/etc/php/"+v+"/mods-available/"+ext+".ini")
	}
}

// Roundcube 1.6 在 PHP 8.5 上会失败（"Cannot redeclare function
// array_first()"）：两者都安装时，网页邮箱仍停留在 8.4。
func TestWebmailStaysOnPHP84(t *testing.T) {
	m, sim := newTest(t)
	completePHP(t, sim, "8.4")
	completePHP(t, sim, "8.5")
	// 网页邮箱曾在 8.5 上运行时留下的进程池。
	writeFiles(t, sim, webmailPool("8.5"))
	if err := os.WriteFile(sim.Path(webmailPool("8.5")), render(webmailPoolTmpl, tmplData{}), 0o644); err != nil {
		t.Fatal(err)
	}
	setUp(t, m)

	for _, c := range []string{
		"runuser -u cpx-webmail -- env ROUNDCUBE_CONFIG_DIR=/etc/cpx/webmail /usr/bin/php8.4 /usr/share/roundcube/bin/updatedb.sh",
		"php-fpm8.4 -t", "systemctl daemon-reload",
	} {
		if !sim.Ran(c) {
			t.Errorf("did not run %q", c)
		}
	}
	for _, c := range sim.Commands() {
		if s := c.String(); strings.Contains(s, "/usr/bin/php8.5") || strings.Contains(s, "php-fpm8.5") || strings.HasPrefix(s, "apt-get install -y -q --no-install-recommends php8") {
			t.Errorf("ran %q", s)
		}
	}
	contains(t, "pool", read(t, sim, webmailPool("8.4")), "user = cpx-webmail")
	if _, err := os.Stat(sim.Path(webmailPool("8.5"))); !errors.Is(err, os.ErrNotExist) {
		t.Error("the PHP 8.5 pool was left")
	}
	contains(t, "gc job", read(t, sim, roundcubeJobDropIn("roundcube-gc")), "ExecStart=/usr/bin/php8.4 /usr/share/roundcube/bin/gc.sh")
	s, err := m.loadServer()
	if err != nil || s.PHPVersion != "8.4" {
		t.Fatalf("stored PHP = %+v, %v", s, err)
	}
}

func TestWebmailInstallsPHP84WhenOnlyNewerIsThere(t *testing.T) {
	sim, err := host.NewSimulator(t.TempDir(), "8.5")
	if err != nil {
		t.Fatal(err)
	}
	m := NewManager(sim, "www-data")
	completePHP(t, sim, "8.5")
	v, err := m.webmailPHP(context.Background())
	if err != nil || v != "8.4" {
		t.Fatalf("webmailPHP = %q, %v", v, err)
	}
	if !sim.Ran("apt-get install -y -q --no-install-recommends php8.4-fpm php8.4-cli php8.4-sqlite3 php8.4-intl php8.4-mbstring php8.4-xml") {
		t.Errorf("PHP 8.4 not installed: %v", sim.Commands())
	}
	if !phpNewer("8.10", "8.4") || phpNewer("8.4", "8.4") || !phpNewer("9.0", "8.5") {
		t.Error("phpNewer compares as text")
	}
}

// 失败的配置不会留下任何网页邮箱的残留，下一次配置可以正常工作。
func TestFailedWebmailSetupLeavesNothing(t *testing.T) {
	m, sim := newTest(t)
	completePHP(t, sim, "8.4")
	sim.Fail = func(c host.Command) error {
		if strings.Contains(c.String(), "updatedb.sh") {
			return errors.New("PHP Fatal error: Cannot redeclare function array_first()")
		}
		return nil
	}
	ctx := context.Background()
	spec := SetupSpec{Hostname: "mail.example.net", HourlyLimit: 500, Webmail: true}
	if _, err := m.Setup(ctx, spec); err == nil || !strings.Contains(err.Error(), "array_first") {
		t.Fatalf("err = %v", err)
	}
	for _, f := range []string{
		webmailDir, webmailConfig, webmailPool("8.4"), roundcubeRoot + "/plugins/cpx_sso",
		roundcubeJobDropIn("roundcube-gc"), roundcubeJobDropIn("roundcube-cleandb"), serverState, mailVhost, postfixMain + ".before-cpx",
	} {
		if _, err := os.Lstat(sim.Path(f)); !errors.Is(err, os.ErrNotExist) {
			t.Errorf("%s was left behind", f)
		}
	}
	if !errors.Is(func() error { _, err := m.loadServer(); return err }(), ErrNotSetUp) {
		t.Error("the mail server counts as set up")
	}

	sim.Fail = nil
	if _, err := m.Setup(ctx, spec); err != nil {
		t.Fatal(err)
	}
	if !m.Status(ctx).Configured {
		t.Error("the retry did not set the mail server up")
	}
}

func TestApplyDomainWritesMaps(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	ctx := context.Background()

	res, err := m.ApplyDomain(ctx, domainSpec())
	if err != nil {
		t.Fatal(err)
	}
	if !res.Changed || res.DKIM.Name != "cpx._domainkey" || !strings.HasPrefix(res.DKIM.Record, "v=DKIM1; k=rsa; p=MIIBIjAN") {
		t.Fatalf("result = %+v", res)
	}
	contains(t, "domains", read(t, sim, postfixMaps+"/domains"), "example.com OK")
	contains(t, "mailboxes", read(t, sim, postfixMaps+"/mailboxes"), "ali@example.com example.com/ali/\n", "info@example.com example.com/info/\n")
	contains(t, "aliases", read(t, sim, postfixMaps+"/aliases"),
		"info@example.com info@example.com\n",
		"ali@example.com ali@example.com, ali@gmail.com\n",
		"sales@example.com info@example.com, ali@example.com\n",
		"@example.com info@example.com\n")
	contains(t, "senders", read(t, sim, postfixMaps+"/senders"), "sales@example.com info@example.com, ali@example.com\n")
	contains(t, "users", read(t, sim, dovecotUsers),
		"info@example.com:"+hash+"::::::userdb_quota_rule=*:storage=1024M userdb_quota_storage_size=1024M userdb_sieve_before=/etc/dovecot/cpx/sieve/spam.sieve\n",
		"ali@example.com:"+hash+"::::::userdb_sieve_before=/etc/dovecot/cpx/sieve/spam.sieve\n")
	contains(t, "dkim_signing", read(t, sim, rspamdLocal+"/dkim_signing.conf"), `"example.com" {`, `path = "/etc/cpx/mail/dkim/example.com.key";`)
	if fi, err := os.Stat(sim.Path(dkimKey("example.com"))); err != nil || fi.Mode().Perm() != 0o640 {
		t.Fatalf("DKIM key: %v %v", fi, err)
	}
	for _, c := range []string{"systemctl reload postfix", "systemctl reload rspamd", "systemctl reload dovecot"} {
		if !sim.Ran(c) {
			t.Errorf("did not run %q", c)
		}
	}

	// 再次应用同一域（顺序不同）不会有任何变化，并保留 DKIM 密钥。
	spec := domainSpec()
	spec.Mailboxes[0], spec.Mailboxes[1] = spec.Mailboxes[1], spec.Mailboxes[0]
	again, err := m.ApplyDomain(ctx, spec)
	if err != nil {
		t.Fatal(err)
	}
	if again.Changed || again.DKIM.Record != res.DKIM.Record {
		t.Fatalf("second apply = %+v", again)
	}
}

func TestSuspendedDomain(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	ctx := context.Background()
	contains(t, "main.cf", read(t, sim, "/etc/postfix/main.cf"), "reject_unknown_recipient_domain, check_recipient_access texthash:/etc/postfix/cpx/suspended, permit_mynetworks,")
	if got := read(t, sim, postfixMaps+"/suspended"); strings.Contains(got, "450") {
		t.Fatalf("suspended map before any domain:\n%s", got)
	}

	spec := domainSpec()
	spec.Suspended = true
	if _, err := m.ApplyDomain(ctx, spec); err != nil {
		t.Fatal(err)
	}
	contains(t, "suspended", read(t, sim, postfixMaps+"/suspended"), "example.com 450 4.2.1 Mailbox temporarily unavailable\n")
	// 邮箱会保留（邮件保留、不会退信），但无法登录。
	contains(t, "mailboxes", read(t, sim, postfixMaps+"/mailboxes"), "info@example.com example.com/info/\n")
	contains(t, "users", read(t, sim, dovecotUsers), "info@example.com:{CRYPT}*::::::nologin=y userdb_quota_rule=*:storage=1024M userdb_quota_storage_size=1024M")

	spec.Suspended = false
	if _, err := m.ApplyDomain(ctx, spec); err != nil {
		t.Fatal(err)
	}
	if got := read(t, sim, postfixMaps+"/suspended") + read(t, sim, dovecotUsers); strings.Contains(got, "450 4.2.1") || strings.Contains(got, "nologin") {
		t.Fatalf("still suspended:\n%s", got)
	}
}

func TestDiskFullDomain(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	ctx := context.Background()
	spec := domainSpec()
	spec.DiskFull = true
	if _, err := m.ApplyDomain(ctx, spec); err != nil {
		t.Fatal(err)
	}
	// 来信会以 "mailbox full" 被延迟；邮箱仍可登录，因此客户可以读取
	// 和删除邮件来腾出空间。
	contains(t, "suspended", read(t, sim, postfixMaps+"/suspended"), "example.com 452 4.2.2 Mailbox full: the account's disk quota is used up\n")
	if got := read(t, sim, dovecotUsers); strings.Contains(got, "nologin") || strings.Contains(got, "{CRYPT}*") {
		t.Fatalf("disk full locked the mailboxes:\n%s", got)
	}

	// 暂停优先于磁盘已满。
	spec.Suspended = true
	if _, err := m.ApplyDomain(ctx, spec); err != nil {
		t.Fatal(err)
	}
	if got := read(t, sim, postfixMaps+"/suspended"); !strings.Contains(got, "450 4.2.1") || strings.Contains(got, "452") {
		t.Fatalf("suspended and full:\n%s", got)
	}

	spec.Suspended, spec.DiskFull = false, false
	if _, err := m.ApplyDomain(ctx, spec); err != nil {
		t.Fatal(err)
	}
	if got := read(t, sim, postfixMaps+"/suspended"); strings.Contains(got, "example.com") {
		t.Fatalf("still refused:\n%s", got)
	}
}

func TestAutoreply(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	ctx := context.Background()
	spec := domainSpec()
	spec.Mailboxes[0].Autoreply = &Autoreply{Subject: `我再次"外出"`, Body: "我休假至10月27日。\n紧急联系：ali@example.com", Until: "2026-10-27"}
	if _, err := m.ApplyDomain(ctx, spec); err != nil {
		t.Fatal(err)
	}
	script := sieveScript("example.com", "info")
	contains(t, "autoreply", read(t, sim, script),
		`fileinto "Junk";`, `if currentdate :value "le" "date" "2026-10-27"`,
		`:addresses ["info@example.com", "sales@example.com"]`, `:subject "我再次\"外出\""`)
	contains(t, "users", read(t, sim, dovecotUsers), "userdb_sieve_before="+script)
	if !sim.Ran("sievec " + script) {
		t.Error("autoreply was not compiled")
	}

	spec.Mailboxes[0].Autoreply = nil
	if _, err := m.ApplyDomain(ctx, spec); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(sim.Path(script)); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("autoreply script was not removed")
	}
}

func TestApplyDomainValidates(t *testing.T) {
	m, _ := newTest(t)
	setUp(t, m)
	for name, change := range map[string]func(*DomainSpec){
		"bad domain":       func(s *DomainSpec) { s.Domain = "localhost" },
		"bad name":         func(s *DomainSpec) { s.Mailboxes[0].Name = "Info" },
		"plus in name":     func(s *DomainSpec) { s.Mailboxes[0].Name = "a+b" },
		"double dot":       func(s *DomainSpec) { s.Mailboxes[0].Name = "a..b" },
		"duplicate":        func(s *DomainSpec) { s.Mailboxes[1].Name = "info" },
		"alias is mailbox": func(s *DomainSpec) { s.Aliases[0].Name = "info" },
		"plain password":   func(s *DomainSpec) { s.Mailboxes[0].PasswordHash = "secret" },
		"colon in hash":    func(s *DomainSpec) { s.Mailboxes[0].PasswordHash = hash + ":x" },
		"bad forward":      func(s *DomainSpec) { s.Mailboxes[0].ForwardTo = []string{"nobody"} },
		"alias to itself":  func(s *DomainSpec) { s.Aliases[0].To = []string{"sales@example.com"} },
		"empty alias":      func(s *DomainSpec) { s.Aliases[0].To = nil },
		"bad until":        func(s *DomainSpec) { s.Mailboxes[0].Autoreply = &Autoreply{Body: "x", Until: "27.10.2026"} },
		"empty autoreply":  func(s *DomainSpec) { s.Mailboxes[0].Autoreply = &Autoreply{Body: " "} },
		"subject newline":  func(s *DomainSpec) { s.Mailboxes[0].Autoreply = &Autoreply{Subject: "a\nBcc: x", Body: "x"} },
	} {
		spec := domainSpec()
		change(&spec)
		var v *ValidationError
		if _, err := m.ApplyDomain(context.Background(), spec); !errors.As(err, &v) {
			t.Errorf("%s: err = %v, want a validation error", name, err)
		}
	}
}

func TestApplyDomainRollsBack(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	ctx := context.Background()
	if _, err := m.ApplyDomain(ctx, domainSpec()); err != nil {
		t.Fatal(err)
	}
	users := read(t, sim, dovecotUsers)

	sim.Fail = func(c host.Command) error {
		if c.String() == "postfix check" {
			return errors.New("postfix: fatal: bad map")
		}
		return nil
	}
	spec := domainSpec()
	spec.Mailboxes = append(spec.Mailboxes, Mailbox{Name: "new", PasswordHash: hash})
	_, err := m.ApplyDomain(ctx, spec)
	var op *OperationError
	if !errors.As(err, &op) || !strings.Contains(err.Error(), "bad map") {
		t.Fatalf("err = %v", err)
	}
	if got := read(t, sim, dovecotUsers); got != users {
		t.Fatalf("users file was not restored:\n%s", got)
	}
	if strings.Contains(read(t, sim, domainFile("example.com")), "new") {
		t.Fatal("stored domain was not restored")
	}
}

func TestDeleteDomainAndPurge(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	ctx := context.Background()
	if _, err := m.ApplyDomain(ctx, domainSpec()); err != nil {
		t.Fatal(err)
	}
	mailFile := sim.Path(VmailDir + "/example.com/info/Maildir/new/1.msg")
	if err := os.MkdirAll(filepath.Dir(mailFile), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(mailFile, []byte(strings.Repeat("x", 1234)), 0o600); err != nil {
		t.Fatal(err)
	}
	u, err := m.Usage("example.com")
	if err != nil || u.Mailboxes["info"] != 1234 || u.Mailboxes["ali"] != 0 {
		t.Fatalf("usage = %+v, %v", u, err)
	}

	// 仍然存在的邮箱绝不会被清理。
	if res, err := m.PurgeMailbox(ctx, "example.com", "info"); err != nil || res.Deleted {
		t.Fatalf("purge of an existing mailbox = %+v, %v", res, err)
	}

	res, err := m.DeleteDomain(ctx, "example.com", false)
	if err != nil || !res.Deleted || res.FilesRemoved {
		t.Fatalf("delete = %+v, %v", res, err)
	}
	if strings.Contains(read(t, sim, postfixMaps+"/domains"), "example.com") || strings.Contains(read(t, sim, dovecotUsers), "example.com") {
		t.Fatal("maps still list the domain")
	}
	if _, err := os.Stat(mailFile); err != nil {
		t.Fatal("mail was removed without remove_files")
	}

	if res, err := m.PurgeMailbox(ctx, "example.com", "info"); err != nil || !res.Deleted {
		t.Fatalf("purge = %+v, %v", res, err)
	}
	if _, err := os.Stat(mailFile); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("purged mail still exists")
	}
	if !sim.Ran("runuser -u vmail -- rm -rf --one-file-system /var/vmail/example.com/info") {
		t.Error("mail was not removed as vmail")
	}

	res, err = m.DeleteDomain(ctx, "example.com", true)
	if err != nil || res.Deleted || !res.FilesRemoved {
		t.Fatalf("second delete = %+v, %v", res, err)
	}
	if _, err := os.Stat(sim.Path(dkimKey("example.com"))); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("DKIM key still exists")
	}
}

func TestWebmailLogin(t *testing.T) {
	m, sim := newTest(t)
	setUp(t, m)
	if _, err := m.ApplyDomain(context.Background(), domainSpec()); err != nil {
		t.Fatal(err)
	}
	login, err := m.WebmailLogin("info@example.com")
	if err != nil {
		t.Fatal(err)
	}
	token, ok := strings.CutPrefix(login.URL, "https://mail.example.net/?_task=login&_action=cpx-sso&_token=")
	if !ok || len(token) != 64 {
		t.Fatalf("url = %s", login.URL)
	}
	contains(t, "token", read(t, sim, webmailSSO+"/"+token+".json"), `"user":"info@example.com"`, `"expires":`)

	var v *ValidationError
	for _, a := range []string{"nobody@example.com", "sales@example.com", "info@example.org", "bad"} {
		if _, err := m.WebmailLogin(a); !errors.As(err, &v) {
			t.Errorf("login for %s: err = %v", a, err)
		}
	}
}
