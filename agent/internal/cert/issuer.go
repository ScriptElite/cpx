package cert

import (
	"context"
	"crypto"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"math/big"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"

	"golang.org/x/crypto/acme"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/version"
)

// LetsEncrypt 是生产环境的 ACME 目录地址。
const LetsEncrypt = "https://acme-v02.api.letsencrypt.org/directory"

// 质询类型。
const (
	HTTP01 = "http-01"
	DNS01  = "dns-01"
)

// Request 描述证书需要覆盖的名称以及证明控制权的方式。
type Request struct {
	Names     []string
	Challenge string
	Email     string
}

// Solver 负责发布和移除质询应答。
type Solver interface {
	// PresentHTTP 使 http://<name>/.well-known/acme-challenge/<token>
	// 返回 keyAuth。
	PresentHTTP(ctx context.Context, name, token, keyAuth string) error
	CleanupHTTP(token string)
	// PresentDNS 在 name（_acme-challenge.<domain>）处发布 TXT 值。
	PresentDNS(ctx context.Context, name string, values []string) error
	CleanupDNS(ctx context.Context, name string)
}

// Issuer 负责获取证书。
type Issuer interface {
	// Obtain 返回证书链（叶子证书在前）及其新密钥。
	Obtain(ctx context.Context, req Request, s Solver) ([]*x509.Certificate, crypto.Signer, error)
}

// ACME 通过 golang.org/x/crypto/acme 从 Let's Encrypt 等 ACME 服务器获取证书。
// 账户在首次使用时创建，并保存在 AccountsDir 下，每个 ACME 服务器一个。
type ACME struct {
	H            host.Host
	DirectoryURL string
	HTTPClient   *http.Client
	// RetryDelays 是尝试连接 ACME 服务器之间的暂停时间；
	// 为 nil 时使用 reachDelays。
	RetryDelays []time.Duration
}

// reachDelays 用于覆盖短暂的网络或 DNS 中断，例如在配置 PowerDNS 时，
// 本服务器的解析器从 127.0.0.53 迁走的数秒（Go 程序最多每五秒重新读取一次 resolv.conf）。
var reachDelays = []time.Duration{3 * time.Second, 6 * time.Second, 12 * time.Second}

// UnreachableError 表示无法连接到 ACME 服务器：名称无法解析、
// 连接失败，或服务器返回错误。由于未向其提出任何请求，稍后重试是安全的。
type UnreachableError struct {
	URL string
	Err error
}

func (e *UnreachableError) Error() string {
	host := e.URL
	if u, err := url.Parse(e.URL); err == nil && u.Host != "" {
		host = u.Host
	}
	return fmt.Sprintf("could not reach the certificate authority (%s): %v", host, e.Err)
}

func (e *UnreachableError) Unwrap() error { return e.Err }

// reach 获取 ACME 目录，在网络故障或服务器错误后重试。
func (a *ACME) reach(ctx context.Context, c *acme.Client) error {
	delays := a.RetryDelays
	if delays == nil {
		delays = reachDelays
	}
	for i := 0; ; i++ {
		_, err := c.Discover(ctx)
		if err == nil {
			return nil
		}
		if !transient(err) || ctx.Err() != nil {
			return err
		}
		if i == len(delays) {
			return &UnreachableError{URL: a.DirectoryURL, Err: err}
		}
		select {
		case <-ctx.Done():
			return &UnreachableError{URL: a.DirectoryURL, Err: err}
		case <-time.After(delays[i]):
		}
	}
}

// transient 报告 err 是否属于无法连接到服务器，而不是服务器给出的应答：
// 解析或连接错误，或 5xx 响应。
func transient(err error) bool {
	var ae *acme.Error
	if errors.As(err, &ae) {
		return ae.StatusCode >= 500
	}
	var dnsErr *net.DNSError
	var opErr *net.OpError
	var urlErr *url.Error
	return errors.As(err, &dnsErr) || errors.As(err, &opErr) || errors.As(err, &urlErr)
}

type account struct {
	URI   string `json:"uri"`
	Email string `json:"email"`
}

