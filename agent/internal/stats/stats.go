// Package stats 把站点的访问日志和邮件日志转换成面板统计背后的数字：
// 每个站点每小时的请求数、带宽、访客、页面、来源页、国家和爬虫，以及
// 每个邮件域每小时发送、接收、拒收和退信的邮件数。
//
// monitor 包已经每两秒读取一次新增的日志行并交给这里。计数保存在内存
// 中，直到面板收集它们（stats.collect），并把每小时和每日的汇总存入
// 自己的数据库；这里不保存历史。访客地址永远不会离开 agent：访客是
// 地址与浏览器的哈希，只保留当天用于去重。
//
// 收集需要确认：一批数据会一直处于待处理状态，并在面板下一次调用中
// 指明它之前反复下发。面板已存储的批次绝不会重复计数，而丢失的批次
// 会重新发送。
package stats

import (
	"encoding/gob"
	"errors"
	"fmt"
	"hash/fnv"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"
)

// 条目种类。
const (
	KindPage     = "page"
	KindReferrer = "referrer"
	KindCountry  = "country"
	KindBot      = "bot"
)

const (
	// maxItems 限制单个站点在一批数据的每小时中保留的不同页面、来源页、
	// 国家或爬虫数量；其余会汇总到 "" 下。
	maxItems = 300
	// maxVisitors 限制每个站点每天记住的访客数；超出后新访客不再计入。
	maxVisitors = 1_000_000
	// maxQueue 限制为查找投递发件人而记住的邮件队列 ID 数量。
	maxQueue = 50_000
	// keepHours 会在面板长时间未收集时丢弃更旧的计数。
	keepHours = 7 * 24
	// maxPath 限制页面路径的长度。
	maxPath = 200
)

// Counts 是一个站点在一小时内的总计。
type Counts struct {
	Requests    uint64 `json:"requests"`
	Bytes       uint64 `json:"bytes"`
	Visitors    uint64 `json:"visitors"` // 今天首次出现，且在本小时内
	Pages       uint64 `json:"pages"`    // 真人产生的页面浏览量
	BotRequests uint64 `json:"bot_requests"`
	BotBytes    uint64 `json:"bot_bytes"`
	S2          uint64 `json:"s2xx"`
	S3          uint64 `json:"s3xx"`
	S4          uint64 `json:"s4xx"`
	S5          uint64 `json:"s5xx"`
}

// Item 是一个页面、来源页、国家或爬虫。
type Item struct {
	Requests uint64 `json:"r"`
	Bytes    uint64 `json:"b"`
	Visitors uint64 `json:"v"`
}

// Hour 是一个站点的一小时。
type Hour struct {
	Hour time.Time `json:"hour"`
	Counts
	// 按种类分组的条目，再按值分组。
	Items map[string]map[string]Item `json:"items"`
}

// SiteHours 是一批数据中一个站点的各小时数据。
type SiteHours struct {
	Domain string `json:"domain"`
	Hours  []Hour `json:"hours"`
}

// MailCounts 是一个邮件域在一小时内的邮件数。
type MailCounts struct {
	Sent     uint64 `json:"sent"`     // 投递到其他服务器
	Received uint64 `json:"received"` // 投递到该域的邮箱
	Rejected uint64 `json:"rejected"` // 在收信时被拒收（垃圾邮件、未知用户）
	Bounced  uint64 `json:"bounced"`  // 无法投递到其他服务器
}

// MailHour 是一个邮件域的一小时。
type MailHour struct {
	Hour time.Time `json:"hour"`
	MailCounts
}

// MailHours 是一批数据中一个邮件域的各小时数据。
type MailHours struct {
	Domain string     `json:"domain"`
	Hours  []MailHour `json:"hours"`
}

// Batch 是 stats.collect 的返回值。
type Batch struct {
	// ID 用于在下次调用的 Ack 中指明该批次；没有可收集内容时为 ""。
	ID    string      `json:"id"`
	Sites []SiteHours `json:"sites"`
	Mail  []MailHours `json:"mail"`
	// Countries 表示国家表是否已加载。
	Countries bool `json:"countries"`
}

// CollectSpec 确认面板上次存储的批次。
type CollectSpec struct {
	Ack string `json:"ack"`
}

type hourKey struct {
	domain string
	hour   int64 // Unix 秒
}

