package dns

import (
	"context"
	"strings"
)

// challengeTTL 让验证记录在解析器缓存中保持短暂。
const challengeTTL = MinTTL

// SetChallenge 在区域中的 name（例如 _acme-challenge.example.com）发布
// ACME DNS-01 挑战的 TXT 值，替换之前在那里发布的任何
// 值。只接受以 _acme-challenge. 开头的名称，
// 因此证书签发永远不会触碰其他记录。
//
// 区域中的其他记录都归面板所有：在 ClearChallenge 运行之前，
// dns.zone.apply 会保留这些记录，而不会把它们当作
// 未知记录删除。
func (m *Manager) SetChallenge(ctx context.Context, zone, name string, values []string) error {
	set, err := challengeSet(zone, name, values)
	if err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	b, err := m.backend()
	if err != nil {
		return err
	}
	if cur, err := b.Zone(ctx, fqdn(zone)); err != nil {
		return &OperationError{err}
	} else if cur == nil {
		return invalid("zone %s is not served by this server", zone)
	}
	if err := b.PatchZone(ctx, fqdn(zone), []Change{{RRSet: set}}); err != nil {
		return rejected(err)
	}
	if m.challenges == nil {
		m.challenges = map[string]bool{}
	}
	m.challenges[set.key()] = true
	return nil
}

// ClearChallenge 删除 SetChallenge 在 name 发布的 TXT 记录。
func (m *Manager) ClearChallenge(ctx context.Context, zone, name string) error {
	set, err := challengeSet(zone, name, []string{"x"})
	if err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	delete(m.challenges, set.key())
	b, err := m.backend()
	if err != nil {
		return err
	}
	if cur, err := b.Zone(ctx, fqdn(zone)); err != nil || cur == nil {
		return err
	}
	if err := b.PatchZone(ctx, fqdn(zone), []Change{{RRSet: RRSet{Name: set.Name, Type: "TXT"}, Delete: true}}); err != nil {
		return &OperationError{err}
	}
	return nil
}

// challengeSet 验证一条挑战记录并返回其记录集。
func challengeSet(zone, name string, values []string) (RRSet, error) {
	if err := validateZone(zone); err != nil {
		return RRSet{}, err
	}
	name = strings.TrimSuffix(strings.ToLower(name), ".")
	if !strings.HasPrefix(name, "_acme-challenge.") || (name != "_acme-challenge."+zone && !strings.HasSuffix(name, "."+zone)) {
		return RRSet{}, invalid("%s is not an ACME challenge name in zone %s", name, zone)
	}
	if _, err := ownerName(strings.TrimSuffix(name, "."+zone), zone); err != nil {
		return RRSet{}, err
	}
	if len(values) == 0 {
		return RRSet{}, invalid("a challenge needs at least one value")
	}
	set := RRSet{Name: name + ".", Type: "TXT", TTL: challengeTTL}
	for _, v := range values {
		if v == "" || len(v) > 255 || !printable(v) || strings.ContainsAny(v, "\" \\") {
			return RRSet{}, invalid("invalid challenge value %q", v)
		}
		set.Records = append(set.Records, quoteTXT(v))
	}
	return set, nil
}

// withoutChallenges 返回 cur 中去除 want 未提及的挑战记录集后的结果，
// 这样区域同步不会删除正在进行的
// 验证。
func (m *Manager) withoutChallenges(cur *Zone, want []RRSet) *Zone {
	if len(m.challenges) == 0 {
		return cur
	}
	wanted := map[string]bool{}
	for _, w := range want {
		wanted[w.key()] = true
	}
	out := &Zone{Name: cur.Name, Serial: cur.Serial}
	for _, s := range cur.RRSets {
		if m.challenges[s.key()] && !wanted[s.key()] {
			continue
		}
		out.RRSets = append(out.RRSets, s)
	}
	return out
}
