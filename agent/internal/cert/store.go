// Package cert 负责获取、安装和续期 TLS 证书：从 Let's Encrypt
//（或任意 ACME 服务器）通过 Nginx 进行 HTTP-01 验证，或通过 Cpx 自有的
// DNS 服务器进行 DNS-01 验证，也可以由用户上传。
//
// 服务器上的目录布局：
//
//	/etc/cpx/ssl/certs/<name>/fullchain.pem   证书与证书链，0644
//	/etc/cpx/ssl/certs/<name>/privkey.pem     私钥，root 0600
//	/etc/cpx/ssl/accounts/<acme host>/        ACME 账户密钥和 URL，root 0700
//	/etc/cpx/panel/ssl/                       面板自身的证书
//	/var/lib/cpx/acme/.well-known/acme-challenge/  HTTP-01 应答，由每个站点提供
//	/etc/cpx/nginx/tls.conf                   所有 HTTPS 站点共享的 TLS 默认配置
//
// 站点通过名称引用证书（site.apply 的 tls.certificate），因此
// 续期只需替换文件并重载 Nginx。
package cert

import (
	"crypto"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"regexp"
	"strings"
	"time"
)

const (
	// Dir 保存站点使用的证书，每个名称一个目录。
	Dir = "/etc/cpx/ssl/certs"
	// PanelDir 保存面板自身 Web 服务器的证书。它像面板的服务一样，
	// 与客户证书分开存放。
	PanelDir = "/etc/cpx/panel/ssl"
	// AccountsDir 为每个 ACME 服务器保存一个 ACME 账户。
	AccountsDir = "/etc/cpx/ssl/accounts"
	// Webroot 是写入 HTTP-01 应答的位置；每个 Cpx 虚拟主机都会从
	// 这里提供 /.well-known/acme-challenge/，因此无论站点自身的文件或
	// 框架如何处理，验证都能成功。
	Webroot = "/var/lib/cpx/acme"
	// ChallengeDir 是 Webroot 内保存令牌的目录。
	ChallengeDir = Webroot + "/.well-known/acme-challenge"
	// TLSConf 保存每个 HTTPS 虚拟主机都会包含的 TLS 设置。
	TLSConf = "/etc/cpx/nginx/tls.conf"
)

// ValidationError 表示一个按原样永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个有效请求在服务器或证书颁发机构处失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

var nameRe = regexp.MustCompile(`^[a-z0-9]([a-z0-9.-]{0,200}[a-z0-9])?$`)

// ValidateName 校验证书名称，该名称会成为目录名。
func ValidateName(name string) error {
	if !nameRe.MatchString(name) || strings.Contains(name, "..") {
		return invalid("certificate name %q may contain only a-z, 0-9, . and -", name)
	}
	return nil
}

// Files 返回站点证书的证书路径与密钥路径。
func Files(name string) (fullchain, key string) {
	return Dir + "/" + name + "/fullchain.pem", Dir + "/" + name + "/privkey.pem"
}

// PanelFiles 返回面板自身证书的路径。
func PanelFiles() (fullchain, key string) {
	return PanelDir + "/fullchain.pem", PanelDir + "/privkey.pem"
}

// Info 描述已安装的证书。
type Info struct {
	Name        string    `json:"name"`
	Names       []string  `json:"names"`
	Issuer      string    `json:"issuer"`
	NotBefore   time.Time `json:"not_before"`
	NotAfter    time.Time `json:"not_after"`
	Serial      string    `json:"serial"`
	Fingerprint string    `json:"fingerprint"`
	// 当证书指定了 OCSP 响应程序时 OCSP 为 true，Nginx 可借此
	// 附带（staple）其应答。Let's Encrypt 已于 2025 年停止运行 OCSP。
	OCSP       bool `json:"ocsp"`
	SelfSigned bool `json:"self_signed"`
}

