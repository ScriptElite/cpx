// 包 api 负责与 Cpx 面板的 /api/v1 通信。
//
// 每个请求都携带密钥或令牌、用户语言（面板以该语言应答）以及
// 命令行版本。对于电脑尚未信任的面板证书（面板自签的第一张证书，
// 即 Let's Encrypt 之前），登录时通过固定该证书的 SHA-256 指纹来访问。
package api

import (
	"bytes"
	"context"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"runtime"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/cli/internal/version"
)

// Options 说明如何访问面板。
type Options struct {
	URL         string
	Token       string
	Fingerprint string
	Connect     string
	Lang        string
	Timeout     time.Duration
}

// Client 是一个面板。
type Client struct {
	base  *url.URL
	token string
	lang  string
	http  *http.Client
}

// Error 是面板对拒绝的请求给出的应答。
type Error struct {
	Status  int
	Message string
	Fields  map[string][]string
}

func (e *Error) Error() string {
	if len(e.Fields) == 0 || e.Message == "" {
		if e.Message == "" {
			return http.StatusText(e.Status)
		}
		return e.Message
	}
	keys := make([]string, 0, len(e.Fields))
	for k := range e.Fields {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	var lines []string
	for _, k := range keys {
		lines = append(lines, e.Fields[k]...)
	}
	// Laravel 的消息会重复第一个字段错误；这里改为列出全部错误。
	return strings.Join(lines, "\n")
}

// PinError 表示面板出示的证书与固定的证书不一致。
type PinError struct {
	Got, Want string
}

func (e *PinError) Error() string {
	return "certificate fingerprint " + Format(e.Got) + " is not the pinned " + Format(e.Want)
}

// NormalizeURL 将 "panel.example.com:8443" 转为 https://panel.example.com:8443。
func NormalizeURL(raw string) (*url.URL, error) {
	raw = strings.TrimSpace(raw)
	if !strings.Contains(raw, "://") {
		raw = "https://" + raw
	}
	u, err := url.Parse(raw)
	if err != nil {
		return nil, err
	}
	if u.Host == "" || (u.Scheme != "https" && u.Scheme != "http") {
		return nil, fmt.Errorf("not a panel address: %s", raw)
	}
	u.Path, u.RawQuery, u.Fragment = "", "", ""
	return u, nil
}

// New 创建一个客户端。
func New(o Options) (*Client, error) {
	base, err := NormalizeURL(o.URL)
	if err != nil {
		return nil, err
	}
	timeout := o.Timeout
	if timeout == 0 {
		timeout = 60 * time.Second
	}
	return &Client{
		base:  base,
		token: o.Token,
		lang:  o.Lang,
		http:  &http.Client{Transport: Transport(base.Hostname(), o.Fingerprint, o.Connect), Timeout: timeout},
	}, nil
}

// URL 是面板的地址。
func (c *Client) URL() *url.URL { return c.base }

// Transport 信任电脑所信任的证书，并在给出指纹时额外信任持有该指纹的
// 证书；connect 会替换实际拨号的地址。
func Transport(host, fingerprint, connect string) *http.Transport {
	tr := http.DefaultTransport.(*http.Transport).Clone()
	if fingerprint != "" {
		want := Normalize(fingerprint)
		tr.TLSClientConfig = &tls.Config{
			ServerName:         host,
			InsecureSkipVerify: true, // 在下方校验：系统根证书，或固定的证书
			VerifyConnection: func(cs tls.ConnectionState) error {
				if len(cs.PeerCertificates) == 0 {
					return errors.New("no certificate")
				}
				if Verify(cs.PeerCertificates, cs.ServerName) == nil {
					return nil
				}
				if got := Fingerprint(cs.PeerCertificates[0]); got != want {
					return &PinError{Got: got, Want: want}
				}
				return nil
			},
		}
	}
	if connect != "" {
		dialer := &net.Dialer{Timeout: 15 * time.Second, KeepAlive: 30 * time.Second}
		tr.Proxy = nil
		tr.DialContext = func(ctx context.Context, network, _ string) (net.Conn, error) {
			return dialer.DialContext(ctx, network, connect)
		}
	}
	return tr
}

// Verify 用系统根证书校验证书链。
func Verify(chain []*x509.Certificate, host string) error {
	inter := x509.NewCertPool()
	for _, c := range chain[1:] {
		inter.AddCert(c)
	}
	_, err := chain[0].Verify(x509.VerifyOptions{DNSName: host, Intermediates: inter})
	return err
}

// Fingerprint 是证书的 SHA-256，小写十六进制。
func Fingerprint(c *x509.Certificate) string {
	sum := sha256.Sum256(c.Raw)
	return hex.EncodeToString(sum[:])
}

// Normalize 接受以 AB:CD:… 或 abcd… 书写、带或不带 "SHA256:"
// 前缀的指纹。
func Normalize(fp string) string {
	fp = strings.TrimPrefix(strings.ToLower(strings.TrimSpace(fp)), "sha256:")
	return strings.NewReplacer(":", "", " ", "").Replace(fp)
}

// Format 按 OpenSSL 的方式写出指纹：AB:CD:…。
func Format(fp string) string {
	fp = strings.ToUpper(Normalize(fp))
	var parts []string
	for i := 0; i+2 <= len(fp); i += 2 {
		parts = append(parts, fp[i:i+2])
	}
	return strings.Join(parts, ":")
}

// Certificate 获取面板出示的证书，但不会信任它。
func Certificate(ctx context.Context, u *url.URL, connect string) ([]*x509.Certificate, error) {
	addr := connect
	if addr == "" {
		addr = HostPort(u)
	}
	dialer := &tls.Dialer{
		NetDialer: &net.Dialer{Timeout: 15 * time.Second},
		Config:    &tls.Config{ServerName: u.Hostname(), InsecureSkipVerify: true}, // 仅用于读取证书
	}
	conn, err := dialer.DialContext(ctx, "tcp", addr)
	if err != nil {
		return nil, err
	}
	defer conn.Close()
	return conn.(*tls.Conn).ConnectionState().PeerCertificates, nil
}

// HostPort 是 URL 的主机加端口，默认 443。
func HostPort(u *url.URL) string {
	if u.Port() != "" {
		return u.Host
	}
	if u.Scheme == "http" {
		return net.JoinHostPort(u.Hostname(), "80")
	}
	return net.JoinHostPort(u.Hostname(), "443")
}

// IsCertificateProblem 判断失败是否源于电脑不信任的证书，
// 而非其他故障。
func IsCertificateProblem(err error) bool {
	var unknown x509.UnknownAuthorityError
	var host x509.HostnameError
	var invalid x509.CertificateInvalidError
	var verify *tls.CertificateVerificationError
	var pin *PinError
	return errors.As(err, &unknown) || errors.As(err, &host) || errors.As(err, &invalid) || errors.As(err, &verify) || errors.As(err, &pin)
}

// Response 是面板接受的应答（2xx）。
type Response struct {
	Status int
	Body   []byte
}

// Data 是应答中的 "data"，没有该字段时返回整个应答。
func (r *Response) Data() json.RawMessage {
	var env struct {
		Data json.RawMessage `json:"data"`
	}
	if json.Unmarshal(r.Body, &env) == nil && len(env.Data) > 0 {
		return env.Data
	}
	return r.Body
}

// Decode 将 Data 读入 v。
func (r *Response) Decode(v any) error {
	return json.Unmarshal(r.Data(), v)
}

// Message 是应答中的 "message"（如有）。
func (r *Response) Message() string {
	var env struct {
		Message string `json:"message"`
	}
	_ = json.Unmarshal(r.Body, &env)
	return env.Message
}

// UserAgent 向面板标明命令行（显示在“访问与 API”下）。
func UserAgent() string {
	return "cpx/" + version.Version + " (" + runtime.GOOS + "/" + runtime.GOARCH + ")"
}

// Do 向 /api/v1<path> 发送请求。body 非 nil 时以 JSON 发送。
// 非 2xx 的应答会返回 *Error。
func (c *Client) Do(ctx context.Context, method, path string, query url.Values, body any) (*Response, error) {
	u := *c.base
	path, raw, _ := strings.Cut(path, "?")
	u.Path = strings.TrimSuffix(c.base.Path, "/") + "/api/v1" + path
	u.RawQuery = raw
	if len(query) > 0 {
		u.RawQuery = query.Encode()
	}
	var reader io.Reader
	if body != nil {
		data, err := json.Marshal(body)
		if err != nil {
			return nil, err
		}
		reader = bytes.NewReader(data)
	}
	req, err := http.NewRequestWithContext(ctx, method, u.String(), reader)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Accept", "application/json")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	if c.token != "" {
		req.Header.Set("Authorization", "Bearer "+c.token)
	}
	if c.lang != "" {
		req.Header.Set("Accept-Language", c.lang)
	}
	req.Header.Set("User-Agent", UserAgent())
	resp, err := c.http.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, 64<<20))
	if err != nil {
		return nil, err
	}
	if resp.StatusCode < 200 || resp.StatusCode > 299 {
		e := &Error{Status: resp.StatusCode}
		var env struct {
			Message string              `json:"message"`
			Errors  map[string][]string `json:"errors"`
		}
		if json.Unmarshal(data, &env) == nil {
			e.Message, e.Fields = env.Message, env.Errors
		}
		if e.Message == "" && len(e.Fields) == 0 {
			e.Message = fmt.Sprintf("%d %s", resp.StatusCode, http.StatusText(resp.StatusCode))
		}
		return nil, e
	}
	return &Response{Status: resp.StatusCode, Body: data}, nil
}

// Get 是以 GET 调用的 Do。
func (c *Client) Get(ctx context.Context, path string, query url.Values) (*Response, error) {
	return c.Do(ctx, http.MethodGet, path, query, nil)
}
