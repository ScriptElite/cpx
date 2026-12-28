package database

import (
	"context"
	"crypto/rand"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/panel"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/terminal"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// Web 数据库管理器运行在 cpx-web 和 cpx-php 上，这是 Cpx 自有的
// Nginx 与 PHP-FPM 进程，拥有独立的配置、账户和
// systemd 单元，并监听自己的端口。客户站点、PHP 版本
// 与进程池从不提供它。phpMyAdmin 服务 MySQL 和 MariaDB，Adminer
// 服务 PostgreSQL。
const (
	// WebUnit 是 Cpx 自有的 Web 服务器（也是面板的，参见 cert.PanelUnit）。
	WebUnit = cert.PanelUnit
	// PHPUnit 是 Cpx 自有的 PHP-FPM。
	PHPUnit = "cpx-php"
	// WebUser 运行 cpx-web 的 worker 进程。
	WebUser = "cpx-web"
	// AdminUser 运行管理器的 PHP。
	AdminUser = "cpx-dbadmin"

	// DefaultPort 是 cpx-web 监听的端口（HTTPS）。
	DefaultPort = 8443
	// SessionTTL 是一次性登录的有效时长。
	SessionTTL = 4 * time.Hour
	// tokenTTL 是登录链接可被打开的有效时长。
	tokenTTL = time.Minute

	webDir      = "/etc/cpx/web"
	webConf     = webDir + "/nginx.conf"
	phpConf     = webDir + "/php-fpm.conf"
	webTLSDir   = webDir + "/tls"
	webCert     = webTLSDir + "/fullchain.pem"
	webKey      = webTLSDir + "/privkey.pem"
	webLogs     = "/var/log/cpx/web"
	webTemp     = "/var/lib/cpx/web"
	adminDir    = "/var/lib/cpx/dbadmin"
	adminWWW    = adminDir + "/www"
	adminTokens = adminDir + "/tokens"
	adminSess   = adminDir + "/sessions"
	adminTmp    = adminDir + "/tmp"
	phpSocket   = "/run/cpx-php/dbadmin.sock"
	pmaConf     = "/etc/phpmyadmin/conf.d/cpx.php"
	webUnitFile = "/etc/systemd/system/" + WebUnit + ".service"
	phpUnitFile = "/etc/systemd/system/" + PHPUnit + ".service"

	pmaIndex     = "/usr/share/phpmyadmin/index.php"
	adminerIndex = "/usr/share/adminer/adminer.php"
)

// sessionPrefix 是临时登录用户名的前缀。连字符
// 使其与客户名称区分开。
const sessionPrefix = "cpx-s-"

// ManagerSpec 配置 Web 管理器。
type ManagerSpec struct {
	Port int `json:"port"`
}

// ManagerStatus 描述 Web 管理器。
type ManagerStatus struct {
	// 执行 db.manager.setup 后 Configured 为 true。
	Configured bool   `json:"configured"`
	Port       int    `json:"port,omitempty"`
	PhpMyAdmin bool   `json:"phpmyadmin"`
	Adminer    bool   `json:"adminer"`
	PHPVersion string `json:"php_version,omitempty"`
}

func (m *Manager) managerStatus(context.Context) ManagerStatus {
	st, err := m.loadState()
	if err != nil || st.Manager == nil {
		return ManagerStatus{}
	}
	return ManagerStatus{
		Configured: true,
		Port:       m.webPort(st),
		PhpMyAdmin: m.exists(pmaIndex) && m.exists(phpConf),
		Adminer:    m.exists(adminerIndex) && m.exists(phpConf),
		PHPVersion: m.adminPHP(),
	}
}

// adminPHP 是 cpx-php 运行的 PHP 版本（来自其 unit），若没有则为空。
func (m *Manager) adminPHP() string {
	data, err := os.ReadFile(m.h.Path(phpUnitFile))
	if err != nil {
		return ""
	}
	if _, rest, ok := strings.Cut(string(data), "/usr/sbin/php-fpm"); ok {
		v, _, _ := strings.Cut(rest, " ")
		return v
	}
	return ""
}

// SetupManager 安装 phpMyAdmin（当安装了 MySQL 或 MariaDB 时）
// 和 Adminer（当安装了 PostgreSQL 时），并在 cpx-web 和
// cpx-php 上运行它们。在某个服务器安装后再运行一次会添加该
// 服务器的工具。如果服务拒绝配置更改，更改会被回滚。
func (m *Manager) SetupManager(ctx context.Context, spec ManagerSpec) (res ManagerStatus, err error) {
	if spec.Port != 0 && (spec.Port < 1 || spec.Port > 65535 || spec.Port == 80 || spec.Port == 443) {
		return ManagerStatus{}, invalid("port must be between 1 and 65535, and not 80 or 443 (the sites' ports)")
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	_, mysql := m.installedProduct(MySQL)
	_, pg := m.installedProduct(PostgreSQL)
	if !mysql && !pg {
		return ManagerStatus{}, invalid("install a database server first")
	}
	st, err := m.loadState()
	if err != nil {
		return ManagerStatus{}, opError(err)
	}
	// 指定的端口会替换 cpx-web 的端口；未指定时保持不变。
	ports := m.webPorts(st)
	if spec.Port != 0 {
		ports = []int{spec.Port}
	}
	php, err := m.applyWeb(ctx, ports, mysql, pg)
	if err != nil {
		return ManagerStatus{}, err
	}
	st.Manager = &ManagerSpec{Port: ports[0]}
	if spec.Port != 0 {
		st.WebPorts = ports
	}
	if err := m.saveState(st); err != nil {
		return ManagerStatus{}, err
	}
	return ManagerStatus{Configured: true, Port: ports[0], PhpMyAdmin: mysql, Adminer: pg, PHPVersion: php}, nil
}

// WebStatus 描述面板所使用的 cpx-web。
type WebStatus struct {
	// Port 是主端口；Ports 是 cpx-web 监听的所有端口。
	Port       int    `json:"port"`
	Ports      []int  `json:"ports"`
	PHPVersion string `json:"php_version"`
	Panel      bool   `json:"panel"`
}

// SetupPanelWeb 在 cpx-web 和 cpx-php 上提供已安装的面板，
// 若已设置数据库管理器则与其并存（install.sh 和每次
// 更新都会运行它）。它不会改动任何已经正确的配置。
func (m *Manager) SetupPanelWeb(ctx context.Context) (WebStatus, error) {
	if !panel.Installed(m.h) {
		return WebStatus{}, invalid("the panel is not installed in %s", panel.CurrentLink)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	_, mysql := m.installedProduct(MySQL)
	_, pg := m.installedProduct(PostgreSQL)
	st, err := m.loadState()
	if err != nil {
		return WebStatus{}, opError(err)
	}
	if st.Manager == nil {
		// 没有管理器时，这些工具保持关闭，直到执行 db.manager.setup。
		mysql, pg = false, false
	}
	ports := m.webPorts(st)
	php, err := m.applyWeb(ctx, ports, mysql, pg)
	if err != nil {
		return WebStatus{}, err
	}
	return WebStatus{Port: ports[0], Ports: ports, PHPVersion: php, Panel: true}, nil
}

// WebPort 是 cpx-web 监听的主端口（面板的端口）。
func (m *Manager) WebPort() int {
	st, _ := m.loadState()
	return m.webPort(st)
}

func (m *Manager) webPort(st *state) int {
	return m.webPorts(st)[0]
}

// webPorts 是 cpx-web 监听的端口，主端口在前：由
// panel.web.ports 设置，否则使用数据库管理器的（旧版设置），
// 再否则使用 DefaultPort。
func (m *Manager) webPorts(st *state) []int {
	switch {
	case st != nil && len(st.WebPorts) > 0:
		return append([]int(nil), st.WebPorts...)
	case st != nil && st.Manager != nil && st.Manager.Port != 0:
		return []int{st.Manager.Port}
	}
	return []int{DefaultPort}
}

// applyWeb 为所请求的工具（若已安装还包括面板）写入 cpx-web 和
// cpx-php 的配置，然后（重新）启动发生
// 更改的服务。cpx-web 监听 ports 中的每个端口。调用时需持有 m.mu
// 锁。
func (m *Manager) applyWeb(ctx context.Context, ports []int, mysql, pg bool) (php string, err error) {
	cfg, withPanel := panel.Load(m.h)
	withPanel = withPanel && panel.Installed(m.h)

	t := txn.New(m.h)
	started := false
	defer func() {
		if err == nil {
			return
		}
		bg := context.WithoutCancel(ctx)
		if rbErr := t.Rollback(bg); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		if started {
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}})
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", PHPUnit, WebUnit}})
		}
		err = opError(err)
	}()

	var packages, markers []string
	if withPanel {
		// 这些工具使用的 PHP 就是面板的，因此 cpx-php 只运行一个版本。
		v := cfg.PHP
		packages = []string{"nginx", "php" + v + "-fpm", "php" + v + "-mbstring", "php" + v + "-xml"}
		if mysql {
			packages = append(packages, "php"+v+"-mysql")
		}
		if pg {
			packages = append(packages, "php"+v+"-pgsql")
		}
		for _, p := range packages[1:] {
			markers = append(markers, map[string]string{
				"fpm": "/usr/sbin/php-fpm" + v, "mbstring": "/etc/php/" + v + "/mods-available/mbstring.ini",
				"xml": "/etc/php/" + v + "/mods-available/xml.ini", "mysql": "/etc/php/" + v + "/mods-available/mysqli.ini",
				"pgsql": "/etc/php/" + v + "/mods-available/pgsql.ini",
			}[strings.TrimPrefix(p, "php"+v+"-")])
		}
	} else {
		packages = []string{"nginx", "php-fpm", "php-mbstring", "php-xml"}
	}
	if mysql {
		packages = append(packages, "phpmyadmin")
		if !withPanel {
			packages = append(packages, "php-mysql")
		}
		markers = append(markers, pmaIndex)
	}
	if pg {
		packages = append(packages, "adminer")
		if !withPanel {
			packages = append(packages, "php-pgsql")
		}
		markers = append(markers, adminerIndex)
	}
	missing := !m.exists("/usr/sbin/nginx")
	for _, f := range markers {
		missing = missing || !m.exists(f)
	}
	if missing {
		if err := installPackages(ctx, m.h, packages, pmaPreseed, nil); err != nil {
			return "", err
		}
	}
	if withPanel {
		php = cfg.PHP
	} else if php, err = m.pickPHP(mysql, pg); err != nil {
		return "", err
	}

	web, err := ensureAccount(ctx, m.h, WebUser, "/nonexistent", "Cpx web server")
	if err != nil {
		return "", err
	}
	admin, err := ensureAccount(ctx, m.h, AdminUser, adminDir, "Cpx database manager")
	if err != nil {
		return "", err
	}
	for _, d := range []struct {
		path     string
		mode     os.FileMode
		uid, gid int
	}{
		{"/etc/cpx", 0o755, 0, 0},
		{webDir, 0o755, 0, 0},
		{webTLSDir, 0o750, 0, 0},
		{"/var/log/cpx", 0o755, 0, 0},
		{webLogs, 0o750, 0, 0},
		{"/var/lib/cpx", 0o755, 0, 0},
		{webTemp, 0o750, web.UID, web.GID},
		{adminDir, 0o755, 0, 0},
		{adminWWW, 0o755, 0, 0},
		{adminTokens, 0o700, admin.UID, admin.GID},
		{adminSess, 0o700, admin.UID, admin.GID},
		{adminTmp, 0o700, admin.UID, admin.GID},
	} {
		if err := t.RootDir(d.path, d.mode, d.uid, d.gid); err != nil {
			return "", err
		}
	}

	data, err := m.webConfData(t, ports, mysql, pg, withPanel)
	if err != nil {
		return "", err
	}
	data.PHP = php
	if err := t.RootDir("/etc/cpx/nginx", 0o755, 0, 0); err != nil {
		return "", err
	}
	if err := t.WriteFile(cert.TLSConf, site.TLSConfig()); err != nil {
		return "", err
	}
	restart := map[string]bool{}
	unitChanged := map[string]bool{}
	track := func(unit string, write func() error) error {
		before := t.Changed
		t.Changed = false
		err := write()
		restart[unit] = restart[unit] || t.Changed
		t.Changed = t.Changed || before
		return err
	}
	daemonReload := false
	if err := track(WebUnit, func() error {
		if err := t.WriteFile(webConf, render(webConfTmpl, data)); err != nil {
			return err
		}
		before := t.Changed
		if err := t.WriteFile(webUnitFile, render(webUnitTmpl, data)); err != nil {
			return err
		}
		unitChanged[WebUnit] = t.Changed != before
		daemonReload = daemonReload || unitChanged[WebUnit]
		return nil
	}); err != nil {
		return "", err
	}
	if err := track(PHPUnit, func() error {
		if err := t.WriteFile(phpConf, render(phpConfTmpl, data)); err != nil {
			return err
		}
		before := t.Changed
		if err := t.WriteFile(phpUnitFile, render(phpUnitTmpl, data)); err != nil {
			return err
		}
		unitChanged[PHPUnit] = t.Changed != before
		daemonReload = daemonReload || unitChanged[PHPUnit]
		for name, tmpl := range adminPages {
			if err := t.WriteFile(adminWWW+"/"+name, render(tmpl, data)); err != nil {
				return err
			}
		}
		if mysql {
			secret, err := m.blowfishSecret()
			if err != nil {
				return err
			}
			data.Secret = secret
			return t.WriteFileMode(pmaConf, render(pmaConfTmpl, data), 0o640, 0, admin.GID)
		}
		return nil
	}); err != nil {
		return "", err
	}

	for _, c := range []host.Command{
		{Name: "php-fpm" + php, Args: []string{"-t", "--fpm-config", phpConf}},
		{Name: "nginx", Args: []string{"-t", "-q", "-c", webConf}},
	} {
		if _, err := m.h.Run(ctx, c); err != nil {
			return "", fmt.Errorf("%s rejected the configuration: %w", c.Name, err)
		}
	}
	started = true
	if daemonReload {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}}); err != nil {
			return "", err
		}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"enable", PHPUnit, WebUnit}}); err != nil {
		return "", err
	}
	for _, u := range []string{PHPUnit, WebUnit} {
		verb := "start"
		if restart[u] {
			// 配置重载不会断开正在使用面板的请求；未运行的服务则由
			// reload-or-restart 启动。只有 unit 本身变化才必须重启。
			verb = "reload-or-restart"
			if unitChanged[u] {
				verb = "restart"
			}
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, u}}); err != nil {
			return "", fmt.Errorf("%s did not start (see journalctl -u %s): %w", u, u, err)
		}
	}
	return php, nil
}

