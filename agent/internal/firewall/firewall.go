// Package firewall 使用 nftables 封锁 IP 地址。
//
// Cpx 维护自己的表，因此发行版的防火墙（ufw、
// iptables-nft、手写规则集）保持不受影响：
//
//	table inet cpx
//	  set allowed4, allowed6   此处永不丢弃的地址和前缀
//	  set blocked4, blocked6   地址和前缀，各自带超时
//	  set country4, country6   被封锁国家的前缀，当
//	                           国家封锁覆盖整个服务器时
//	  set countrypass4, countrypass6
//	                           国家封锁永不拦截的对象：Cloudflare 的
//	                           代理网段和服务器自身地址
//	  chain input              接受允许集，然后丢弃被封锁
//	                           的地址，先于其他过滤器；随后询问 "country"
//	  chain country            为空，直到某个国家被针对整个
//	                           服务器封锁
//	/etc/cpx/firewall/blocks.json    上次应用的封锁，root 0600
//	/etc/cpx/firewall/allowed.json   允许的地址，root 0600
//
// "accept" 仅结束此链：端口过滤器和 Fail2ban 自己的表
// 仍会看到该数据包，因此允许的地址只豁免于 Cpx 的
// 封锁，而不豁免于关闭的端口。
//
// 被封锁的国家比被封锁的地址处理得更温和。只有
// 新连接会被丢弃，因此服务器自身所请求内容的应答
// 仍能到达，并有四个端口保持开放：80 和 443，由 Nginx
// 自行拒绝该国的访客（它也能看到 Cloudflare 代理后的
// 访客，并放行 Let's Encrypt 的验证）、25，
// 以免该国的邮件服务器发来的邮件丢失，以及 53，使
// 此处托管的域名仍能为其解析。国家集合由
// geoblock 包填充，不在此处存储：它们会从国家表
// 重新计算。
//
// 国家规则读取连接状态，一条这样的规则就会让
// 内核跟踪服务器的每个连接。因此它们不属于
// 创建时的表：它们与第一批前缀一起被放入 "country" 链，
// 并随最后一批被移除；对 Cpx 而言，未针对整个服务器
// 封锁任何国家的服务器不会跟踪任何连接。
//
// 封锁由内核自身限时（集合元素的超时），
// 因此即使 agent 或面板停机也会按时结束。状态
// 文件仅在重启后、agent 启动时恢复封锁。
package firewall

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cloudflare"
	"github.com/ScriptElite/cpx/agent/internal/host"
)

const (
	stateDir    = "/etc/cpx/firewall"
	stateFile   = stateDir + "/blocks.json"
	allowedFile = stateDir + "/allowed.json"

	// Table 是 Cpx 拥有的 nftables 表。
	Table = "cpx"

	// MaxSeconds 是最长的定时封锁；更长的即为永久。
	MaxSeconds = 365 * 24 * 3600

	// MaxBatch 是单次 BlockMany、UnblockMany 或
	// SetAllowed 调用可处理的地址数。
	MaxBatch = 1000

	// OpenPorts 是被封锁国家在其封锁覆盖整个服务器时
	// 仍可访问的 TCP 端口。
	OpenPorts = "25, 53, 80, 443"

	// countryChunk 是国家集合中一条 "add element" 语句
	// 所容纳的前缀数。
	countryChunk = 2000
)

// ruleset 从头创建该表。在 "delete
// table" 之前先 "add table"，使删除无论该表是否存在都能生效。
const ruleset = `add table inet cpx
delete table inet cpx
table inet cpx {
	set allowed4 {
		type ipv4_addr
		flags interval
		auto-merge
	}
	set allowed6 {
		type ipv6_addr
		flags interval
		auto-merge
	}
	set blocked4 {
		type ipv4_addr
		flags interval, timeout
	}
	set blocked6 {
		type ipv6_addr
		flags interval, timeout
	}
	set country4 {
		type ipv4_addr
		flags interval
		auto-merge
	}
	set country6 {
		type ipv6_addr
		flags interval
		auto-merge
	}
	set countrypass4 {
		type ipv4_addr
		flags interval
		auto-merge
	}
	set countrypass6 {
		type ipv6_addr
		flags interval
		auto-merge
	}
	chain country {
	}
	chain input {
		type filter hook input priority filter - 10; policy accept;
		iifname "lo" accept
		ip saddr @allowed4 accept
		ip6 saddr @allowed6 accept
		ip saddr @blocked4 counter drop
		ip6 saddr @blocked6 counter drop
		jump country
	}
}
`

