package site

import (
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

// 缓存与加速：Nginx 保留 PHP（或 Apache）生成的页面，再次发送时
// 不再运行应用（页面缓存），并让浏览器保留图片、样式、脚本和字体
//（浏览器缓存），同时压缩文本响应（gzip）。
//
// 页面缓存默认是安全的：只缓存 GET 和 HEAD 请求，绝不缓存设置 Cookie
// 或由应用标记为 private 或 no-cache 的响应（Laravel 和 PHP 会话会这样
// 标记），带有分析类以外 Cookie、带有 Authorization 头、或命中下列路径
// 的请求会跳过缓存。每个站点在 /var/cache/cpx/nginx/<domain> 有自己的
// 缓存区，归 Web 服务器所有。

// CacheSpec 是站点的缓存与压缩设置。
type CacheSpec struct {
	// Page 将生成的页面保留 PageMinutes 分钟。
	Page        bool `json:"page"`
	PageMinutes int  `json:"page_minutes"`
	// Exclude 列出更多从不缓存的路径（如 /shop/cart 这样的前缀）。
	Exclude []string `json:"exclude"`
	// Browser 让浏览器保留静态文件 BrowserDays 天。
	Browser     bool `json:"browser"`
	BrowserDays int  `json:"browser_days"`
	// Gzip 压缩文本、脚本、样式、SVG 和字体。
	Gzip bool `json:"gzip"`
}

// CacheRoot 保存所有站点的页面缓存。
const CacheRoot = "/var/cache/cpx/nginx"

// CacheDir 是站点的页面缓存目录。
func CacheDir(domain string) string { return CacheRoot + "/" + domain }

// cacheBypass 是登录、管理、购物车和编程接口的路径，
// 无论站点如何设置都不缓存。
var cacheBypass = []string{
	"/wp-admin/", "/wp-login.php", "/wp-json/", "/xmlrpc.php", "/wp-cron.php", "/wp-comments-post.php",
	"/cart", "/checkout", "/my-account",
	"/admin", "/login", "/logout", "/register", "/api/", "/livewire/", "/sanctum/", "/broadcasting/",
}

// cacheCookieOK 是不会改变页面的 Cookie：分析统计、
// 同意横幅和语言切换器。带其他任何 Cookie 的请求会跳过缓存。
const cacheCookieOK = `_ga|_gid|_gat|_gcl|_fbp|_fbc|_hj|_clck|_clsk|_pk_|cookieconsent|cookielawinfo|cmplz|CookieConsent|pll_language|wp-wpml_current_language|wp_lang`

var excludeRe = regexp.MustCompile(`^/[A-Za-z0-9._~!$&'()*+,;=:@%/-]{0,199}$`)

const (
	maxExclude   = 30
	cacheMaxSize = "256m"
)

func (c *CacheSpec) validate() error {
	if c == nil {
		return nil
	}
	if c.Page && (c.PageMinutes < 1 || c.PageMinutes > 10080) {
		return invalid("cache.page_minutes must be between 1 and 10080")
	}
	if c.Browser && (c.BrowserDays < 1 || c.BrowserDays > 365) {
		return invalid("cache.browser_days must be between 1 and 365")
	}
	if len(c.Exclude) > maxExclude {
		return invalid("at most %d excluded paths are allowed", maxExclude)
	}
	for _, p := range c.Exclude {
		if !excludeRe.MatchString(p) || strings.Contains(p, "..") {
			return invalid("excluded path %q must start with / and contain no spaces or quotes", p)
		}
	}
	return nil
}

// cacheData 是 vhost 实现缓存所需的数据。
type cacheData struct {
	// Var 是站点独有的 Nginx 名称后缀。
	Var     string
	Page    bool
	Dir     string
	Minutes int
	// Bypass 是跳过缓存的路径的正则表达式。
	Bypass   []string
	CookieOK string
	MaxSize  string
	Browser  bool
	Days     int
	Gzip     bool
}

// fillCache 添加 vhost 的缓存部分。被暂停的站点，以及请求会转到
// 应用服务器（Octane）的站点，不保留页面。
func fillCache(d *tmplData, s Spec) {
	c := s.Cache
	if c == nil || (!c.Page && !c.Browser && !c.Gzip) {
		return
	}
	cd := &cacheData{Var: maintenanceVar(s.Domain), Browser: c.Browser, Days: c.BrowserDays, Gzip: c.Gzip}
	if c.Page && !s.Suspended && s.Proxy == nil {
		cd.Page, cd.Dir, cd.Minutes, cd.CookieOK, cd.MaxSize = true, CacheDir(s.Domain), c.PageMinutes, cacheCookieOK, cacheMaxSize
		for _, p := range append(append([]string{}, cacheBypass...), c.Exclude...) {
			cd.Bypass = append(cd.Bypass, "^"+regexp.QuoteMeta(p))
		}
	}
	d.Cache = cd
}

// CacheUsage 是站点页面缓存占用的容量。
type CacheUsage struct {
	Files int   `json:"files"`
	Bytes int64 `json:"bytes"`
}

// CacheStatus 统计站点页面缓存的占用。这些文件属于 Web 服务器，
// 位于客户主目录之外，因此由 root 读取。
func (m *Manager) CacheStatus(domain string) (CacheUsage, error) {
	if err := ValidateDomain(domain); err != nil {
		return CacheUsage{}, err
	}
	var u CacheUsage
	err := filepath.WalkDir(m.h.Path(CacheDir(domain)), func(_ string, e fs.DirEntry, err error) error {
		if err != nil {
			if errors.Is(err, fs.ErrNotExist) {
				return nil
			}
			return err
		}
		if e.Type().IsRegular() {
			if fi, err := e.Info(); err == nil {
				u.Files++
				u.Bytes += fi.Size()
			}
		}
		return nil
	})
	return u, err
}

// PurgeCache 清空站点的页面缓存。Nginx 会发现文件缺失，
// 并重新向应用请求。
func (m *Manager) PurgeCache(domain string) (CacheUsage, error) {
	before, err := m.CacheStatus(domain)
	if err != nil {
		return CacheUsage{}, err
	}
	dir := m.h.Path(CacheDir(domain))
	entries, err := os.ReadDir(dir)
	if errors.Is(err, os.ErrNotExist) {
		return before, nil
	}
	if err != nil {
		return CacheUsage{}, &OperationError{err}
	}
	for _, e := range entries {
		if err := os.RemoveAll(filepath.Join(dir, e.Name())); err != nil {
			return CacheUsage{}, &OperationError{err}
		}
	}
	return before, nil
}