// 阻止 phpMyAdmin 配置 Apache 或自建数据库的
// debconf 应答。
const pmaPreseed = `phpmyadmin phpmyadmin/dbconfig-install boolean false
phpmyadmin phpmyadmin/reconfigure-webserver multiselect
`

// pickPHP 返回带有工具所需扩展的最新 PHP-FPM
// 版本。
func (m *Manager) pickPHP(mysql, pg bool) (string, error) {
	entries, _ := os.ReadDir(m.h.Path("/etc/php"))
	var versions []string
	for _, e := range entries {
		v := e.Name()
		if site.ValidatePHPVersion(v) != nil || !m.exists("/usr/sbin/php-fpm"+v) {
			continue
		}
		mods := []string{"mbstring", "xml"}
		if mysql {
			mods = append(mods, "mysqli")
		}
		if pg {
			mods = append(mods, "pgsql")
		}
		ok := true
		for _, mod := range mods {
			ok = ok && m.exists("/etc/php/"+v+"/mods-available/"+mod+".ini")
		}
		if ok {
			versions = append(versions, v)
		}
	}
	sort.Slice(versions, func(i, j int) bool { return phpLess(versions[i], versions[j]) })
	if len(versions) == 0 {
		return "", errors.New("no PHP-FPM version has the extensions the database manager needs (mysqli or pgsql, mbstring, xml)")
	}
	return versions[len(versions)-1], nil
}

