package site

import (
	"bytes"
	_ "embed"
	"html/template"

	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// suspendedHTML 是站点被暂停时 Nginx 提供的页面：与默认站点页面
//（placeholder.html）同一套深色配色，默认中文，访问 #en 时显示英文。
// 用 html/template 渲染，原因文字会被转义。
//
//go:embed suspended.html
var suspendedHTML string

var suspendedTmpl = template.Must(template.New("suspended").Parse(suspendedHTML))

type suspendedData struct {
	Domain string
	Reason string
}

// suspendedPage 是站点被暂停期间 Nginx 提供的文件。
func suspendedPage(domain string) string { return SuspendedDir + "/" + domain + ".html" }

// suspendedContent 渲染暂停页；顶部保留 Cpx 标记，文件仍可被识别为
// Cpx 所有。
func suspendedContent(domain, reason string) []byte {
	var b bytes.Buffer
	if err := suspendedTmpl.Execute(&b, suspendedData{Domain: domain, Reason: reason}); err != nil {
		// 模板是静态的；走到这里是程序缺陷。
		panic(err)
	}
	return []byte("<!-- " + txn.Marker + ". Manual changes are overwritten. -->\n" + b.String())
}
