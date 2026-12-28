package site

import (
	"bytes"
	_ "embed"
	"html/template"
	"net"
	"net/url"
	"strconv"
)

// placeholderHTML 是新文档根目录初始使用的页面：站点名称、如何替换它，
// 以及 Cpx 是什么。它是单个文件，不引用外部资源；默认中文，
// 访问 #en 时显示英文。
//
//go:embed placeholder.html
var placeholderHTML string

var placeholderTmpl = template.Must(template.New("placeholder").Parse(placeholderHTML))

type placeholderData struct {
	Domain     string
	PHPVersion string
	// PanelURL 是登录按钮使用的面板地址；为空则不显示该按钮。
	// PanelHost 是去掉协议后的同一地址。
	PanelURL  string
	PanelHost string
}

// placeholderPage 为域名渲染默认页面。
func placeholderPage(domain, php, panelURL string) []byte {
	d := placeholderData{Domain: domain, PHPVersion: php}
	if u, err := url.Parse(panelURL); err == nil && panelURL != "" {
		d.PanelURL = u.String()
		d.PanelHost = u.Host
	}
	var b bytes.Buffer
	if err := placeholderTmpl.Execute(&b, d); err != nil {
		// 模板是静态的且数据已经过校验；走到这里是程序缺陷。
		panic(err)
	}
	return b.Bytes()
}

// validatePanelURL 只接受 https://name[:port][/]，不接受其他形式。
func validatePanelURL(s string) error {
	u, err := url.Parse(s)
	if err != nil || u.Scheme != "https" || u.User != nil || u.Opaque != "" ||
		(u.Path != "" && u.Path != "/") || u.RawQuery != "" || u.Fragment != "" || u.ForceQuery {
		return invalid("panel_url %q must look like https://server.example.com:8443/", s)
	}
	host := u.Hostname()
	if net.ParseIP(host) == nil && ValidateDomain(host) != nil {
		return invalid("panel_url %q: %q is not a host name or IP address", s, host)
	}
	if p := u.Port(); p != "" {
		if n, err := strconv.Atoi(p); err != nil || n < 1 || n > 65535 {
			return invalid("panel_url %q: bad port", s)
		}
	}
	return nil
}
