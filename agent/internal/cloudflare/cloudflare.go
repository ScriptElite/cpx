// Package cloudflare 在 DNS 托管于 Cloudflare 的区域中发布 DNS-01 应答，
// 并了解 Cloudflare 的代理地址范围。
//
// 面板保存 Cloudflare API 令牌；它随每个证书请求传入，
// 代理从不存储该令牌。这里只包含证书所需的调用：
// 添加和移除 TXT 记录。
package cloudflare

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"slices"
	"strings"
	"time"
)

// API 是 Cloudflare 的 v4 API。
const API = "https://api.cloudflare.com/client/v4"

// Zone 说明发布位置：Cloudflare 上的区域，以及获准
// 编辑其 DNS 记录的令牌。
type Zone struct {
	// ZoneID 是 Cloudflare 为该区域分配的 id。
	ZoneID string `json:"zone_id"`
	// Token 是拥有该区域 Zone → DNS → Edit 权限的 API 令牌。
	Token string `json:"token"`
	// Nameservers 是该区域的 Cloudflare 名称服务器。
	// 在请求证书颁发机构查看之前，会先等待应答出现在那里。
	Nameservers []string `json:"nameservers"`
}

// Valid 报告 z 是否具备发布所需的内容。
func (z *Zone) Valid() error {
	if z == nil {
		return fmt.Errorf("no Cloudflare zone")
	}
	if !idRe(z.ZoneID) {
		return fmt.Errorf("Cloudflare zone id %q is not valid", z.ZoneID)
	}
	if z.Token == "" || len(z.Token) > 200 || strings.ContainsAny(z.Token, " \t\r\n") {
		return fmt.Errorf("the Cloudflare API token is missing or not valid")
	}
	for _, ns := range z.Nameservers {
		if ns == "" || len(ns) > 253 || strings.ContainsAny(ns, " /:") {
			return fmt.Errorf("Cloudflare name server %q is not valid", ns)
		}
	}
	return nil
}

func idRe(s string) bool {
	if len(s) != 32 {
		return false
	}
	for _, c := range s {
		if !(c >= '0' && c <= '9' || c >= 'a' && c <= 'f') {
			return false
		}
	}
	return true
}

// Client 使用一个令牌与 API 通信。
type Client struct {
	Token string
	// Base 是 API 地址；测试会将其指向一个假服务。
	Base string
	HTTP *http.Client
}

// NewClient 返回用于 token 的客户端。
func NewClient(token string) *Client {
	return &Client{Token: token, Base: API, HTTP: &http.Client{Timeout: 30 * time.Second}}
}

// Error 是 Cloudflare 返回的错误。
type Error struct {
	Status  int
	Code    int
	Message string
}

func (e *Error) Error() string {
	if e.Code != 0 {
		return fmt.Sprintf("Cloudflare: %s (%d)", e.Message, e.Code)
	}
	return fmt.Sprintf("Cloudflare: HTTP %d", e.Status)
}

type envelope struct {
	Success bool            `json:"success"`
	Errors  []apiError      `json:"errors"`
	Result  json.RawMessage `json:"result"`
}

type apiError struct {
	Code    int    `json:"code"`
	Message string `json:"message"`
}

func (c *Client) do(ctx context.Context, method, path string, body any, out any) error {
	var r io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return err
		}
		r = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.Base+path, r)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return fmt.Errorf("Cloudflare could not be reached: %w", err)
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	var env envelope
	if err := json.Unmarshal(data, &env); err != nil || !env.Success {
		e := &Error{Status: resp.StatusCode}
		if len(env.Errors) > 0 {
			e.Code, e.Message = env.Errors[0].Code, env.Errors[0].Message
		}
		return e
	}
	if out != nil {
		return json.Unmarshal(env.Result, out)
	}
	return nil
}

// AddTXT 添加一条 TXT 记录并返回其 id。
func (c *Client) AddTXT(ctx context.Context, zoneID, name, value string) (string, error) {
	var rec struct {
		ID string `json:"id"`
	}
	err := c.do(ctx, http.MethodPost, "/zones/"+zoneID+"/dns_records", map[string]any{
		"type": "TXT", "name": name, "content": value, "ttl": 60,
		"comment": "Cpx: Let's Encrypt validation, removed after use",
	}, &rec)
	return rec.ID, err
}

// Delete 移除一条记录。
func (c *Client) Delete(ctx context.Context, zoneID, id string) error {
	return c.do(ctx, http.MethodDelete, "/zones/"+zoneID+"/dns_records/"+id, nil, nil)
}

// Lookup 向名称服务器查询 TXT 值；测试会替换它。
type Lookup func(ctx context.Context, server, name string) ([]string, error)

// LookupTXT 直接询问 server（不经过解析器的缓存）。
func LookupTXT(ctx context.Context, server, name string) ([]string, error) {
	r := &net.Resolver{PreferGo: true, Dial: func(ctx context.Context, network, _ string) (net.Conn, error) {
		d := net.Dialer{Timeout: 5 * time.Second}
		return d.DialContext(ctx, network, net.JoinHostPort(server, "53"))
	}}
	return r.LookupTXT(ctx, name)
}

// Await 等待直到每个名称服务器都以全部 values 应答 name，
// 最多等待 limit。它不会失败：最终由证书颁发机构自身的
// 查询决定。
func Await(ctx context.Context, lookup Lookup, servers []string, name string, values []string, limit time.Duration) {
	if len(servers) == 0 {
		return
	}
	deadline := time.Now().Add(limit)
	for time.Now().Before(deadline) {
		all := true
		for _, s := range servers {
			got, err := lookup(ctx, s, name)
			if err != nil || !containsAll(got, values) {
				all = false
				break
			}
		}
		if all {
			return
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(2 * time.Second):
		}
	}
}

func containsAll(got, want []string) bool {
	for _, w := range want {
		if !slices.Contains(got, w) {
			return false
		}
	}
	return true
}
