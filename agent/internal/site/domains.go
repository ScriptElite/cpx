package site

import (
	"net/url"
	"regexp"
	"slices"
	"sort"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 站点不只用自己的域名应答：别名提供同一批文件，子域名使用各自的
// 文档根目录并沿用站点的 PHP 池，重定向会把整个主机名或站点上的某个
// 路径转到别处。站点还可以替换 Web 服务器自带的错误页，并附带管理员
// 自己的 Nginx 和 Apache 指令。

// SubdomainSpec 是从自己的文档根目录提供服务的主机名。
type SubdomainSpec struct {
	Name string `json:"name"`
	// WebRoot 相对于站点目录，与 Spec.WebRoot 相同：
	// 独立文件夹用 "subdomains/blog"，主站内部的文件夹用
	// "public_html/blog"。
	WebRoot string `json:"web_root"`
}

// RedirectSpec 把请求转到别处。需设置 Hosts（完整主机名，由各自的
// server 块提供服务）或 Path（站点自有域名上的某个路径）之一。
type RedirectSpec struct {
	Hosts []string `json:"hosts"`
	// Path 如 "/old-page"，同时匹配其下的所有内容。
	Path string `json:"path"`
	// Target 是绝对 http(s) URL，或同一主机上的路径。
	Target string `json:"target"`
	// Code 是 301（永久）或 302（临时）。
	Code int `json:"code"`
	// KeepPath 会把请求路径的剩余部分和查询字符串追加到 Target。
	KeepPath bool `json:"keep_path"`
}

// 站点可替换的错误页。"50x" 涵盖 500、502 和 504；503 仍归维护页和
// 暂停页使用。
var errorCodes = map[string]string{"403": "403", "404": "404", "50x": "500 502 504"}

const (
	// ErrorPagesRoot 保存每个站点自有的错误页，Nginx 可读。
	ErrorPagesRoot = "/var/lib/cpx/errors"
	maxSubdomains  = 100
	maxRedirects   = 200
	maxDirectives  = 64 << 10
)

// ConfigError 报告 Web 服务器在测试时拒绝的配置；此情况下未改动任何内容。
type ConfigError struct {
	Server string
	Output string
}

func (e *ConfigError) Error() string {
	return e.Server + " rejected the configuration: " + e.Output
}

var (
	redirectPathRe = regexp.MustCompile(`^(/[A-Za-z0-9._~-]+)+$`)
	// 会被 Nginx 当作变量、引号、转义或指令结束符的字符，
	// 绝不会出现在目标地址中。
	unsafeTargetRe = regexp.MustCompile("[\\s\"'\\\\$;{}`<>^|]")
)

func errorPageFile(domain, key string) string {
	return ErrorPagesRoot + "/" + domain + "/cpx-error-" + key + ".html"
}

func (s Spec) validateDomains() error {
	if len(s.Subdomains) > maxSubdomains {
		return invalid("at most %d subdomains are allowed", maxSubdomains)
	}
	if len(s.Redirects) > maxRedirects {
		return invalid("at most %d redirects are allowed", maxRedirects)
	}
	seen := map[string]bool{s.Domain: true}
	for _, a := range s.Aliases {
		seen[a] = true
	}
	name := func(n string) error {
		if err := ValidateDomain(n); err != nil {
			return err
		}
		if seen[n] {
			return invalid("%q is listed twice or equals the domain or an alias", n)
		}
		seen[n] = true
		return nil
	}
	for _, sub := range s.Subdomains {
		if err := name(sub.Name); err != nil {
			return err
		}
		if err := ValidateRelPath(sub.WebRoot); err != nil {
			return invalid("subdomain %s: web_root: %s", sub.Name, err.Error())
		}
		if sub.WebRoot == "logs" || strings.HasPrefix(sub.WebRoot, "logs/") {
			return invalid("subdomain %s: the logs folder cannot be a document root", sub.Name)
		}
	}
	if p := s.PreferredHost; p != "" {
		other := wwwPair(p)
		if p != s.Domain && other != s.Domain {
			return invalid("preferred_host %q must be the domain or its www. name", p)
		}
		if !slices.Contains(s.Aliases, p) && !slices.Contains(s.Aliases, other) {
			return invalid("preferred_host %q needs both %s and %s among the site's names", p, p, other)
		}
	}
	paths := map[string]bool{}
	for _, r := range s.Redirects {
		if (len(r.Hosts) == 0) == (r.Path == "") {
			return invalid("a redirect needs either hosts or a path")
		}
		for _, h := range r.Hosts {
			if err := name(h); err != nil {
				return err
			}
		}
		if r.Path != "" {
			if !redirectPathRe.MatchString(r.Path) || len(r.Path) > 200 || strings.HasPrefix(r.Path, "/.well-known") || strings.Contains(r.Path, "/../") || strings.HasSuffix(r.Path, "/..") || strings.HasSuffix(r.Path, "/.") {
				return invalid("redirect path %q must look like /old-page", r.Path)
			}
			if paths[r.Path] {
				return invalid("redirect path %q is listed twice", r.Path)
			}
			paths[r.Path] = true
		}
		if r.Code != 301 && r.Code != 302 {
			return invalid("redirect code must be 301 or 302")
		}
		if err := validTarget(r.Target, r.KeepPath); err != nil {
			return err
		}
		if len(r.Hosts) > 0 && strings.HasPrefix(r.Target, "/") {
			return invalid("a host name redirect needs a full address such as https://example.com")
		}
	}
	for k, html := range s.ErrorPages {
		if _, ok := errorCodes[k]; !ok {
			return invalid("error page %q must be 403, 404 or 50x", k)
		}
		if len(html) > maxPageSize {
			return invalid("error page %s must be smaller than 256 KB", k)
		}
	}
	if err := validDirectives(s.NginxDirectives, "nginx_directives"); err != nil {
		return err
	}
	return validDirectives(s.ApacheDirectives, "apache_directives")
}

func validTarget(t string, keepPath bool) error {
	if len(t) > 2000 || unsafeTargetRe.MatchString(t) {
		return invalid("redirect target %q contains characters that are not allowed", t)
	}
	if strings.HasPrefix(t, "/") && !strings.HasPrefix(t, "//") {
		if keepPath && strings.Contains(t, "?") {
			return invalid("a redirect that keeps the path cannot have a query string in its target")
		}
		return nil
	}
	u, err := url.Parse(t)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" || u.User != nil {
		return invalid("redirect target %q must be an http:// or https:// address or a path such as /new-page", t)
	}
	if keepPath && (u.RawQuery != "" || u.Fragment != "") {
		return invalid("a redirect that keeps the path cannot have a query string in its target")
	}
	return nil
}