// describe 概述一个叶子证书。
func describe(name string, leaf *x509.Certificate) Info {
	issuer := leaf.Issuer.Organization
	in := Info{
		Name:       name,
		Names:      leaf.DNSNames,
		Issuer:     leaf.Issuer.CommonName,
		NotBefore:  leaf.NotBefore.UTC(),
		NotAfter:   leaf.NotAfter.UTC(),
		Serial:     strings.ToUpper(leaf.SerialNumber.Text(16)),
		OCSP:       len(leaf.OCSPServer) > 0,
		SelfSigned: leaf.CheckSignatureFrom(leaf) == nil,
	}
	if len(issuer) > 0 {
		in.Issuer = issuer[0]
	}
	if in.Names == nil {
		in.Names = []string{}
	}
	sum := sha256.Sum256(leaf.Raw)
	in.Fingerprint = strings.ToUpper(hex.EncodeToString(sum[:]))
	return in
}

// ReadInfo 解析已安装的证书文件。
func ReadInfo(path, name string) (Info, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return Info{}, err
	}
	chain, err := parseChain(data)
	if err != nil {
		return Info{}, fmt.Errorf("%s: %w", path, err)
	}
	return describe(name, chain[0]), nil
}

// parseChain 按顺序解码 data 中的每一个 CERTIFICATE 块。
func parseChain(data []byte) ([]*x509.Certificate, error) {
	var out []*x509.Certificate
	for {
		var b *pem.Block
		b, data = pem.Decode(data)
		if b == nil {
			break
		}
		if b.Type != "CERTIFICATE" {
			continue
		}
		c, err := x509.ParseCertificate(b.Bytes)
		if err != nil {
			return nil, fmt.Errorf("the certificate cannot be read: %v", err)
		}
		out = append(out, c)
	}
	if len(out) == 0 {
		return nil, errors.New("no PEM certificate found")
	}
	return out, nil
}

// parseKey 解码 PKCS#8、PKCS#1 或 SEC 1 格式的 PEM 私钥。
func parseKey(data []byte) (crypto.Signer, error) {
	for {
		var b *pem.Block
		b, data = pem.Decode(data)
		if b == nil {
			return nil, errors.New("no PEM private key found")
		}
		if !strings.HasSuffix(b.Type, "PRIVATE KEY") {
			continue
		}
		if strings.Contains(b.Type, "ENCRYPTED") || b.Headers["Proc-Type"] != "" {
			return nil, errors.New("the private key is protected with a password; upload it without one")
		}
		var k any
		var err error
		switch b.Type {
		case "RSA PRIVATE KEY":
			k, err = x509.ParsePKCS1PrivateKey(b.Bytes)
		case "EC PRIVATE KEY":
			k, err = x509.ParseECPrivateKey(b.Bytes)
		default:
			k, err = x509.ParsePKCS8PrivateKey(b.Bytes)
		}
		if err != nil {
			return nil, fmt.Errorf("the private key cannot be read: %v", err)
		}
		s, ok := k.(crypto.Signer)
		if !ok {
			return nil, errors.New("unsupported private key type")
		}
		switch s.(type) {
		case *rsa.PrivateKey, *ecdsa.PrivateKey, ed25519.PrivateKey:
			return s, nil
		}
		return nil, errors.New("unsupported private key type")
	}
}

// publicKeyEqual 报告证书是否属于 key。
func publicKeyEqual(c *x509.Certificate, key crypto.Signer) bool {
	type equaler interface{ Equal(crypto.PublicKey) bool }
	pub, ok := c.PublicKey.(equaler)
	return ok && pub.Equal(key.Public())
}

// KeyMatches 报告 PEM 私钥是否属于 c。
func KeyMatches(c *x509.Certificate, keyPEM []byte) bool {
	key, err := parseKey(keyPEM)
	return err == nil && publicKeyEqual(c, key)
}

// Describe 像描述已安装证书那样概述一个叶子证书。
func Describe(name string, leaf *x509.Certificate) Info { return describe(name, leaf) }

// encodeChain 将证书渲染为 PEM。
func encodeChain(chain []*x509.Certificate) []byte {
	var b strings.Builder
	for _, c := range chain {
		b.Write(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: c.Raw}))
	}
	return []byte(b.String())
}

// encodeKey 将私钥渲染为 PKCS#8 PEM。
func encodeKey(key crypto.Signer) ([]byte, error) {
	der, err := x509.MarshalPKCS8PrivateKey(key)
	if err != nil {
		return nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der}), nil
}