func phpLess(a, b string) bool {
	am, an, _ := strings.Cut(a, ".")
	bm, bn, _ := strings.Cut(b, ".")
	if am != bm {
		return len(am) < len(bm) || (len(am) == len(bm) && am < bm)
	}
	return len(an) < len(bn) || (len(an) == len(bn) && an < bn)
}

// webConfData 是 cpx-web 配置所依据的数据。
func (m *Manager) webConfData(t *txn.Tx, ports []int, mysql, pg, withPanel bool) (webData, error) {
	certFile, keyFile, err := m.webTLS(t)
	if err != nil {
		return webData{}, err
	}
	data := webData{
		Marker: txn.Marker, Ports: ports, IPv6: m.hasIPv6(), Cert: certFile, Key: keyFile, Socket: phpSocket,
		WWW: adminWWW, Logs: webLogs, Temp: webTemp, WebUser: WebUser, AdminUser: AdminUser,
		PhpMyAdmin: mysql, Adminer: pg, Tokens: adminTokens, Sessions: adminSess, Tmp: adminTmp, TLSConf: cert.TLSConf,
		Panel: withPanel, PanelRoot: panel.CurrentLink + "/panel/public", PanelSocket: panel.Socket, PanelUser: panel.User,
		NoIndex: NoIndex, TerminalSocket: terminal.Socket,
	}
	data.PanelCert, data.PanelKey = cert.PanelFiles()
	data.PanelNames = m.panelNames(data.PanelCert, data.PanelKey)
	return data, nil
}

