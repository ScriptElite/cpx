// Package site 负责开通网站：拥有网站的系统账户、其目录、
// 一个 Nginx 虚拟主机和一个 PHP-FPM 池。
//
// 服务器上的目录布局（Ubuntu 24.04）：
//
//	/home/<user>/                          客户主目录，<user>:www-data 0710
//	/home/<user>/tmp/                      PHP 临时文件与会话
//	/home/<user>/web/<domain>/public_html/ 文档根目录
//	/home/<user>/web/<domain>/logs/        PHP 错误日志
//	/var/log/cpx/sites/<domain>/           Nginx 日志，root:<user> 0750
//	/etc/nginx/sites-available/<domain>.conf（另有 sites-enabled 符号链接）
//	/etc/php/<version>/fpm/pool.d/<domain>.conf
//	/run/php/cpx-<domain>.sock          PHP-FPM 套接字
//
// 每个操作都是幂等且事务化的：执行两次结果相同，中途失败会恢复
// 之前的状态。
package site

import (
	"context"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/tuning"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// userComment 标记由 Cpx 创建的账户。不带该标记的账户
// 绝不会被接管或删除。
const userComment = "Cpx site user"

// OperationError 表示一个合法请求在服务器上执行失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// Spec 是站点的期望状态。
type Spec struct {
	Domain     string   `json:"domain"`
	User       string   `json:"user"`
	PHPVersion string   `json:"php_version"`
	Aliases    []string `json:"aliases"`
	// PreferredHost 是域名与其 www. 配对（www.<domain>，或不带 www. 的
	// 域名）中访客最终应停留的那一个。对另一个名称的请求会在到达应用之前
	// 得到指向它的 301，并保留路径和查询。为空时两个名称都按原样提供。
	PreferredHost string `json:"preferred_host"`
	// TLS 让站点同时通过 HTTPS 提供；nil 表示仅 HTTP。
	TLS *TLSSpec `json:"tls"`
	// WebRoot 是 Nginx 提供的目录，相对于站点目录：
	// "public_html"（默认），或例如 Laravel 应用的
	// "laravel/current/public"。
	WebRoot string `json:"web_root"`
	// Proxy 把请求交给本地应用服务器（Octane）。
	Proxy *ProxySpec `json:"proxy"`
	// WebSockets 把路径转发给本地 WebSocket 服务器（Reverb）。
	WebSockets []WebSocketSpec `json:"websockets"`
	// Maintenance 向访客展示维护页；nil 表示正常提供站点。
	Maintenance *MaintenanceSpec `json:"maintenance"`
	// Suspended 用 503 和暂停页应答每个请求
	//（Let's Encrypt 验证除外）。文件、数据库和 PHP-FPM 池保留；
	// 不会向 PHP 或应用服务器传递任何内容。
	Suspended bool `json:"suspended"`
	// SuspendReason 是显示在暂停页上的一行说明（管理员填写）；为空时
	// 暂停页只显示通用文案。
	SuspendReason string `json:"suspend_reason"`
	// WebServer 为 "nginx"（默认：Nginx 把 PHP 交给 PHP-FPM）或
	// "apache"（Nginx 位于 Apache 之前，由 Apache 读取 .htaccess 文件）。
	WebServer string `json:"web_server"`
	// PHP 保存站点自己的 PHP 设置；nil 表示使用服务器的设置。
	PHP *PHPSpec `json:"php"`
	// Subdomains 由各自的文档根目录提供服务（见 domains.go）。
	Subdomains []SubdomainSpec `json:"subdomains"`
	// Redirects 把主机名或路径转到别处。
	Redirects []RedirectSpec `json:"redirects"`
	// ErrorPages 替换 Web 服务器自带的页面："403"、"404" 和
	// "50x" 映射到 HTML。
	ErrorPages map[string]string `json:"error_pages"`
	// NginxDirectives 写入站点的 Nginx server 块，
	// ApacheDirectives 写入其 Apache vhost。二者在生效前都会先经过测试。
	NginxDirectives  string `json:"nginx_directives"`
	ApacheDirectives string `json:"apache_directives"`
	// Cache 保存页面缓存、浏览器缓存和压缩设置（见
	// cache.go）；nil 则沿用 Nginx 的默认值。
	Cache *CacheSpec `json:"cache"`
	// NoIndex 发送 X-Robots-Tag: noindex，用于预发布副本。
	NoIndex bool `json:"noindex"`
	// PanelURL 是面板地址（https://name:port/），用于新文档根目录默认页上的
	// 登录按钮；为空则不显示该按钮。
	PanelURL string `json:"panel_url"`
}

// DefaultWebRoot 是新站点的文档根目录。
const DefaultWebRoot = "public_html"

// TLSSpec 指定站点使用哪个已安装的证书（见 cert 包）。
type TLSSpec struct {
	Certificate string `json:"certificate"`
	// Redirect 用 301 把普通 HTTP 请求转到 HTTPS，
	// Let's Encrypt 验证请求除外。
	Redirect bool `json:"redirect"`
}

// Result 描述已开通的站点。
type Result struct {
	Domain       string `json:"domain"`
	User         string `json:"user"`
	UID          int    `json:"uid"`
	Home         string `json:"home"`
	DocumentRoot string `json:"document_root"`
	PHPVersion   string `json:"php_version"`
	PHPSocket    string `json:"php_socket"`
	NginxConfig  string `json:"nginx_config"`
	ApacheConfig string `json:"apache_config,omitempty"`
	FPMConfig    string `json:"fpm_config"`
	UserCreated  bool   `json:"user_created"`
	Changed      bool   `json:"changed"`
}

// DeleteSpec 说明删除站点时要一并移除的内容。
type DeleteSpec struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
	// RemoveFiles 删除 /home/<user>/web/<domain> 和 Nginx 日志。
	RemoveFiles bool `json:"remove_files"`
	// RemoveUser 在账户已无站点时删除该账户及其主目录。
	RemoveUser bool `json:"remove_user"`
}