// accountDir 是所配置 ACME 服务器的账户目录。
func (a *ACME) accountDir() string {
	u, err := url.Parse(a.DirectoryURL)
	name := "default"
	if err == nil && u.Host != "" {
		name = strings.NewReplacer(":", "_", "/", "_").Replace(u.Host)
	}
	return AccountsDir + "/" + name
}

// client 返回带有已注册账户的 ACME 客户端。
func (a *ACME) client(ctx context.Context, email string) (*acme.Client, error) {
	dir := a.H.Path(a.accountDir())
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	key, err := loadOrCreateKey(filepath.Join(dir, "account.key"))
	if err != nil {
		return nil, err
	}
	c := &acme.Client{Key: key, DirectoryURL: a.DirectoryURL, HTTPClient: a.HTTPClient, UserAgent: "cpx-agent/" + version.Version}
	if err := a.reach(ctx, c); err != nil {
		return nil, err
	}

	var acct account
	if data, err := os.ReadFile(filepath.Join(dir, "account.json")); err == nil {
		_ = json.Unmarshal(data, &acct)
	}
	contact := []string{}
	if email != "" {
		contact = []string{"mailto:" + email}
	}
	switch {
	case acct.URI == "":
		reg, err := c.Register(ctx, &acme.Account{Contact: contact}, acme.AcceptTOS)
		if errors.Is(err, acme.ErrAccountAlreadyExists) {
			reg, err = c.GetReg(ctx, "")
		}
		if err != nil {
			return nil, fmt.Errorf("registering with the certificate authority: %w", explain(err))
		}
		acct = account{URI: reg.URI, Email: email}
	case email != "" && acct.Email != email:
		c.KID = acme.KeyID(acct.URI)
		if _, err := c.UpdateReg(ctx, &acme.Account{URI: acct.URI, Contact: contact}); err != nil {
			return nil, fmt.Errorf("updating the account e-mail: %w", explain(err))
		}
		acct.Email = email
	default:
		c.KID = acme.KeyID(acct.URI)
		return c, nil
	}
	c.KID = acme.KeyID(acct.URI)
	data, _ := json.Marshal(acct)
	return c, os.WriteFile(filepath.Join(dir, "account.json"), data, 0o600)
}

