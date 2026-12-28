package site

import (
	"bytes"
	"text/template"

	"github.com/ScriptElite/cpx/agent/internal/txn"
)

var nginxTmpl = template.Must(template.New("nginx").Parse(`# {{.Marker}}. Manual changes are overwritten.
# Site: {{.Domain}} (user {{.User}}, PHP {{.PHPVersion}}{{if .Apache}}, Apache{{end}})
{{- define "apacheHeaders"}}
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
        proxy_read_timeout 300s;
{{- end}}
{{- define "proxyCache"}}
{{- with .Cache}}{{if .Page}}
        proxy_cache cpx_{{.Var}};
        proxy_cache_key $scheme$request_method$host$request_uri;
        proxy_cache_valid 200 301 302 {{.Minutes}}m;
        proxy_cache_valid 404 1m;
        proxy_cache_use_stale error timeout updating http_500 http_503;
        proxy_cache_background_update on;
        proxy_cache_lock on;
        proxy_cache_bypass $cpx_cache_skip_{{.Var}};
        proxy_no_cache $cpx_cache_skip_{{.Var}};
{{- end}}{{end}}
{{- end}}
{{- define "acme"}}
    # Let's Encrypt validation, answered by Cpx whatever the site does.
    location ^~ /.well-known/acme-challenge/ {
        root {{.ACMERoot}};
        default_type "text/plain";
        try_files $uri =404;
    }
{{- end}}
{{- if .Maint}}
# Maintenance: everyone gets the maintenance page except these addresses,
# browsers holding the bypass cookie, and Let's Encrypt validation.
geo $cpx_maint_ip_{{.MaintVar}} {
    default 1;
{{- range .MaintAllow}}
    {{.}} 0;
{{- end}}
}
map $cookie_cpx_maintenance $cpx_maint_c_{{.MaintVar}} {
{{- if .MaintSecret}}
    "{{.MaintSecret}}" 0;
{{- end}}
    default $cpx_maint_ip_{{.MaintVar}};
}
map $uri $cpx_maint_{{.MaintVar}} {
{{- if .MaintSecret}}
    "/{{.MaintSecret}}" 0;
{{- end}}
    "~^/\.well-known/acme-challenge/" 0;
    default $cpx_maint_c_{{.MaintVar}};
}
{{- end}}
{{- with .Cache}}
{{- if .Page}}
# Page cache (Cache and speed): pages are kept for {{.Minutes}} minutes.
{{if $.Apache}}proxy_cache_path{{else}}fastcgi_cache_path{{end}} {{.Dir}} levels=1:2 keys_zone=cpx_{{.Var}}:10m max_size={{.MaxSize}} inactive=1d use_temp_path=off;
# Requests with a cookie other than an analytics one, with an
# Authorization header, or for sign-in, administration and cart pages are
# sent to the application.
map $http_cookie $cpx_cache_cookie_{{.Var}} {
    "" 0;
    "~^(\s*({{.CookieOK}})[^=]*=[^;]*;?)*$" 0;
    default 1;
}
map $http_authorization $cpx_cache_auth_{{.Var}} {
    "" $cpx_cache_cookie_{{.Var}};
    default 1;
}
map $request_uri $cpx_cache_skip_{{.Var}} {
{{- range .Bypass}}
    "~{{.}}" 1;
{{- end}}
    default $cpx_cache_auth_{{.Var}};
}
{{- end}}
{{- if .Browser}}
# Browser cache (Cache and speed): static files for {{.Days}} days.
map $sent_http_content_type $cpx_expires_{{.Var}} {
    default off;
    "~^image/" {{.Days}}d;
    "~^font/" {{.Days}}d;
    "~^(video|audio)/" {{.Days}}d;
    "~^text/css" {{.Days}}d;
    "~javascript" {{.Days}}d;
    "~^application/(x-font|font|vnd\.ms-fontobject)" {{.Days}}d;
}
{{- end}}
{{- end}}
{{- define "listen"}}
{{- if not .Redirect}}
    listen 80;
{{- if .IPv6}}
    listen [::]:80;
{{- end}}
{{- end}}
{{- if .TLS}}
    # "listen ... http2" works on the Nginx 1.24 of Ubuntu 24.04; newer
    # versions accept it with a deprecation notice.
    listen 443 ssl http2;
{{- if .IPv6}}
    listen [::]:443 ssl http2;
{{- end}}
    ssl_certificate {{.CertFile}};
    ssl_certificate_key {{.KeyFile}};
    include {{.TLSConf}};
{{- if .Stapling}}
    ssl_stapling on;
    ssl_stapling_verify on;
    resolver {{.Resolvers}} valid=300s;
{{- end}}
{{- end}}
{{- end}}
{{- define "body"}}

    root {{.DocumentRoot}};
    index index.php index.html index.htm;

    access_log {{.LogDir}}/access.log;
    error_log {{.LogDir}}/error.log;

{{- if .Pool.BodyMB}}
    client_max_body_size {{.Pool.BodyMB}}m; # PHP post_max_size
{{- end}}

    # Cpx's additions for this site (Security): WAF mode, password
    # protected folders, blocked paths. Missing files are fine.
    include {{.ExtraConf}};
{{- with .Cache}}
{{- if .Gzip}}

    # Compression (Cache and speed).
    gzip on;
    gzip_vary on;
    gzip_proxied any;
    gzip_comp_level 5;
    gzip_min_length 256;
    gzip_types text/plain text/css text/xml text/javascript application/javascript application/json application/xml application/rss+xml application/atom+xml application/manifest+json image/svg+xml font/ttf font/otf application/vnd.ms-fontobject;
{{- end}}
{{- if .Browser}}
    expires $cpx_expires_{{.Var}};
{{- end}}
{{- if .Page}}
    add_header X-Cpx-Cache $upstream_cache_status;
{{- end}}
{{- end}}
{{- if .NoIndex}}

    # A staging copy (copy the site): search engines are asked to stay out.
    add_header X-Robots-Tag "noindex, nofollow" always;
{{- end}}
{{- if .Directives}}

    # The administrator's own directives (Web server directives).
{{.Directives}}
{{- end}}
{{template "acme" .}}
{{- if .Suspended}}

    # The hosting account is suspended: every request gets the suspension
    # page. The files stay where they are.
    error_page 503 @cpx_suspended;
    location @cpx_suspended {
        root {{.SuspendedRoot}};
        try_files /{{.Domain}}.html =503;
        add_header Cache-Control "no-store" always;
    }

    location / {
        return 503;
    }
{{- else}}
{{- if .ErrorPages}}

    # The site's own error pages (Error pages).
{{- range .ErrorPages}}
    error_page {{.Codes}} {{.URI}};
    location = {{.URI}} {
        root {{$.ErrorRoot}};
        internal;
    }
{{- end}}
{{- end}}
{{- range .PathRedirects}}

    # Redirect (Redirects): {{.Path}} and everything below it.
    location = {{.Path}} {
        return {{.Code}} "{{.Exact}}";
    }
    location ~ "{{.Pattern}}" {
        return {{.Code}} "{{.Below}}";
    }
{{- end}}
{{- if .Maint}}

    error_page 503 @cpx_maintenance;
    location @cpx_maintenance {
        root {{.MaintRoot}};
        try_files /{{.Domain}}.html =503;
        add_header Cache-Control "no-store" always;
{{- if .MaintRetry}}
        add_header Retry-After {{.MaintRetry}} always;
{{- end}}
    }
{{- if .MaintSecret}}

    # The bypass link: sets the cookie, then back to the home page.
    location = /{{.MaintSecret}} {
        add_header Set-Cookie "cpx_maintenance={{.MaintSecret}}; Path=/; Max-Age=43200; HttpOnly; SameSite=Lax{{if .TLS}}; Secure{{end}}";
        return 302 /;
    }
{{- end}}

    if ($cpx_maint_{{.MaintVar}}) {
        return 503;
    }
{{- end}}
{{- range .WebSockets}}

    # WebSocket server (Laravel Reverb).
    location ^~ {{.Path}} {
        proxy_pass http://127.0.0.1:{{.Port}};
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $cpx_connection_upgrade;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }
{{- end}}
{{- if .ProxyPort}}

    # Application server (Laravel Octane); static files are served directly.
    location / {
        try_files $uri @app;
    }

    location ~ \.php$ {
        try_files /cpx-no-such-file @app;
    }

    location @app {
        proxy_pass http://127.0.0.1:{{.ProxyPort}};
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header Scheme $scheme;
        proxy_set_header SERVER_PORT $server_port;
        proxy_set_header REMOTE_ADDR $remote_addr;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $cpx_connection_upgrade;
        proxy_read_timeout 120s;
    }
{{- else if .Apache}}

    # Apache serves the site (.htaccess works); Nginx sends existing static
    # files itself and everything else to Apache.
    location / {
        proxy_pass http://127.0.0.1:{{.ApachePort}};
{{- template "apacheHeaders"}}
{{- template "proxyCache" .}}
    }

    location ~* \.(?:css|js|mjs|map|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|otf|eot|mp4|webm|ogg|mp3|pdf|txt|xml|zip|gz)$ {
        try_files $uri @apache;
    }

    location @apache {
        proxy_pass http://127.0.0.1:{{.ApachePort}};
{{- template "apacheHeaders"}}
{{- template "proxyCache" .}}
    }
{{- else}}

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_pass unix:{{.PHPSocket}};
{{- with .Cache}}{{if .Page}}
        fastcgi_cache cpx_{{.Var}};
        fastcgi_cache_key $scheme$request_method$host$request_uri;
        fastcgi_cache_valid 200 301 302 {{.Minutes}}m;
        fastcgi_cache_valid 404 1m;
        fastcgi_cache_use_stale error timeout updating http_500 http_503;
        fastcgi_cache_background_update on;
        fastcgi_cache_lock on;
        fastcgi_cache_bypass $cpx_cache_skip_{{.Var}};
        fastcgi_no_cache $cpx_cache_skip_{{.Var}};
{{- end}}{{end}}
    }
{{- end}}

    location ~ /\.(?!well-known) {
        deny all;
    }
{{- end}}
{{- end}}
{{- define "group"}}
{{- if .Redirect}}
server {
    listen 80;
{{- if .IPv6}}
    listen [::]:80;
{{- end}}
    server_name {{.ServerNames}};

    access_log {{.LogDir}}/access.log;
    error_log {{.LogDir}}/error.log;
{{template "acme" .}}

    location / {
        return 301 https://$host$request_uri;
    }
}
{{- end}}
server {
{{- template "listen" .}}
    server_name {{.ServerNames}};
{{- template "body" .}}
}
{{- if .PlainNames}}

# Not in the certificate yet (its DNS may not point here): plain HTTP
# until the certificate covers it.
server {
    listen 80;
{{- if .IPv6}}
    listen [::]:80;
{{- end}}
    server_name {{.PlainNames}};
{{- template "body" .}}
}
{{- end}}
{{- end}}
{{- template "group" .}}
{{- range .Subdomains}}

# Subdomain {{.ServerNames}}: its own document root, the site's PHP.
{{- template "group" .}}
{{- end}}
{{- range .HostRedirects}}

{{if .Preferred}}# Preferred address: {{.Names}} goes to {{.Preferred}}
{{- else}}# Redirect (Redirects): {{.Names}}
{{- end}}
server {
    listen 80;
{{- if $.IPv6}}
    listen [::]:80;
{{- end}}
{{- if .TLS}}
    listen 443 ssl http2;
{{- if $.IPv6}}
    listen [::]:443 ssl http2;
{{- end}}
    ssl_certificate {{$.CertFile}};
    ssl_certificate_key {{$.KeyFile}};
    include {{$.TLSConf}};
{{- end}}
    server_name {{.Names}};

    access_log {{$.LogDir}}/access.log;
    error_log {{$.LogDir}}/error.log;
{{template "acme" $}}

    location / {
        return {{.Code}} "{{.Target}}";
    }
}
{{- end}}
`))