// countryRules 在某国家被针对整个服务器封锁时填充 "country" 链。
// "return" 将数据包交回 input 链，由该链为此表接受它。
var countryRules = []string{
	"ip saddr @countrypass4 return",
	"ip6 saddr @countrypass6 return",
	"ip saddr @country4 ct state new tcp dport != { " + OpenPorts + " } counter drop",
	"ip saddr @country4 ct state new udp dport != 53 counter drop",
	"ip6 saddr @country6 ct state new tcp dport != { " + OpenPorts + " } counter drop",
	"ip6 saddr @country6 ct state new udp dport != 53 counter drop",
}

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 包装更改防火墙时的失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// Spec 请求封锁一个地址。
type Spec struct {
	// Address 是 IPv4 或 IPv6 地址，或诸如
	// 203.0.113.0/24 的前缀（IPv4 至少 /16，IPv6 至少 /48）。
	Address string `json:"address"`
	// Seconds 是封锁持续的时长；0 表示封锁直到被移除。
	Seconds int `json:"seconds"`
	// Reason 会显示在封锁旁边。
	Reason string `json:"reason"`
}

// Block 是一个正在被封锁的地址。
type Block struct {
	Address string     `json:"address"`
	Reason  string     `json:"reason"`
	Created time.Time  `json:"created_at"`
	Expires *time.Time `json:"expires_at"`
}

// Manager 更改封锁。操作会被串行化。
type Manager struct {
	h  host.Host
	mu sync.Mutex
	// Now 是时钟；测试会替换它。
	Now func() time.Time
	// Protected 返回绝不可封锁的地址（服务器
	// 自身）；回环、未指定和组播地址总是如此。
	Protected func() []netip.Addr
	// Changed 若设置，会在封锁更改后运行（edge 包
	// 将其镜像到 Nginx，供 Cloudflare 后的访客使用）。其
	// 失败不会撤销封锁。
	Changed func(ctx context.Context)

	// 上次应用的国家集合：表被重建时会重新填充它们。
	country4, country6 []netip.Prefix
	// 上次应用时可通过国家规则的对象。
	countryPass []netip.Prefix
}

// NewManager 返回一个在 h 上工作的 Manager。
func NewManager(h host.Host) *Manager {
	return &Manager{h: h, Now: time.Now}
}

// Normalize 解析地址或前缀并返回其规范形式
// （"2001:db8::1"、"203.0.113.0/24"）；仅覆盖一个地址的前缀会变成
// 该地址。
func Normalize(s string) (netip.Prefix, error) {
	s = strings.TrimSpace(s)
	var p netip.Prefix
	if strings.Contains(s, "/") {
		pp, err := netip.ParsePrefix(s)
		if err != nil {
			return netip.Prefix{}, invalid("%q is not an IP address or prefix", s)
		}
		p = pp.Masked()
	} else {
		a, err := netip.ParseAddr(s)
		if err != nil || a.Zone() != "" {
			return netip.Prefix{}, invalid("%q is not an IP address", s)
		}
		p = netip.PrefixFrom(a.Unmap(), a.Unmap().BitLen())
	}
	if p.Addr().Is4In6() {
		p = netip.PrefixFrom(p.Addr().Unmap(), p.Bits()-96)
	}
	return p, nil
}

func format(p netip.Prefix) string {
	if p.IsSingleIP() {
		return p.Addr().String()
	}
	return p.String()
}

// shape 拒绝既不可封锁也不可允许的前缀：过宽的，
// 或回环、未指定、组播地址。verb 是
// "block" 或 "allow"。
func shape(p netip.Prefix, verb string) error {
	a := p.Addr()
	if a.Is4() && p.Bits() < 16 || a.Is6() && p.Bits() < 48 {
		return invalid("%s is too wide; %s at most a /16 (IPv4) or /48 (IPv6)", format(p), verb)
	}
	for _, bad := range []netip.Prefix{
		netip.MustParsePrefix("127.0.0.0/8"), netip.MustParsePrefix("::1/128"),
		netip.MustParsePrefix("0.0.0.0/32"), netip.MustParsePrefix("::/128"),
		netip.MustParsePrefix("224.0.0.0/4"), netip.MustParsePrefix("ff00::/8"),
	} {
		if bad.Overlaps(p) {
			return invalid("%s cannot be %sed: it is a loopback, unspecified or multicast address", format(p), verb)
		}
	}
	return nil
}

