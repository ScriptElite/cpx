// Package monitor 监视每个站点的资源使用情况以及谁在攻击它。
//
// agent 每两秒采样一次机器：从 /proc 读取每个进程的 CPU 时间、内存和
// 磁盘 I/O，通过状态 socket 读取每个站点的 PHP-FPM 进程池，读取每个站点
// Nginx 访问日志的新增行、邮件和 SSH 日志，以及客户数据库服务器的进程
// 列表。进程按其 PHP-FPM 进程池、systemd unit（Laravel worker 和进程）
// 或账户归因到站点；其余的属于系统服务，Cpx 自身的服务与共享服务分开
// 统计。
//
// 最近十分钟的数据保留在内存中；面板读取它所选窗口内的平均值
// （monitor.live），并自行保存每分钟的历史记录。违反规则的地址
// （请求洪水、登录页密码猜测、邮件或 SSH、404 扫描）会被列为可疑地址；
// 是否封禁由面板决定（firewall 包）。
//
// 临时资源限制（limits.go）也在这里执行，因为把站点的 PHP-FPM worker
// 保持在限制之内需要同样的进程扫描。
package monitor

import (
	"context"
	"log/slog"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/stats"
)

const (
	// DefaultInterval 是机器的采样间隔。
	DefaultInterval = 2 * time.Second
	// Retention 是保留在内存中的历史时长。
	Retention = 10 * time.Minute
)

// poolLimiter 修改站点的 PHP-FPM worker 限制（site.Manager）。
type poolLimiter interface {
	SetMaxChildren(ctx context.Context, domain string, n int) error
}

// Monitor 在后台采样机器，并回答有关采样数据的问题。
type Monitor struct {
	h        host.Host
	sampler  sampler
	pools    poolLimiter
	log      *slog.Logger
	interval time.Duration
	now      func() time.Time

	// restartWait 是 RestartPool 允许 worker 优雅停止的时间。
	restartWait time.Duration

	mu         sync.Mutex
	sites      []siteInfo
	sitesAt    time.Time
	last       time.Time
	prev       map[int]mark
	prevUptime float64
	prevBusy   uint64
	prevTotal  uint64
	prevRx     uint64
	prevTx     uint64
	server     serverInfo
	series     map[string][]point // "site:<domain>"、"account:<user>"、"unit:<name>"、"server"
	units      map[string]int     // 每个 unit 的进程数，最近一次采样
	dbServers  []string
	detect     *detector
	mail       *mailCounter
	limits     map[string]*Limit
	limitUnits map[string]map[string]bool // 已施加限制的 unit，按站点
	// traffic 统计每个站点自启动以来发送的字节数，用于面板的月度流量。
	traffic map[string]uint64
	started time.Time

	// DatabaseSites 设置后，把数据库名映射到使用它的站点；连接其他
	// 数据库时会按名称归因。
	DatabaseSites func() map[string]string

	// Stats 设置后，会接收新增的访问和邮件日志行，供面板做统计。
	Stats *stats.Aggregator
}

type mark struct {
	start, cpu, io uint64
}

type serverInfo struct {
	CPUs        int        `json:"cpus"`
	MemoryTotal uint64     `json:"memory_total"`
	Load        [3]float64 `json:"load"`
	Uptime      int64      `json:"uptime"`
}

// point 是某个站点、账户、unit 或整台服务器的一次采样。
type point struct {
	At       time.Time
	Dt       float64 // 与上一次采样相隔的秒数
	CPU      float64 // 单核的百分比（整台服务器则为所有核的百分比）
	Mem      uint64
	IO       float64 // 字节/秒
	Procs    int
	PHP      *poolStatus
	PHPMax   int
	Requests int
	Err4     int
	Err5     int
	DBConns  int
	DBActive int
	DBLong   int
	Mail     int
	NetRx    float64 // 整台服务器：每秒接收的字节数
	NetTx    float64 // 每秒发送的字节数
}

