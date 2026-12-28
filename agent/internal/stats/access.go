package stats

import (
	"net/url"
	"path"
	"strconv"
	"strings"
)

// Request 是 Nginx "combined" 格式的一条访问日志行：
//
//	1.2.3.4 - - [20/Oct/2026:09:12:01 +0300] "GET /a?b HTTP/1.1" 200 512 "https://ref/" "Mozilla/5.0 ..."
type Request struct {
	IP       string
	Method   string
	Path     string // 不含查询字符串
	Status   int
	Bytes    uint64 // 发送的响应正文大小
	Referrer string
	Agent    string
}

// ParseRequest 解析一条 combined 格式的日志行。
func ParseRequest(line string) (Request, bool) {
	ip, rest, ok := strings.Cut(line, " ")
	if !ok || ip == "" {
		return Request{}, false
	}
	req, rest, ok := quoted(rest)
	if !ok {
		return Request{}, false
	}
	// 状态码和大小位于请求与来源页之间。
	q := strings.IndexByte(rest, '"')
	mid := rest
	if q >= 0 {
		mid = rest[:q]
	}
	f := strings.Fields(mid)
	if len(f) == 0 {
		return Request{}, false
	}
	status, err := strconv.Atoi(f[0])
	if err != nil {
		return Request{}, false
	}
	r := Request{IP: ip, Status: status}
	if len(f) > 1 {
		r.Bytes, _ = strconv.ParseUint(f[1], 10, 64)
	}
	if parts := strings.Fields(req); len(parts) >= 2 {
		r.Method = parts[0]
		r.Path, _, _ = strings.Cut(parts[1], "?")
	}
	if q >= 0 {
		var ref string
		if ref, rest, ok = quoted(rest[q:]); ok {
			r.Referrer = ref
			r.Agent, _, _ = quoted(rest)
		}
	}
	return r, true
}

// quoted 返回 s 中第一对双引号之间的文本（Nginx 会把内部引号转义为
// \x22）以及其后的内容。
func quoted(s string) (string, string, bool) {
	i := strings.IndexByte(s, '"')
	if i < 0 {
		return "", s, false
	}
	j := strings.IndexByte(s[i+1:], '"')
	if j < 0 {
		return "", s, false
	}
	return s[i+1 : i+1+j], s[i+j+2:], true
}

// staticExt 是属于页面而非页面本身的文件。
var staticExt = map[string]bool{
	".css": true, ".js": true, ".mjs": true, ".map": true, ".json": true, ".xml": true, ".txt": true,
	".png": true, ".jpg": true, ".jpeg": true, ".gif": true, ".webp": true, ".avif": true, ".svg": true, ".ico": true, ".bmp": true,
	".woff": true, ".woff2": true, ".ttf": true, ".otf": true, ".eot": true,
	".mp4": true, ".webm": true, ".mp3": true, ".ogg": true, ".wav": true,
	".pdf": true, ".zip": true, ".gz": true, ".rar": true, ".7z": true,
}

// IsPage 报告请求是否取回了一个供人浏览的页面：一次成功的 GET，且目标
// 不是图片、脚本、样式或下载文件。
func (r Request) IsPage() bool {
	if r.Method != "GET" || r.Status < 200 || r.Status >= 300 {
		return false
	}
	return !staticExt[strings.ToLower(path.Ext(r.Path))]
}