// guard 是检查封锁时依据的内容，每次调用读取一次。
type guard struct {
	cloudflare []netip.Prefix
	own        []netip.Addr
	allowed    []netip.Prefix
}

func (m *Manager) guard(allowed []netip.Prefix) guard {
	g := guard{cloudflare: cloudflare.Ranges(m.h), allowed: allowed}
	if m.Protected != nil {
		g.own = m.Protected()
	}
	return g
}

func (g guard) check(p netip.Prefix) error {
	if err := shape(p, "block"); err != nil {
		return err
	}
	// Cloudflare 代理后的访客通过 Cloudflare 的地址
	// 访问本服务器：封锁其中一个会封锁所有。
	if r, ok := cloudflare.Overlaps(g.cloudflare, p); ok {
		return invalid("%s cannot be blocked: it is in Cloudflare's proxy range %s, which visitors of sites behind Cloudflare come from", format(p), r)
	}
	for _, own := range g.own {
		if p.Contains(own.Unmap()) {
			return invalid("%s cannot be blocked: it is this server's own address %s", format(p), own)
		}
	}
	// 允许条目内部的封锁永远不会命中。围绕它的更宽封锁
	// 则没问题：其中的允许地址仍可访问。
	for _, a := range g.allowed {
		if a.Bits() <= p.Bits() && a.Overlaps(p) {
			return invalid("%s cannot be blocked: it is in the allowed list (%s)", format(p), format(a))
		}
	}
	return nil
}

// checkSpec 拒绝无法保存的时长或原因。
func checkSpec(spec Spec) error {
	if spec.Seconds < 0 || spec.Seconds > MaxSeconds {
		return invalid("seconds must be between 0 (until removed) and %d", MaxSeconds)
	}
	if len(spec.Reason) > 200 {
		return invalid("reason is longer than 200 characters")
	}
	return nil
}

// newBlock 返回 spec 所请求的封锁，从当前时间开始。
func newBlock(p netip.Prefix, spec Spec, now time.Time) Block {
	b := Block{Address: format(p), Reason: strings.TrimSpace(spec.Reason), Created: now}
	if spec.Seconds > 0 {
		exp := now.Add(time.Duration(spec.Seconds) * time.Second)
		b.Expires = &exp
	}
	return b
}

// replaceElement 将 b 放入其集合，无论该地址之前是否存在：
// add + delete + add，在一个事务中完成，因此新超时总会生效。
func replaceElement(p netip.Prefix, b Block, now time.Time) string {
	return fmt.Sprintf("add element inet %[1]s %[2]s { %[3]s }\ndelete element inet %[1]s %[2]s { %[3]s }\nadd element inet %[1]s %[2]s { %[3]s%[4]s }\n",
		Table, setFor(p), b.Address, timeout(b, now))
}

// removeElement 将地址从其集合中移除。内核可能
// 已经丢弃了该元素；先添加再删除，两种情况都能移除。
func removeElement(p netip.Prefix) string {
	return fmt.Sprintf("add element inet %[1]s %[2]s { %[3]s }\ndelete element inet %[1]s %[2]s { %[3]s }\n", Table, setFor(p), format(p))
}

func (m *Manager) nft(ctx context.Context, script string) error {
	_, err := m.h.Run(ctx, host.Command{Name: "nft", Args: []string{"-f", "-"}, Stdin: []byte(script)})
	return err
}

// Block 封锁一个地址，或更改已被封锁地址的
// 时长和原因。
func (m *Manager) Block(ctx context.Context, spec Spec) (Block, error) {
	p, err := Normalize(spec.Address)
	if err != nil {
		return Block{}, err
	}
	if err := checkSpec(spec); err != nil {
		return Block{}, err
	}
	changed := false
	defer m.notify(ctx, &changed) // 在锁释放后执行
	m.mu.Lock()
	defer m.mu.Unlock()

	blocks, allowed, err := m.state()
	if err != nil {
		return Block{}, &OperationError{err}
	}
	if err := m.guard(allowed).check(p); err != nil {
		return Block{}, err
	}
	addr := format(p)
	for _, b := range blocks {
		bp, _ := Normalize(b.Address)
		if b.Address != addr && bp.Overlaps(p) {
			return Block{}, invalid("%s overlaps %s, which is already blocked; remove that block first", addr, b.Address)
		}
	}
	if err := m.ensure(ctx, blocks, allowed); err != nil {
		return Block{}, &OperationError{err}
	}

	now := m.Now().UTC().Truncate(time.Second)
	b := newBlock(p, spec, now)
	if err := m.nft(ctx, replaceElement(p, b, now)); err != nil {
		return Block{}, &OperationError{err}
	}

	kept := blocks[:0]
	for _, old := range blocks {
		if old.Address != addr {
			kept = append(kept, old)
		}
	}
	if err := m.save(append(kept, b)); err != nil {
		return Block{}, &OperationError{err}
	}
	changed = true
	return b, nil
}