// webTLS 返回 cpx-web 自有的自签名证书，首次使用时
// 生成。它响应 IP 地址以及除面板名之外的每个名称，因此
// 在面板拥有证书之前打开的页面在此之后仍能正常工作。
func (m *Manager) webTLS(t *txn.Tx) (string, string, error) {
	if m.exists(webCert) && m.exists(webKey) {
		return webCert, webKey, nil
	}
	name, _ := os.Hostname()
	if name == "" {
		name = "localhost"
	}
	certPEM, keyPEM, err := selfSigned(name)
	if err != nil {
		return "", "", err
	}
	if err := t.WriteOwned(webKey, keyPEM, 0o600, 0, 0); err != nil {
		return "", "", err
	}
	return webCert, webKey, t.WriteOwned(webCert, certPEM, 0o644, 0, 0)
}

// panelNames 是面板自有证书（Let's Encrypt
// 或上传的）上的名称，若没有则为空。
func (m *Manager) panelNames(full, key string) []string {
	if !m.exists(key) {
		return nil
	}
	data, err := os.ReadFile(m.h.Path(full))
	if err != nil {
		return nil
	}
	block, _ := pem.Decode(data)
	if block == nil {
		return nil
	}
	c, err := x509.ParseCertificate(block.Bytes)
	if err != nil {
		return nil
	}
	var names []string
	for _, n := range c.DNSNames {
		if n = strings.ToLower(n); validServerName(n) && !slices.Contains(names, n) {
			names = append(names, n)
		}
	}
	return names
}

