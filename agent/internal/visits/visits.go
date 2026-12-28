// Package visits 根据站点的 Nginx 访问日志回答 "这个地址在这里做过
// 什么？"。
//
//	/var/log/cpx/sites/<domain>/access.log        今天
//	/var/log/cpx/sites/<domain>/access.log.1      昨天（delaycompress）
//	/var/log/cpx/sites/<domain>/access.log.N.gz   更早，取决于日志保留时长
//
// 这里不做任何索引：一次查询按从新到旧的顺序读取日志，直到完成或用完
// 时间预算。因超时未完成的报告会明确标示，并覆盖每个站点最新的日志。
package visits

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"io"
	"net"
	"net/netip"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/firewall"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/monitor"
	"github.com/ScriptElite/cpx/agent/internal/stats"
)

const (
	sitesLogs = "/var/log/cpx/sites"

	// DefaultLimit 和 MaxLimit 限制报告中的最近请求数量。
	DefaultLimit = 200
	MaxLimit     = 500

	// DefaultBudget 是一次查询可读取日志的时长。
	DefaultBudget = 20 * time.Second

	// maxLine 是可读取的最长日志行；更长的会被跳过。
	maxLine = 64 << 10
	// maxPaths 是每个站点统计的不同路径数量上限；扫描随机路径的地址
	// 不能把内存占满。
	maxPaths = 2000
	maxText  = 200

	timeLayout = "02/Jan/2006:15:04:05 -0700"
)

// ValidationError 表示一个按原样永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

// Spec 询问某个地址做过什么。
type Spec struct {
	// Address 是 IPv4 或 IPv6 地址，或一个前缀（IPv4 至少 /16，
	// IPv6 至少 /48）。
	Address string `json:"address"`
	// Limit 是返回的最近请求数：0 时为 200，最多 500。
	Limit int `json:"limit"`
}

// Report 是某个地址在本服务器各站点上的活动。
type Report struct {
	Address string `json:"address"`
	// Hostname 是该地址的反向 DNS 名称；没有反向记录或 Address 是前缀
	// 时为 ""。
	Hostname string `json:"hostname"`
	Requests int    `json:"requests"`
	// Denied 统计以 403 应答的请求数。
	Denied int `json:"denied"`
	// Logins 统计发往登录页的 POST 数。
	Logins int          `json:"logins"`
	First  *time.Time   `json:"first"`
	Last   *time.Time   `json:"last"`
	Sites  []SiteVisits `json:"sites"`
	// Recent 是最新的请求，最新的在前。
	Recent []Visit `json:"recent"`
	// Since 是读取到的最旧日志行：报告覆盖从那时起的时间范围。没有日志
	// 时为 nil。
	Since *time.Time `json:"since"`
	// Truncated 表示在所有日志读完之前时间预算就已用完。
	Truncated bool `json:"truncated"`
}

// SiteVisits 是该地址在一个站点上的活动。
type SiteVisits struct {
	Domain   string `json:"domain"`
	Requests int    `json:"requests"`
	Denied   int    `json:"denied"`
	// TopPath 是被请求最多的路径，TopCount 是其次数。
	TopPath  string `json:"top_path"`
	TopCount int    `json:"top_count"`
	// Statuses 按状态码统计应答数（"200"、"403"）。
	Statuses map[string]int `json:"statuses"`
	Last     time.Time      `json:"last"`
}

// Visit 是一次请求。
type Visit struct {
	At     time.Time `json:"at"`
	Domain string    `json:"domain"`
	Method string    `json:"method"`
	Path   string    `json:"path"`
	Status int       `json:"status"`
	Agent  string    `json:"agent"`

	file, line int // 读取位置，用于排列同一秒内的请求
}

// Manager 负责读取日志。
type Manager struct {
	h host.Host
	// Now 是用于衡量预算的时钟；测试中会替换。
	Now func() time.Time
	// Budget 是一次查询可读取日志的时长。
	Budget time.Duration
	// Resolve 返回地址的反向 DNS 名称，没有则为 ""。
	Resolve func(ctx context.Context, address string) string
}

// NewManager 返回一个读取 h 的日志的 Manager。
func NewManager(h host.Host) *Manager {
	return &Manager{h: h, Now: time.Now, Budget: DefaultBudget, Resolve: lookup}
}

var hostnameRe = regexp.MustCompile(`^[A-Za-z0-9._-]{1,253}$`)

// lookup 询问系统的解析器，最多两秒。名称来自运行该地址反向区域的人，
// 因此任何不像主机名的内容都会被丢弃。
func lookup(ctx context.Context, address string) string {
	ctx, cancel := context.WithTimeout(ctx, 2*time.Second)
	defer cancel()
	names, err := net.DefaultResolver.LookupAddr(ctx, address)
	if err != nil || len(names) == 0 {
		return ""
	}
	name := strings.TrimSuffix(names[0], ".")
	if !hostnameRe.MatchString(name) {
		return ""
	}
	return name
}

