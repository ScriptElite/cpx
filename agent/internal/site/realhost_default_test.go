//go:build realhost

package site

import (
	"context"
	"crypto/tls"
	"io"
	"net"
	"net/http"
	"os"
	"strings"
	"testing"

	"github.com/ScriptElite/cpx/agent/internal/cert"
)

// TestRealHostDefaultServer 向真实 Nginx 请求没有站点提供的域名，
// 分别通过 HTTP 和 HTTPS（SNI），旁边是一个持有证书的站点。它们
// 应得到 Cpx 的默认页面，绝不会是另一个站点：
//
//	sudo go test -tags realhost -run TestRealHostDefaultServer ./internal/site
func TestRealHostDefaultServer(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	h := serviceHost{}
	m := NewManager(h, "www-data")
	versions, err := m.PHPVersions()
	if err != nil || len(versions) == 0 {
		t.Fatalf("no PHP-FPM installed: %v", err)
	}
	php := versions[len(versions)-1]
	startIfStopped(t, "/run/nginx.pid", "nginx")
	startIfStopped(t, "/run/php/php"+php+"-fpm.pid", "php-fpm"+php)

	ctx := context.Background()
	// "aaa" 排在最前：Nginx 过去会回退到第一个 HTTPS 站点。
	secure := Spec{Domain: "cpx-aaa.example", User: "cpxaa", PHPVersion: php}
	plain := Spec{Domain: "cpx-zzz.example", User: "cpxzz", PHPVersion: php}
	t.Cleanup(func() {
		for _, s := range []Spec{secure, plain} {
			_, _ = m.Delete(ctx, DeleteSpec{Domain: s.Domain, User: s.User, RemoveFiles: true, RemoveUser: true})
		}
	})
	if _, err := m.Apply(ctx, secure); err != nil {
		t.Fatal(err)
	}
	certs := cert.NewManager(h, nil, &cert.Simulated{})
	if _, err := certs.Issue(ctx, cert.IssueSpec{Name: secure.Domain, Names: []string{secure.Domain}}); err != nil {
		t.Fatal(err)
	}
	secure.TLS = &TLSSpec{Certificate: secure.Domain}
	if _, err := m.Apply(ctx, secure); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Apply(ctx, plain); err != nil {
		t.Fatal(err)
	}

	// 各站点为自己的名称应答。
	fetchTLS(t, secure.Domain, 200, secure.Domain)
	get(t, plain.Domain, "/", plain.Domain)

	// 一个尚无证书的站点、一个没有站点使用的域名、裸 IP
	// 地址：都得到默认页面，绝不会是另一个站点。
	for _, name := range []string{plain.Domain, "cpx-unknown.example"} {
		if body := fetchTLS(t, name, 404, "No site"); strings.Contains(body, secure.Domain) {
			t.Fatalf("https://%s served %s:\n%s", name, secure.Domain, body)
		}
	}
	if body := getStatus(t, "cpx-unknown.example", "/", 404, "cpx-unknown.example"); strings.Contains(body, secure.Domain) {
		t.Fatalf("http://cpx-unknown.example served %s", secure.Domain)
	}
	getStatus(t, "127.0.0.1", "/", 404, "No site")
}

// fetchTLS 以 name 作为 SNI 和 Host 通过 HTTPS 请求 /，
// 模拟不校验证书的代理（Cloudflare "Full"）的做法。
func fetchTLS(t *testing.T, name string, status int, want string) string {
	t.Helper()
	client := &http.Client{Transport: &http.Transport{
		TLSClientConfig: &tls.Config{ServerName: name, InsecureSkipVerify: true},
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, "127.0.0.1:443")
		},
	}}
	var body string
	waitFor(t, func() bool {
		resp, err := client.Get("https://" + name + "/")
		if err != nil {
			body = err.Error()
			return false
		}
		defer resp.Body.Close()
		b, _ := io.ReadAll(resp.Body)
		body = string(b)
		return resp.StatusCode == status && strings.Contains(body, want)
	})
	return body
}