// validServerName 将证书中的名称限制为 server_name 能够安全
// 接受的名称：主机名，通配符以 "*." 开头。
func validServerName(n string) bool {
	n = strings.TrimPrefix(n, "*.")
	if n == "" || len(n) > 253 {
		return false
	}
	for _, label := range strings.Split(n, ".") {
		if label == "" || len(label) > 63 || label[0] == '-' || label[len(label)-1] == '-' {
			return false
		}
		for _, r := range label {
			if !(r >= 'a' && r <= 'z' || r >= '0' && r <= '9' || r == '-') {
				return false
			}
		}
	}
	return true
}

// PanelCertificateChanged 在面板名称上提供面板的新证书，
// 而 IP 地址继续使用 cpx-web 自有的证书；随后
// 证书存储会重新加载 cpx-web。
func (m *Manager) PanelCertificateChanged(ctx context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	if !m.exists(webConf) {
		return nil // 尚未设置
	}
	st, err := m.loadState()
	if err != nil {
		return err
	}
	_, mysql := m.installedProduct(MySQL)
	_, pg := m.installedProduct(PostgreSQL)
	if st.Manager == nil {
		mysql, pg = false, false
	}
	_, withPanel := panel.Load(m.h)
	withPanel = withPanel && panel.Installed(m.h)
	t := txn.New(m.h)
	data, err := m.webConfData(t, m.webPorts(st), mysql, pg, withPanel)
	if err == nil {
		err = t.WriteFile(webConf, render(webConfTmpl, data))
	}
	if err == nil && t.Changed {
		if _, err = m.h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t", "-q", "-c", webConf}}); err != nil {
			err = fmt.Errorf("nginx rejected the configuration: %w", err)
		}
	}
	if err != nil {
		return errors.Join(err, t.Rollback(context.WithoutCancel(ctx)))
	}
	return nil
}

