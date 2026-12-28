// Package dns 运行 Cpx 的权威 DNS 服务器：使用 LMDB 后端的
// PowerDNS Authoritative，仅通过其 HTTP API 管理。
//
// 服务器上的布局（Ubuntu 24.04）：
//
//	/etc/powerdns/pdns-cpx.conf     实例配置，root:pdns 0640（保存 API 密钥）
//	/var/lib/powerdns/cpx.lmdb      区域数据
//	pdns@cpx.service                该实例（自带的 pdns.service 已禁用）
//	127.0.0.1:8081                  HTTP API，仅可从本主机访问
//
// 面板将用户编辑的记录保存在自己的数据库中，并通过 dns.zone.apply
// 发送整个区域；agent 将其转换为最小的
// 记录集更改集合，并在一次原子 API 调用中应用，因此
// 每个操作都是幂等的，被拒绝的更改会让区域保持
// 原样。
package dns

import (
	"context"
	"errors"
	"fmt"
	"sort"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/tuning"
)

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个有效请求在服务器上失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// ErrNotSetUp 由区域操作在 dns.setup 运行之前返回。
var ErrNotSetUp = errors.New("the DNS server is not set up yet")

// Manager 运行 DNS 服务器及其区域。操作会被串行化。
type Manager struct {
	h          host.Host
	newBackend func(APIConfig) Backend
	// apiWait 限制 Setup 等待 PowerDNS 应答的时长。
	apiWait time.Duration
	mu      sync.Mutex
	// challenges 是由 SetChallenge 发布且尚未清除的
	// ACME TXT 记录集；ApplyZone 会保留它们。
	challenges map[string]bool
}

// NewManager 返回一个通过 HTTP API 与 PowerDNS 通信的 Manager。
func NewManager(h host.Host) *Manager {
	return &Manager{h: h, newBackend: func(c APIConfig) Backend { return NewAPI(c) }, apiWait: 30 * time.Second}
}

// NewSimulatedManager 返回一个区域存放在 b 中的 Manager；供
// 测试和试运行使用。
func NewSimulatedManager(h host.Host, b Backend) *Manager {
	return &Manager{h: h, newBackend: func(APIConfig) Backend { return b }, apiWait: time.Second}
}

// backend 返回区域存储，或返回 ErrNotSetUp。
func (m *Manager) backend() (Backend, error) {
	cfg, err := m.readConfig()
	if err != nil {
		return nil, err
	}
	return m.newBackend(cfg), nil
}

// ZoneResult 描述已应用的区域。
type ZoneResult struct {
	Zone    string      `json:"zone"`
	Serial  int64       `json:"serial"`
	Created bool        `json:"created"`
	Changed bool        `json:"changed"`
	DNSSEC  *DNSSECInfo `json:"dnssec,omitempty"`
}