// tlsConf 会被每个 HTTPS vhost 包含：TLS 1.2 和 1.3，采用 Mozilla
// 的 "intermediate" 密码套件，最近十年的浏览器都支持。
var tlsConf = []byte(`# ` + txn.Marker + `. Manual changes are overwritten.
# TLS settings shared by every HTTPS site (Mozilla "intermediate").
ssl_protocols TLSv1.2 TLSv1.3;
ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305;
ssl_prefer_server_ciphers off;
ssl_session_cache shared:CpxTLS:10m;
ssl_session_timeout 1d;
ssl_session_tickets off;
`)

var fpmTmpl = template.Must(template.New("fpm").Parse(`; {{.Marker}}. Manual changes are overwritten.
[{{.Domain}}]
user = {{.User}}
group = {{.User}}

listen = {{.PHPSocket}}
listen.owner = {{.WebUser}}
listen.group = {{.WebUser}}
listen.mode = 0660

pm = {{.Pool.PM}}
pm.max_children = {{.MaxChildren}}
{{- if eq .Pool.PM "dynamic"}}
pm.start_servers = {{.Pool.StartServers}}
pm.min_spare_servers = {{.Pool.MinSpare}}
pm.max_spare_servers = {{.Pool.MaxSpare}}
{{- end}}
pm.process_idle_timeout = 30s
pm.max_requests = {{.Pool.MaxRequests}}
; Workers without a temporary limit (Live Monitoring).
; cpx-max-children = {{.Pool.Base}}
{{- if .Pool.RequestTimeout}}
request_terminate_timeout = {{.Pool.RequestTimeout}}s
{{- end}}
; Live monitoring reads the pool's status here; Nginx never passes this
; path, and the status socket only answers root and the web server.
pm.status_path = /cpx-fpm-status
pm.status_listen = {{.StatusSocket}}

chdir = /
php_admin_value[open_basedir] = {{.Home}}/
php_admin_value[upload_tmp_dir] = {{.Home}}/tmp
php_admin_value[sys_temp_dir] = {{.Home}}/tmp
php_admin_value[session.save_path] = {{.Home}}/tmp
php_admin_value[error_log] = {{.SiteDir}}/logs/php-error.log
php_admin_flag[log_errors] = on
{{- if .Pool.Disable}}
php_admin_value[disable_functions] = {{.Pool.Disable}}
{{- end}}
{{- if or .Pool.Values .Pool.AdminValues}}

; The site's own PHP settings (PHP and Web Server).
{{- range .Pool.AdminValues}}
php_admin_value[{{.Key}}] = {{.Value}}
{{- end}}
{{- range .Pool.Values}}
php_value[{{.Key}}] = {{.Value}}
{{- end}}
{{- end}}
`))