// DeleteResult 描述已移除的内容。
type DeleteResult struct {
	Domain       string `json:"domain"`
	FilesRemoved bool   `json:"files_removed"`
	UserRemoved  bool   `json:"user_removed"`
}

// Manager 在 Host 上应用站点变更。各项操作串行执行。
type Manager struct {
	h       host.Host
	webUser string
	mu      sync.Mutex

	// MaxChildren 设置后，为站点返回临时的 PHP-FPM 工作进程上限
	//（见 monitor 包）；0 表示 DefaultMaxChildren。
	MaxChildren func(domain string) int
}

// DefaultMaxChildren 是站点池可运行的 PHP-FPM 工作进程数。
const DefaultMaxChildren = 10

// NewManager 返回一个 Manager。webUser 是 Nginx 运行所用的账户。
func NewManager(h host.Host, webUser string) *Manager {
	return &Manager{h: h, webUser: webUser}
}

type paths struct {
	home, siteDir, docroot, logDir, socket, status, nginxAvail, nginxEnabled, fpm string
}

func layout(domain, user, php, webRoot string) paths {
	home := "/home/" + user
	site := home + "/web/" + domain
	if webRoot == "" {
		webRoot = DefaultWebRoot
	}
	return paths{
		home:         home,
		siteDir:      site,
		docroot:      site + "/" + webRoot,
		logDir:       "/var/log/cpx/sites/" + domain,
		socket:       PHPSocket(domain),
		status:       StatusSocket(domain),
		nginxAvail:   "/etc/nginx/sites-available/" + domain + ".conf",
		nginxEnabled: "/etc/nginx/sites-enabled/" + domain + ".conf",
		fpm:          fpmPool(php, domain),
	}
}

func fpmPool(php, domain string) string { return "/etc/php/" + php + "/fpm/pool.d/" + domain + ".conf" }

// PHPSocket 是站点 PHP-FPM 池的监听位置。
func PHPSocket(domain string) string { return "/run/php/cpx-" + domain + ".sock" }

// StatusSocket 是站点 PHP-FPM 池应答状态请求的位置。
func StatusSocket(domain string) string { return "/run/php/cpx-" + domain + ".status.sock" }

// ExtraDir 保存由 agent 其他部分（security 包）写入的站点 Nginx 片段：
// WAF 模式、受保护文件夹、被拦截的路径。其中的每个 *.conf 都会被包含进
// 站点的 server 块。
func ExtraDir(domain string) string { return ExtraRoot + "/" + domain }