// bots 是值得命名的爬虫，按顺序与小写后的 user agent 匹配。
var bots = []struct{ match, name string }{
	{"googlebot", "Googlebot"}, {"google-inspectiontool", "Googlebot"}, {"adsbot-google", "Google Ads"},
	{"bingbot", "Bingbot"}, {"yandex", "YandexBot"}, {"baiduspider", "Baiduspider"}, {"duckduckbot", "DuckDuckBot"},
	{"applebot", "Applebot"}, {"petalbot", "PetalBot"}, {"seznambot", "SeznamBot"},
	{"ahrefsbot", "AhrefsBot"}, {"semrushbot", "SemrushBot"}, {"mj12bot", "MJ12bot"}, {"dotbot", "DotBot"}, {"dataforseobot", "DataForSeoBot"},
	{"bytespider", "Bytespider"}, {"gptbot", "GPTBot"}, {"chatgpt-user", "ChatGPT"}, {"oai-searchbot", "OpenAI"}, {"claudebot", "ClaudeBot"},
	{"claude-user", "Claude"}, {"perplexitybot", "PerplexityBot"}, {"ccbot", "CCBot"}, {"amazonbot", "Amazonbot"}, {"meta-externalagent", "Meta"},
	{"facebookexternalhit", "Facebook"}, {"twitterbot", "Twitterbot"}, {"linkedinbot", "LinkedInBot"}, {"slackbot", "Slackbot"},
	{"telegrambot", "TelegramBot"}, {"whatsapp", "WhatsApp"}, {"discordbot", "Discordbot"},
	{"uptimerobot", "UptimeRobot"}, {"pingdom", "Pingdom"}, {"statuscake", "StatusCake"}, {"betteruptime", "Better Stack"},
	{"wordpress", "WordPress"}, {"curl/", "curl"}, {"wget/", "Wget"}, {"python-requests", "python-requests"},
	{"python-urllib", "Python"}, {"aiohttp", "Python"}, {"go-http-client", "Go"}, {"okhttp", "OkHttp"}, {"java/", "Java"},
	{"apache-httpclient", "Java"}, {"libwww-perl", "Perl"}, {"guzzlehttp", "Guzzle"}, {"node-fetch", "Node.js"}, {"axios/", "Node.js"},
	{"scrapy", "Scrapy"}, {"headlesschrome", "Headless Chrome"}, {"phantomjs", "PhantomJS"}, {"lighthouse", "Lighthouse"},
	{"zgrab", "zgrab"}, {"masscan", "masscan"}, {"nmap", "Nmap"}, {"censys", "Censys"}, {"expanse", "Expanse"},
}

// botWords 在未匹配到名称时，把看似浏览器的 user agent 标记为自动程序
// （"Mozilla/5.0 (compatible; Foobot/1.0; +http://foo.example)"）。
var botWords = []string{"bot", "crawl", "spider", "slurp", "+http", "archiver", "preview"}

// Bot 对不认识名字的爬虫返回的名称。
const (
	NoAgent   = "-"          // 完全没有 user agent
	OtherTool = "other-tool" // 库或命令行工具
	OtherBot  = "other-bot"  // 自报身份的爬虫，但不在列表中
)

// Bot 返回请求背后的爬虫或工具名称；如果是浏览器则返回 ""。缺少
// user agent 视为爬虫。
func (r Request) Bot() string {
	a := strings.ToLower(r.Agent)
	if a == "" || a == "-" {
		return NoAgent
	}
	for _, b := range bots {
		if strings.Contains(a, b.match) {
			return b.name
		}
	}
	if !strings.HasPrefix(a, "mozilla/") && !strings.HasPrefix(a, "opera") {
		return OtherTool
	}
	for _, w := range botWords {
		if strings.Contains(a, w) {
			return OtherBot
		}
	}
	return ""
}

// ReferrerHost 返回访客的来源主机（去掉 "www."）；没有来源、或来源就是
// 站点自身（names 之一，或站点的子域）时返回 ""。
func (r Request) ReferrerHost(names []string) string {
	if r.Referrer == "" || r.Referrer == "-" {
		return ""
	}
	u, err := url.Parse(r.Referrer)
	if err != nil || u.Host == "" {
		return ""
	}
	host := strings.ToLower(u.Hostname())
	host = strings.TrimSuffix(host, ".")
	for _, n := range names {
		n = strings.TrimPrefix(strings.ToLower(n), "www.")
		if host == n || strings.HasSuffix(host, "."+n) {
			return ""
		}
	}
	host = strings.TrimPrefix(host, "www.")
	if len(host) > 120 {
		host = host[:120]
	}
	return host
}
