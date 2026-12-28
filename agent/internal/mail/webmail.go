package mail

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// WebmailPackages 在开启网页邮箱时安装。php-cgi 可避免 apt 为
// Roundcube 所依赖的 php 软件包引入 Apache（或其他 PHP-FPM 服务）；
// 网页邮箱运行在 webmailPHP 所选定版本的独立 PHP-FPM 进程池上。
var WebmailPackages = []string{"roundcube-core", "roundcube-sqlite3", "roundcube-plugins", "sqlite3", "php-cgi"}

// webmailMaxPHP 是 Ubuntu 的 Roundcube（1.6）可运行的最新 PHP 版本：
// PHP 8.5 把 array_first() 变成了内置函数，而 Roundcube 1.6 自己又会
// 声明它（"Cannot redeclare function array_first()"）。
const webmailMaxPHP = "8.4"

// webmailPHPParts 是 Roundcube 对某个 PHP 版本所需的组成部分：软件包
// 后缀以及标记其已安装的文件（%s 为版本号）。
var webmailPHPParts = []struct{ pkg, file string }{
	{"fpm", "/usr/sbin/php-fpm%s"},
	{"cli", "/usr/bin/php%s"},
	{"sqlite3", "/etc/php/%s/mods-available/pdo_sqlite.ini"},
	{"intl", "/etc/php/%s/mods-available/intl.ini"},
	{"mbstring", "/etc/php/%s/mods-available/mbstring.ini"},
	{"xml", "/etc/php/%s/mods-available/xml.ini"},
}

// roundcubeJobs 是该软件包自带的 systemd 日常维护任务；Cpx 的 drop-in
// 让它们针对网页邮箱的数据库、账户和 PHP 版本运行。
var roundcubeJobs = map[string]string{"roundcube-gc": "gc.sh", "roundcube-cleandb": "cleandb.sh"}

var webmailFiles = []string{"/usr/share/roundcube/index.php", "/usr/share/roundcube/plugins/managesieve/managesieve.php", "/usr/bin/sqlite3"}

const (
	// WebmailUser 用于运行 Roundcube 的 PHP；它既不是客户，也不是面板。
	WebmailUser = "cpx-webmail"

	webmailDir     = "/var/lib/cpx/webmail"
	webmailData    = webmailDir + "/data"
	webmailPlugin  = webmailDir + "/plugins/cpx_sso"
	webmailConfig  = "/etc/cpx/webmail"
	webmailLogs    = "/var/log/cpx/webmail"
	webmailSocket  = "/run/php/cpx-webmail.sock"
	webmailSSO     = webmailData + "/sso"
	roundcubeRoot  = "/var/lib/roundcube"
	roundcubeSQL   = "/usr/share/roundcube/SQL"
	autoconfigDir  = "/var/lib/cpx/mail/autoconfig"
	mailVhost      = "/etc/nginx/sites-available/cpx-mail.conf"
	mailVhostLink  = "/etc/nginx/sites-enabled/cpx-mail.conf"
	ssoTokenExpiry = time.Minute
)

func webmailPool(version string) string {
	return "/etc/php/" + version + "/fpm/pool.d/cpx-webmail.conf"
}

func roundcubeJobDropIn(unit string) string {
	return "/etc/systemd/system/" + unit + ".service.d/cpx.conf"
}