// New 返回真实机器的监视器。pools 负责施加 PHP worker 限制；log 可以为
// nil。
func New(h host.Host, pools poolLimiter, log *slog.Logger) *Monitor {
	return newMonitor(h, newSystemSampler(h), pools, log)
}

// NewDemo 返回用于试运行的监视器：站点是模拟器根目录下的真实进程池，
// 其负载是虚构的。
func NewDemo(h host.Host, pools poolLimiter, log *slog.Logger) *Monitor {
	m := newMonitor(h, nil, pools, log)
	d := newDemoSampler(m.now)
	d.h = h
	m.sampler = d
	return m
}

func newMonitor(h host.Host, s sampler, pools poolLimiter, log *slog.Logger) *Monitor {
	if log == nil {
		log = slog.New(slog.DiscardHandler)
	}
	return &Monitor{
		h: h, sampler: s, pools: pools, log: log,
		interval: DefaultInterval, now: time.Now, restartWait: 3 * time.Second,
		prev: map[int]mark{}, series: map[string][]point{}, units: map[string]int{},
		detect: newDetector(), mail: newMailCounter(),
		limits: map[string]*Limit{}, limitUnits: map[string]map[string]bool{},
		traffic: map[string]uint64{}, started: time.Now().UTC(),
	}
}

// Run 持续采样直到 ctx 结束。agent 停止时仍生效的限制会先被重新加载。
func (m *Monitor) Run(ctx context.Context) {
	if err := m.loadLimits(ctx); err != nil {
		m.log.Error("loading resource limits", "err", err)
	}
	t := time.NewTicker(m.interval)
	defer t.Stop()
	for {
		m.Sample(ctx)
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		}
	}
}

// Sample 立即进行一次采样。
func (m *Monitor) Sample(ctx context.Context) {
	now := m.now()
	m.mu.Lock()
	if m.sites == nil || now.Sub(m.sitesAt) >= 10*time.Second {
		m.sites, m.sitesAt = discoverSites(m.h), now
	}
	sites := append([]siteInfo(nil), m.sites...)
	m.mu.Unlock()

	r := m.sampler.sample(ctx, sites)

	m.mu.Lock()
	m.process(now, sites, r)
	procs := r.procs
	m.mu.Unlock()

	m.enforceLimits(ctx, now, procs)
}

// owner 表示进程为谁工作。
type owner struct {
	site    string
	account string
	unit    string
}

func attribute(p proc, byDomain map[string]*siteInfo, byUID map[int]string) owner {
	if name, ok := strings.CutPrefix(p.Cmd, "php-fpm: pool "); ok {
		if _, ok := byDomain[strings.TrimSpace(name)]; ok {
			return owner{site: strings.TrimSpace(name)}
		}
	}
	if d := unitSite(p.Unit); d != "" {
		if _, ok := byDomain[d]; ok {
			return owner{site: d}
		}
	}
	if acc, ok := byUID[p.UID]; ok {
		return owner{account: acc}
	}
	unit := p.Unit
	if unit == "" {
		unit = "other"
	}
	return owner{unit: unit}
}

// unitSite 返回 Laravel worker、调度器或进程 unit 所属的站点，或某个
// 限制 scope 所属的站点。
func unitSite(unit string) string {
	for _, prefix := range []string{"cpx-queue-", "cpx-proc-"} {
		if rest, ok := strings.CutPrefix(unit, prefix); ok {
			d, _, _ := strings.Cut(rest, "_")
			return d
		}
	}
	for _, prefix := range []string{"cpx-schedule-", "cpx-redis-"} {
		if rest, ok := strings.CutPrefix(unit, prefix); ok {
			return strings.TrimSuffix(rest, ".service")
		}
	}
	if rest, ok := strings.CutPrefix(unit, "cpx-limit-"); ok {
		return unescape(strings.TrimSuffix(rest, ".scope"))
	}
	return ""
}

