package site

import (
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	_ "embed"
	"encoding/pem"
	"errors"
	"fmt"
	"math/big"
	"os"
	"text/template"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 服务器的默认站点。当没有 server_name 匹配时，Nginx 会把请求交给
// 其所在端口的默认服务器：某个尚未取得证书的域名（只存在其 80 端口
// 的 server 块）、被误指到这里的域名、裸 IP 地址。若没有自己的默认
// 服务器，Nginx 会选择读到的最前面的服务器，那可能是另一位客户的站点。
// Cpx 的默认服务器用自签证书在 80 和 443 端口上，以自有的 404 页面
// 应答所有这类请求。
const (
	DefaultSiteDir      = "/var/lib/cpx/default-site"
	defaultSiteAvail    = "/etc/nginx/sites-available/cpx-default.conf"
	defaultSiteEnabled  = "/etc/nginx/sites-enabled/cpx-default.conf"
	defaultSiteTLSDir   = "/etc/cpx/nginx/default"
	defaultSiteCert     = defaultSiteTLSDir + "/cert.pem"
	defaultSiteKey      = defaultSiteTLSDir + "/key.pem"
	distroDefaultLink   = "/etc/nginx/sites-enabled/default"
	distroDefaultTarget = "/etc/nginx/sites-available/default"
)

//go:embed default.html
var defaultSiteHTML string

var defaultSitePage = template.Must(template.New("default-page").Parse(defaultSiteHTML))

var defaultSiteTmpl = template.Must(template.New("default").Parse(`# {{.Marker}}. Manual changes are overwritten.
# The default server: requests for a name no site here serves (a site
# without its certificate yet, a name pointed here by mistake, the IP
# address) get Cpx's "no site" page, never another site.
server {
    listen 80 default_server;
{{- if .IPv6}}
    listen [::]:80 default_server;
{{- end}}
    listen 443 ssl http2 default_server;
{{- if .IPv6}}
    listen [::]:443 ssl http2 default_server;
{{- end}}
    ssl_certificate {{.Cert}};
    ssl_certificate_key {{.Key}};
    include {{.TLSConf}};
    server_name _;

    root {{.Root}};
    # The "no site" page is never listed by search engines. No robots.txt
    # here: a customer's name answered here until its certificate arrives
    # must not turn crawlers away from the site.
    add_header X-Robots-Tag "noindex, nofollow" always;

    # Let's Encrypt validation, here too: a proxy in front (Cloudflare)
    # may send it over HTTPS before the site has a certificate.
    location ^~ /.well-known/acme-challenge/ {
        root {{.ACMERoot}};
        default_type "text/plain";
        try_files $uri =404;
    }

    error_page 404 /index.html;
    location = /index.html {
        internal;
        ssi on;
        add_header Cache-Control "no-store" always;
        add_header X-Robots-Tag "noindex, nofollow" always;
    }

    location / {
        return 404;
    }
}
`))

// writeDefaultSite 写入默认服务器及其页面和证书，并把发行版自带的
// 默认站点（它占用了 80 端口）从 sites-enabled 中移除，其文件仍留在
// sites-available 中。
func (m *Manager) writeDefaultSite(t *txn.Tx) error {
	for _, d := range []string{"/var/lib/cpx", DefaultSiteDir, "/etc/cpx", "/etc/cpx/nginx"} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return err
		}
	}
	if err := t.RootDir(defaultSiteTLSDir, 0o700, 0, 0); err != nil {
		return err
	}
	if !m.exists(defaultSiteCert) || !m.exists(defaultSiteKey) {
		certPEM, keyPEM, err := selfSigned("default.cpx.invalid")
		if err != nil {
			return err
		}
		if err := t.WriteOwned(defaultSiteKey, keyPEM, 0o600, 0, 0); err != nil {
			return err
		}
		if err := t.WriteOwned(defaultSiteCert, certPEM, 0o644, 0, 0); err != nil {
			return err
		}
	}
	if err := t.WriteFile(cert.TLSConf, tlsConf); err != nil {
		return err
	}
	var page bytes.Buffer
	if err := defaultSitePage.Execute(&page, map[string]string{"Marker": txn.Marker}); err != nil {
		return err
	}
	if err := t.WriteFile(DefaultSiteDir+"/index.html", page.Bytes()); err != nil {
		return err
	}
	var conf bytes.Buffer
	if err := defaultSiteTmpl.Execute(&conf, map[string]any{
		"Marker": txn.Marker, "IPv6": m.hasIPv6(), "Cert": defaultSiteCert, "Key": defaultSiteKey,
		"TLSConf": cert.TLSConf, "Root": DefaultSiteDir, "ACMERoot": cert.Webroot,
	}); err != nil {
		return err
	}
	if err := t.WriteFile(defaultSiteAvail, conf.Bytes()); err != nil {
		return err
	}
	if err := t.Symlink(defaultSiteAvail, defaultSiteEnabled); err != nil {
		return err
	}
	// Ubuntu 自带的默认站点；管理员改过的链接保持不动
	//（由 Nginx 报告冲突）。
	if target, err := os.Readlink(m.h.Path(distroDefaultLink)); err == nil &&
		(target == distroDefaultTarget || target == "../sites-available/default") {
		return t.Unlink(distroDefaultLink)
	}
	return nil
}

// EnsureDefaultSite 在安装了 Nginx 的地方写入默认服务器，并在有变更时
// 重载 Nginx。每次更新都会调用它，因此在此功能出现之前就已配置好的
// 服务器无需改动站点也能获得它。
func (m *Manager) EnsureDefaultSite(ctx context.Context) (changed bool, err error) {
	if !m.exists("/usr/sbin/nginx") || !m.exists("/etc/nginx/sites-enabled") {
		return false, nil
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
				err = errors.Join(err, rbErr)
			}
		}
	}()
	if err := m.writeDefaultSite(t); err != nil {
		return false, &OperationError{fmt.Errorf("default site: %w", err)}
	}
	if !t.Changed {
		return false, nil
	}
	if err := m.checkAndReload(ctx, t, nil, false); err != nil {
		return false, err
	}
	return true, nil
}

// selfSigned 为 hostname 返回有效期十年的证书和私钥。当浏览器请求的
// 域名没有站点提供时，默认服务器会展示该证书；它并不打算被任何人信任。
func selfSigned(hostname string) (certPEM, keyPEM []byte, err error) {
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return nil, nil, err
	}
	serial, err := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 127))
	if err != nil {
		return nil, nil, err
	}
	tmpl := &x509.Certificate{
		SerialNumber:          serial,
		Subject:               pkix.Name{CommonName: hostname, Organization: []string{"Cpx (self-signed)"}},
		DNSNames:              []string{hostname},
		NotBefore:             time.Now().Add(-time.Hour),
		NotAfter:              time.Now().AddDate(10, 0, 0),
		KeyUsage:              x509.KeyUsageDigitalSignature,
		ExtKeyUsage:           []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
		BasicConstraintsValid: true,
	}
	der, err := x509.CreateCertificate(rand.Reader, tmpl, tmpl, &key.PublicKey, key)
	if err != nil {
		return nil, nil, err
	}
	keyDER, err := x509.MarshalPKCS8PrivateKey(key)
	if err != nil {
		return nil, nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}),
		pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: keyDER}), nil
}