// Skipped 是批处理中被跳过的一项及其原因。
type Skipped struct {
	// Address 是该项被传入时的原样。
	Address string `json:"address"`
	Error   string `json:"error"`
}

// BatchResult 是 BlockMany 的结果。
type BatchResult struct {
	Blocked []Block   `json:"blocked"`
	Skipped []Skipped `json:"skipped"`
}

// BlockMany 在一个 nftables 事务中封锁最多 MaxBatch 个地址，
// 因此防火墙只更改一次，Changed 也只运行一次。无法
// 封锁的项（不是地址、受保护、与既有封锁或更早的项
// 重叠）会连同原因被跳过；其他项仍会被封锁。已封锁的
// 地址会获得新的时长和原因。当 nftables
// 拒绝该事务时，不会封锁也不会存储任何内容。
func (m *Manager) BlockMany(ctx context.Context, specs []Spec) (BatchResult, error) {
	res := BatchResult{Blocked: []Block{}, Skipped: []Skipped{}}
	if len(specs) > MaxBatch {
		return res, invalid("at most %d addresses can be blocked at once", MaxBatch)
	}
	changed := false
	defer m.notify(ctx, &changed) // 在锁释放后执行
	m.mu.Lock()
	defer m.mu.Unlock()

	blocks, allowed, err := m.state()
	if err != nil {
		return res, &OperationError{err}
	}
	stored := make([]netip.Prefix, 0, len(blocks))
	for _, b := range blocks {
		bp, _ := Normalize(b.Address)
		stored = append(stored, bp)
	}
	g := m.guard(allowed)
	now := m.Now().UTC().Truncate(time.Second)
	var script strings.Builder
	var taken []netip.Prefix
	replaced := map[string]bool{}
	for _, spec := range specs {
		skip := func(err error) {
			res.Skipped = append(res.Skipped, Skipped{Address: strings.TrimSpace(spec.Address), Error: err.Error()})
		}
		p, err := Normalize(spec.Address)
		if err == nil {
			err = checkSpec(spec)
		}
		if err == nil {
			err = g.check(p)
		}
		if err == nil {
			err = overlap(p, stored, taken)
		}
		if err != nil {
			skip(err)
			continue
		}
		b := newBlock(p, spec, now)
		script.WriteString(replaceElement(p, b, now))
		taken = append(taken, p)
		replaced[b.Address] = true
		res.Blocked = append(res.Blocked, b)
	}
	if len(res.Blocked) == 0 {
		return res, nil
	}
	if err := m.ensure(ctx, blocks, allowed); err != nil {
		return BatchResult{Blocked: []Block{}, Skipped: res.Skipped}, &OperationError{err}
	}
	if err := m.nft(ctx, script.String()); err != nil {
		return BatchResult{Blocked: []Block{}, Skipped: res.Skipped}, &OperationError{err}
	}
	kept := make([]Block, 0, len(blocks)+len(res.Blocked))
	for _, old := range blocks {
		if !replaced[old.Address] {
			kept = append(kept, old)
		}
	}
	if err := m.save(append(kept, res.Blocked...)); err != nil {
		return BatchResult{Blocked: []Block{}, Skipped: res.Skipped}, &OperationError{err}
	}
	changed = true
	return res, nil
}

// overlap 在 p 与另一条既有封锁重叠，或与同一批中
// 更早被选中的项重叠时拒绝 p。
func overlap(p netip.Prefix, stored, taken []netip.Prefix) error {
	for _, sp := range stored {
		if sp != p && sp.Overlaps(p) {
			return invalid("%s overlaps %s, which is already blocked; remove that block first", format(p), format(sp))
		}
	}
	for _, t := range taken {
		if t == p {
			return invalid("%s is listed more than once", format(p))
		}
		if t.Overlaps(p) {
			return invalid("%s overlaps %s, which is in the same list", format(p), format(t))
		}
	}
	return nil
}