// ApplyZone 创建或更新区域，使其正好提供 spec。
func (m *Manager) ApplyZone(ctx context.Context, spec ZoneSpec) (ZoneResult, error) {
	sets, err := spec.normalize()
	if err != nil {
		return ZoneResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	b, err := m.backend()
	if err != nil {
		return ZoneResult{}, err
	}
	name := fqdn(spec.Zone)
	res := ZoneResult{Zone: spec.Zone}

	cur, err := b.Zone(ctx, name)
	if err != nil {
		return ZoneResult{}, &OperationError{err}
	}
	if cur == nil {
		if err := b.CreateZone(ctx, name, sets); err != nil {
			return ZoneResult{}, rejected(err)
		}
		res.Created, res.Changed = true, true
	} else if changes := diff(m.withoutChallenges(cur, sets), sets); len(changes) > 0 {
		if err := b.PatchZone(ctx, name, changes); err != nil {
			return ZoneResult{}, rejected(err)
		}
		res.Changed = true
	}

	z := cur
	if res.Changed {
		if z, err = b.Zone(ctx, name); err != nil || z == nil {
			return ZoneResult{}, &OperationError{fmt.Errorf("zone %s missing after the change: %v", spec.Zone, err)}
		}
	}

	// 区域的 kind 和 catalog 跟随从服务器，其
	// 签名跟随面板。
	p := tuning.Load(m.h).PowerDNS
	if len(p.AXFRAllow) > 0 {
		if err := m.ensureCatalog(ctx, b, p.Catalog); err != nil {
			return ZoneResult{}, err
		}
	}
	optsChanged, err := m.applySecondaryOptions(ctx, b, z, p)
	if err != nil {
		return ZoneResult{}, err
	}
	signChanged := false
	if spec.DNSSEC != nil {
		if res.DNSSEC, signChanged, err = m.applyDNSSEC(ctx, b, z, *spec.DNSSEC); err != nil {
			return ZoneResult{}, err
		}
	}
	if signChanged {
		// 新的 serial 使从服务器获取带（或不带）其签名的
		// 区域；缓存应答仍会携带旧状态。
		if !res.Changed {
			if err := touch(ctx, b, z); err != nil {
				return ZoneResult{}, &OperationError{err}
			}
		}
		_ = b.FlushCache(ctx, name)
		res.Changed = true
	}
	if z.Kind == kindPrimary && (res.Changed || optsChanged) {
		// 从服务器会在下一次 SOA 刷新时看到更改；现在
		// 就告知它们。它们通过 UDP 访问，因此失败不属于
		// 该区域的问题。
		_ = b.Notify(ctx, name)
	}

	res.Serial = z.Serial
	if signChanged {
		if z, err = b.Zone(ctx, name); err != nil || z == nil {
			return ZoneResult{}, &OperationError{fmt.Errorf("zone %s missing after the change: %v", spec.Zone, err)}
		}
		res.Serial = z.Serial
	}
	return res, nil
}

// touch 在不更改区域记录的情况下提升其 serial。
func touch(ctx context.Context, b Backend, z *Zone) error {
	for _, s := range z.RRSets {
		if s.Type == "SOA" {
			return b.PatchZone(ctx, z.Name, []Change{{RRSet: s}})
		}
	}
	return nil
}

// rejected 将 PowerDNS 的拒绝（内容错误、记录冲突）
// 转换为用户可据此处理的验证错误。
func rejected(err error) error {
	var ae *apiError
	if errors.As(err, &ae) && ae.Status == 422 {
		return invalid("the DNS server rejected the zone: %s", ae.Message)
	}
	return &OperationError{err}
}

// diff 返回将 cur 变为 want 所需的更改。SOA serial
// 留给 PowerDNS 处理：更改后的 SOA 保留当前 serial，
// 随后由 SOA-EDIT-API 提升。
func diff(cur *Zone, want []RRSet) []Change {
	have := map[string]RRSet{}
	for _, s := range cur.RRSets {
		have[s.key()] = s
	}
	var changes []Change
	seen := map[string]bool{}
	for _, w := range want {
		seen[w.key()] = true
		h, ok := have[w.key()]
		if w.Type == "SOA" {
			if ok && len(h.Records) == 1 && h.TTL == w.TTL && soaWithoutSerial(h.Records[0]) == soaWithoutSerial(w.Records[0]) {
				continue
			}
			w.Records = []string{soaWithSerial(w.Records[0], cur.Serial)}
			changes = append(changes, Change{RRSet: w})
			continue
		}
		if !ok || !h.equal(w) {
			changes = append(changes, Change{RRSet: w})
		}
	}
	var gone []string
	for k := range have {
		if !seen[k] {
			gone = append(gone, k)
		}
	}
	sort.Strings(gone)
	for _, k := range gone {
		changes = append(changes, Change{RRSet: have[k], Delete: true})
	}
	return changes
}

// ZoneInfo 是区域的实际服务内容，采用面板的记录形式。
type ZoneInfo struct {
	Zone    string   `json:"zone"`
	Serial  int64    `json:"serial"`
	SOA     string   `json:"soa"`
	Records []Record `json:"records"`
}

// GetZone 返回 DNS 服务器为 zone 提供的内容。
func (m *Manager) GetZone(ctx context.Context, zone string) (ZoneInfo, error) {
	if err := validateZone(zone); err != nil {
		return ZoneInfo{}, err
	}
	b, err := m.backend()
	if err != nil {
		return ZoneInfo{}, err
	}
	z, err := b.Zone(ctx, fqdn(zone))
	if err != nil {
		return ZoneInfo{}, &OperationError{err}
	}
	if z == nil {
		return ZoneInfo{}, invalid("zone %s does not exist on the DNS server", zone)
	}
	info := ZoneInfo{Zone: zone, Serial: z.Serial, Records: []Record{}}
	for _, s := range z.RRSets {
		if s.Type == "SOA" {
			if len(s.Records) == 1 {
				info.SOA = s.Records[0]
			}
			continue
		}
		for _, c := range sorted(s.Records) {
			info.Records = append(info.Records, Record{Name: relativeName(s.Name, zone), Type: s.Type, TTL: s.TTL, Content: displayContent(s.Type, c)})
		}
	}
	return info, nil
}

// DeleteResult 描述已删除的区域。
type DeleteResult struct {
	Zone    string `json:"zone"`
	Deleted bool   `json:"deleted"`
}

// DeleteZone 删除区域及其所有记录。删除不存在的区域
// 会成功，因此面板可以重试。
func (m *Manager) DeleteZone(ctx context.Context, zone string) (DeleteResult, error) {
	if err := validateZone(zone); err != nil {
		return DeleteResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	b, err := m.backend()
	if err != nil {
		return DeleteResult{}, err
	}
	cur, err := b.Zone(ctx, fqdn(zone))
	if err != nil {
		return DeleteResult{}, &OperationError{err}
	}
	if cur == nil {
		return DeleteResult{Zone: zone}, nil
	}
	if err := b.DeleteZone(ctx, fqdn(zone)); err != nil {
		return DeleteResult{}, &OperationError{err}
	}
	return DeleteResult{Zone: zone, Deleted: true}, nil
}

func validateZone(zone string) error {
	_, err := ZoneSpec{Zone: zone}.normalizeName()
	return err
}