func (m *Monitor) process(now time.Time, sites []siteInfo, r raw) {
	dt := r.uptime - m.prevUptime
	first := m.prevUptime == 0 || dt <= 0
	if first {
		dt = m.interval.Seconds()
	}

	m.server = serverInfo{CPUs: r.cpus, MemoryTotal: r.memTotal, Load: r.load, Uptime: int64(r.uptime)}

	byDomain := map[string]*siteInfo{}
	byUID := map[int]string{}
	names := map[string]string{} // 主机名 -> 站点
	sitesSet := map[string]bool{}
	accounts := map[string][]string{}
	for i := range sites {
		si := &sites[i]
		byDomain[si.Domain] = si
		sitesSet[si.Domain] = true
		for _, n := range si.Names {
			names[n] = si.Domain
		}
		accounts[si.User] = append(accounts[si.User], si.Domain)
	}
	for acc := range accounts {
		if u, err := m.h.LookupUser(acc); err == nil {
			byUID[u.UID] = acc
		}
	}

	pts := map[string]*point{}
	get := func(key string) *point {
		p := pts[key]
		if p == nil {
			p = &point{At: now, Dt: dt}
			pts[key] = p
		}
		return p
	}
	for _, si := range sites {
		get("site:" + si.Domain).PHPMax = si.MaxChildren
	}

	next := make(map[int]mark, len(r.procs))
	units := map[string]int{}
	for _, p := range r.procs {
		next[p.PID] = mark{start: p.Start, cpu: p.CPU, io: p.IO}
		var dCPU, dIO uint64
		if old, ok := m.prev[p.PID]; ok && old.start == p.Start {
			if p.CPU >= old.cpu {
				dCPU = p.CPU - old.cpu
			}
			if p.IO >= old.io {
				dIO = p.IO - old.io
			}
		} else if !first && float64(p.Start)/clockTicks >= m.prevUptime {
			// 自上次采样以来启动：它完成的所有工作都算新增。
			dCPU, dIO = p.CPU, p.IO
		}
		o := attribute(p, byDomain, byUID)
		var key string
		switch {
		case o.site != "":
			key = "site:" + o.site
		case o.account != "":
			// 只属于一个站点的账户：它的其他进程（cron、SSH、Tinker）
			// 也计入该站点。
			if s := accounts[o.account]; len(s) == 1 {
				key = "site:" + s[0]
			} else {
				key = "account:" + o.account
			}
		default:
			key = "unit:" + o.unit
			units[o.unit]++
		}
		pt := get(key)
		pt.CPU += float64(dCPU) / clockTicks / dt * 100
		pt.IO += float64(dIO) / dt
		pt.Mem += p.Mem
		pt.Procs++
	}
	m.prev = next
	m.prevUptime = r.uptime
	m.units = units

	for d, st := range r.pools {
		st := st
		get("site:" + d).PHP = &st
	}

	for d, lines := range r.access {
		if !sitesSet[d] {
			continue
		}
		t := newWebTick(now, lines)
		pt := get("site:" + d)
		pt.Requests, pt.Err4, pt.Err5 = t.requests, t.err4, t.err5
		m.traffic[d] += t.bytes
		m.detect.addWeb(d, t)
		if m.Stats != nil {
			m.Stats.AddAccess(d, byDomain[d].Names, lines, now)
		}
	}
	m.detect.addAuthLines(r.mailLog, r.authLog, now)
	m.detect.expire(now, sitesSet)
	if m.Stats != nil {
		m.Stats.AddMail(r.mailLog, now)
		m.Stats.Forget(sitesSet)
	}

	m.mail.add(r.mailLog, now)
	for uid, n := range m.mail.byUID {
		if acc, ok := byUID[uid]; ok {
			if s := accounts[acc]; len(s) == 1 {
				get("site:" + s[0]).Mail += n
			} else {
				get("account:" + acc).Mail += n
			}
		}
	}
	for dom, n := range m.mail.byDom {
		if d, ok := names[dom]; ok {
			get("site:" + d).Mail += n
		}
	}

	m.dbServers = r.dbServers
	var dbSites map[string]string
	if m.DatabaseSites != nil && len(r.db) > 0 {
		dbSites = m.DatabaseSites()
	}
	for _, c := range r.db {
		if d, ok := dbSites[c.DB]; ok && sitesSet[d] {
			pt := get("site:" + d)
			pt.DBConns++
			if c.Active {
				pt.DBActive++
				pt.DBLong = max(pt.DBLong, c.Seconds)
			}
			continue
		}
		for acc, ds := range accounts {
			if !ownsDatabase(acc, c.User) && !ownsDatabase(acc, c.DB) {
				continue
			}
			key := "account:" + acc
			if len(ds) == 1 {
				key = "site:" + ds[0]
			}
			pt := get(key)
			pt.DBConns++
			if c.Active {
				pt.DBActive++
				pt.DBLong = max(pt.DBLong, c.Seconds)
			}
			break
		}
	}

	srv := get("server")
	if !first && r.cpuTotal > m.prevTotal {
		srv.CPU = float64(r.cpuBusy-m.prevBusy) / float64(r.cpuTotal-m.prevTotal) * 100
	}
	m.prevBusy, m.prevTotal = r.cpuBusy, r.cpuTotal
	if !first && r.netRx >= m.prevRx && r.netTx >= m.prevTx && m.prevRx+m.prevTx > 0 {
		srv.NetRx = float64(r.netRx-m.prevRx) / dt
		srv.NetTx = float64(r.netTx-m.prevTx) / dt
	}
	m.prevRx, m.prevTx = r.netRx, r.netTx
	if r.memTotal > r.memAvail {
		srv.Mem = r.memTotal - r.memAvail
	}
	srv.Procs = len(r.procs)

	keep := now.Add(-Retention)
	for key, series := range m.series {
		if _, ok := pts[key]; ok {
			continue
		}
		// 已安静下来的键（某个 unit 停止了）仍会随时间淘汰。
		for len(series) > 0 && series[0].At.Before(keep) {
			series = series[1:]
		}
		if len(series) == 0 {
			delete(m.series, key)
		} else {
			m.series[key] = series
		}
	}
	for key, p := range pts {
		series := append(m.series[key], *p)
		for len(series) > 0 && series[0].At.Before(keep) {
			series = series[1:]
		}
		m.series[key] = series
	}
	m.last = now
}

