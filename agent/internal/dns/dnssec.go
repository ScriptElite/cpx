package dns

import (
	"context"
	"errors"
	"strconv"
	"strings"
)

const (
	// nsec3Param 是已签名区域证明名称不存在的方式：
	// 无额外迭代且无盐的 NSEC3（RFC 9276）。narrow 模式
	// 会稍微更好地隐藏名称，但 PowerDNS 无法将
	// narrow 区域传输给从服务器。
	nsec3Param = "1 0 0 -"
	// signedSOAEdit 在 PowerDNS 每次续签签名（每周）时提升
	// 已签名区域所提供的 serial，使从服务器在旧签名
	// 过期之前获取新签名。
	signedSOAEdit = "INCEPTION-INCREMENT"
)

// DNSSECSpec 是面板为区域期望的签名方式。
type DNSSECSpec struct {
	Enabled bool `json:"enabled"`
	// Key 是区域以 PowerDNS 格式表示的私钥，即先前
	// apply 返回的内容。它在区域被关闭再打开、删除再恢复，
	// 或迁移到另一台服务器时，保持注册商处的 DS 记录
	// 有效。为空时允许 agent 使用或生成一个。
	Key string `json:"key,omitempty"`
}

// DNSSECInfo 描述区域的签名情况。
type DNSSECInfo struct {
	Enabled   bool `json:"enabled"`
	KeyTag    int  `json:"key_tag,omitempty"`
	Algorithm int  `json:"algorithm,omitempty"`
	// DS 是交给注册商的记录，SHA-256 在前。
	DS []string `json:"ds,omitempty"`
	// DNSKEY 是公钥，供转而要求它的注册商使用。
	DNSKEY string `json:"dnskey,omitempty"`
	// Key 是私钥，仅在面板未发送它时回传，
	// 以便面板保存它。
	Key string `json:"key,omitempty"`
}

// applyDNSSEC 使区域的签名符合 spec。密钥永不
// 删除：关闭签名会停用它们，再次打开时
// 使用同一密钥，因此注册商处的 DS 记录保持有效。
func (m *Manager) applyDNSSEC(ctx context.Context, b Backend, z *Zone, spec DNSSECSpec) (*DNSSECInfo, bool, error) {
	keys, err := b.Keys(ctx, z.Name)
	if err != nil {
		return nil, false, &OperationError{err}
	}
	changed := false
	setActive := func(k Key, on bool) error {
		if k.Active == on && k.Published == on {
			return nil
		}
		changed = true
		return b.SetKeyActive(ctx, z.Name, k.ID, on)
	}

	if !spec.Enabled {
		for _, k := range keys {
			if err := setActive(k, false); err != nil {
				return nil, false, &OperationError{err}
			}
		}
		if z.NSEC3Param != "" || z.SOAEdit == signedSOAEdit {
			none := ""
			if err := b.SetZoneOptions(ctx, z.Name, ZoneOptions{NSEC3Param: &none, SOAEdit: &none}); err != nil {
				return nil, false, &OperationError{err}
			}
			changed = true
		}
		return &DNSSECInfo{}, changed, nil
	}

	var use *Key
	sendBack := ""
	want := normalizeKey(spec.Key)
	switch {
	case want != "":
		for i, k := range keys {
			priv, err := b.PrivateKey(ctx, z.Name, k.ID)
			if err != nil {
				return nil, false, &OperationError{err}
			}
			if normalizeKey(priv) == want {
				use = &keys[i]
				break
			}
		}
		if use == nil {
			k, err := b.AddKey(ctx, z.Name, spec.Key)
			var ae *apiError
			if errors.As(err, &ae) && ae.Status == 422 {
				return nil, false, invalid("the zone's DNSSEC key could not be used: %s", ae.Message)
			}
			if err != nil {
				return nil, false, &OperationError{err}
			}
			keys, use, changed = append(keys, k), &k, true
		}
	case len(keys) > 0:
		// 先前生成（或手动创建）的密钥：优先使用正在使用的那个。
		use = &keys[0]
		for i, k := range keys {
			if k.Active {
				use = &keys[i]
				break
			}
		}
	default:
		k, err := b.AddKey(ctx, z.Name, "")
		if err != nil {
			return nil, false, &OperationError{err}
		}
		keys, use, changed = append(keys, k), &k, true
	}
	if want == "" {
		priv, err := b.PrivateKey(ctx, z.Name, use.ID)
		if err != nil {
			return nil, false, &OperationError{err}
		}
		sendBack = priv
	}
	for _, k := range keys {
		if err := setActive(k, k.ID == use.ID); err != nil {
			return nil, false, &OperationError{err}
		}
	}
	if z.NSEC3Param != nsec3Param || z.SOAEdit != signedSOAEdit {
		p, e := nsec3Param, signedSOAEdit
		if err := b.SetZoneOptions(ctx, z.Name, ZoneOptions{NSEC3Param: &p, SOAEdit: &e}); err != nil {
			return nil, false, &OperationError{err}
		}
		changed = true
	}
	if changed {
		if err := b.Rectify(ctx, z.Name); err != nil {
			return nil, false, &OperationError{err}
		}
	}
	info := keyInfo(*use)
	info.Key = sendBack
	return &info, changed, nil
}

// dnssecInfo 描述区域当前的签名情况。
func dnssecInfo(ctx context.Context, b Backend, zone string) (*DNSSECInfo, error) {
	keys, err := b.Keys(ctx, zone)
	if err != nil {
		return nil, err
	}
	for _, k := range keys {
		if k.Active {
			info := keyInfo(k)
			return &info, nil
		}
	}
	return &DNSSECInfo{}, nil
}

// keyInfo 是面板为活动密钥显示的内容：其带 SHA-256 和 SHA-384
// 摘要的 DS 记录。SHA-1 被排除（RFC 8624）。
func keyInfo(k Key) DNSSECInfo {
	info := DNSSECInfo{Enabled: true, DNSKEY: k.DNSKEY, DS: []string{}}
	for _, digest := range []string{"2", "4"} {
		for _, ds := range k.DS {
			f := strings.Fields(ds)
			if len(f) == 4 && f[2] == digest {
				info.DS = append(info.DS, ds)
				info.KeyTag, _ = strconv.Atoi(f[0])
				info.Algorithm, _ = strconv.Atoi(f[1])
			}
		}
	}
	return info
}

// normalizeKey 使私钥的两份副本可比较。
func normalizeKey(k string) string {
	var lines []string
	for _, l := range strings.Split(k, "\n") {
		if l = strings.Join(strings.Fields(l), " "); l != "" {
			lines = append(lines, l)
		}
	}
	return strings.Join(lines, "\n")
}