// logFile 是一个访问日志，当前的或轮转过的。
type logFile struct {
	domain, path string
	// age 对 access.log 为 0，对 access.log.N[.gz] 为 N。
	age int
	gz  bool
}

// Address 根据每个站点的访问日志，报告某个地址或前缀的活动。
func (m *Manager) Address(ctx context.Context, spec Spec) (Report, error) {
	p, err := firewall.Normalize(spec.Address)
	if err != nil {
		return Report{}, &ValidationError{err.Error()}
	}
	if p.Addr().Is4() && p.Bits() < 16 || p.Addr().Is6() && p.Bits() < 48 {
		return Report{}, &ValidationError{p.String() + " is too wide; look up at most a /16 (IPv4) or /48 (IPv6)"}
	}
	limit := spec.Limit
	if limit <= 0 {
		limit = DefaultLimit
	}
	limit = min(limit, MaxLimit)

	rep := Report{Address: p.String(), Sites: []SiteVisits{}, Recent: []Visit{}}
	var needle []byte
	hostname := make(chan string, 1)
	if p.IsSingleIP() {
		rep.Address = p.Addr().String()
		needle = []byte(rep.Address + " ")
		go func() { hostname <- m.Resolve(ctx, rep.Address) }()
	} else {
		hostname <- ""
	}

	sc := scan{prefix: p, needle: needle, limit: limit, sites: map[string]*siteAcc{}}
	start := m.Now()
	spent := func() bool { return m.Now().Sub(start) > m.Budget }
	for i, f := range m.files() {
		if err := ctx.Err(); err != nil {
			return Report{}, err
		}
		if spent() {
			rep.Truncated = true
			break
		}
		if !sc.read(ctx, m.h.Path(f.path), f, i, spent) {
			if err := ctx.Err(); err != nil {
				return Report{}, err
			}
			rep.Truncated = true
			break
		}
	}

	sc.trim()
	rep.Recent = append(rep.Recent, sc.recent...)
	for domain, a := range sc.sites {
		s := SiteVisits{Domain: domain, Requests: a.requests, Denied: a.denied, Statuses: a.statuses, Last: a.last}
		for path, n := range a.paths {
			if n > s.TopCount || n == s.TopCount && path < s.TopPath {
				s.TopPath, s.TopCount = path, n
			}
		}
		rep.Sites = append(rep.Sites, s)
		rep.Requests += a.requests
		rep.Denied += a.denied
		rep.Logins += a.logins
	}
	sort.Slice(rep.Sites, func(i, j int) bool {
		if rep.Sites[i].Requests != rep.Sites[j].Requests {
			return rep.Sites[i].Requests > rep.Sites[j].Requests
		}
		return rep.Sites[i].Domain < rep.Sites[j].Domain
	})
	rep.First, rep.Last, rep.Since = sc.first, sc.last, sc.since
	rep.Hostname = <-hostname
	return rep, nil
}

// files 按从新到旧列出每个站点的访问日志：先各站点今天的日志，再是
// 昨天的，依此类推，因此超出时间的查询也读到了每个站点相同的天数。
func (m *Manager) files() []logFile {
	var out []logFile
	sites, _ := os.ReadDir(m.h.Path(sitesLogs))
	for _, s := range sites {
		// 只认真正的目录：绝不是指向别处的链接。
		if !s.Type().IsDir() || strings.HasPrefix(s.Name(), ".") {
			continue
		}
		dir := sitesLogs + "/" + s.Name()
		entries, _ := os.ReadDir(m.h.Path(dir))
		for _, e := range entries {
			rest, ok := strings.CutPrefix(e.Name(), "access.log")
			if !ok || !e.Type().IsRegular() {
				continue
			}
			f := logFile{domain: s.Name(), path: dir + "/" + e.Name()}
			if rest != "" {
				rest, f.gz = strings.CutSuffix(rest, ".gz")
				n, err := strconv.Atoi(strings.TrimPrefix(rest, "."))
				if err != nil || n < 1 || !strings.HasPrefix(rest, ".") {
					continue
				}
				f.age = n
			}
			out = append(out, f)
		}
	}
	sort.Slice(out, func(i, j int) bool {
		if out[i].age != out[j].age {
			return out[i].age < out[j].age
		}
		return out[i].domain < out[j].domain
	})
	return out
}

type siteAcc struct {
	requests, denied, logins int
	paths                    map[string]int
	statuses                 map[string]int
	last                     time.Time
}

// scan 收集匹配的日志行。
type scan struct {
	prefix netip.Prefix
	// needle 对单个地址是 "address "：该地址的日志行以它开头，
	// 因此其他行无需解析就会被跳过。
	needle []byte
	limit  int

	sites              map[string]*siteAcc
	recent             []Visit
	first, last, since *time.Time
}