// writeWebmail 写入邮件 vhost（总是写入，用于证书校验和邮件客户端设置），
// 并在开启网页邮箱时，在 s.PHPVersion 上写入网页邮箱的账户、配置
// （包括 Roundcube 的数据库）和 PHP-FPM 进程池。它报告是否需要重载
// Nginx 或 PHP-FPM。
func (m *Manager) writeWebmail(ctx context.Context, t *txn.Tx, s *server, data tmplData) (bool, error) {
	return changes(t, func() error {
		data = m.webmailData(s, data)
		for _, d := range []string{"/var/lib/cpx", "/var/lib/cpx/mail", autoconfigDir, cert.Webroot} {
			if err := t.RootDir(d, 0o755, 0, 0); err != nil {
				return err
			}
		}
		if err := t.WriteFile(autoconfigDir+"/config-v1.1.xml", render(autoconfigTmpl, data)); err != nil {
			return err
		}

		// 除正在使用的版本外，已安装版本的 PHP-FPM 进程池都会被移除，
		// 关闭网页邮箱时也一样。
		versions, err := m.phpVersions()
		if err != nil {
			return err
		}
		roundcube := s.Webmail && data.WebmailApp == Roundcube
		snappy := s.Webmail && data.WebmailApp == SnappyMail
		switch {
		case roundcube:
			if err := m.writeRoundcube(ctx, t, s, data); err != nil {
				return err
			}
		case snappy:
			if err := m.writeSnappyMail(ctx, t, s, data); err != nil {
				return err
			}
		}
		for _, v := range versions {
			if v != s.PHPVersion {
				if err := t.RemoveFile(webmailPool(v)); err != nil {
					return err
				}
			}
		}
		if !snappy {
			if err := t.RemoveFile(snappyMailSSO); err != nil {
				return err
			}
		}
		if !roundcube {
			if err := t.Unlink(roundcubeRoot + "/plugins/cpx_sso"); err != nil {
				return err
			}
			for unit := range roundcubeJobs {
				if err := t.RemoveFile(roundcubeJobDropIn(unit)); err != nil {
					return err
				}
			}
		}

		if s.Webmail {
			if err := t.RootDir("/etc/cpx/nginx", 0o755, 0, 0); err != nil {
				return err
			}
			if err := t.WriteFile(cert.TLSConf, site.TLSConfig()); err != nil {
				return err
			}
		}
		if err := t.WriteFile(mailVhost, render(mailVhostTmpl, data)); err != nil {
			return err
		}
		return t.Symlink(mailVhost, mailVhostLink)
	})
}

// webmailData 把网页邮箱的设置补充到 data 中。
func (m *Manager) webmailData(s *server, data tmplData) tmplData {
	data.Webmail = s.Webmail
	data.WebUser = m.webUser
	data.ACMERoot = cert.Webroot
	data.TLSConf = cert.TLSConf
	data.AutoconfigDir = autoconfigDir
	data.LogDir, data.ConfigDir, data.DataDir = webmailLogs, webmailConfig, webmailData
	data.PHPSocket = webmailSocket
	data.MasterPass, data.DESKey = s.MasterPassword, s.DESKey
	data.WebmailApp = s.webmailApp()
	data.SnappyData, data.SSODir, data.SSOFile = snappyMailData, webmailSSO, snappyMailSSO
	if data.WebmailApp == SnappyMail {
		data.WebmailRoot = snappyMailRoot(s.SnappyMailVersion)
	}
	return data
}