// Usage 是站点、账户、服务或服务器在某个窗口内的资源使用。
type Usage struct {
	// CPU 是平均 CPU 使用率，以单核百分比表示；对服务器而言是所有核的
	// 百分比。
	CPU float64 `json:"cpu"`
	// Memory 是平均常驻内存，单位为字节。
	Memory uint64 `json:"memory"`
	// IO 是每秒从存储读取和写入的字节数。
	IO        float64 `json:"io"`
	Processes int     `json:"processes"`
}

// SiteUsage 补充只有站点才有的数据。
type SiteUsage struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
	Usage
	PHP PHPUsage `json:"php"`
	// Requests、ClientErrors（4xx）和 ServerErrors（5xx）均为每秒的值。
	Requests     float64   `json:"requests"`
	ClientErrors float64   `json:"client_errors"`
	ServerErrors float64   `json:"server_errors"`
	DB           DBUsage   `json:"db"`
	MailPerHour  float64   `json:"mail_per_hour"`
	TopIPs       []IPCount `json:"top_ips"`
	Limit        *Limit    `json:"limit"`
	// Traffic 是该站点自快照的 Started 以来发送的字节数；只在 agent
	// 运行期间增长。
	Traffic uint64 `json:"traffic"`
}

// PHPUsage 是 PHP-FPM 进程池的状态：平均忙碌 worker 数、最大积压数，
// 以及进程池是否达到了其 worker 上限。
type PHPUsage struct {
	Known      bool    `json:"known"`
	Busy       float64 `json:"busy"`
	Workers    int     `json:"workers"`
	Max        int     `json:"max"`
	Queue      int     `json:"queue"`
	MaxReached bool    `json:"max_reached"`
}