// validDirectives 拒绝会使这些行跳出所在块的写法；
// 其余问题由 Web 服务器自身的测试发现。
func validDirectives(text, field string) error {
	if len(text) > maxDirectives {
		return invalid("%s must be smaller than 64 KB", field)
	}
	if strings.ContainsRune(text, 0) {
		return invalid("%s contains a NUL character", field)
	}
	depth := 0
	for _, line := range strings.Split(text, "\n") {
		line = strings.TrimSpace(line)
		if strings.HasPrefix(line, "#") {
			continue
		}
		for _, c := range stripQuoted(line) {
			switch c {
			case '{':
				depth++
			case '}':
				depth--
			}
			if depth < 0 {
				return invalid("%s closes a block it did not open", field)
			}
		}
	}
	if depth != 0 {
		return invalid("%s leaves a block open", field)
	}
	return nil
}

// stripQuoted 去掉一行中的引号字符串和注释。
func stripQuoted(line string) string {
	var b strings.Builder
	var quote rune
	escaped := false
	for _, c := range line {
		switch {
		case escaped:
			escaped = false
		case c == '\\':
			escaped = true
		case quote != 0:
			if c == quote {
				quote = 0
			}
		case c == '"' || c == '\'':
			quote = c
		case c == '#':
			return b.String()
		default:
			b.WriteRune(c)
		}
	}
	return b.String()
}

// covers 报告以 names 为名的证书是否覆盖 host：完全匹配的名称，
// 或向其上一级命中的泛域名。
func covers(names []string, host string) bool {
	for _, n := range names {
		if n == host {
			return true
		}
		if strings.HasPrefix(n, "*.") {
			if i := strings.IndexByte(host, '.'); i > 0 && host[i+1:] == n[2:] {
				return true
			}
		}
	}
	return false
}

// splitNames 把主机名分为证书可提供的和其余两部分。没有名称的证书
//（只有通用名）按原样视为可提供全部名称，与以往一致。
func splitNames(certNames, hosts []string) (tls, plain []string) {
	if len(certNames) == 0 {
		return hosts, nil
	}
	for _, h := range hosts {
		if covers(certNames, h) {
			tls = append(tls, h)
		} else {
			plain = append(plain, h)
		}
	}
	return tls, plain
}

// hostRedirect 是只做重定向的 server 块。
type hostRedirect struct {
	Names  string
	TLS    bool
	Code   int
	Target string
	// Preferred 是站点的首选主机名，当此处把其 www. 配对的另一个
	// 名称也指向该主机时使用。
	Preferred string
}

// pathRedirect 是站点 server 块内的一对 location：
// 路径本身，以及其下的所有内容。
type pathRedirect struct {
	Path    string
	Pattern string
	Code    int
	Exact   string
	Below   string
}

// errorPage 是一条 error_page 指令及其提供的文件。
type errorPage struct {
	Codes string
	URI   string
}