// ExtraRoot 保存所有站点的 ExtraDir。
const ExtraRoot = "/etc/cpx/nginx/sites"

// AccessLog 是站点的 Nginx 访问日志。
func AccessLog(domain string) string { return "/var/log/cpx/sites/" + domain + "/access.log" }

// Domains 按本包写入的 vhost 列出服务器上的站点：
// /etc/nginx/sites-available/<domain>.conf，且其第二行写有同一个域名。
// 该目录中的其他 vhost（默认站点、webmail、手写的配置）不算站点。
func Domains(h host.Host) []string {
	dir := h.Path("/etc/nginx/sites-available")
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil
	}
	var out []string
	for _, e := range entries {
		domain, ok := strings.CutSuffix(e.Name(), ".conf")
		if !ok || e.IsDir() || ValidateDomain(domain) != nil {
			continue
		}
		data, err := os.ReadFile(filepath.Join(dir, e.Name()))
		if err != nil || !txn.HasMarker(data) {
			continue
		}
		_, rest, _ := strings.Cut(string(data), "\n")
		if strings.HasPrefix(rest, "# Site: "+domain+" ") {
			out = append(out, domain)
		}
	}
	sort.Strings(out)
	return out
}

// tempLimit 是站点的临时 PHP 工作进程上限，或 0。
func (m *Manager) tempLimit(domain string) int {
	if m.MaxChildren != nil {
		return max(m.MaxChildren(domain), 0)
	}
	return 0
}

// PHPVersions 列出已安装 PHP-FPM 的 PHP 版本。
func (m *Manager) PHPVersions() ([]string, error) {
	entries, err := os.ReadDir(m.h.Path("/etc/php"))
	if errors.Is(err, os.ErrNotExist) {
		return []string{}, nil
	}
	if err != nil {
		return nil, err
	}
	versions := []string{}
	for _, e := range entries {
		if ValidatePHPVersion(e.Name()) != nil {
			continue
		}
		if fi, err := os.Stat(m.h.Path("/etc/php/" + e.Name() + "/fpm/pool.d")); err == nil && fi.IsDir() {
			versions = append(versions, e.Name())
		}
	}
	sort.Strings(versions)
	return versions, nil
}

