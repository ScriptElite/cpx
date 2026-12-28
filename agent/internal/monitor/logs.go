package monitor

import (
	"net/netip"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// 将地址标记为可疑的规则。Web 规则统计最近一分钟，邮件和 SSH 的登录
// 规则统计最近十分钟。
const (
	FloodPerMinute     = 300 // 单个地址发往单个站点的请求数
	LoginPerMinute     = 20  // 发往登录页的 POST 数
	ScanPerMinute      = 60  // "404 Not Found" 响应数
	AuthFailsPer10Min  = 10  // 邮件或 SSH 登录失败数
	webWindow          = time.Minute
	authWindow         = 10 * time.Minute
	suspectMemory      = 10 * time.Minute
	topIPs             = 5
	maxTrackedAuthIPs  = 5000
	maxTrackedMessages = 20000
)

// loginPaths 是机器人会尝试猜测密码的登录页。
var loginPaths = map[string]bool{
	"/wp-login.php": true, "/xmlrpc.php": true, "/login": true, "/admin/login": true,
	"/user/login": true, "/administrator/index.php": true, "/admin": true,
}

// LoginPath 判断 path 是否为机器人会尝试猜测密码的登录页。
func LoginPath(path string) bool { return loginPaths[strings.ToLower(path)] }

// access 是一条解析后的 Nginx 访问日志行（"combined" 格式）。
type access struct {
	IP     string
	Method string
	Path   string
	Status int
	Bytes  uint64 // 发送的响应正文大小
}

func parseAccess(line string) (access, bool) {
	ip, rest, ok := strings.Cut(line, " ")
	if !ok {
		return access{}, false
	}
	q1 := strings.IndexByte(rest, '"')
	if q1 < 0 {
		return access{}, false
	}
	q2 := strings.IndexByte(rest[q1+1:], '"')
	if q2 < 0 {
		return access{}, false
	}
	req := strings.Fields(rest[q1+1 : q1+1+q2])
	after := strings.Fields(rest[q1+q2+2:])
	if len(after) == 0 {
		return access{}, false
	}
	status, err := strconv.Atoi(after[0])
	if err != nil {
		return access{}, false
	}
	a := access{IP: ip, Status: status}
	if len(after) > 1 {
		a.Bytes, _ = strconv.ParseUint(after[1], 10, 64)
	}
	if len(req) >= 2 {
		a.Method = req[0]
		a.Path, _, _ = strings.Cut(req[1], "?")
	}
	return a, true
}

// ipCount 是某个地址在一次采样中对某个站点所做的操作统计。
type ipCount struct {
	Requests  int
	Logins    int
	NotFound  int
	LoginPath string
}

// webTick 是某个站点在一次采样中的流量。
type webTick struct {
	at       time.Time
	requests int
	bytes    uint64
	err4     int
	err5     int
	ips      map[string]*ipCount
}

func newWebTick(at time.Time, lines []string) webTick {
	t := webTick{at: at, ips: map[string]*ipCount{}}
	for _, line := range lines {
		a, ok := parseAccess(line)
		if !ok {
			continue
		}
		t.requests++
		t.bytes += a.Bytes
		switch {
		case a.Status >= 500:
			t.err5++
		case a.Status >= 400:
			t.err4++
		}
		c := t.ips[a.IP]
		if c == nil {
			c = &ipCount{}
			t.ips[a.IP] = c
		}
		c.Requests++
		if a.Status == 404 {
			c.NotFound++
		}
		if a.Method == "POST" && loginPaths[strings.ToLower(a.Path)] {
			c.Logins++
			c.LoginPath = a.Path
		}
	}
	return t
}

// Suspect 是最近违反某条规则的地址。
type Suspect struct {
	IP string `json:"ip"`
	// Target 是被攻击的站点；当攻击针对整台服务器（邮件和 SSH 登录）时
	// 为空。
	Target string `json:"target"`
	// Kind 为 flood、login、scan、mail 或 ssh。
	Kind string `json:"kind"`
	// Detail 是登录页或邮件服务。
	Detail string `json:"detail"`
	// Count 是规则窗口内当前统计到的请求数或登录失败数
	// （Web 规则按每分钟，登录按每十分钟）。
	Count int       `json:"count"`
	Peak  int       `json:"peak"`
	Since time.Time `json:"since"`
	Last  time.Time `json:"last"`
}

type suspectKey struct{ ip, target, kind string }

// detector 保存各条规则所查看的时间窗口。
type detector struct {
	web      map[string][]webTick // 按站点分组，最新的在最后
	auth     map[authKey][]authEvent
	suspects map[suspectKey]*Suspect
}

type authKey struct{ ip, kind string }

type authEvent struct {
	at     time.Time
	n      int
	detail string
}

func newDetector() *detector {
	return &detector{web: map[string][]webTick{}, auth: map[authKey][]authEvent{}, suspects: map[suspectKey]*Suspect{}}
}

// addWeb 记录一次站点流量采样并应用 Web 规则。
func (d *detector) addWeb(site string, t webTick) {
	ticks := append(d.web[site], t)
	for len(ticks) > 0 && t.at.Sub(ticks[0].at) >= webWindow {
		ticks = ticks[1:]
	}
	d.web[site] = ticks

	totals := d.ipTotals(site)
	for ip, c := range totals {
		if skipIP(ip) {
			continue
		}
		d.check(ip, site, "flood", "", c.Requests, FloodPerMinute, t.at)
		d.check(ip, site, "login", c.LoginPath, c.Logins, LoginPerMinute, t.at)
		d.check(ip, site, "scan", "", c.NotFound, ScanPerMinute, t.at)
	}
	// 已经安静下来的可疑地址显示其当前计数。
	for k, s := range d.suspects {
		if k.target != site || s.Kind == "mail" || s.Kind == "ssh" {
			continue
		}
		c := totals[k.ip]
		if c == nil {
			s.Count = 0
			continue
		}
		switch s.Kind {
		case "flood":
			s.Count = c.Requests
		case "login":
			s.Count = c.Logins
		case "scan":
			s.Count = c.NotFound
		}
	}
}

func (d *detector) ipTotals(site string) map[string]*ipCount {
	totals := map[string]*ipCount{}
	for _, t := range d.web[site] {
		for ip, c := range t.ips {
			s := totals[ip]
			if s == nil {
				s = &ipCount{}
				totals[ip] = s
			}
			s.Requests += c.Requests
			s.Logins += c.Logins
			s.NotFound += c.NotFound
			if c.LoginPath != "" {
				s.LoginPath = c.LoginPath
			}
		}
	}
	return totals
}

// IPCount 是一个地址及其最近一分钟内发送的请求数。
type IPCount struct {
	IP       string `json:"ip"`
	Requests int    `json:"requests"`
}

// top 返回最近一分钟内向站点发送请求最多的地址。
func (d *detector) top(site string) []IPCount {
	totals := d.ipTotals(site)
	list := make([]IPCount, 0, len(totals))
	for ip, c := range totals {
		list = append(list, IPCount{IP: ip, Requests: c.Requests})
	}
	sort.Slice(list, func(i, j int) bool {
		if list[i].Requests != list[j].Requests {
			return list[i].Requests > list[j].Requests
		}
		return list[i].IP < list[j].IP
	})
	if len(list) > topIPs {
		list = list[:topIPs]
	}
	return list
}

func (d *detector) check(ip, target, kind, detail string, count, limit int, at time.Time) {
	if count < limit {
		return
	}
	k := suspectKey{ip, target, kind}
	s := d.suspects[k]
	if s == nil {
		s = &Suspect{IP: ip, Target: target, Kind: kind, Since: at}
		d.suspects[k] = s
	}
	s.Count, s.Last = count, at
	if count > s.Peak {
		s.Peak = count
	}
	if detail != "" {
		s.Detail = detail
	}
}

var (
	saslFailRe    = regexp.MustCompile(`postfix/[a-z/]*smtpd\[\d+\]: warning: [^\[\s]*\[([0-9A-Fa-f:.]+)\]: SASL \S+ authentication failed`)
	dovecotFailRe = regexp.MustCompile(`dovecot: (imap|pop3|submission|managesieve)-login: .*auth failed(?:, (\d+) attempts)?.*\brip=([0-9A-Fa-f:.]+)`)
	sshFailRe     = regexp.MustCompile(`sshd\[\d+\]: (?:Failed \S+ for (?:invalid user )?\S*|Invalid user \S*) from ([0-9A-Fa-f:.]+) port`)
	pickupRe      = regexp.MustCompile(`postfix/pickup\[\d+\]: ([0-9A-Za-z]+): uid=(\d+) from=`)
	qmgrFromRe    = regexp.MustCompile(`postfix/qmgr\[\d+\]: ([0-9A-Za-z]+): from=<[^@>]*@([^>]+)>, size=\d+, nrcpt=(\d+)`)
)

// addAuthLines 对新出现的 mail.log 和 auth.log 行应用登录规则。
func (d *detector) addAuthLines(mail, auth []string, at time.Time) {
	add := func(ip, kind, detail string, n int) {
		if _, err := netip.ParseAddr(ip); err != nil || skipIP(ip) {
			return
		}
		k := authKey{ip, kind}
		if _, ok := d.auth[k]; !ok && len(d.auth) >= maxTrackedAuthIPs {
			return
		}
		d.auth[k] = append(d.auth[k], authEvent{at: at, n: n, detail: detail})
	}
	for _, line := range mail {
		if m := saslFailRe.FindStringSubmatch(line); m != nil {
			add(m[1], "mail", "smtp", 1)
		} else if m := dovecotFailRe.FindStringSubmatch(line); m != nil {
			n, _ := strconv.Atoi(m[2])
			add(m[3], "mail", m[1], max(n, 1))
		}
	}
	for _, line := range auth {
		if m := sshFailRe.FindStringSubmatch(line); m != nil {
			add(m[1], "ssh", "ssh", 1)
		}
	}
	for k, events := range d.auth {
		for len(events) > 0 && at.Sub(events[0].at) >= authWindow {
			events = events[1:]
		}
		if len(events) == 0 {
			delete(d.auth, k)
			if s := d.suspects[suspectKey{k.ip, "", k.kind}]; s != nil {
				s.Count = 0
			}
			continue
		}
		d.auth[k] = events
		n := 0
		for _, e := range events {
			n += e.n
		}
		if s := d.suspects[suspectKey{k.ip, "", k.kind}]; s != nil {
			s.Count = n
		}
		d.check(k.ip, "", k.kind, events[len(events)-1].detail, n, AuthFailsPer10Min, at)
	}
}

// expire 忘掉已安静一段时间的可疑地址，以及已不存在站点的流量窗口。
func (d *detector) expire(at time.Time, sites map[string]bool) {
	for k, s := range d.suspects {
		if at.Sub(s.Last) >= suspectMemory || (k.target != "" && !sites[k.target]) {
			delete(d.suspects, k)
		}
	}
	for s := range d.web {
		if !sites[s] {
			delete(d.web, s)
		}
	}
}

func (d *detector) list() []Suspect {
	out := make([]Suspect, 0, len(d.suspects))
	for _, s := range d.suspects {
		out = append(out, *s)
	}
	sort.Slice(out, func(i, j int) bool {
		if out[i].Count != out[j].Count {
			return out[i].Count > out[j].Count
		}
		return out[i].IP < out[j].IP
	})
	return out
}

// skipIP 让服务器自身与自己的通信不参与规则。
func skipIP(ip string) bool {
	a, err := netip.ParseAddr(ip)
	return err != nil || a.IsLoopback() || a.IsUnspecified()
}

// mailCounter 统计每个发件人发送的邮件数：PHP 的 mail() 按账户统计
// （即 Postfix 的 pickup 所记录的 uid），其他邮件按发件人域统计。
// 每封邮件只计一次，无论 Postfix 重试多少次。
type mailCounter struct {
	seen  map[string]time.Time
	byUID map[int]int
	byDom map[string]int
}

func newMailCounter() *mailCounter {
	return &mailCounter{seen: map[string]time.Time{}}
}

func (c *mailCounter) add(lines []string, at time.Time) {
	c.byUID, c.byDom = map[int]int{}, map[string]int{}
	for _, line := range lines {
		if m := pickupRe.FindStringSubmatch(line); m != nil {
			if _, dup := c.seen[m[1]]; dup {
				continue
			}
			c.seen[m[1]] = at
			uid, _ := strconv.Atoi(m[2])
			c.byUID[uid]++
		} else if m := qmgrFromRe.FindStringSubmatch(line); m != nil {
			if _, dup := c.seen[m[1]]; dup {
				continue
			}
			c.seen[m[1]] = at
			c.byDom[strings.ToLower(m[2])]++
		}
	}
	for id, t := range c.seen {
		if at.Sub(t) > 6*time.Hour || len(c.seen) > maxTrackedMessages {
			delete(c.seen, id)
		}
	}
}
