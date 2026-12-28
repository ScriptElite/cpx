package site

import (
	"os"
	"text/template"

	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 站点可以运行在 Apache 之后：Nginx 仍然应答每个请求（TLS、
// Let's Encrypt、维护页和暂停页、实时监控的访问日志），
// 并自行提供已有的静态文件，其余请求全部交给 Apache；
// Apache 会遵循 .htaccess，并把 PHP 交给站点自己的 PHP-FPM 池。
// Apache 只监听回环地址。

// 站点可使用的 Web 服务器。
const (
	WebNginx  = "nginx"
	WebApache = "apache"
)

const (
	// ApachePort 是 Apache 的监听位置，仅限 127.0.0.1。
	ApachePort = 7080
	// ApachePorts 是 Apache 的监听配置文件；一旦通过 Cpx 安装 Apache，
	// 该文件就归 Cpx 所有。
	ApachePorts = "/etc/apache2/ports.conf"
)

func apacheAvail(domain string) string   { return "/etc/apache2/sites-available/" + domain + ".conf" }
func apacheEnabled(domain string) string { return "/etc/apache2/sites-enabled/" + domain + ".conf" }

// ApacheConfig 是站点的 Apache vhost 路径，供其他位置的检查使用。
func ApacheConfig(domain string) string { return apacheAvail(domain) }

// ApacheReady 报告 Apache 是否已安装并已由 Cpx 完成设置
//（其 ports.conf 归 Cpx 所有）。
func (m *Manager) ApacheReady() bool {
	if _, err := os.Stat(m.h.Path("/usr/sbin/apache2")); err != nil {
		return false
	}
	data, err := os.ReadFile(m.h.Path(ApachePorts))
	return err == nil && txn.HasMarker(data)
}

var apacheTmpl = template.Must(template.New("apache").Parse(`# {{.Marker}}. Manual changes are overwritten.
# Site: {{.Domain}} (user {{.User}}, PHP {{.PHPVersion}}), behind Nginx.
{{- define "vhostBody"}}
    DocumentRoot {{.DocumentRoot}}
    ErrorLog {{.LogDir}}/apache-error.log

    # Visitors' addresses and HTTPS come from Nginx.
    RemoteIPHeader X-Real-IP
    RemoteIPInternalProxy 127.0.0.1
    SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on

    <Directory {{.SiteDir}}>
        Options -Indexes +SymLinksIfOwnerMatch
        AllowOverride All
        Require all granted
        DirectoryIndex index.php index.html index.htm
    </Directory>

    # PHP runs in the site's own PHP-FPM pool, as the site's user.
    <FilesMatch "\.php$">
        <If "-f %{REQUEST_FILENAME}">
            SetHandler "proxy:unix:{{.PHPSocket}}|fcgi://cpx-{{.Domain}}/"
        </If>
    </FilesMatch>
{{- end}}
<VirtualHost 127.0.0.1:{{.ApachePort}}>
    ServerName {{.Domain}}
{{- range .Aliases}}
    ServerAlias {{.}}
{{- end}}
{{- template "vhostBody" .}}
{{- if .ApacheDirectives}}

    # The administrator's own directives (Web server directives).
{{.ApacheDirectives}}
{{- end}}
</VirtualHost>
{{- range .Subdomains}}

# Subdomain {{.ServerNames}}.
<VirtualHost 127.0.0.1:{{.ApachePort}}>
    ServerName {{.ServerNames}}
{{- template "vhostBody" .}}
</VirtualHost>
{{- end}}
`))