// Apply 创建或更新站点，使其与 spec 一致。
func (m *Manager) Apply(ctx context.Context, spec Spec) (res Result, err error) {
	if err := spec.validate(); err != nil {
		return Result{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.apply(ctx, spec)
}

// apply 是持有锁时对合法 spec 执行 Apply 的内部实现。
func (m *Manager) apply(ctx context.Context, spec Spec) (res Result, err error) {
	versions, err := m.PHPVersions()
	if err != nil {
		return Result{}, &OperationError{err}
	}
	if !contains(versions, spec.PHPVersion) {
		return Result{}, invalid("PHP %s is not installed (installed: %s)", spec.PHPVersion, strings.Join(versions, ", "))
	}
	apache := spec.WebServer == WebApache
	if apache && !m.ApacheReady() {
		return Result{}, invalid("%s", i18n.T(ctx, "Apache is not installed; install it from Software first"))
	}
	web, err := m.h.LookupUser(m.webUser)
	if err != nil {
		return Result{}, &OperationError{fmt.Errorf("web server user %q: %w", m.webUser, err)}
	}

	p := layout(spec.Domain, spec.User, spec.PHPVersion, spec.WebRoot)
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
				err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
			}
			var v *ValidationError
			if !errors.As(err, &v) {
				err = &OperationError{err}
			}
		}
	}()

	u, created, err := m.ensureUser(ctx, t, spec.User, p.home)
	if err != nil {
		return Result{}, err
	}
	// 已从这个名称改名离开的站点，其文件夹会保留为新文件夹的链接
	//（见 Rename）；如果有同名的新站点，则替换它。
	if err := m.dropRenameLink(t, p.siteDir); err != nil {
		return Result{}, err
	}

	// 主目录位于 root 所有的 /home 中，因此由 root 创建。
	// 其下的所有内容都以客户身份创建。
	if err := t.RootDir(p.home, 0o710, u.UID, web.GID); err != nil {
		return Result{}, err
	}
	if err := t.UserDirs(ctx, u.Name, "0700", p.home+"/tmp"); err != nil {
		return Result{}, err
	}
	if err := t.UserDirs(ctx, u.Name, "0755", p.home+"/web", p.siteDir); err != nil {
		return Result{}, err
	}
	if err := t.UserDirs(ctx, u.Name, "0750", p.siteDir+"/logs"); err != nil {
		return Result{}, err
	}
	// public_html 始终存在；其他 Web 根目录（如 Laravel 的发布目录）
	// 由部署到那里的程序创建。
	public := p.siteDir + "/" + DefaultWebRoot
	_, statErr := os.Lstat(m.h.Path(public))
	newDocroot := errors.Is(statErr, os.ErrNotExist)
	if err := t.UserDirs(ctx, u.Name, "0755", public); err != nil {
		return Result{}, err
	}
	data := tmplData{
		Marker:       txn.Marker,
		Domain:       spec.Domain,
		User:         u.Name,
		PHPVersion:   spec.PHPVersion,
		WebUser:      m.webUser,
		ServerNames:  strings.Join(append([]string{spec.Domain}, spec.Aliases...), " "),
		Home:         p.home,
		SiteDir:      p.siteDir,
		DocumentRoot: p.docroot,
		LogDir:       p.logDir,
		PHPSocket:    p.socket,
		StatusSocket: p.status,
		IPv6:         m.hasIPv6(),
		ACMERoot:     cert.Webroot,
		Apache:       apache,
		ApachePort:   ApachePort,
		Aliases:      spec.Aliases,
		ExtraConf:    ExtraDir(spec.Domain) + "/*.conf",
	}
	certNames, err := m.tlsData(&data, spec.TLS)
	if err != nil {
		return Result{}, err
	}
	webData(&data, spec)
	fillCache(&data, spec)
	data.NoIndex = spec.NoIndex
	domainData(&data, spec, p.siteDir, certNames)
	poolData(&data, spec.PHP, m.tempLimit(spec.Domain))
	if newDocroot {
		index := host.AsUser(u.Name, host.Command{Name: "tee", Args: []string{public + "/index.html"}, Stdin: placeholderPage(spec.Domain, spec.PHPVersion, spec.PanelURL)})
		if _, err := m.h.Run(ctx, index); err != nil {
			return Result{}, err
		}
	}
	// 子域名：缺失的文档根目录会以站点用户身份创建，
	// 并附带一个占位页。
	for _, sub := range spec.Subdomains {
		root := p.siteDir + "/" + sub.WebRoot
		if _, err := os.Lstat(m.h.Path(root)); !errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err := t.UserDirs(ctx, u.Name, "0755", root); err != nil {
			return Result{}, err
		}
		index := host.AsUser(u.Name, host.Command{Name: "tee", Args: []string{root + "/index.html"}, Stdin: placeholderPage(sub.Name, spec.PHPVersion, spec.PanelURL)})
		if _, err := m.h.Run(ctx, index); err != nil {
			return Result{}, err
		}
	}
	if err := m.writeErrorPages(t, spec); err != nil {
		return Result{}, err
	}
	if err := t.RootDir("/var/log/cpx/sites", 0o755, 0, 0); err != nil {
		return Result{}, err
	}
	if err := t.RootDir(p.logDir, 0o750, 0, u.GID); err != nil {
		return Result{}, err
	}
	// 每个 vhost 都从共享的 webroot 应答 Let's Encrypt 验证。
	for _, d := range []string{"/var/lib/cpx", cert.Webroot, cert.Webroot + "/.well-known", cert.ChallengeDir} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return Result{}, err
		}
	}
	// 默认服务器（以及它与每个 HTTPS 站点共用的 tls.conf）：
	// 本站点尚未提供的域名不得落到其他站点。
	if err := m.writeDefaultSite(t); err != nil {
		return Result{}, err
	}

	// 页面缓存归 Web 服务器所有；关闭它会丢弃已保留的内容，
	// 因此再次开启时会从空开始。
	if data.Cache != nil && data.Cache.Page {
		for _, d := range []string{"/var/cache/cpx", CacheRoot} {
			if err := t.RootDir(d, 0o755, 0, 0); err != nil {
				return Result{}, err
			}
		}
		if err := t.RootDir(CacheDir(spec.Domain), 0o700, web.UID, web.GID); err != nil {
			return Result{}, err
		}
	} else if m.exists(CacheDir(spec.Domain)) {
		if err := os.RemoveAll(m.h.Path(CacheDir(spec.Domain))); err != nil {
			return Result{}, err
		}
	}

	// 每个 vhost 都会继承的服务器级 Nginx 限制（服务）。
	if err := tuning.WriteNginx(t, tuning.Load(m.h).Nginx); err != nil {
		return Result{}, err
	}

	if data.ProxyPort != 0 || len(data.WebSockets) > 0 {
		if err := t.RootDir("/etc/nginx/conf.d", 0o755, 0, 0); err != nil {
			return Result{}, err
		}
		if err := t.WriteFile(websocketConf, wsConf); err != nil {
			return Result{}, err
		}
	}
	if spec.Suspended {
		if err := t.RootDir(SuspendedDir, 0o755, 0, 0); err != nil {
			return Result{}, err
		}
		if err := t.WriteFile(suspendedPage(spec.Domain), suspendedContent(spec.Domain, spec.SuspendReason)); err != nil {
			return Result{}, err
		}
	} else if err := t.RemoveFile(suspendedPage(spec.Domain)); err != nil {
		return Result{}, err
	}
	if spec.Maintenance != nil {
		if err := t.RootDir(MaintenanceDir, 0o755, 0, 0); err != nil {
			return Result{}, err
		}
		if err := t.WriteFile(maintenancePage(spec.Domain), pageContent(spec.Domain, spec.Maintenance.HTML)); err != nil {
			return Result{}, err
		}
	} else if err := t.RemoveFile(maintenancePage(spec.Domain)); err != nil {
		return Result{}, err
	}

	// PHP-FPM：每个站点一个池。切换到其他 PHP 版本时，会从旧版本中
	// 移除该池。
	reload := []string{spec.PHPVersion}
	if err := t.WriteFile(p.fpm, render(fpmTmpl, data)); err != nil {
		return Result{}, err
	}
	for _, v := range versions {
		if v == spec.PHPVersion {
			continue
		}
		before := t.Changed
		t.Changed = false
		if err := t.RemoveFile(fpmPool(v, spec.Domain)); err != nil {
			return Result{}, err
		}
		if t.Changed {
			reload = append(reload, v)
		}
		t.Changed = t.Changed || before
	}

	// Apache：只有当站点运行在其后时，vhost 才存在。
	before := t.Changed
	t.Changed = false
	if apache {
		if err := t.WriteFile(apacheAvail(spec.Domain), render(apacheTmpl, data)); err != nil {
			return Result{}, err
		}
		if err := t.Symlink(apacheAvail(spec.Domain), apacheEnabled(spec.Domain)); err != nil {
			return Result{}, err
		}
	} else if err := m.removeApacheSite(t, spec.Domain); err != nil {
		return Result{}, err
	}
	apacheChanged := t.Changed
	t.Changed = t.Changed || before

	if err := t.WriteFile(p.nginxAvail, render(nginxTmpl, data)); err != nil {
		return Result{}, err
	}
	if err := t.Symlink(p.nginxAvail, p.nginxEnabled); err != nil {
		return Result{}, err
	}

	res = Result{
		Domain:       spec.Domain,
		User:         u.Name,
		UID:          u.UID,
		Home:         p.home,
		DocumentRoot: p.docroot,
		PHPVersion:   spec.PHPVersion,
		PHPSocket:    p.socket,
		NginxConfig:  p.nginxAvail,
		FPMConfig:    p.fpm,
		UserCreated:  created,
		Changed:      t.Changed,
	}
	if apache {
		res.ApacheConfig = apacheAvail(spec.Domain)
	}
	if !t.Changed {
		return res, nil
	}
	if err := m.checkAndReload(ctx, t, reload, apacheChanged); err != nil {
		return Result{}, err
	}
	return res, nil
}