// notify 在 *changed 为真时运行 Changed。
func (m *Manager) notify(ctx context.Context, changed *bool) {
	if *changed && m.Changed != nil {
		m.Changed(context.WithoutCancel(ctx))
	}
}

// Unblock 移除一条封锁；移除未被封锁的地址（或其封锁
// 已到期）不算错误。它报告是否移除了封锁。
func (m *Manager) Unblock(ctx context.Context, address string) (bool, error) {
	if _, err := Normalize(address); err != nil {
		return false, err
	}
	n, err := m.UnblockMany(ctx, []string{address})
	return n > 0, err
}

// UnblockMany 在一个 nftables 事务中移除最多 MaxBatch 条封锁，
// 并报告其中有多少条仍在生效。未被封锁或
// 根本不是地址的项会被跳过。
func (m *Manager) UnblockMany(ctx context.Context, addresses []string) (int, error) {
	if len(addresses) > MaxBatch {
		return 0, invalid("at most %d addresses can be unblocked at once", MaxBatch)
	}
	remove := map[string]bool{}
	var script strings.Builder
	for _, a := range addresses {
		p, err := Normalize(a)
		if err != nil || remove[format(p)] {
			continue
		}
		remove[format(p)] = true
		script.WriteString(removeElement(p))
	}
	if len(remove) == 0 {
		return 0, nil
	}
	changed := false
	defer m.notify(ctx, &changed) // 在锁释放后执行
	m.mu.Lock()
	defer m.mu.Unlock()

	blocks, err := m.load()
	if err != nil {
		return 0, &OperationError{err}
	}
	found := 0
	kept := blocks[:0]
	for _, b := range blocks {
		if remove[b.Address] {
			found++
			continue
		}
		kept = append(kept, b)
	}
	if err := m.nft(ctx, script.String()); err != nil {
		// 没有表意味着没有封锁任何内容。
		if _, lerr := m.h.Run(ctx, host.Command{Name: "nft", Args: []string{"list", "table", "inet", Table}}); lerr == nil {
			return 0, &OperationError{err}
		}
	}
	if err := m.save(kept); err != nil {
		return 0, &OperationError{err}
	}
	changed = found > 0
	return found, nil
}

// Allowed 返回已排序的允许地址和前缀。
func (m *Manager) Allowed() ([]string, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	allowed, err := m.loadAllowed()
	if err != nil {
		return nil, &OperationError{err}
	}
	return formatAll(allowed), nil
}

// SetAllowed 替换允许列表：这些地址和前缀
// 即使位于更宽的封锁内，也永远不会被 Cpx 的封锁丢弃。列表会
// 以规范化且排序后的形式返回。任一无法允许的条目都会拒绝
// 整个列表，因为调用方发送的是它希望生效的列表。
func (m *Manager) SetAllowed(ctx context.Context, addresses []string) ([]string, error) {
	if len(addresses) > MaxBatch {
		return nil, invalid("at most %d addresses can be allowed", MaxBatch)
	}
	seen := map[netip.Prefix]bool{}
	list := []netip.Prefix{}
	for _, a := range addresses {
		p, err := Normalize(a)
		if err != nil {
			return nil, err
		}
		if err := shape(p, "allow"); err != nil {
			return nil, err
		}
		if !seen[p] {
			seen[p] = true
			list = append(list, p)
		}
	}
	sortPrefixes(list)

	changed := false
	defer m.notify(ctx, &changed) // 在锁释放后执行
	m.mu.Lock()
	defer m.mu.Unlock()

	blocks, current, err := m.state()
	if err != nil {
		return nil, &OperationError{err}
	}
	if err := m.ensure(ctx, blocks, current); err != nil {
		return nil, &OperationError{err}
	}
	script := fmt.Sprintf("flush set inet %[1]s allowed4\nflush set inet %[1]s allowed6\n", Table) + allowedElements(list)
	if err := m.nft(ctx, script); err != nil {
		return nil, &OperationError{err}
	}
	if err := m.saveAllowed(list); err != nil {
		return nil, &OperationError{err}
	}
	changed = strings.Join(formatAll(current), " ") != strings.Join(formatAll(list), " ")
	return formatAll(list), nil
}

