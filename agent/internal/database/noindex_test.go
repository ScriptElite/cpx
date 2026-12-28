package database

import (
	"bytes"
	"strings"
	"testing"
)

// 搜索引擎绝不能收录面板、其登录页或数据库工具：每个响应都带有
// X-Robots-Tag，而 robots.txt 允许爬虫进入以便它们看到该标记
// （无法抓取的页面反而会保持收录状态）。
func TestCpxWebIsNeverIndexed(t *testing.T) {
	var buf bytes.Buffer
	if err := webConfTmpl.Execute(&buf, webData{
		Marker: "m", Ports: []int{8443}, Cert: "c", Key: "k", TLSConf: "tls",
		PanelNames: []string{"server.example.com"}, PanelCert: "pc", PanelKey: "pk",
		Socket: "s", WWW: "w", Logs: "l", Temp: "t", WebUser: "www-data",
		PhpMyAdmin: true, Adminer: true,
		Panel: true, PanelRoot: "/opt/cpx/current/panel/public", PanelSocket: "p", PanelUser: "cpx",
		NoIndex: NoIndex,
	}); err != nil {
		t.Fatal(err)
	}
	conf := buf.String()
	header := `add_header X-Robots-Tag "noindex, nofollow, noarchive, nosnippet" always;`
	robots := "location = /robots.txt {\n            default_type text/plain;\n            return 200 \"# Every response here is noindex (X-Robots-Tag).\\nUser-agent: *\\nDisallow:\\n\";\n        }"

	// 两个服务器块：一个用于 IP 地址，一个用于面板域名。
	if n := strings.Count(conf, "\n    server {"); n != 2 {
		t.Fatalf("%d servers:\n%s", n, conf)
	}
	for i, srv := range strings.Split(conf, "\n    server {")[1:] {
		if !strings.Contains(srv, "\n        "+header) || !strings.Contains(srv, robots) {
			t.Errorf("server %d is not kept out of search engines:\n%s", i, srv)
		}
	}

	// 拥有自己 add_header 的块在 Nginx 中会丢弃服务器的头部，
	// 因此每个块都必须重复 X-Robots-Tag。
	for _, b := range blocks(conf) {
		if strings.Contains(b, "add_header ") && !strings.Contains(b, header) {
			t.Errorf("headers without X-Robots-Tag:\n%s", b)
		}
	}
	// 面板自身的头部被隐藏，使响应只携带一个。
	if !strings.Contains(conf, "fastcgi_hide_header X-Robots-Tag;") {
		t.Error("the panel's X-Robots-Tag comes twice")
	}
}

// blocks 返回直接写在每个 { } 块内的指令。
func blocks(conf string) []string {
	var out []string
	stack := []*strings.Builder{{}}
	for _, line := range strings.Split(conf, "\n") {
		l := strings.TrimSpace(line)
		switch {
		case strings.HasPrefix(l, "#"):
		case strings.HasSuffix(l, "{"):
			stack = append(stack, &strings.Builder{})
		case l == "}":
			out = append(out, stack[len(stack)-1].String())
			stack = stack[:len(stack)-1]
		default:
			stack[len(stack)-1].WriteString(l + "\n")
		}
	}
	return out
}