// removeApacheSite 移除站点的 Apache vhost（如果存在）。
func (m *Manager) removeApacheSite(t *txn.Tx, domain string) error {
	if err := t.Unlink(apacheEnabled(domain)); err != nil {
		return err
	}
	return t.RemoveFile(apacheAvail(domain))
}

// Delete 移除站点的 Web 服务器配置，并按需移除其
// 文件和账户。
func (m *Manager) Delete(ctx context.Context, spec DeleteSpec) (res DeleteResult, err error) {
	if err := ValidateDomain(spec.Domain); err != nil {
		return DeleteResult{}, err
	}
	if err := ValidateUser(spec.User); err != nil {
		return DeleteResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	versions, err := m.PHPVersions()
	if err != nil {
		return DeleteResult{}, &OperationError{err}
	}
	p := layout(spec.Domain, spec.User, "", "")
	res = DeleteResult{Domain: spec.Domain}

	t := txn.New(m.h)
	fail := func(err error) (DeleteResult, error) {
		if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		var v *ValidationError
		if errors.As(err, &v) {
			return DeleteResult{}, err
		}
		return DeleteResult{}, &OperationError{err}
	}

	if err := t.Unlink(p.nginxEnabled); err != nil {
		return fail(err)
	}
	if err := t.RemoveFile(p.nginxAvail); err != nil {
		return fail(err)
	}
	if err := t.RemoveFile(maintenancePage(spec.Domain)); err != nil {
		return fail(err)
	}
	if err := t.RemoveFile(suspendedPage(spec.Domain)); err != nil {
		return fail(err)
	}
	for k := range errorCodes {
		if err := t.RemoveFile(errorPageFile(spec.Domain, k)); err != nil {
			return fail(err)
		}
	}
	before := t.Changed
	t.Changed = false
	if err := m.removeApacheSite(t, spec.Domain); err != nil {
		return fail(err)
	}
	apacheChanged := t.Changed
	t.Changed = t.Changed || before
	var reload []string
	for _, v := range versions {
		before := t.Changed
		t.Changed = false
		if err := t.RemoveFile(fpmPool(v, spec.Domain)); err != nil {
			return fail(err)
		}
		if t.Changed {
			reload = append(reload, v)
		}
		t.Changed = t.Changed || before
	}
	if t.Changed {
		if err := m.checkAndReload(ctx, t, reload, apacheChanged); err != nil {
			return fail(err)
		}
	}
	// 从这里开始已没有东西在提供该站点，因此文件移除是最终操作。
	if err := os.RemoveAll(m.h.Path(ExtraDir(spec.Domain))); err != nil {
		return res, &OperationError{err}
	}
	if err := os.RemoveAll(m.h.Path(ErrorPagesRoot + "/" + spec.Domain)); err != nil {
		return res, &OperationError{err}
	}
	if err := os.RemoveAll(m.h.Path(CacheDir(spec.Domain))); err != nil {
		return res, &OperationError{err}
	}

	u, err := m.h.LookupUser(spec.User)
	userExists := err == nil
	if err != nil && !errors.Is(err, host.ErrUserNotFound) {
		return res, &OperationError{err}
	}

	if spec.RemoveFiles {
		if err := os.RemoveAll(m.h.Path(p.logDir)); err != nil {
			return res, &OperationError{err}
		}
		if userExists {
			if _, err := m.h.Run(ctx, host.AsUser(u.Name, host.Command{Name: "rm", Args: []string{"-rf", "--one-file-system", p.siteDir}})); err != nil {
				return res, &OperationError{err}
			}
		}
		// 改名留下的链接（旧名 → 此文件夹）会随之一并移除。
		m.removeRenameLinks(p.home+"/web", spec.Domain)
		res.FilesRemoved = true
	}

	if spec.RemoveUser && userExists {
		if u.Comment != userComment {
			return res, &OperationError{fmt.Errorf("user %q was not created by Cpx; not removing it", u.Name)}
		}
		left, err := os.ReadDir(m.h.Path(p.home + "/web"))
		if err != nil && !errors.Is(err, os.ErrNotExist) {
			return res, &OperationError{err}
		}
		if len(left) > 0 {
			return res, nil // 还有其他站点在使用该账户
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "userdel", Args: []string{u.Name}}); err != nil {
			return res, &OperationError{err}
		}
		// 账户已不存在，因此其主目录内不会有并发操作。
		if err := os.RemoveAll(m.h.Path(p.home)); err != nil {
			return res, &OperationError{err}
		}
		res.UserRemoved = true
	}
	// 已经消失的账户（中途停止的迁移、在 userdel 之后中断的删除），
	// 只要其主目录中不再留有站点文件夹，就视为已移除，
	// 以便面板也将其遗忘。
	if spec.RemoveUser && !userExists {
		left, err := os.ReadDir(m.h.Path(p.home + "/web"))
		if err != nil && !errors.Is(err, os.ErrNotExist) {
			return res, &OperationError{err}
		}
		res.UserRemoved = len(left) == 0
	}
	return res, nil
}