// allowedElements 填充允许集合。位于另一个条目内部的条目
// 会被省略：更宽的条目已经覆盖它。
func allowedElements(allowed []netip.Prefix) string {
	sets := map[string][]string{}
	for _, p := range allowed {
		covered := false
		for _, o := range allowed {
			covered = covered || o != p && o.Bits() <= p.Bits() && o.Overlaps(p)
		}
		if !covered {
			set := "allowed4"
			if p.Addr().Is6() {
				set = "allowed6"
			}
			sets[set] = append(sets[set], format(p))
		}
	}
	var b strings.Builder
	for _, set := range []string{"allowed4", "allowed6"} {
		if len(sets[set]) > 0 {
			fmt.Fprintf(&b, "add element inet %s %s { %s }\n", Table, set, strings.Join(sets[set], ", "))
		}
	}
	return b.String()
}

func sortPrefixes(list []netip.Prefix) {
	sort.Slice(list, func(i, j int) bool {
		if c := list[i].Addr().Compare(list[j].Addr()); c != 0 {
			return c < 0
		}
		return list[i].Bits() < list[j].Bits()
	})
}

func formatAll(list []netip.Prefix) []string {
	out := make([]string, 0, len(list))
	for _, p := range list {
		out = append(out, format(p))
	}
	return out
}

// SetCountries 在一个 nftables 事务中替换被封锁国家的前缀
// （丢弃什么见包注释）以及国家封锁永不拦截的
// 地址。空列表会清空集合并移除规则；
// 没有封锁任何国家且没有表的服务器不会为此获得表。
// 当 nftables 拒绝时，一切保持原样。
func (m *Manager) SetCountries(ctx context.Context, v4, v6, pass []netip.Prefix) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	if len(v4)+len(v6) == 0 {
		pass = nil
		if !m.complete(ctx) {
			m.country4, m.country6, m.countryPass = nil, nil, nil
			return nil
		}
	} else {
		blocks, allowed, err := m.state()
		if err != nil {
			return &OperationError{err}
		}
		if err := m.ensure(ctx, blocks, allowed); err != nil {
			return &OperationError{err}
		}
	}
	var b strings.Builder
	fmt.Fprintf(&b, "flush chain inet %s country\n", Table)
	for _, set := range []string{"country4", "country6", "countrypass4", "countrypass6"} {
		fmt.Fprintf(&b, "flush set inet %s %s\n", Table, set)
	}
	b.WriteString(countryScript(v4, v6, pass))
	if err := m.nft(ctx, b.String()); err != nil {
		return &OperationError{err}
	}
	m.country4, m.country6, m.countryPass = v4, v6, pass
	return nil
}

// countryScript 填充国家集合，每条语句放几千个前缀，
// 以免某一行无限增长，并添加读取它们的规则。
// 没有前缀时它为空：没有规则，也就没有连接跟踪。
func countryScript(v4, v6, pass []netip.Prefix) string {
	if len(v4)+len(v6) == 0 {
		return ""
	}
	var b strings.Builder
	fill := func(set string, list []netip.Prefix) {
		for len(list) > 0 {
			n := min(len(list), countryChunk)
			fmt.Fprintf(&b, "add element inet %s %s { ", Table, set)
			for i, p := range list[:n] {
				if i > 0 {
					b.WriteString(", ")
				}
				b.WriteString(p.String())
			}
			b.WriteString(" }\n")
			list = list[n:]
		}
	}
	fill("country4", v4)
	fill("country6", v6)
	var pass4, pass6 []netip.Prefix
	for _, p := range pass {
		if p.Addr().Is4() {
			pass4 = append(pass4, p)
		} else {
			pass6 = append(pass6, p)
		}
	}
	fill("countrypass4", pass4)
	fill("countrypass6", pass6)
	for _, rule := range countryRules {
		fmt.Fprintf(&b, "add rule inet %s country %s\n", Table, rule)
	}
	return b.String()
}

// List 返回仍在生效的封锁，最新在前。
func (m *Manager) List() ([]Block, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	blocks, err := m.load()
	if err != nil {
		return nil, &OperationError{err}
	}
	sort.Slice(blocks, func(i, j int) bool { return blocks[i].Created.After(blocks[j].Created) })
	return blocks, nil
}

