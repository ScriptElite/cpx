package laravel

import (
	"context"
	"crypto/tls"
	"errors"
	"io"
	"net"
	"net/http"
	"strings"
	"time"
)

// CheckHealth 像部署时那样，从本服务器请求站点的 path 路径。
func (m *Manager) CheckHealth(ctx context.Context, domain, path string) (HealthResult, error) {
	if err := (Target{Domain: domain, User: "x"}).validate(); err != nil {
		return HealthResult{}, err
	}
	if !strings.HasPrefix(path, "/") || len(path) > 200 || strings.ContainsAny(path, " \r\n#") {
		return HealthResult{}, invalid("path must start with / (for example /up)")
	}
	return m.Health(ctx, domain, path), nil
}

// healthDial 将健康检查连接到本服务器自己的 Nginx，
// 而不论 DNS 如何解析（测试会把它指向别处）。
var healthDial = func(ctx context.Context, network, addr string) (net.Conn, error) {
	_, port, err := net.SplitHostPort(addr)
	if err != nil {
		return nil, err
	}
	dialer := &net.Dialer{Timeout: 5 * time.Second}
	return dialer.DialContext(ctx, "tcp", net.JoinHostPort("127.0.0.1", port))
}

// sameSite 报告重定向是否仍停留在本站点：即站点自身域名，
// 或站点首选地址所重定向到的 www/裸域 对应域名。
func sameSite(domain, host string) bool {
	domain, host = strings.ToLower(domain), strings.ToLower(host)
	return host == domain || host == "www."+domain || "www."+host == domain
}

// checkHealth 从本服务器自己的 Nginx 请求 http://<domain><path>，
// 跟随到 HTTPS 以及站点首选地址（www 或裸域）的重定向，
// 并将 2xx 响应视为通过。它会在几秒内重试三次：
// PHP-FPM 可能仍在重载。
func checkHealth(ctx context.Context, domain, path string) HealthResult {
	client := &http.Client{
		Timeout: 15 * time.Second,
		Transport: &http.Transport{
			DialContext: healthDial,
			// 证书是本服务器自己的；刚签发或自签名的证书
			// 不能让部署失败。发送的名称就是请求所用的名称，
			// 这样 Nginx 才能选中该站点。
			TLSClientConfig:   &tls.Config{InsecureSkipVerify: true}, //nolint:gosec
			DisableKeepAlives: true,
		},
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) >= 5 || !sameSite(domain, req.URL.Hostname()) {
				return http.ErrUseLastResponse
			}
			return nil
		},
	}
	var res HealthResult
	for attempt := 0; attempt < 3; attempt++ {
		if attempt > 0 {
			select {
			case <-ctx.Done():
				return res
			case <-time.After(2 * time.Second):
			}
		}
		res = healthOnce(ctx, client, "http://"+domain+path)
		if res.OK {
			return res
		}
	}
	return res
}

func healthOnce(ctx context.Context, client *http.Client, url string) HealthResult {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return HealthResult{Error: err.Error()}
	}
	req.Header.Set("User-Agent", "Cpx health check")
	start := time.Now()
	resp, err := client.Do(req)
	if err != nil {
		var ne net.Error
		if errors.As(err, &ne) && ne.Timeout() {
			return HealthResult{Error: "no answer within 15 seconds"}
		}
		return HealthResult{Error: "connection failed"}
	}
	defer resp.Body.Close()
	_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 1<<20))
	res := HealthResult{
		OK:     resp.StatusCode >= 200 && resp.StatusCode < 300,
		Status: resp.StatusCode,
		Millis: time.Since(start).Milliseconds(),
		URL:    resp.Request.URL.String(),
	}
	if loc := resp.Header.Get("Location"); resp.StatusCode >= 300 && resp.StatusCode < 400 && loc != "" {
		res.Location = loc
	}
	return res
}