// blowfishSecret 在多次设置之间保留 phpMyAdmin 的 cookie 加密密钥。
func (m *Manager) blowfishSecret() (string, error) {
	if data, err := os.ReadFile(m.h.Path(pmaConf)); err == nil {
		for _, line := range strings.Split(string(data), "\n") {
			if rest, ok := strings.CutPrefix(line, "$cfg['blowfish_secret'] = sodium_hex2bin('"); ok {
				if s, _, ok := strings.Cut(rest, "'"); ok && len(s) == 64 {
					return s, nil
				}
			}
		}
	}
	return randomHex(32)
}

func randomHex(n int) (string, error) {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

// ensureAccount 创建一个系统账户（不可登录，不创建家目录），或
// 返回已存在的账户。
func ensureAccount(ctx context.Context, h host.Host, name, home, comment string) (host.User, error) {
	u, err := h.LookupUser(name)
	if err == nil {
		return u, nil
	}
	if !errors.Is(err, host.ErrUserNotFound) {
		return host.User{}, err
	}
	if _, err := h.Run(ctx, host.Command{Name: "useradd", Args: []string{
		"--system", "--user-group", "--no-create-home", "--home-dir", home, "--shell", "/usr/sbin/nologin", "--comment", comment, name,
	}}); err != nil {
		return host.User{}, err
	}
	return h.LookupUser(name)
}

// LoginSpec 请求对某个数据库进行一次性登录。
type LoginSpec struct {
	Server   string `json:"server"`
	Database string `json:"database"`
}

// Login 是一个登录链接：位于 cpx-web 的 Port 上的 Path，在
// Expires 之前可使用一次。
type Login struct {
	Path    string    `json:"path"`
	Port    int       `json:"port"`
	Tool    string    `json:"tool"`
	Expires time.Time `json:"expires"`
}

// Login 创建一个对一个数据库拥有完全访问权限的临时用户（有效期
// 为 SessionTTL），以及一个一次性链接，用它可将浏览器登录到
// 管理器中。从不涉及客户自己的用户和
// 密码。
func (m *Manager) Login(ctx context.Context, spec LoginSpec) (Login, error) {
	if err := (DatabaseSpec{Server: spec.Server, Name: spec.Database}).validate(); err != nil {
		return Login{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	e, err := m.engineFor(spec.Server)
	if err != nil {
		return Login{}, err
	}
	st, err := m.loadState()
	if err != nil {
		return Login{}, opError(err)
	}
	if st.Manager == nil {
		return Login{}, invalid("the database manager is not set up")
	}
	tool, page, ready := "phpmyadmin", "/phpmyadmin/cpx-sso.php?token=", m.exists(pmaIndex)
	if spec.Server == PostgreSQL {
		tool, page, ready = "adminer", "/adminer/?cpx_token=", m.exists(adminerIndex)
	}
	if !ready {
		return Login{}, invalid("%s is not installed; set the database manager up again", tool)
	}
	if _, ok := st.Databases[key(spec.Server, spec.Database)]; !ok {
		return Login{}, invalid("database %s is not managed by Cpx", spec.Database)
	}
	m.sweepLocked(ctx, st)

	suffix, err := randomHex(6)
	if err != nil {
		return Login{}, opError(err)
	}
	password, err := randomHex(24)
	if err != nil {
		return Login{}, opError(err)
	}
	user := sessionPrefix + suffix
	expires := m.now().Add(SessionTTL)
	if err := e.createSession(ctx, user, password, spec.Database, expires); err != nil {
		return Login{}, opError(err)
	}
	st.Sessions = append(st.Sessions, session{Server: spec.Server, User: user, Database: spec.Database, Expires: expires})
	if err := m.saveState(st); err != nil {
		_ = e.dropSession(ctx, user, spec.Database)
		return Login{}, opError(err)
	}

	token, err := randomHex(32)
	if err != nil {
		return Login{}, opError(err)
	}
	linkExpires := m.now().Add(tokenTTL)
	body, _ := json.Marshal(map[string]any{
		"server": spec.Server, "user": user, "password": password, "database": spec.Database, "expires": linkExpires.Unix(),
	})
	acct, err := m.h.LookupUser(AdminUser)
	if err != nil {
		return Login{}, opError(err)
	}
	p := m.h.Path(adminTokens + "/" + token + ".json")
	if err := os.WriteFile(p, body, 0o600); err != nil {
		return Login{}, opError(err)
	}
	if err := m.h.Chown(p, acct.UID, acct.GID); err != nil {
		_ = os.Remove(p)
		return Login{}, opError(err)
	}
	return Login{Path: page + token, Port: m.webPort(st), Tool: tool, Expires: linkExpires.UTC()}, nil
}

// Run 在 agent 运行期间执行清理：过期的登录用户、未使用的
// 链接和旧备份。
func (m *Manager) Run(ctx context.Context) {
	tick := time.NewTicker(5 * time.Minute)
	defer tick.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
			m.Sweep(ctx)
		}
	}
}

// Sweep 执行一轮 Run 的清理。
func (m *Manager) Sweep(ctx context.Context) {
	m.mu.Lock()
	defer m.mu.Unlock()
	st, err := m.loadState()
	if err != nil {
		return
	}
	m.sweepLocked(ctx, st)
	_ = m.saveState(st)
}

func (m *Manager) sweepLocked(ctx context.Context, st *state) {
	now := m.now()
	st.Sessions = slices.DeleteFunc(st.Sessions, func(s session) bool {
		if s.Expires.After(now) {
			return false
		}
		e, ok := m.engines[s.Server]
		if !ok {
			return true
		}
		return e.dropSession(ctx, s.User, s.Database) == nil
	})
	for _, dir := range []struct {
		path string
		age  time.Duration
	}{{adminTokens, 2 * tokenTTL}, {BackupDir, BackupRetention}} {
		entries, _ := os.ReadDir(m.h.Path(dir.path))
		for _, e := range entries {
			fi, err := e.Info()
			if err != nil || now.Sub(fi.ModTime()) <= dir.age {
				continue
			}
			switch {
			case fi.Mode().IsRegular():
				_ = os.Remove(filepath.Join(m.h.Path(dir.path), e.Name()))
			case fi.IsDir() && dir.path == BackupDir && strings.HasPrefix(e.Name(), "upgrade-") && !m.keeps(dir.path+"/"+e.Name()):
				// 某次升级的转储文件（以及保存的软件包）。
				_ = os.RemoveAll(filepath.Join(m.h.Path(dir.path), e.Name()))
			}
		}
	}
}
