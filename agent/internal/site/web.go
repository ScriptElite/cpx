package site

import (
	"net/netip"
	"regexp"
	"strings"
	"text/template"

	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// vhost 除了提供文件和 PHP 之外还能做什么：把请求交给长期运行的应用
// 服务器（Laravel Octane），转发 WebSocket 路径（Laravel Reverb），
// 以及向团队以外的所有人展示维护页。

// ProxySpec 把所有非静态文件的请求发送给本地 HTTP 服务器，
// 而不是 PHP-FPM。
type ProxySpec struct {
	Port int `json:"port"`
}

// WebSocketSpec 把 Path 之下的请求转发给本地 WebSocket 服务器。
type WebSocketSpec struct {
	// Path 以斜杠开头并以斜杠结尾，例如 "/app/"。
	Path string `json:"path"`
	Port int    `json:"port"`
}

// MaintenanceSpec 用 503 和维护页应答每个请求，但列出的地址、
// 打开过秘密链接的浏览器以及 Let's Encrypt 验证除外。
type MaintenanceSpec struct {
	// Allow 列出可以看到站点的 IP 地址和网段（CIDR）。
	Allow []string `json:"allow"`
	// Secret 设置后，访问 https://<domain>/<secret> 会设置一个 Cookie，
	// 允许该浏览器进入。
	Secret string `json:"secret"`
	// Retry 是以秒为单位的 Retry-After 头；0 表示不发送。
	Retry int `json:"retry"`
	// HTML 是展示的页面；为空时展示 Cpx 自带的页面。
	HTML string `json:"html"`
}

const (
	// MaintenanceDir 保存维护页，Nginx 可读。
	MaintenanceDir = "/var/lib/cpx/maintenance"
	// SuspendedDir 保存被暂停站点的页面。
	SuspendedDir = "/var/lib/cpx/suspended"
	// websocketConf 定义代理 vhost 所使用的 Connection 头映射。
	websocketConf = "/etc/nginx/conf.d/cpx-websocket.conf"
	maxAllow      = 100
	maxPageSize   = 256 << 10
)

var (
	wsPathRe = regexp.MustCompile(`^/([A-Za-z0-9._-]+/)*$`)
	secretRe = regexp.MustCompile(`^[A-Za-z0-9_-]{8,64}$`)
)

func validPort(p int) bool { return p >= 1024 && p <= 65535 }

func (s Spec) validateWeb() error {
	if s.Proxy != nil && !validPort(s.Proxy.Port) {
		return invalid("proxy.port must be between 1024 and 65535")
	}
	if len(s.WebSockets) > 10 {
		return invalid("at most 10 websocket paths are allowed")
	}
	seen := map[string]bool{}
	for _, w := range s.WebSockets {
		if !wsPathRe.MatchString(w.Path) || len(w.Path) > 64 || w.Path == "/" || strings.HasPrefix(w.Path, "/.well-known/") {
			return invalid("websocket path %q must look like /app/", w.Path)
		}
		if seen[w.Path] {
			return invalid("websocket path %q is listed twice", w.Path)
		}
		seen[w.Path] = true
		if !validPort(w.Port) {
			return invalid("websocket port must be between 1024 and 65535")
		}
	}
	if mt := s.Maintenance; mt != nil {
		if len(mt.Allow) > maxAllow {
			return invalid("at most %d allowed addresses are allowed", maxAllow)
		}
		for _, a := range mt.Allow {
			if _, err := parseAllow(a); err != nil {
				return invalid("%q is not an IP address or network", a)
			}
		}
		if mt.Secret != "" && !secretRe.MatchString(mt.Secret) {
			return invalid("maintenance.secret must be 8-64 letters, digits, - or _")
		}
		if mt.Retry < 0 || mt.Retry > 86400 {
			return invalid("maintenance.retry must be between 0 and 86400 seconds")
		}
		if len(mt.HTML) > maxPageSize {
			return invalid("the maintenance page must be smaller than 256 KB")
		}
	}
	return nil
}

// parseAllow 读取一个地址或 CIDR 形式的网段。
func parseAllow(s string) (netip.Prefix, error) {
	if strings.Contains(s, "/") {
		p, err := netip.ParsePrefix(s)
		return p.Masked(), err
	}
	a, err := netip.ParseAddr(s)
	if err != nil {
		return netip.Prefix{}, err
	}
	return netip.PrefixFrom(a, a.BitLen()), nil
}

// maintenanceVar 把域名转换为唯一的 Nginx 变量后缀：
// "." 和 "-" 映射为不同的序列，而域名中不含 "_"。
func maintenanceVar(domain string) string {
	return strings.NewReplacer(".", "_d", "-", "_h").Replace(domain)
}

// maintenancePage 是维护期间 Nginx 提供的文件。
func maintenancePage(domain string) string { return MaintenanceDir + "/" + domain + ".html" }

// defaultPage 使用纯 text/template：html/template 会丢弃标记注释。
// 域名是已经校验过的主机名。
var defaultPage = template.Must(template.New("page").Parse(`<!-- {{.Marker}}. Manual changes are overwritten. -->
<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>正在维护 · {{.Domain}}</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f6f8f8;color:#11191c}
main{max-width:30rem;padding:2rem 1.5rem;text-align:center}
h1{font-size:1.5rem;margin:0 0 .75rem}
p{margin:.25rem 0;line-height:1.55;color:#4b5b60}
@media (prefers-color-scheme:dark){body{background:#0f1719;color:#e3ecec}p{color:#9fb1b4}}
</style>
<main>
<h1>网站正在维护</h1>
<p><strong>{{.Domain}}</strong> 很快就会恢复，请稍后再试。</p>
</main>
</html>
`))

// pageContent 返回顶部带有 Cpx 标记的维护页，
// 使文件仍可被识别为 Cpx 所有。
func pageContent(domain, html string) []byte {
	if strings.TrimSpace(html) == "" {
		var b strings.Builder
		_ = defaultPage.Execute(&b, map[string]string{"Marker": txn.Marker, "Domain": domain})
		return []byte(b.String())
	}
	return []byte("<!-- " + txn.Marker + ". Manual changes are overwritten. -->\n" + html)
}

// suspendedPage 是站点被暂停期间 Nginx 提供的文件。
func suspendedPage(domain string) string { return SuspendedDir + "/" + domain + ".html" }

var suspendedTmpl = template.Must(template.New("suspended").Parse(`<!-- {{.Marker}}. Manual changes are overwritten. -->
<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>服务不可用 · {{.Domain}}</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f6f8f8;color:#11191c}
main{max-width:30rem;padding:2rem 1.5rem;text-align:center}
h1{font-size:1.5rem;margin:0 0 .75rem}
p{margin:.25rem 0;line-height:1.55;color:#4b5b60}
@media (prefers-color-scheme:dark){body{background:#0f1719;color:#e3ecec}p{color:#9fb1b4}}
</style>
<main>
<h1>网站暂时无法访问</h1>
<p><strong>{{.Domain}}</strong> 的主机账户已被停用。</p>
<p>如果你是网站所有者，请联系主机服务提供商。</p>
</main>
</html>
`))

func suspendedContent(domain string) []byte {
	var b strings.Builder
	_ = suspendedTmpl.Execute(&b, map[string]string{"Marker": txn.Marker, "Domain": domain})
	return []byte(b.String())
}

var wsConf = []byte(`# ` + txn.Marker + `. Manual changes are overwritten.
# Connection header for vhosts that proxy WebSockets (Octane, Reverb).
map $http_upgrade $cpx_connection_upgrade {
    default upgrade;
    ''      close;
}
`)

// webData 填充 vhost 的代理、WebSocket 和维护部分。
func webData(d *tmplData, s Spec) {
	if s.Suspended {
		// 被暂停的站点不运行任何东西：没有代理、没有 WebSocket、
		// 没有维护绕过。
		d.Suspended, d.SuspendedRoot = true, SuspendedDir
		return
	}
	if s.Proxy != nil {
		d.ProxyPort = s.Proxy.Port
	}
	d.WebSockets = s.WebSockets
	if mt := s.Maintenance; mt != nil {
		d.Maint = true
		d.MaintVar = maintenanceVar(s.Domain)
		d.MaintSecret = mt.Secret
		d.MaintRetry = mt.Retry
		d.MaintRoot = MaintenanceDir
		for _, a := range mt.Allow {
			p, _ := parseAllow(a)
			d.MaintAllow = append(d.MaintAllow, p.String())
		}
	}
}