// read 加入一个日志文件。提前停止时返回 false：时间预算用完或调用被
// 取消。
func (s *scan) read(ctx context.Context, path string, f logFile, index int, spent func() bool) bool {
	fh, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return true
	}
	defer fh.Close()
	if fi, err := fh.Stat(); err != nil || !fi.Mode().IsRegular() {
		return true
	}
	var in io.Reader = fh
	if f.gz {
		zr, err := gzip.NewReader(fh)
		if err != nil {
			return true // 不是 gzip 文件：无需读取
		}
		defer zr.Close()
		in = zr
	}
	r := bufio.NewReaderSize(in, maxLine)
	dated := false
	for n := 0; ; n++ {
		if n%4096 == 4095 && (spent() || ctx.Err() != nil) {
			return false
		}
		line, long, err := r.ReadLine()
		if err != nil {
			// 读到末尾，或归档损坏：已读取的内容仍然有效。
			return true
		}
		if long {
			for long && err == nil {
				_, long, err = r.ReadLine()
			}
			continue
		}
		if !dated {
			// 各行按时间排序，因此第一条带时间的行就是该文件中最旧的。
			if at, ok := lineTime(line); ok {
				dated = true
				if s.since == nil || at.Before(*s.since) {
					s.since = &at
				}
			}
		}
		if !s.matches(line) {
			continue
		}
		at, ok := lineTime(line)
		if !ok {
			continue
		}
		req, ok := stats.ParseRequest(string(line))
		if !ok {
			continue
		}
		s.add(Visit{
			At: at, Domain: f.domain, Method: clip(req.Method, 16), Path: clip(req.Path, maxText),
			Status: req.Status, Agent: clip(req.Agent, maxText), file: index, line: n,
		})
	}
}

func (s *scan) matches(line []byte) bool {
	if s.needle != nil {
		return bytes.HasPrefix(line, s.needle)
	}
	ip, _, ok := bytes.Cut(line, []byte{' '})
	if !ok {
		return false
	}
	a, err := netip.ParseAddr(string(ip))
	return err == nil && s.prefix.Contains(a.Unmap())
}

func (s *scan) add(v Visit) {
	a := s.sites[v.Domain]
	if a == nil {
		a = &siteAcc{paths: map[string]int{}, statuses: map[string]int{}}
		s.sites[v.Domain] = a
	}
	a.requests++
	a.statuses[strconv.Itoa(v.Status)]++
	if v.Status == 403 {
		a.denied++
	}
	if v.Method == "POST" && monitor.LoginPath(v.Path) {
		a.logins++
	}
	if v.Path != "" {
		if _, known := a.paths[v.Path]; known || len(a.paths) < maxPaths {
			a.paths[v.Path]++
		}
	}
	if v.At.After(a.last) {
		a.last = v.At
	}
	if s.first == nil || v.At.Before(*s.first) {
		at := v.At
		s.first = &at
	}
	if s.last == nil || v.At.After(*s.last) {
		at := v.At
		s.last = &at
	}
	s.recent = append(s.recent, v)
	if len(s.recent) >= 4*s.limit {
		s.trim()
	}
}

// trim 保留最新的请求，最新的在前。同一秒内的请求保持记录顺序，最后
// 记录的排在最前。
func (s *scan) trim() {
	sort.Slice(s.recent, func(i, j int) bool {
		a, b := s.recent[i], s.recent[j]
		if !a.At.Equal(b.At) {
			return a.At.After(b.At)
		}
		if a.file != b.file {
			return a.file < b.file
		}
		return a.line > b.line
	})
	if len(s.recent) > s.limit {
		s.recent = s.recent[:s.limit]
	}
}

// lineTime 读取日志行中的 "[18/Nov/2026:10:00:00 +0000]"：请求之前的
// 最后一个方括号。HTTP Basic 认证的用户名位于它之前，可能是访客发送的
// 任意内容，包括方括号；Nginx 会将其中的双引号写成 \x22，因此行中
// 第一个引号标记请求的开始。
func lineTime(line []byte) (time.Time, bool) {
	head := line
	if q := bytes.IndexByte(line, '"'); q >= 0 {
		head = line[:q]
	}
	i := bytes.LastIndexByte(head, '[')
	if i < 0 {
		return time.Time{}, false
	}
	j := bytes.IndexByte(line[i:], ']')
	if j < 0 {
		return time.Time{}, false
	}
	at, err := time.Parse(timeLayout, string(line[i+1:i+j]))
	if err != nil {
		return time.Time{}, false
	}
	return at.UTC(), true
}

// clip 把 s 截短到 n 个字节，并去掉不可打印的字符：路径和 user agent
// 都是访客发送的任意内容。
func clip(s string, n int) string {
	if len(s) > n {
		s = s[:n]
	}
	return strings.Map(func(r rune) rune {
		if r < 0x20 || r == 0x7f || r == '�' {
			return -1
		}
		return r
	}, s)
}
