package cloudflare

import (
	"encoding/json"
	"fmt"
	"net/netip"
	"os"
	"slices"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// RangesFile 保存面板最近一次发送的 Cloudflare 代理地址范围
//（面板每周读取 https://www.cloudflare.com/ips/）。
const RangesFile = "/etc/cpx/cloudflare-ips.json"

// Builtin 是构建本版本时公布的 Cloudflare 代理地址范围；
// 在面板发送更新的列表之前，它们作为替代使用。
var Builtin = []string{
	"173.245.48.0/20", "103.21.244.0/22", "103.22.200.0/22", "103.31.4.0/22",
	"141.101.64.0/18", "108.162.192.0/18", "190.93.240.0/20", "188.114.96.0/20",
	"197.234.240.0/22", "198.41.128.0/17", "162.158.0.0/15", "104.16.0.0/13",
	"104.24.0.0/14", "172.64.0.0/13", "131.0.72.0/22",
	"2400:cb00::/32", "2606:4700::/32", "2803:f800::/32", "2405:b500::/32",
	"2405:8100::/32", "2a06:98c0::/29", "2c0f:f248::/32",
}

// MaxRanges 限定面板可以发送的列表长度。
const MaxRanges = 200

// ParseRanges 校验前缀列表，并以规范、排序后的形式返回。
// 每个前缀至少为 /8（IPv4）或 /16（IPv6）：
// 更宽的前缀会信任或保护半个互联网。
func ParseRanges(list []string) ([]netip.Prefix, error) {
	if len(list) == 0 || len(list) > MaxRanges {
		return nil, fmt.Errorf("between 1 and %d ranges are needed", MaxRanges)
	}
	out := make([]netip.Prefix, 0, len(list))
	for _, s := range list {
		p, err := netip.ParsePrefix(s)
		if err != nil {
			return nil, fmt.Errorf("%q is not an IP range", s)
		}
		p = p.Masked()
		if p.Addr().Is4() && p.Bits() < 8 || p.Addr().Is6() && p.Bits() < 16 {
			return nil, fmt.Errorf("%s is too wide for a Cloudflare range", p)
		}
		if !slices.Contains(out, p) {
			out = append(out, p)
		}
	}
	slices.SortFunc(out, func(a, b netip.Prefix) int {
		if c := a.Addr().Compare(b.Addr()); c != 0 {
			return c
		}
		return a.Bits() - b.Bits()
	})
	return out, nil
}

// Ranges 返回当前生效的地址范围：面板的列表，
// 或内置列表。
func Ranges(h host.Host) []netip.Prefix {
	var list []string
	if data, err := os.ReadFile(h.Path(RangesFile)); err == nil && json.Unmarshal(data, &list) == nil {
		if p, err := ParseRanges(list); err == nil {
			return p
		}
	}
	p, _ := ParseRanges(Builtin)
	return p
}

// Overlaps 返回与 p 重叠的 Cloudflare 地址范围（若有）。
func Overlaps(ranges []netip.Prefix, p netip.Prefix) (netip.Prefix, bool) {
	for _, r := range ranges {
		if r.Overlaps(p) {
			return r, true
		}
	}
	return netip.Prefix{}, false
}