// Obtain 实现 Issuer。
func (a *ACME) Obtain(ctx context.Context, req Request, s Solver) ([]*x509.Certificate, crypto.Signer, error) {
	c, err := a.client(ctx, req.Email)
	if err != nil {
		return nil, nil, err
	}
	order, err := c.AuthorizeOrder(ctx, acme.DomainIDs(req.Names...))
	if err != nil {
		return nil, nil, explain(err)
	}

	// 先收集所有需要证明的内容：某个名称及其通配符的 DNS-01 应答
	// 共用一个 TXT 记录集，必须一起发布。
	type pending struct {
		authz *acme.Authorization
		chal  *acme.Challenge
	}
	var todo []pending
	txt := map[string][]string{}
	var tokens []string
	var txtNames []string
	defer func() {
		bg := context.WithoutCancel(ctx)
		for _, t := range tokens {
			s.CleanupHTTP(t)
		}
		for _, n := range txtNames {
			s.CleanupDNS(bg, n)
		}
	}()
	for _, u := range order.AuthzURLs {
		z, err := c.GetAuthorization(ctx, u)
		if err != nil {
			return nil, nil, explain(err)
		}
		if z.Status == acme.StatusValid {
			continue
		}
		var chal *acme.Challenge
		for _, ch := range z.Challenges {
			if ch.Type == req.Challenge {
				chal = ch
			}
		}
		if chal == nil {
			return nil, nil, fmt.Errorf("the certificate authority does not offer %s validation for %s", req.Challenge, z.Identifier.Value)
		}
		switch req.Challenge {
		case HTTP01:
			ka, err := c.HTTP01ChallengeResponse(chal.Token)
			if err != nil {
				return nil, nil, err
			}
			if err := s.PresentHTTP(ctx, z.Identifier.Value, chal.Token, ka); err != nil {
				return nil, nil, err
			}
			tokens = append(tokens, chal.Token)
		case DNS01:
			v, err := c.DNS01ChallengeRecord(chal.Token)
			if err != nil {
				return nil, nil, err
			}
			name := "_acme-challenge." + z.Identifier.Value
			if txt[name] == nil {
				txtNames = append(txtNames, name)
			}
			txt[name] = append(txt[name], v)
		}
		todo = append(todo, pending{z, chal})
	}
	for _, n := range txtNames {
		if err := s.PresentDNS(ctx, n, txt[n]); err != nil {
			return nil, nil, err
		}
	}
	for _, p := range todo {
		if _, err := c.Accept(ctx, p.chal); err != nil {
			return nil, nil, explain(err)
		}
	}
	for _, p := range todo {
		if _, err := c.WaitAuthorization(ctx, p.authz.URI); err != nil {
			return nil, nil, explain(err)
		}
	}

	// 轮询应答不会重复返回订单 URL；保留原始 URL。
	orderURL := order.URI
	order, err = c.WaitOrder(ctx, orderURL)
	if err != nil {
		return nil, nil, explain(err)
	}
	order.URI = orderURL
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return nil, nil, err
	}
	csr, err := x509.CreateCertificateRequest(rand.Reader, &x509.CertificateRequest{
		Subject:  pkix.Name{CommonName: commonName(req.Names)},
		DNSNames: req.Names,
	}, key)
	if err != nil {
		return nil, nil, err
	}
	ders, err := finalize(ctx, c, order, csr)
	if err != nil {
		return nil, nil, explain(err)
	}
	var chain []*x509.Certificate
	for _, d := range ders {
		cert, err := x509.ParseCertificate(d)
		if err != nil {
			return nil, nil, fmt.Errorf("the certificate authority sent an unreadable certificate: %w", err)
		}
		chain = append(chain, cert)
	}
	if len(chain) == 0 {
		return nil, nil, errors.New("the certificate authority sent no certificate")
	}
	return chain, key, nil
}

// finalize 提交 CSR 并下载证书。异步完成订单的服务器
// 可能不会在应答中重复订单 URL（Pebble 不会，Let's Encrypt 异步完成订单），
// 此时 CreateOrderCert 会轮询一个空 URL；这种情况下改为
// 在已知 URL 上轮询订单。
func finalize(ctx context.Context, c *acme.Client, order *acme.Order, csr []byte) ([][]byte, error) {
	ders, _, err := c.CreateOrderCert(ctx, order.FinalizeURL, csr, true)
	if err == nil {
		return ders, nil
	}
	var ae *acme.Error
	var oe *acme.OrderError
	if errors.As(err, &ae) || errors.As(err, &oe) || ctx.Err() != nil {
		return nil, err
	}
	o, werr := c.WaitOrder(ctx, order.URI)
	if werr != nil {
		return nil, errors.Join(err, werr)
	}
	if o.Status != acme.StatusValid || o.CertURL == "" {
		return nil, err
	}
	return c.FetchCert(ctx, o.CertURL, true)
}

// commonName 选取主题名称：第一个不是通配符的名称（最多 64 字节），
// 否则为空。
func commonName(names []string) string {
	for _, n := range names {
		if !strings.HasPrefix(n, "*.") && len(n) <= 64 {
			return n
		}
	}
	return ""
}

// explain 将 ACME 问题文档简化为其中便于人阅读的部分。
func explain(err error) error {
	var ae *acme.Error
	if errors.As(err, &ae) && ae.Detail != "" {
		msg := ae.Detail
		for _, sp := range ae.Subproblems {
			msg += "; " + sp.Detail
		}
		return fmt.Errorf("%s (%s)", msg, strings.TrimPrefix(ae.ProblemType, "urn:ietf:params:acme:error:"))
	}
	var ze *acme.AuthorizationError
	if errors.As(err, &ze) {
		var parts []string
		for _, e := range ze.Errors {
			if errors.As(e, &ae) && ae.Detail != "" {
				parts = append(parts, ae.Detail)
			} else {
				parts = append(parts, e.Error())
			}
		}
		return fmt.Errorf("validation of %s failed: %s", ze.Identifier, strings.Join(parts, "; "))
	}
	return err
}