// DBUsage 是站点到各数据库服务器的连接情况。
type DBUsage struct {
	Connections float64 `json:"connections"`
	Active      float64 `json:"active"`
	Longest     int     `json:"longest"`
}

// AccountUsage 是拥有多个站点的账户在其站点之外使用的资源。
type AccountUsage struct {
	User string `json:"user"`
	Usage
	MailPerHour float64  `json:"mail_per_hour"`
	DB          DBUsage  `json:"db"`
	Sites       []string `json:"sites"`
}

// ServiceUsage 是一个系统服务。
type ServiceUsage struct {
	Unit  string `json:"unit"`
	Name  string `json:"name"`
	Group string `json:"group"`
	Usage
}

// Snapshot 是 monitor.live 的返回值。
type Snapshot struct {
	At time.Time `json:"at"`
	// Started 是流量计数器的起始时间。
	Started  time.Time      `json:"started"`
	Window   int            `json:"window"`
	Interval int            `json:"interval"`
	Server   ServerUsage    `json:"server"`
	Sites    []SiteUsage    `json:"sites"`
	Accounts []AccountUsage `json:"accounts"`
	Services []ServiceUsage `json:"services"`
	Suspects []Suspect      `json:"suspects"`
	// Databases 是计入连接数的数据库服务器。
	Databases []string `json:"databases"`
	// History 在请求时保存某个站点的采样。
	History []HistoryPoint `json:"history,omitempty"`
}

// ServerUsage 是整台机器。
type ServerUsage struct {
	serverInfo
	CPU    float64 `json:"cpu"`
	Memory uint64  `json:"memory"`
	// NetRx 和 NetTx 是除回环外每个网络接口每秒接收和发送的字节数。
	NetRx float64 `json:"net_rx"`
	NetTx float64 `json:"net_tx"`
}

// HistoryPoint 是某个站点的一次采样，用于图表。
type HistoryPoint struct {
	At       time.Time `json:"at"`
	CPU      float64   `json:"cpu"`
	Memory   uint64    `json:"memory"`
	Requests float64   `json:"requests"`
	PHPBusy  int       `json:"php_busy"`
}

// SnapshotSpec 请求一次快照。
type SnapshotSpec struct {
	// Window 是平均值覆盖的秒数（2 到 600）。
	Window int `json:"window"`
	// History 设置后，会补充该站点在窗口内的采样。
	History string `json:"history"`
}