// writeRoundcube 让 Roundcube 读取 Cpx 的配置，并使用其自有的 SQLite
// 数据库和 PHP-FPM 进程池。
func (m *Manager) writeRoundcube(ctx context.Context, t *txn.Tx, s *server, data tmplData) error {
	acct, err := m.ensureAccount(ctx, WebmailUser, webmailDir, "Cpx webmail")
	if err != nil {
		return err
	}
	for _, d := range []struct {
		path     string
		mode     os.FileMode
		uid, gid int
	}{
		{webmailDir, 0o755, 0, 0},
		{webmailDir + "/plugins", 0o755, 0, 0},
		{webmailPlugin, 0o755, 0, 0},
		{webmailData, 0o700, acct.UID, acct.GID},
		{webmailData + "/temp", 0o700, acct.UID, acct.GID},
		{webmailSSO, 0o700, acct.UID, acct.GID},
		{webmailConfig, 0o750, 0, acct.GID},
		{"/var/log/cpx", 0o755, 0, 0},
		{webmailLogs, 0o750, acct.UID, acct.GID},
	} {
		if err := t.RootDir(d.path, d.mode, d.uid, d.gid); err != nil {
			return err
		}
	}
	if err := t.WriteFileMode(webmailConfig+"/config.inc.php", render(roundcubeConfigTmpl, data), 0o640, 0, acct.GID); err != nil {
		return err
	}
	// Roundcube 的默认值沿用软件包自带的。
	for _, f := range []string{"defaults.inc.php", "mimetypes.php"} {
		if err := t.ReplaceSymlink("/etc/roundcube/"+f, webmailConfig+"/"+f); err != nil {
			return err
		}
	}
	if err := t.WriteFile(webmailPlugin+"/cpx_sso.php", ssoPlugin); err != nil {
		return err
	}
	if err := t.Symlink(webmailPlugin, roundcubeRoot+"/plugins/cpx_sso"); err != nil {
		return err
	}
	data.PHPSocket = webmailSocket
	if err := t.WriteFile(webmailPool(s.PHPVersion), render(webmailPoolTmpl, data)); err != nil {
		return err
	}
	// Roundcube 的脚本以 "#!/usr/bin/env php" 开头，指向服务器上最新的
	// PHP；这里改为用网页邮箱所用的 PHP 运行它们。
	php := "/usr/bin/php" + s.PHPVersion
	for unit, script := range roundcubeJobs {
		if err := t.RootDir("/etc/systemd/system/"+unit+".service.d", 0o755, 0, 0); err != nil {
			return err
		}
		if err := t.WriteFile(roundcubeJobDropIn(unit), roundcubeJobUnit(php, script)); err != nil {
			return err
		}
	}

	// 数据库只创建一次，之后每次配置（包括 Roundcube 软件包更新后）
	// 都会升级它。
	db := webmailData + "/roundcube.db"
	if !m.exists(db) {
		schema, err := os.ReadFile(m.h.Path(roundcubeSQL + "/sqlite.initial.sql"))
		if err != nil {
			return fmt.Errorf("Roundcube's database schema: %w", err)
		}
		if _, err := m.h.Run(ctx, host.AsUser(WebmailUser, host.Command{Name: "sqlite3", Args: []string{db}, Stdin: schema})); err != nil {
			return fmt.Errorf("creating Roundcube's database: %w", err)
		}
		t.Changed = true
	}
	if _, err := m.h.Run(ctx, host.AsUser(WebmailUser, host.Command{Name: "env", Args: []string{
		"ROUNDCUBE_CONFIG_DIR=" + webmailConfig, php, "/usr/share/roundcube/bin/updatedb.sh", "--package=roundcube", "--dir=" + roundcubeSQL,
	}})); err != nil {
		return fmt.Errorf("upgrading Roundcube's database: %w", err)
	}
	return nil
}

// phpVersions 列出安装了 PHP-FPM 的 PHP 版本。
func (m *Manager) phpVersions() ([]string, error) {
	entries, err := os.ReadDir(m.h.Path("/etc/php"))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out []string
	for _, e := range entries {
		if site.ValidatePHPVersion(e.Name()) == nil && m.exists("/etc/php/"+e.Name()+"/fpm/pool.d") {
			out = append(out, e.Name())
		}
	}
	sort.Strings(out)
	return out, nil
}

// webmailPHP 选择网页邮箱运行的 PHP 版本：在不超过 webmailMaxPHP 的版本
// 中，选择具备 Roundcube 所需全部组件的最新版本（SnappyMail 需要的
// 更少）。若都不满足，则为服务器上不超过 webmailMaxPHP 的最新版本
// （或 webmailMaxPHP 本身）安装缺失的组件。
func (m *Manager) webmailPHP(ctx context.Context) (string, error) {
	entries, err := os.ReadDir(m.h.Path("/etc/php"))
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return "", err
	}
	var versions []string
	for _, e := range entries {
		if site.ValidatePHPVersion(e.Name()) == nil && !phpNewer(e.Name(), webmailMaxPHP) {
			versions = append(versions, e.Name())
		}
	}
	// 从新到旧。
	sort.Slice(versions, func(i, j int) bool { return phpNewer(versions[i], versions[j]) })
	for _, v := range versions {
		if len(m.webmailPHPMissing(v)) == 0 {
			return v, nil
		}
	}
	v := webmailMaxPHP
	if len(versions) > 0 {
		v = versions[0]
	}
	if err := m.install(ctx, "PHP "+v+" for webmail", m.webmailPHPMissing(v)); err != nil {
		return "", err
	}
	if missing := m.webmailPHPMissing(v); len(missing) > 0 {
		return "", fmt.Errorf("PHP %s for webmail is incomplete after installing it: %s missing", v, strings.Join(missing, " "))
	}
	return v, nil
}

// webmailPHPMissing 列出版本 v 缺少的、Roundcube 所需的软件包。
func (m *Manager) webmailPHPMissing(v string) []string {
	var out []string
	for _, p := range webmailPHPParts {
		if !m.exists(fmt.Sprintf(p.file, v)) {
			out = append(out, "php"+v+"-"+p.pkg)
		}
	}
	return out
}