// Restore 用仍然生效的封锁和允许地址重建表；
// agent 在启动时调用它，使两者都能在重启后保留。
func (m *Manager) Restore(ctx context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	blocks, allowed, err := m.state()
	if err != nil {
		return err
	}
	if len(blocks) == 0 && len(allowed) == 0 && len(m.country4)+len(m.country6) == 0 {
		return nil
	}
	return m.create(ctx, blocks, allowed)
}

// ensure 在表缺失或不完整时创建它，并写入所有已存储的封锁和
// 允许地址：首次使用、有人清空了规则集，或
// 表由早于允许集合和国家链的 agent 创建。
func (m *Manager) ensure(ctx context.Context, blocks []Block, allowed []netip.Prefix) error {
	if m.complete(ctx) {
		return nil
	}
	return m.create(ctx, blocks, allowed)
}

// complete 报告表及其所有部分是否都在（"country" 链
// 是最后添加到其中的）那一项。
func (m *Manager) complete(ctx context.Context) bool {
	_, err := m.h.Run(ctx, host.Command{Name: "nft", Args: []string{"list", "chain", "inet", Table, "country"}})
	return err == nil
}

func (m *Manager) create(ctx context.Context, blocks []Block, allowed []netip.Prefix) error {
	var b strings.Builder
	b.WriteString(ruleset)
	b.WriteString(allowedElements(allowed))
	b.WriteString(countryScript(m.country4, m.country6, m.countryPass))
	now := m.Now()
	for _, bl := range blocks {
		p, err := Normalize(bl.Address)
		if err != nil {
			continue
		}
		fmt.Fprintf(&b, "add element inet %s %s { %s%s }\n", Table, setFor(p), bl.Address, timeout(bl, now))
	}
	if err := m.nft(ctx, b.String()); err != nil {
		return fmt.Errorf("creating the nftables table: %w", err)
	}
	return nil
}

func setFor(p netip.Prefix) string {
	if p.Addr().Is4() {
		return "blocked4"
	}
	return "blocked6"
}

func timeout(b Block, now time.Time) string {
	if b.Expires == nil {
		return ""
	}
	s := int(b.Expires.Sub(now).Round(time.Second).Seconds())
	if s < 1 {
		s = 1
	}
	return fmt.Sprintf(" timeout %ds", s)
}

// state 读取两个状态文件。
func (m *Manager) state() ([]Block, []netip.Prefix, error) {
	blocks, err := m.load()
	if err != nil {
		return nil, nil, err
	}
	allowed, err := m.loadAllowed()
	return blocks, allowed, err
}

// loadAllowed 读取已排序的允许列表。
func (m *Manager) loadAllowed() ([]netip.Prefix, error) {
	data, err := os.ReadFile(m.h.Path(allowedFile))
	if errors.Is(err, os.ErrNotExist) {
		return []netip.Prefix{}, nil
	}
	if err != nil {
		return nil, err
	}
	var all []string
	if err := json.Unmarshal(data, &all); err != nil {
		return nil, fmt.Errorf("%s: %w", allowedFile, err)
	}
	list := []netip.Prefix{}
	for _, a := range all {
		if p, err := Normalize(a); err == nil {
			list = append(list, p)
		}
	}
	sortPrefixes(list)
	return list, nil
}

func (m *Manager) saveAllowed(list []netip.Prefix) error {
	return m.write(allowedFile, formatAll(list))
}

// load 读取状态文件，并丢弃已到期的封锁。
func (m *Manager) load() ([]Block, error) {
	data, err := os.ReadFile(m.h.Path(stateFile))
	if errors.Is(err, os.ErrNotExist) {
		return []Block{}, nil
	}
	if err != nil {
		return nil, err
	}
	var all []Block
	if err := json.Unmarshal(data, &all); err != nil {
		return nil, fmt.Errorf("%s: %w", stateFile, err)
	}
	now := m.Now()
	blocks := []Block{}
	for _, b := range all {
		if b.Expires == nil || b.Expires.After(now) {
			blocks = append(blocks, b)
		}
	}
	return blocks, nil
}

func (m *Manager) save(blocks []Block) error {
	return m.write(stateFile, blocks)
}

// write 一步替换状态文件。
func (m *Manager) write(file string, v any) error {
	if err := os.MkdirAll(m.h.Path(stateDir), 0o700); err != nil {
		return err
	}
	data, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	tmp := m.h.Path(file + ".tmp")
	if err := os.WriteFile(tmp, append(data, '\n'), 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, m.h.Path(file))
}