// AccountExists 报告站点的系统账户是否在服务器上。
func (m *Manager) AccountExists(name string) (bool, error) {
	if err := ValidateUser(name); err != nil {
		return false, err
	}
	_, err := m.h.LookupUser(name)
	if errors.Is(err, host.ErrUserNotFound) {
		return false, nil
	}
	return err == nil, err
}

// ensureUser 返回站点的账户，不存在时创建它。
func (m *Manager) ensureUser(ctx context.Context, t *txn.Tx, name, home string) (host.User, bool, error) {
	u, err := m.h.LookupUser(name)
	if err == nil {
		if u.Comment != userComment || u.UID < 1000 {
			return host.User{}, false, invalid("user %q already exists and was not created by Cpx", name)
		}
		if filepath.Clean(u.Home) != home {
			return host.User{}, false, invalid("user %q has home %s, expected %s", name, u.Home, home)
		}
		return u, false, nil
	}
	if !errors.Is(err, host.ErrUserNotFound) {
		return host.User{}, false, err
	}
	add := host.Command{Name: "useradd", Args: []string{
		"--home-dir", home, "--no-create-home", "--shell", "/usr/sbin/nologin",
		"--user-group", "--comment", userComment, name,
	}}
	if _, err := m.h.Run(ctx, add); err != nil {
		return host.User{}, false, err
	}
	t.Changed = true
	t.OnUndo(func(ctx context.Context) error {
		_, err := m.h.Run(ctx, host.Command{Name: "userdel", Args: []string{name}})
		return err
	})
	u, err = m.h.LookupUser(name)
	if err != nil {
		return host.User{}, false, fmt.Errorf("user %q missing after useradd: %w", name, err)
	}
	return u, true, nil
}