type hourAcc struct {
	Counts
	Items map[string]map[string]*Item
}

type dayVisitors struct {
	Day  string
	Seen map[uint64]struct{}
}

// Aggregator 累加日志行，直到它们被收集。
type Aggregator struct {
	mu       sync.Mutex
	now      func() time.Time
	geo      *Geo
	epoch    string
	seq      int
	web      map[hourKey]*hourAcc
	mail     map[hourKey]*MailCounts
	pending  *Batch
	visitors map[string]*dayVisitors
	queue    map[string]string // Postfix 队列 ID -> 本地发件人域
	order    []string          // 队列 ID，最旧的在前

	// MailDomains 返回服务器的邮件域；只有它们会被统计。
	MailDomains func() map[string]bool
	// OnGeo 设置后，会在国家表安装后运行（据此重新计算国家地址段）。
	OnGeo func()
}

// New 返回一个空的聚合器。
func New() *Aggregator {
	return &Aggregator{
		now: time.Now, epoch: fmt.Sprintf("%x", time.Now().UnixNano()),
		web: map[hourKey]*hourAcc{}, mail: map[hourKey]*MailCounts{},
		visitors: map[string]*dayVisitors{}, queue: map[string]string{},
	}
}

// SetClock 替换用于让计数过期的时钟，供重放固定日期日志的测试使用。
func (a *Aggregator) SetClock(now func() time.Time) {
	a.mu.Lock()
	a.now = now
	a.mu.Unlock()
}

// SetGeo 安装国家表。
func (a *Aggregator) SetGeo(g *Geo) {
	a.mu.Lock()
	a.geo = g
	a.mu.Unlock()
	if a.OnGeo != nil {
		a.OnGeo()
	}
}

// Geo 返回国家表；在安装之前为 nil。
func (a *Aggregator) Geo() *Geo {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.geo
}

// HasGeo 判断是否已安装国家表。
func (a *Aggregator) HasGeo() bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.geo.Size() > 0
}

// Country 返回地址注册所在的国家；未知或未安装国家表时返回 ""。
func (a *Aggregator) Country(ip string) string {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.geo.Country(ip)
}

func (a *Aggregator) acc(domain string, at time.Time) *hourAcc {
	k := hourKey{domain, at.UTC().Truncate(time.Hour).Unix()}
	h := a.web[k]
	if h == nil {
		h = &hourAcc{Items: map[string]map[string]*Item{}}
		a.web[k] = h
	}
	return h
}

func (h *hourAcc) item(kind, value string) *Item {
	m := h.Items[kind]
	if m == nil {
		m = map[string]*Item{}
		h.Items[kind] = m
	}
	it := m[value]
	if it == nil {
		if len(m) >= maxItems {
			value = ""
			if it = m[value]; it != nil {
				return it
			}
		}
		it = &Item{}
		m[value] = it
	}
	return it
}