// Snapshot 返回最近一个窗口内的平均值。
func (m *Monitor) Snapshot(spec SnapshotSpec) Snapshot {
	m.mu.Lock()
	defer m.mu.Unlock()
	w := spec.Window
	if w <= 0 {
		w = 10
	}
	w = min(max(w, 2), int(Retention.Seconds()))
	now := m.last
	if now.IsZero() {
		now = m.now()
	}
	since := now.Add(-time.Duration(w) * time.Second)

	snap := Snapshot{At: now.UTC(), Started: m.started, Window: w, Interval: int(m.interval.Seconds()), Sites: []SiteUsage{}, Accounts: []AccountUsage{}, Services: []ServiceUsage{}, Databases: append([]string{}, m.dbServers...)}
	snap.Server.serverInfo = m.server
	sa := aggregate(m.series["server"], since)
	snap.Server.CPU, snap.Server.Memory = sa.CPU, sa.Mem
	snap.Server.NetRx, snap.Server.NetTx = round(sa.netRx, 0), round(sa.netTx, 0)

	accounts := map[string][]string{}
	for _, si := range m.sites {
		accounts[si.User] = append(accounts[si.User], si.Domain)
		a := aggregate(m.series["site:"+si.Domain], since)
		su := SiteUsage{
			Domain: si.Domain, User: si.User,
			Usage:        Usage{CPU: round(a.CPU, 1), Memory: a.Mem, IO: round(a.IO, 0), Processes: a.Procs},
			PHP:          a.php,
			Requests:     round(a.reqRate, 2),
			ClientErrors: round(a.err4Rate, 2),
			ServerErrors: round(a.err5Rate, 2),
			DB:           a.db,
			MailPerHour:  round(a.mailRate*3600, 1),
			TopIPs:       m.detect.top(si.Domain),
			Limit:        m.activeLimit(si.Domain),
			Traffic:      m.traffic[si.Domain],
		}
		su.PHP.Max = si.MaxChildren
		snap.Sites = append(snap.Sites, su)
	}
	for acc, ds := range accounts {
		if len(ds) < 2 {
			continue
		}
		series := m.series["account:"+acc]
		if len(series) == 0 {
			continue
		}
		a := aggregate(series, since)
		snap.Accounts = append(snap.Accounts, AccountUsage{User: acc, Usage: Usage{CPU: round(a.CPU, 1), Memory: a.Mem, IO: round(a.IO, 0), Processes: a.Procs},
			MailPerHour: round(a.mailRate*3600, 1), DB: a.db, Sites: ds})
	}
	sort.Slice(snap.Accounts, func(i, j int) bool { return snap.Accounts[i].User < snap.Accounts[j].User })
	for key, series := range m.series {
		unit, ok := strings.CutPrefix(key, "unit:")
		if !ok {
			continue
		}
		a := aggregate(series, since)
		if a.n == 0 {
			continue
		}
		name, group := describeUnit(unit)
		snap.Services = append(snap.Services, ServiceUsage{Unit: unit, Name: name, Group: group, Usage: Usage{CPU: round(a.CPU, 1), Memory: a.Mem, IO: round(a.IO, 0), Processes: m.units[unit]}})
	}
	sort.Slice(snap.Services, func(i, j int) bool {
		if snap.Services[i].CPU != snap.Services[j].CPU {
			return snap.Services[i].CPU > snap.Services[j].CPU
		}
		return snap.Services[i].Memory > snap.Services[j].Memory
	})
	snap.Suspects = m.detect.list()

	if spec.History != "" {
		snap.History = history(m.series["site:"+spec.History], since)
	}
	return snap
}

type agg struct {
	n        int
	CPU      float64
	Mem      uint64
	IO       float64
	Procs    int
	reqRate  float64
	err4Rate float64
	err5Rate float64
	mailRate float64
	netRx    float64
	netTx    float64
	php      PHPUsage
	db       DBUsage
}

// aggregate 对 since 之后的采样求平均。比率用计数除以覆盖时长；CPU 按
// 每个采样自身的时长加权。
func aggregate(series []point, since time.Time) agg {
	var a agg
	var secs, cpu, io, mem, busy, conns, active, rx, tx float64
	var req, e4, e5, mail int
	phpN := 0
	for _, p := range series {
		if !p.At.After(since) {
			continue
		}
		a.n++
		secs += p.Dt
		cpu += p.CPU * p.Dt
		io += p.IO * p.Dt
		rx += p.NetRx * p.Dt
		tx += p.NetTx * p.Dt
		mem += float64(p.Mem)
		req, e4, e5, mail = req+p.Requests, e4+p.Err4, e5+p.Err5, mail+p.Mail
		conns += float64(p.DBConns)
		active += float64(p.DBActive)
		a.db.Longest = max(a.db.Longest, p.DBLong)
		a.Procs = p.Procs
		if p.PHP != nil {
			phpN++
			busy += float64(p.PHP.Active)
			a.php.Workers = p.PHP.Total
			a.php.Queue = max(a.php.Queue, p.PHP.Queue)
			a.php.MaxReached = a.php.MaxReached || (p.PHPMax > 0 && p.PHP.Total >= p.PHPMax && p.PHP.Idle == 0)
		}
	}
	if a.n == 0 || secs == 0 {
		return a
	}
	a.CPU = cpu / secs
	a.IO = io / secs
	a.netRx = rx / secs
	a.netTx = tx / secs
	a.Mem = uint64(mem / float64(a.n))
	a.reqRate = float64(req) / secs
	a.err4Rate = float64(e4) / secs
	a.err5Rate = float64(e5) / secs
	a.mailRate = float64(mail) / secs
	a.db.Connections = round(conns/float64(a.n), 1)
	a.db.Active = round(active/float64(a.n), 1)
	if phpN > 0 {
		a.php.Known = true
		a.php.Busy = round(busy/float64(phpN), 1)
	}
	return a
}