// group 是 vhost 中的一个主机名组：主站或某个子域名。证书尚未覆盖的
// 名称即使站点会重定向到 HTTPS，也仍走普通 HTTP，这样 DNS 还不指向这里的
// 新别名在证书就绪之前就能工作。
func (d *tmplData) splitTLS(certNames, hosts []string) {
	d.ServerNames = strings.Join(hosts, " ")
	if !d.TLS {
		return
	}
	tls, plain := splitNames(certNames, hosts)
	if len(tls) == 0 {
		d.TLS, d.Redirect = false, false
		return
	}
	if d.Redirect {
		d.ServerNames = strings.Join(tls, " ")
		d.PlainNames = strings.Join(plain, " ")
	}
}

// wwwPair 返回域名与其 www. 名称中的另一半。
func wwwPair(host string) string {
	if bare, ok := strings.CutPrefix(host, "www."); ok {
		return bare
	}
	return "www." + host
}

// served 报告以 names 为名的证书是否提供 host；没有名称（只有通用名）
// 的证书提供全部名称，与 splitNames 中一致。
func served(names []string, host string) bool {
	return len(names) == 0 || covers(names, host)
}

// preferredRedirect 把首选主机的 www. 配对中的另一个名称从 main 中取出，
// 并用指向首选项的重定向来应答它。对于有证书的站点，首选名称必须在证书
// 之中，否则访客会被送到无法访问的地址；在证书覆盖它之前，两个名称都
// 按原样提供服务。
func preferredRedirect(s Spec, main []string, tls bool, certNames []string) ([]string, *hostRedirect) {
	p := s.PreferredHost
	if p == "" || (tls && !served(certNames, p)) {
		return main, nil
	}
	other := wwwPair(p)
	scheme := "http"
	if tls {
		scheme = "https"
	}
	kept := slices.DeleteFunc(slices.Clone(main), func(n string) bool { return n == other })
	return kept, &hostRedirect{
		Names:     other,
		TLS:       tls && served(certNames, other),
		Code:      301,
		Target:    scheme + "://" + p + "$request_uri",
		Preferred: p,
	}
}

// domainData 填充子域名、重定向、错误页和指令。
// base 必须已经带有主站的 TLS 设置。
func domainData(d *tmplData, s Spec, siteDir string, certNames []string) {
	main := append([]string{s.Domain}, s.Aliases...)
	tls, redirect := d.TLS, d.Redirect
	main, preferred := preferredRedirect(s, main, tls, certNames)
	d.splitTLS(certNames, main)
	if preferred != nil {
		d.HostRedirects = append(d.HostRedirects, *preferred)
	}

	keys := make([]string, 0, len(s.ErrorPages))
	for k := range s.ErrorPages {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		d.ErrorPages = append(d.ErrorPages, errorPage{Codes: errorCodes[k], URI: "/cpx-error-" + k + ".html"})
	}
	d.ErrorRoot = ErrorPagesRoot + "/" + s.Domain

	for _, sub := range s.Subdomains {
		c := *d
		c.TLS, c.Redirect, c.PlainNames = tls, redirect, ""
		c.DocumentRoot = siteDir + "/" + sub.WebRoot
		c.ProxyPort, c.WebSockets, c.Maint = 0, nil, false
		c.PathRedirects, c.Directives, c.Subdomains, c.HostRedirects = nil, "", nil, nil
		c.splitTLS(certNames, []string{sub.Name})
		d.Subdomains = append(d.Subdomains, c)
	}

	for _, r := range s.Redirects {
		if r.Path != "" {
			pr := pathRedirect{Path: r.Path, Pattern: "^" + regexp.QuoteMeta(r.Path) + "(/.*)$", Code: r.Code, Exact: r.Target, Below: r.Target}
			if r.KeepPath {
				pr.Exact += "$is_args$args"
				pr.Below = strings.TrimSuffix(r.Target, "/") + "$1$is_args$args"
			}
			d.PathRedirects = append(d.PathRedirects, pr)
			continue
		}
		target := r.Target
		if r.KeepPath {
			target = strings.TrimSuffix(target, "/") + "$request_uri"
		}
		hr := hostRedirect{Names: strings.Join(r.Hosts, " "), Code: r.Code, Target: target}
		if tls {
			covered, _ := splitNames(certNames, r.Hosts)
			hr.TLS = len(covered) > 0
		}
		d.HostRedirects = append(d.HostRedirects, hr)
	}
	d.Directives = indent(s.NginxDirectives)
	d.ApacheDirectives = indent(s.ApacheDirectives)
}

// indent 把管理员的多行内容缩进一级放入块中。
func indent(text string) string {
	text = strings.TrimSpace(strings.ReplaceAll(text, "\r\n", "\n"))
	if text == "" {
		return ""
	}
	lines := strings.Split(text, "\n")
	for i, l := range lines {
		if l = strings.TrimRight(l, " \t"); l != "" {
			lines[i] = "    " + l
		} else {
			lines[i] = ""
		}
	}
	return strings.Join(lines, "\n")
}

// errorPageContent 在错误页顶部加上 Cpx 的标记。
func errorPageContent(html string) []byte {
	return []byte("<!-- " + txn.Marker + ". Manual changes are overwritten. -->\n" + html)
}