// checkAndReload 校验新配置并重载服务。
// 如果校验失败，调用方的回滚会在任何重载发生之前恢复旧文件。
// 如果重载失败，则回滚文件，并用旧配置再次重载服务。
func (m *Manager) checkAndReload(ctx context.Context, t *txn.Tx, phpVersions []string, apache bool) error {
	for _, v := range phpVersions {
		if _, err := m.h.Run(ctx, host.Command{Name: "php-fpm" + v, Args: []string{"-t"}}); err != nil {
			return fmt.Errorf("PHP-FPM %s rejected the configuration: %w", v, err)
		}
	}
	// Apache 自身已不在时被移除的 vhost 无需检查。
	apache = apache && m.exists("/usr/sbin/apache2")
	if apache {
		if out, err := m.h.Run(ctx, host.Command{Name: "apache2ctl", Args: []string{"configtest"}}); err != nil {
			return configError("apache", out, err)
		}
	}
	if out, err := m.h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t"}}); err != nil {
		return configError("nginx", out, err)
	}

	units := []string{}
	for _, v := range phpVersions {
		units = append(units, "php"+v+"-fpm")
	}
	// 先 Apache 后 Nginx，这样 Nginx 不会在 Apache 尚不认识某站点时
	// 就把该站点的请求发给它。
	if apache {
		units = append(units, "apache2")
	}
	units = append(units, "nginx")
	for _, unit := range units {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", unit}}); err != nil {
			rbErr := t.Rollback(context.WithoutCancel(ctx))
			for _, u := range units {
				_, _ = m.h.Run(context.WithoutCancel(ctx), host.Command{Name: "systemctl", Args: []string{"reload", u}})
			}
			return errors.Join(fmt.Errorf("reloading %s failed: %w", unit, err), rbErr)
		}
	}
	return nil
}

