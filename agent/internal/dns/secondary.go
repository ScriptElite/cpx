package dns

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	hostnames "github.com/ScriptElite/cpx/agent/internal/hostname"
	"github.com/ScriptElite/cpx/agent/internal/tuning"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// PowerDNS 术语中的区域 kind。
const (
	kindNative   = "Native"
	kindPrimary  = "Master"
	kindProducer = "Producer"
)

// Secondaries 描述从名称服务器。
type Secondaries struct {
	// Addresses 可传输区域：地址和网络。
	Addresses []string `json:"addresses"`
	// Notify 是每次更改时被告知的地址。
	Notify []string `json:"notify"`
	// Catalog 是列出所有区域的目录区域（RFC 9432），
	// 这样读取它的从服务器会自行获取新区域。
	// 没有从服务器时为空。
	Catalog string `json:"catalog"`
	// Zones 是从服务器获得的区域数量。
	Zones int `json:"zones"`
}

// SecondariesSpec 设置从名称服务器。
type SecondariesSpec struct {
	Addresses []string `json:"addresses"`
}

// GetSecondaries 报告从名称服务器。
func (m *Manager) GetSecondaries(ctx context.Context) (Secondaries, error) {
	b, err := m.backend()
	if err != nil {
		return Secondaries{}, err
	}
	return m.secondaries(ctx, b, tuning.Load(m.h).PowerDNS)
}

func (m *Manager) secondaries(ctx context.Context, b Backend, p tuning.PowerDNS) (Secondaries, error) {
	out := Secondaries{Addresses: p.AXFRAllow, Notify: tuning.NotifyAddresses(p)}
	if len(p.AXFRAllow) == 0 {
		return out, nil
	}
	out.Catalog = strings.TrimSuffix(p.Catalog, ".")
	zones, err := b.Zones(ctx)
	if err != nil {
		return Secondaries{}, &OperationError{err}
	}
	for _, z := range zones {
		if z.Kind != kindProducer {
			out.Zones++
		}
	}
	return out, nil
}

// SetSecondaries 允许给定服务器传输所有区域，告知它们
// 每次更改，并在目录区域中为它们列出区域。空
// 列表会停止这一切。PowerDNS 需重启以读取更改；如果它
// 无法恢复，则恢复先前的配置。
func (m *Manager) SetSecondaries(ctx context.Context, spec SecondariesSpec) (res Secondaries, err error) {
	allow, err := tuning.ParseAXFRAllow(spec.Addresses)
	if err != nil {
		return Secondaries{}, invalid("%s", err)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	b, err := m.backend()
	if err != nil {
		return Secondaries{}, err
	}

	s := tuning.Load(m.h)
	s.PowerDNS.AXFRAllow = allow
	if len(allow) > 0 && s.PowerDNS.Catalog == "" {
		s.PowerDNS.Catalog = catalogName(m.hostname())
	}
	p := s.PowerDNS

	conf, err := os.ReadFile(m.h.Path(configPath))
	if err != nil {
		return Secondaries{}, &OperationError{err}
	}
	updated := tuning.SetPowerDNS(conf, p)
	t := txn.New(m.h)
	restarted := false
	fail := func(err error) (Secondaries, error) {
		bg := context.WithoutCancel(ctx)
		if rbErr := t.Rollback(bg); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		if restarted {
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", unit}})
		}
		var v *ValidationError
		if !errors.As(err, &v) {
			err = &OperationError{err}
		}
		return Secondaries{}, err
	}
	pdns, err := m.h.LookupUser("pdns")
	if err != nil {
		return fail(fmt.Errorf("pdns account: %w", err))
	}
	if err := tuning.Save(t, s); err != nil {
		return fail(err)
	}
	if !bytes.Equal(updated, conf) {
		if err := t.WriteFileMode(configPath, updated, 0o640, 0, pdns.GID); err != nil {
			return fail(err)
		}
		if out, err := m.h.Run(ctx, host.Command{Name: pdnsBinary, Args: []string{"--config-name=" + instance, "--config=check"}}); err != nil {
			return fail(invalid("PowerDNS rejected the configuration: %s", strings.TrimSpace(out)))
		}
		// PowerDNS 无法重新加载这些设置；重启需要一点时间。
		restarted = true
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"restart", unit}}); err != nil {
			return fail(err)
		}
		if _, err := m.waitForAPI(ctx, b); err != nil {
			return fail(err)
		}
	}

	if err := m.syncSecondaries(ctx, b, p); err != nil {
		return Secondaries{}, err
	}
	return m.secondaries(ctx, b, p)
}