// phpNewer 报告 PHP 版本 a（例如 "8.10"）是否比 b 更新。
func phpNewer(a, b string) bool {
	n := func(s string) int { v, _ := strconv.Atoi(s); return v }
	amaj, amin, _ := strings.Cut(a, ".")
	bmaj, bmin, _ := strings.Cut(b, ".")
	if amaj != bmaj {
		return n(amaj) > n(bmaj)
	}
	return n(amin) > n(bmin)
}

// checkWeb 测试 PHP-FPM 和 Nginx 的配置。
func (m *Manager) checkWeb(ctx context.Context, php string) error {
	if php != "" {
		if _, err := m.h.Run(ctx, host.Command{Name: "php-fpm" + php, Args: []string{"-t"}}); err != nil {
			return fmt.Errorf("php-fpm rejected the webmail pool: %w", err)
		}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t"}}); err != nil {
		return fmt.Errorf("nginx rejected the configuration: %w", err)
	}
	return nil
}

// reloadWeb 重载所有 PHP-FPM 版本（被移除的进程池也必须停止）以及 Nginx。
func (m *Manager) reloadWeb(ctx context.Context, _ string) error {
	versions, err := m.phpVersions()
	if err != nil {
		return err
	}
	for _, v := range versions {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "php" + v + "-fpm"}}); err != nil {
			return err
		}
	}
	_, err = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}})
	return err
}

// Login 是一次网页邮箱一键登录。
type Login struct {
	URL     string    `json:"url"`
	Expires time.Time `json:"expires"`
}

// WebmailLogin 创建一个一次性令牌，可在一分钟内无需密码地登录 address
// 在网页邮箱中的邮箱。
func (m *Manager) WebmailLogin(address string) (Login, error) {
	local, domain, _ := strings.Cut(address, "@")
	if err := validateDomain(domain); err != nil {
		return Login{}, err
	}
	if err := validateLocal(local); err != nil {
		return Login{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	s, err := m.loadServer()
	if err != nil {
		return Login{}, err
	}
	if !s.Webmail {
		return Login{}, invalid("webmail is turned off")
	}
	d, err := m.loadDomain(domain)
	if err != nil {
		return Login{}, opError(err)
	}
	if d == nil || d.mailbox(local) == nil {
		return Login{}, invalid("%s is not a mailbox on this server", address)
	}
	acct, err := m.h.LookupUser(WebmailUser)
	if err != nil {
		return Login{}, opError(err)
	}
	m.expireTokens()

	token, err := randomHex(32)
	if err != nil {
		return Login{}, opError(err)
	}
	expires := time.Now().Add(ssoTokenExpiry)
	body, _ := json.Marshal(map[string]any{"user": address, "expires": expires.Unix()})
	p := m.h.Path(webmailSSO + "/" + token + ".json")
	if err := os.WriteFile(p, body, 0o600); err != nil {
		return Login{}, opError(err)
	}
	if err := m.h.Chown(p, acct.UID, acct.GID); err != nil {
		_ = os.Remove(p)
		return Login{}, opError(err)
	}
	if s.webmailApp() == SnappyMail {
		return Login{URL: "https://" + s.Hostname + "/cpx-sso.php?token=" + token, Expires: expires.UTC()}, nil
	}
	return Login{URL: "https://" + s.Hostname + "/?_task=login&_action=cpx-sso&_token=" + token, Expires: expires.UTC()}, nil
}

// expireTokens 删除无人使用的令牌。
func (m *Manager) expireTokens() {
	entries, _ := os.ReadDir(m.h.Path(webmailSSO))
	for _, e := range entries {
		if fi, err := e.Info(); err == nil && time.Since(fi.ModTime()) > 2*ssoTokenExpiry {
			_ = os.Remove(m.h.Path(webmailSSO + "/" + e.Name()))
		}
	}
}

// UsesCertificate 报告邮件服务是否使用名为 name 的证书
// （cert.Consumer）。
func (m *Manager) UsesCertificate(name string) bool {
	s, err := m.loadServer()
	return err == nil && s.Certificate == name
}

// ReloadCertificate 让 Postfix 和 Dovecot 读取续期后的证书。
// Nginx 由证书库自身负责重载。
func (m *Manager) ReloadCertificate(ctx context.Context) error {
	for _, u := range []string{"postfix", "dovecot"} {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", u}}); err != nil {
			return err
		}
	}
	return nil
}