// tlsData 填充 vhost 的 HTTPS 部分。证书必须已经安装
//（ssl.issue 或 ssl.install）。
// 它返回证书所提供的名称。
func (m *Manager) tlsData(d *tmplData, spec *TLSSpec) ([]string, error) {
	if spec == nil {
		return nil, nil
	}
	if err := cert.ValidateName(spec.Certificate); err != nil {
		return nil, err
	}
	full, key := cert.Files(spec.Certificate)
	info, err := cert.ReadInfo(m.h.Path(full), spec.Certificate)
	if errors.Is(err, os.ErrNotExist) {
		return nil, invalid("certificate %q is not installed", spec.Certificate)
	}
	if err != nil {
		return nil, err
	}
	if _, err := os.Stat(m.h.Path(key)); err != nil {
		return nil, invalid("the private key of certificate %q is missing", spec.Certificate)
	}
	d.TLS, d.Redirect = true, spec.Redirect
	d.CertFile, d.KeyFile, d.TLSConf = full, key, cert.TLSConf
	if info.OCSP {
		if r := m.resolvers(); r != "" {
			d.Stapling, d.Resolvers = true, r
		}
	}
	return info.Names, nil
}

// resolvers 返回 resolv.conf 中的上游名称服务器，供 OCSP stapling 使用。
// 本地存根监听器会被跳过：Cpx 的 DNS 服务器可能已将其关闭。
func (m *Manager) resolvers() string {
	var out []string
	for _, f := range []string{"/run/systemd/resolve/resolv.conf", "/etc/resolv.conf"} {
		data, err := os.ReadFile(m.h.Path(f))
		if err != nil {
			continue
		}
		for _, line := range strings.Split(string(data), "\n") {
			fields := strings.Fields(line)
			if len(fields) != 2 || fields[0] != "nameserver" || strings.HasPrefix(fields[1], "127.") {
				continue
			}
			ip, err := netip.ParseAddr(fields[1])
			if err != nil || ip.Zone() != "" {
				continue
			}
			if ip.Is6() {
				out = append(out, "["+ip.String()+"]")
			} else {
				out = append(out, ip.String())
			}
		}
		if len(out) > 0 {
			break
		}
	}
	return strings.Join(out, " ")
}

// writeErrorPages 写入站点自有的错误页，并移除已不再需要的错误页。
func (m *Manager) writeErrorPages(t *txn.Tx, spec Spec) error {
	if len(spec.ErrorPages) > 0 {
		if err := t.RootDir(ErrorPagesRoot, 0o755, 0, 0); err != nil {
			return err
		}
		if err := t.RootDir(ErrorPagesRoot+"/"+spec.Domain, 0o755, 0, 0); err != nil {
			return err
		}
	}
	for k := range errorCodes {
		html, ok := spec.ErrorPages[k]
		if !ok {
			if err := t.RemoveFile(errorPageFile(spec.Domain, k)); err != nil {
				return err
			}
			continue
		}
		if err := t.WriteFile(errorPageFile(spec.Domain, k), errorPageContent(html)); err != nil {
			return err
		}
	}
	return nil
}

// configError 描述失败的配置测试：测试已运行并被拒绝时为 ConfigError，
// 无法运行时为普通错误。
func configError(server, out string, err error) error {
	if host.ExitCode(err) <= 0 {
		return fmt.Errorf("%s configuration test failed: %w", server, err)
	}
	return &ConfigError{Server: server, Output: testOutput(out, err)}
}

// testOutput 是配置测试打印的内容，去掉了只说明测试正在运行的行。
func testOutput(out string, err error) string {
	text := out
	if text == "" {
		text = err.Error()
	}
	var keep []string
	for _, line := range strings.Split(text, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.Contains(line, "test failed") || strings.Contains(line, "syntax is ok") {
			continue
		}
		keep = append(keep, line)
	}
	if len(keep) == 0 {
		return err.Error()
	}
	return strings.Join(keep, "\n")
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

// hasIPv6 报告内核是否支持 IPv6；如果内核无 IPv6 却被要求监听 [::]，
// Nginx 会拒绝启动。
func (m *Manager) hasIPv6() bool {
	_, err := os.Stat(m.h.Path("/proc/net/if_inet6"))
	return err == nil
}

func contains(list []string, s string) bool {
	for _, v := range list {
		if v == s {
			return true
		}
	}
	return false
}