// syncSecondaries 为每个区域设置从服务器所要求的 kind 和 catalog，
// 并告知从服务器获取现在具有它们的区域。
// 目录区域仅在存在从服务器时存在。
func (m *Manager) syncSecondaries(ctx context.Context, b Backend, p tuning.PowerDNS) error {
	zones, err := b.Zones(ctx)
	if err != nil {
		return &OperationError{err}
	}
	on := len(p.AXFRAllow) > 0
	if on {
		if err := m.ensureCatalog(ctx, b, p.Catalog); err != nil {
			return err
		}
	}
	for _, z := range zones {
		if z.Kind == kindProducer {
			continue
		}
		if _, err := m.applySecondaryOptions(ctx, b, &z, p); err != nil {
			return err
		}
		if on {
			_ = b.Notify(ctx, z.Name)
		}
	}
	for _, z := range zones {
		if z.Kind == kindProducer && (!on || z.Name != p.Catalog) {
			if err := b.DeleteZone(ctx, z.Name); err != nil {
				return &OperationError{err}
			}
		}
	}
	if on {
		_ = b.Notify(ctx, p.Catalog)
	}
	return nil
}

// applySecondaryOptions 设置区域的 kind 和 catalog：存在从服务器时
// 为主区域并列入目录，否则为 native 区域（不发
// NOTIFY）。
func (m *Manager) applySecondaryOptions(ctx context.Context, b Backend, z *Zone, p tuning.PowerDNS) (bool, error) {
	kind, catalog := kindNative, ""
	if len(p.AXFRAllow) > 0 {
		kind, catalog = kindPrimary, p.Catalog
	}
	var o ZoneOptions
	if z.Kind != kind {
		o.Kind = &kind
	}
	if z.Catalog != catalog {
		o.Catalog = &catalog
	}
	if o.Kind == nil && o.Catalog == nil {
		return false, nil
	}
	if err := b.SetZoneOptions(ctx, z.Name, o); err != nil {
		return false, &OperationError{err}
	}
	z.Kind, z.Catalog = kind, catalog
	return true, nil
}

// ensureCatalog 在缺失时创建目录区域。PowerDNS
// 会用指定它的区域填充它。
func (m *Manager) ensureCatalog(ctx context.Context, b Backend, name string) error {
	if z, err := b.Zone(ctx, name); err != nil {
		return &OperationError{err}
	} else if z != nil {
		return nil
	}
	sets := []RRSet{
		{Name: name, Type: "SOA", TTL: 3600, Records: []string{"invalid. invalid. 1 3600 600 2419200 3600"}},
		{Name: name, Type: "NS", TTL: 3600, Records: []string{"invalid."}},
	}
	if err := b.CreateZone(ctx, name, sets); err != nil {
		return &OperationError{fmt.Errorf("creating the catalog zone: %w", err)}
	}
	kind := kindProducer
	if err := b.SetZoneOptions(ctx, name, ZoneOptions{Kind: &kind}); err != nil {
		return &OperationError{fmt.Errorf("creating the catalog zone: %w", err)}
	}
	return nil
}

// catalogName 以本服务器主机名命名其目录区域，
// 这样一个从服务器就能服务多个 Cpx 服务器。在 .invalid 下
// 它永远无法在互联网上被查询。
func catalogName(hostname string) string {
	hostname = strings.ToLower(strings.TrimSuffix(strings.TrimSpace(hostname), "."))
	if hostnames.Validate(hostname) != nil {
		hostname = "cpx"
	}
	return "catalog." + hostname + ".invalid."
}

func (m *Manager) hostname() string {
	if b, err := os.ReadFile(m.h.Path("/etc/hostname")); err == nil && strings.TrimSpace(string(b)) != "" {
		return string(b)
	}
	name, _ := os.Hostname()
	return name
}