// history 返回至多 150 个点，每个点代表它所涵盖采样的平均值。
func history(series []point, since time.Time) []HistoryPoint {
	var in []point
	for _, p := range series {
		if p.At.After(since) {
			in = append(in, p)
		}
	}
	step := (len(in) + 149) / 150
	if step < 1 {
		step = 1
	}
	out := []HistoryPoint{}
	for i := 0; i < len(in); i += step {
		chunk := in[i:min(i+step, len(in))]
		a := aggregate(chunk, chunk[0].At.Add(-time.Nanosecond))
		hp := HistoryPoint{At: chunk[len(chunk)-1].At.UTC(), CPU: round(a.CPU, 1), Memory: a.Mem, Requests: round(a.reqRate, 2)}
		if a.php.Known {
			hp.PHPBusy = int(a.php.Busy + 0.5)
		}
		out = append(out, hp)
	}
	return out
}

func round(v float64, digits int) float64 {
	p := 1.0
	for i := 0; i < digits; i++ {
		p *= 10
	}
	return float64(int64(v*p+0.5)) / p
}

// describeUnit 为系统服务命名并归组："cpx"（面板自身的服务）、"shared"
// （每个站点都会用到的服务）或 "system"（操作系统）。
func describeUnit(unit string) (string, string) {
	base := strings.TrimSuffix(strings.TrimSuffix(unit, ".service"), ".scope")
	switch {
	case base == "cpx-agent":
		return "Cpx agent", "cpx"
	case strings.HasPrefix(base, "cpx-web") && base != "cpx-webmail":
		return "Cpx paneli (web)", "cpx"
	case strings.HasPrefix(base, "cpx-"):
		return base, "cpx"
	case strings.HasPrefix(base, "postgresql@") && strings.HasSuffix(base, "-main"):
		// "main" 簇存放客户的数据库（Databases）。
		return "PostgreSQL", "shared"
	case strings.HasPrefix(base, "postgresql"):
		return "PostgreSQL (panel database)", "cpx"
	case base == "nginx":
		return "Nginx", "shared"
	case strings.HasPrefix(base, "php") && strings.HasSuffix(base, "-fpm"):
		return "PHP " + strings.TrimSuffix(strings.TrimPrefix(base, "php"), "-fpm") + " FPM", "shared"
	case strings.HasPrefix(base, "pdns"):
		return "PowerDNS", "shared"
	case strings.HasPrefix(base, "postfix"):
		return "Postfix", "shared"
	case base == "dovecot":
		return "Dovecot", "shared"
	case base == "rspamd":
		return "Rspamd", "shared"
	case base == "redis-server@cpx-mail":
		return "Redis (mail)", "shared"
	case base == "mysql":
		return "MySQL", "shared"
	case base == "mariadb":
		return "MariaDB", "shared"
	case base == "apache2":
		return "Apache", "shared"
	case base == "memcached":
		return "Memcached", "shared"
	case base == "supervisor":
		return "Supervisor", "shared"
	case base == "redis-server":
		return "Redis", "shared"
	case base == "clamav-daemon":
		return "ClamAV", "shared"
	case base == "clamav-freshclam":
		return "ClamAV signature updater", "shared"
	case base == "fail2ban":
		return "Fail2ban", "system"
	case base == "other":
		return "Other processes", "system"
	case base == "ssh":
		return "SSH", "system"
	}
	return base, "system"
}

// escape 按 systemd-escape 的方式把域转换为 unit 名称的一部分："-"
// 变为 "\x2d"，因此不会被当作 slice 分隔符。
func escape(s string) string {
	return strings.ReplaceAll(s, "-", `\x2d`)
}

func unescape(s string) string {
	return strings.ReplaceAll(s, `\x2d`, "-")
}

func itoa(n int) string { return strconv.Itoa(n) }