// loadOrCreateKey 读取 ECDSA 密钥，缺失时创建。
func loadOrCreateKey(path string) (crypto.Signer, error) {
	if data, err := os.ReadFile(path); err == nil {
		return parseKey(data)
	} else if !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return nil, err
	}
	data, err := encodeKey(key)
	if err != nil {
		return nil, err
	}
	return key, os.WriteFile(path, data, 0o600)
}

// Simulated 使用一次性本地 CA 签发证书，用于演练模式和测试。
// 它仍会发布并移除每一个质询应答，
// 因此 HTTP 与 DNS 链路都会得到验证。
type Simulated struct {
	// Fail 若设置，会在签发前被调用。
	Fail func(Request) error
	// Validity 是所签发证书的有效期；为零时表示 90 天。
	Validity time.Duration

	ca    *x509.Certificate
	caKey crypto.Signer
}

// Simulated 使用的签发者名称。
const SimulatedIssuer = "Cpx Dry Run CA"

// Obtain 实现 Issuer。
func (sim *Simulated) Obtain(ctx context.Context, req Request, s Solver) ([]*x509.Certificate, crypto.Signer, error) {
	for i, n := range req.Names {
		token := fmt.Sprintf("simulated-%d", i)
		switch req.Challenge {
		case HTTP01:
			if err := s.PresentHTTP(ctx, n, token, token+".key"); err != nil {
				return nil, nil, err
			}
			s.CleanupHTTP(token)
		case DNS01:
			name := "_acme-challenge." + strings.TrimPrefix(n, "*.")
			if err := s.PresentDNS(ctx, name, []string{"simulated-" + token}); err != nil {
				return nil, nil, err
			}
			s.CleanupDNS(ctx, name)
		}
	}
	if sim.Fail != nil {
		if err := sim.Fail(req); err != nil {
			return nil, nil, err
		}
	}
	if sim.ca == nil {
		key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
		if err != nil {
			return nil, nil, err
		}
		tmpl := &x509.Certificate{
			SerialNumber:          big.NewInt(1),
			Subject:               pkix.Name{CommonName: SimulatedIssuer, Organization: []string{SimulatedIssuer}},
			NotBefore:             time.Now().Add(-time.Hour),
			NotAfter:              time.Now().AddDate(10, 0, 0),
			IsCA:                  true,
			BasicConstraintsValid: true,
			KeyUsage:              x509.KeyUsageCertSign,
		}
		der, err := x509.CreateCertificate(rand.Reader, tmpl, tmpl, key.Public(), key)
		if err != nil {
			return nil, nil, err
		}
		sim.ca, _ = x509.ParseCertificate(der)
		sim.caKey = key
	}
	validity := sim.Validity
	if validity == 0 {
		validity = 90 * 24 * time.Hour
	}
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return nil, nil, err
	}
	serial, _ := rand.Int(rand.Reader, big.NewInt(1<<62))
	tmpl := &x509.Certificate{
		SerialNumber: serial,
		Subject:      pkix.Name{CommonName: commonName(req.Names)},
		DNSNames:     req.Names,
		NotBefore:    time.Now().Add(-time.Minute),
		NotAfter:     time.Now().Add(validity),
		KeyUsage:     x509.KeyUsageDigitalSignature,
		ExtKeyUsage:  []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	der, err := x509.CreateCertificate(rand.Reader, tmpl, sim.ca, key.Public(), sim.caKey)
	if err != nil {
		return nil, nil, err
	}
	leaf, _ := x509.ParseCertificate(der)
	return []*x509.Certificate{leaf, sim.ca}, key, nil
}

// pemCert 渲染单个证书（供测试使用）。
func pemCert(c *x509.Certificate) string {
	return string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: c.Raw}))
}