type tmplData struct {
	Marker       string
	Domain       string
	User         string
	PHPVersion   string
	WebUser      string
	ServerNames  string
	Home         string
	SiteDir      string
	DocumentRoot string
	LogDir       string
	PHPSocket    string
	StatusSocket string
	MaxChildren  int
	IPv6         bool
	ACMERoot     string

	// HTTPS，当站点持有证书时启用。
	TLS       bool
	Redirect  bool
	CertFile  string
	KeyFile   string
	TLSConf   string
	Stapling  bool
	Resolvers string

	// Octane、Reverb 和维护模式（见 web.go）。
	ProxyPort   int
	WebSockets  []WebSocketSpec
	Maint       bool
	MaintVar    string
	MaintAllow  []string
	MaintSecret string
	MaintRetry  int
	MaintRoot   string

	// Apache，当站点运行在其后时启用（见 apache.go）。
	Apache     bool
	ApachePort int
	Aliases    []string

	// Suspended 表示只提供暂停页。
	Suspended     bool
	SuspendedRoot string

	// ExtraConf 是站点额外片段（ExtraDir）的 glob。
	ExtraConf string

	// 证书尚未覆盖的名称，走普通 HTTP，
	// 其余名称则重定向到 HTTPS。
	PlainNames string
	// Subdomains 是此数据的完整副本，各有自己的名称和文档根目录，
	// 渲染为各自的 server 块。
	Subdomains       []tmplData
	HostRedirects    []hostRedirect
	PathRedirects    []pathRedirect
	ErrorPages       []errorPage
	ErrorRoot        string
	Directives       string
	ApacheDirectives string

	// Pool 保存站点的 PHP-FPM 池设置（见 php.go）。
	Pool pool

	// Cache 是站点的页面缓存、浏览器缓存和压缩设置（见
	// cache.go）；nil 则沿用 Nginx 的默认值。
	Cache *cacheData
	// NoIndex 请求搜索引擎不要收录预发布副本。
	NoIndex bool
}

func render(t *template.Template, d tmplData) []byte {
	var b bytes.Buffer
	if err := t.Execute(&b, d); err != nil {
		// 模板是静态的且数据已经过校验；走到这里是程序缺陷。
		panic(err)
	}
	return b.Bytes()
}

// TLSConfig 返回每个 HTTPS vhost 都会包含的共享 TLS 设置文件
//（cert.TLSConf），供 Cpx 写入的其他 vhost 使用。
func TLSConfig() []byte { return tlsConf }
