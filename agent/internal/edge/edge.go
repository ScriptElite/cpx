// Package edge 让 Nginx 正确处理位于 Cloudflare 代理之后的站点。
//
// 位于代理之后的访客会从 Cloudflare 的某个地址到达本服务器。
// 以下 http 级别的文件修复由此带来的问题：
//
//	/etc/nginx/conf.d/cpx-realip.conf   仅信任来自 Cloudflare 地址范围的 CF-Connecting-IP，
//	                                       以便日志、WAF、限制和 PHP 看到访客的真实地址
//	/etc/nginx/conf.d/cpx-blocked.conf  防火墙的封锁以 "deny" 行表示：
//	                                       防火墙丢弃被封锁访客自身的连接，
//	                                       Nginx 则拒绝经由 Cloudflare 的这类访客
//	/etc/cpx/cloudflare-ips.json        面板最近一次发送的地址范围
//
// 自行设置 allow/deny 规则（IP 限制、受保护目录）的站点不会继承
// http 级别的 deny 行；防火墙仍会覆盖直接连接的访客。
package edge

import (
	"context"
	"encoding/json"
	"fmt"
	"net/netip"
	"os"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cloudflare"
	"github.com/ScriptElite/cpx/agent/internal/firewall"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	RealIPConf  = "/etc/nginx/conf.d/cpx-realip.conf"
	BlockedConf = "/etc/nginx/conf.d/cpx-blocked.conf"
)

// ValidationError 表示一个按原样永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

// OperationError 包装更改服务器时的失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// Spec 是面板发送的内容。
type Spec struct {
	// Ranges 是 Cloudflare 的代理地址范围；为空时保留当前生效的范围。
	Ranges []string `json:"ranges"`
}

// Status 说明当前生效的内容。
type Status struct {
	Ranges  int  `json:"ranges"`
	Blocked int  `json:"blocked"`
	Nginx   bool `json:"nginx"`
	Changed bool `json:"changed"`
}

// Manager 负责写入文件。各操作串行执行。
type Manager struct {
	h  host.Host
	fw *firewall.Manager
	mu sync.Mutex
	// Now 是时钟；测试会替换它。
	Now func() time.Time
}

// NewManager 返回一个 Manager；fw 提供封锁列表。
func NewManager(h host.Host, fw *firewall.Manager) *Manager {
	return &Manager{h: h, fw: fw, Now: time.Now}
}

// Apply 保存新的地址范围（如有提供）并重写两个文件。
func (m *Manager) Apply(ctx context.Context, spec Spec) (Status, error) {
	var ranges []netip.Prefix
	if len(spec.Ranges) > 0 {
		r, err := cloudflare.ParseRanges(spec.Ranges)
		if err != nil {
			return Status{}, &ValidationError{err.Error()}
		}
		ranges = r
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	t := txn.New(m.h)
	if ranges != nil {
		if err := t.RootDir("/etc/cpx", 0o755, 0, 0); err != nil {
			return Status{}, &OperationError{err}
		}
		list := make([]string, len(ranges))
		for i, r := range ranges {
			list[i] = r.String()
		}
		data, _ := json.MarshalIndent(list, "", "  ")
		if err := t.WriteOwned(cloudflare.RangesFile, append(data, '\n'), 0o644, 0, 0); err != nil {
			_ = t.Rollback(ctx)
			return Status{}, &OperationError{err}
		}
	}
	st, err := m.write(ctx, t)
	if err != nil {
		_ = t.Rollback(ctx)
		return Status{}, err
	}
	return st, nil
}

// Sync 根据当前生效的状态重写文件（防火墙的封锁变更后，
// 以及代理启动时）。错误会返回以便记录日志；不会留下写了一半的状态。
func (m *Manager) Sync(ctx context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	t := txn.New(m.h)
	if _, err := m.write(ctx, t); err != nil {
		_ = t.Rollback(ctx)
		return err
	}
	return nil
}

// Run 每五分钟重写一次 deny 行，使已过期的封锁也离开 Nginx
//（防火墙自身的封锁在内核中结束）。
func (m *Manager) Run(ctx context.Context, log func(error)) {
	tick := time.NewTicker(5 * time.Minute)
	defer tick.Stop()
	for {
		if err := m.Sync(ctx); err != nil {
			log(err)
		}
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

func (m *Manager) write(ctx context.Context, t *txn.Tx) (Status, error) {
	ranges := cloudflare.Ranges(m.h)
	st := Status{Ranges: len(ranges)}
	if fi, err := os.Stat(m.h.Path("/etc/nginx")); err != nil || !fi.IsDir() {
		return st, nil
	}
	st.Nginx = true
	var denies []string
	if m.fw != nil {
		blocks, err := m.fw.List()
		if err != nil {
			return st, &OperationError{err}
		}
		now := m.Now()
		for _, b := range blocks {
			if b.Expires != nil && !b.Expires.After(now) {
				continue
			}
			if _, err := netip.ParsePrefix(b.Address); err != nil {
				if _, err := netip.ParseAddr(b.Address); err != nil {
					continue
				}
			}
			denies = append(denies, b.Address)
		}
	}
	st.Blocked = len(denies)
	if err := t.RootDir("/etc/nginx/conf.d", 0o755, 0, 0); err != nil {
		return st, &OperationError{err}
	}
	if err := t.WriteFile(RealIPConf, RealIPContent(ranges)); err != nil {
		return st, &OperationError{err}
	}
	if err := t.WriteFile(BlockedConf, BlockedContent(denies)); err != nil {
		return st, &OperationError{err}
	}
	if !t.Changed {
		return st, nil
	}
	st.Changed = true
	if out, err := m.h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t"}}); err != nil {
		return st, &ValidationError{"Nginx refused the configuration, nothing was changed: " + strings.TrimSpace(out)}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx.service"}}); err != nil {
		return st, &OperationError{fmt.Errorf("reloading Nginx: %w", err)}
	}
	return st, nil
}

// RealIPContent 仅信任来自这些地址范围的 CF-Connecting-IP。
func RealIPContent(ranges []netip.Prefix) []byte {
	var b strings.Builder
	fmt.Fprintf(&b, "# %s. Manual changes are overwritten.\n", txn.Marker)
	b.WriteString("# Visitors behind Cloudflare's proxy: Nginx, the WAF, the logs and PHP\n")
	b.WriteString("# see the visitor's address. Only Cloudflare's ranges are trusted.\n")
	for _, r := range ranges {
		fmt.Fprintf(&b, "set_real_ip_from %s;\n", r)
	}
	b.WriteString("real_ip_header CF-Connecting-IP;\n")
	return []byte(b.String())
}

// BlockedContent 拒绝防火墙封锁的地址。
func BlockedContent(addresses []string) []byte {
	var b strings.Builder
	fmt.Fprintf(&b, "# %s. Manual changes are overwritten.\n", txn.Marker)
	b.WriteString("# Addresses blocked on the Security page, refused here too when they\n")
	b.WriteString("# come through Cloudflare's proxy.\n")
	for _, a := range addresses {
		fmt.Fprintf(&b, "deny %s;\n", a)
	}
	return []byte(b.String())
}