// AddAccess 统计站点新增的访问日志行。names 是站点所应答的主机名，
// 因此访客在站点自身页面间跳转不会被算作外部来源。
func (a *Aggregator) AddAccess(domain string, names []string, lines []string, at time.Time) {
	if len(lines) == 0 {
		return
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	h := a.acc(domain, at)
	day := at.In(time.Local).Format("2006-01-02")
	seen := a.visitors[domain]
	if seen == nil || seen.Day != day {
		seen = &dayVisitors{Day: day, Seen: map[uint64]struct{}{}}
		a.visitors[domain] = seen
	}
	for _, line := range lines {
		r, ok := ParseRequest(line)
		if !ok {
			continue
		}
		h.Requests++
		h.Bytes += r.Bytes
		switch {
		case r.Status >= 500:
			h.S5++
		case r.Status >= 400:
			h.S4++
		case r.Status >= 300:
			h.S3++
		case r.Status >= 200:
			h.S2++
		}
		if bot := r.Bot(); bot != "" {
			h.BotRequests++
			h.BotBytes += r.Bytes
			it := h.item(KindBot, bot)
			it.Requests++
			it.Bytes += r.Bytes
			continue
		}
		country := a.geo.Country(r.IP)
		if country == "" {
			country = "-"
		}
		c := h.item(KindCountry, country)
		c.Requests++
		c.Bytes += r.Bytes
		f := fnv.New64a()
		f.Write([]byte(r.IP))
		f.Write([]byte{0})
		f.Write([]byte(r.Agent))
		key := f.Sum64()
		if _, ok := seen.Seen[key]; !ok && len(seen.Seen) < maxVisitors {
			seen.Seen[key] = struct{}{}
			h.Visitors++
			c.Visitors++
		}
		if r.IsPage() {
			h.Pages++
			p := r.Path
			if len(p) > maxPath {
				p = p[:maxPath]
			}
			it := h.item(KindPage, p)
			it.Requests++
			it.Bytes += r.Bytes
			if ref := r.ReferrerHost(names); ref != "" {
				h.item(KindReferrer, ref).Requests++
			}
		}
	}
}

var (
	qmgrFrom   = regexp.MustCompile(`postfix/qmgr\[\d+\]: ([0-9A-Za-z]+): from=<[^@>]*@([^>]+)>`)
	delivery   = regexp.MustCompile(`postfix/(lmtp|smtp|virtual|local)\[\d+\]: ([0-9A-Za-z]+): to=<[^@>]*@([^>]+)>,.* status=(sent|bounced)`)
	rejectLine = regexp.MustCompile(`(?:: reject: |milter-reject: ).*; from=<[^>]*> to=<[^@>]*@([^>]+)>`)
)

// AddMail 统计邮件日志的新增行。
func (a *Aggregator) AddMail(lines []string, at time.Time) {
	if len(lines) == 0 || a.MailDomains == nil {
		return
	}
	domains := a.MailDomains()
	if len(domains) == 0 {
		return
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	get := func(d string) *MailCounts {
		k := hourKey{d, at.UTC().Truncate(time.Hour).Unix()}
		c := a.mail[k]
		if c == nil {
			c = &MailCounts{}
			a.mail[k] = c
		}
		return c
	}
	for _, line := range lines {
		if m := qmgrFrom.FindStringSubmatch(line); m != nil {
			d := strings.ToLower(m[2])
			if domains[d] {
				if _, ok := a.queue[m[1]]; !ok {
					a.order = append(a.order, m[1])
				}
				a.queue[m[1]] = d
				for len(a.order) > maxQueue {
					delete(a.queue, a.order[0])
					a.order = a.order[1:]
				}
			}
			continue
		}
		if m := delivery.FindStringSubmatch(line); m != nil {
			agent, id, rcpt, status := m[1], m[2], strings.ToLower(m[3]), m[4]
			if agent == "smtp" {
				if sender, ok := a.queue[id]; ok {
					if status == "sent" {
						get(sender).Sent++
					} else {
						get(sender).Bounced++
					}
				}
			} else if status == "sent" && domains[rcpt] {
				get(rcpt).Received++
			}
			continue
		}
		if m := rejectLine.FindStringSubmatch(line); m != nil {
			if d := strings.ToLower(m[1]); domains[d] {
				get(d).Rejected++
			}
		}
	}
}

// Collect 丢弃面板已确认的批次，并下发待处理的批次；若没有待处理批次，
// 则把自那以后统计到的内容冻结为新批次。
func (a *Aggregator) Collect(spec CollectSpec) Batch {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.pending != nil && spec.Ack != "" && spec.Ack == a.pending.ID {
		a.pending = nil
	}
	a.trim()
	if a.pending == nil && (len(a.web) > 0 || len(a.mail) > 0) {
		a.seq++
		b := &Batch{ID: fmt.Sprintf("%s-%d", a.epoch, a.seq), Sites: []SiteHours{}, Mail: []MailHours{}}
		sites := map[string]*SiteHours{}
		for k, h := range a.web {
			s := sites[k.domain]
			if s == nil {
				s = &SiteHours{Domain: k.domain}
				sites[k.domain] = s
			}
			hr := Hour{Hour: time.Unix(k.hour, 0).UTC(), Counts: h.Counts, Items: map[string]map[string]Item{}}
			for kind, m := range h.Items {
				hr.Items[kind] = make(map[string]Item, len(m))
				for v, it := range m {
					hr.Items[kind][v] = *it
				}
			}
			s.Hours = append(s.Hours, hr)
		}
		for _, s := range sites {
			sort.Slice(s.Hours, func(i, j int) bool { return s.Hours[i].Hour.Before(s.Hours[j].Hour) })
			b.Sites = append(b.Sites, *s)
		}
		sort.Slice(b.Sites, func(i, j int) bool { return b.Sites[i].Domain < b.Sites[j].Domain })
		mail := map[string]*MailHours{}
		for k, c := range a.mail {
			m := mail[k.domain]
			if m == nil {
				m = &MailHours{Domain: k.domain}
				mail[k.domain] = m
			}
			m.Hours = append(m.Hours, MailHour{Hour: time.Unix(k.hour, 0).UTC(), MailCounts: *c})
		}
		for _, m := range mail {
			sort.Slice(m.Hours, func(i, j int) bool { return m.Hours[i].Hour.Before(m.Hours[j].Hour) })
			b.Mail = append(b.Mail, *m)
		}
		sort.Slice(b.Mail, func(i, j int) bool { return b.Mail[i].Domain < b.Mail[j].Domain })
		a.pending = b
		a.web, a.mail = map[hourKey]*hourAcc{}, map[hourKey]*MailCounts{}
	}
	out := Batch{Sites: []SiteHours{}, Mail: []MailHours{}}
	if a.pending != nil {
		out = *a.pending
	}
	out.Countries = a.geo.Size() > 0
	return out
}

// trim 丢弃面板一周都未收集的计数，避免停止收集的面板让 agent 无限
// 增长。
func (a *Aggregator) trim() {
	oldest := a.now().Add(-keepHours * time.Hour).Unix()
	for k := range a.web {
		if k.hour < oldest {
			delete(a.web, k)
		}
	}
	for k := range a.mail {
		if k.hour < oldest {
			delete(a.mail, k)
		}
	}
}

// saved 是 Save 写入的内容：尚未收集的计数和当天的访客，因此 agent
// 重启既不会丢失也不会重复统计。
type saved struct {
	Epoch    string
	Seq      int
	Web      map[string]map[int64]*hourAcc
	Mail     map[string]map[int64]*MailCounts
	Pending  *Batch
	Visitors map[string]*dayVisitors
}

// Save 把聚合器的状态写入文件。
func (a *Aggregator) Save(file string) error {
	a.mu.Lock()
	s := saved{Epoch: a.epoch, Seq: a.seq, Web: map[string]map[int64]*hourAcc{}, Mail: map[string]map[int64]*MailCounts{}, Pending: a.pending, Visitors: a.visitors}
	for k, h := range a.web {
		if s.Web[k.domain] == nil {
			s.Web[k.domain] = map[int64]*hourAcc{}
		}
		s.Web[k.domain][k.hour] = h
	}
	for k, c := range a.mail {
		if s.Mail[k.domain] == nil {
			s.Mail[k.domain] = map[int64]*MailCounts{}
		}
		s.Mail[k.domain][k.hour] = c
	}
	defer a.mu.Unlock()
	if err := os.MkdirAll(filepath.Dir(file), 0o700); err != nil {
		return err
	}
	tmp := file + ".tmp"
	f, err := os.OpenFile(tmp, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	if err := gob.NewEncoder(f).Encode(s); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	return os.Rename(tmp, file)
}

// Load 读取 Save 写入的内容并删除该文件，因此同一份计数不会被加载两次。
// 文件缺失不算错误。
func (a *Aggregator) Load(file string) error {
	f, err := os.Open(file)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	var s saved
	err = gob.NewDecoder(f).Decode(&s)
	f.Close()
	_ = os.Remove(file)
	if err != nil {
		return err
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	a.epoch, a.seq, a.pending = s.Epoch, s.Seq, s.Pending
	for d, hours := range s.Web {
		for hr, h := range hours {
			if h.Items == nil {
				h.Items = map[string]map[string]*Item{}
			}
			a.web[hourKey{d, hr}] = h
		}
	}
	for d, hours := range s.Mail {
		for hr, c := range hours {
			a.mail[hourKey{d, hr}] = c
		}
	}
	for d, v := range s.Visitors {
		if v != nil && v.Seen != nil {
			a.visitors[d] = v
		}
	}
	return nil
}

// Forget 丢弃已不存在站点的访客记录。
func (a *Aggregator) Forget(sites map[string]bool) {
	a.mu.Lock()
	defer a.mu.Unlock()
	for d := range a.visitors {
		if !sites[d] {
			delete(a.visitors, d)
		}
	}
}
