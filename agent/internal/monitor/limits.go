package monitor

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 临时资源限制。
//
// 限制会在一定时间内约束单个站点：CPU 和内存通过一个承载该站点 PHP-FPM
// worker 的 systemd scope 实现（其 Laravel worker 和进程 unit 也施加相同
// 的上限），PHP worker 数量则通过进程池的 pm.max_children 实现。PHP-FPM
// 会从其 master 派生新的 worker，因此每次采样都会把该站点的新 worker
// 移入该 scope。限制结束（到期或被移除）时，各项上限恢复为不限制，
// 进程池恢复为常规大小；已经在 scope 中的 worker 会在那里完成当前请求，
// 并照常被替换。
//
//	/etc/cpx/limits/<domain>.json   生效中的限制，root 0600
//	cpx-limit-<domain>.scope        该站点受限的 PHP-FPM worker
const limitsDir = "/etc/cpx/limits"

// MaxLimitSeconds 是临时限制可维持的最长时间。
const MaxLimitSeconds = 7 * 24 * 3600

// ValidationError 表示一个按原样永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 包装在更改服务器时发生的失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// LimitSpec 请求对站点施加临时限制。为 0 表示该资源不限制；至少要
// 设置一项。
type LimitSpec struct {
	Domain string `json:"domain"`
	// CPU 以单核的百分比表示：100 表示一个核，50 表示半个核。
	CPU int `json:"cpu"`
	// MemoryMB 限制该站点各进程使用的内存。
	MemoryMB int `json:"memory_mb"`
	// PHPWorkers 是该站点最多可运行的 PHP-FPM worker 数。
	PHPWorkers int `json:"php_workers"`
	// Seconds 是限制持续的时间（60 秒到 7 天）。
	Seconds int `json:"seconds"`
}

// Limit 是一条生效中的限制。
type Limit struct {
	Domain     string    `json:"domain"`
	CPU        int       `json:"cpu"`
	MemoryMB   int       `json:"memory_mb"`
	PHPWorkers int       `json:"php_workers"`
	Created    time.Time `json:"created_at"`
	Expires    time.Time `json:"expires_at"`
}

func (l *Limit) caps() bool { return l.CPU > 0 || l.MemoryMB > 0 }

func limitFile(domain string) string { return limitsDir + "/" + domain + ".json" }

func scopeName(domain string) string { return "cpx-limit-" + escape(domain) + ".scope" }

// PHPWorkers 返回站点的临时 PHP worker 限制，没有则为 0；site.Manager
// 会查询它，以便重新应用站点时保留该限制。
func (m *Monitor) PHPWorkers(domain string) int {
	m.mu.Lock()
	defer m.mu.Unlock()
	if l := m.activeLimit(domain); l != nil {
		return l.PHPWorkers
	}
	return 0
}

// activeLimit 在站点限制有效期间返回其副本。调用时持有 m.mu。
func (m *Monitor) activeLimit(domain string) *Limit {
	l := m.limits[domain]
	if l == nil || !l.Expires.After(m.now()) {
		return nil
	}
	c := *l
	return &c
}

// Limits 返回生效中的限制。
func (m *Monitor) Limits() []Limit {
	m.mu.Lock()
	defer m.mu.Unlock()
	out := []Limit{}
	for d := range m.limits {
		if l := m.activeLimit(d); l != nil {
			out = append(out, *l)
		}
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Domain < out[j].Domain })
	return out
}

func (m *Monitor) siteByDomain(domain string) (siteInfo, bool) {
	for _, si := range discoverSites(m.h) {
		if si.Domain == domain {
			return si, true
		}
	}
	return siteInfo{}, false
}

// ApplyLimit 对站点施加限制，替换其原有的限制。
func (m *Monitor) ApplyLimit(ctx context.Context, spec LimitSpec) (Limit, error) {
	if err := site.ValidateDomain(spec.Domain); err != nil {
		return Limit{}, err
	}
	switch {
	case spec.CPU == 0 && spec.MemoryMB == 0 && spec.PHPWorkers == 0:
		return Limit{}, invalid("set at least one of cpu, memory_mb and php_workers")
	case spec.CPU != 0 && (spec.CPU < 5 || spec.CPU > 6400):
		return Limit{}, invalid("cpu must be between 5 and 6400 (percent of one core)")
	case spec.MemoryMB != 0 && (spec.MemoryMB < 64 || spec.MemoryMB > 1<<20):
		return Limit{}, invalid("memory_mb must be at least 64")
	case spec.PHPWorkers < 0 || spec.PHPWorkers > 1000:
		return Limit{}, invalid("php_workers must be between 1 and 1000")
	case spec.Seconds < 60 || spec.Seconds > MaxLimitSeconds:
		return Limit{}, invalid("seconds must be between 60 and %d", MaxLimitSeconds)
	}
	if _, ok := m.siteByDomain(spec.Domain); !ok {
		return Limit{}, invalid("site %s does not exist on this server", spec.Domain)
	}

	now := m.now().UTC().Truncate(time.Second)
	l := &Limit{Domain: spec.Domain, CPU: spec.CPU, MemoryMB: spec.MemoryMB, PHPWorkers: spec.PHPWorkers,
		Created: now, Expires: now.Add(time.Duration(spec.Seconds) * time.Second)}

	m.mu.Lock()
	old := m.limits[spec.Domain]
	m.mu.Unlock()

	if err := m.saveLimit(l); err != nil {
		return Limit{}, &OperationError{err}
	}
	m.mu.Lock()
	m.limits[spec.Domain] = l
	delete(m.limitUnits, spec.Domain)
	m.mu.Unlock()

	if err := m.pools.SetMaxChildren(ctx, spec.Domain, spec.PHPWorkers); err != nil {
		m.dropLimit(ctx, spec.Domain, old)
		return Limit{}, err
	}
	if l.caps() {
		m.capUnits(ctx, l)
		m.sweep(ctx, l, readProcs(m.h))
	} else if old != nil && old.caps() {
		m.uncap(ctx, spec.Domain)
	}
	return *l, nil
}

// RemoveLimit 立即结束站点的限制。它报告之前是否存在限制。
func (m *Monitor) RemoveLimit(ctx context.Context, domain string) (bool, error) {
	if err := site.ValidateDomain(domain); err != nil {
		return false, err
	}
	m.mu.Lock()
	l := m.limits[domain]
	m.mu.Unlock()
	if l == nil {
		return false, nil
	}
	return true, m.end(ctx, l)
}

// end 解除限制：不再限制各项上限、恢复常规进程池大小、删除状态文件。
func (m *Monitor) end(ctx context.Context, l *Limit) error {
	var errs []error
	if l.caps() {
		m.uncap(ctx, l.Domain)
	}
	if l.PHPWorkers > 0 {
		if _, ok := m.siteByDomain(l.Domain); ok {
			if err := m.pools.SetMaxChildren(ctx, l.Domain, 0); err != nil {
				errs = append(errs, err)
			}
		}
	}
	m.mu.Lock()
	if m.limits[l.Domain] == l {
		delete(m.limits, l.Domain)
		delete(m.limitUnits, l.Domain)
	}
	m.mu.Unlock()
	if err := os.Remove(m.h.Path(limitFile(l.Domain))); err != nil && !errors.Is(err, os.ErrNotExist) {
		errs = append(errs, err)
	}
	if len(errs) > 0 {
		return &OperationError{errors.Join(errs...)}
	}
	return nil
}

// dropLimit 恢复某次失败更改之前生效的限制。
func (m *Monitor) dropLimit(ctx context.Context, domain string, old *Limit) {
	m.mu.Lock()
	if old != nil {
		m.limits[domain] = old
	} else {
		delete(m.limits, domain)
	}
	m.mu.Unlock()
	if old != nil {
		_ = m.saveLimit(old)
	} else {
		_ = os.Remove(m.h.Path(limitFile(domain)))
	}
}

func (m *Monitor) saveLimit(l *Limit) error {
	if err := os.MkdirAll(m.h.Path(limitsDir), 0o700); err != nil {
		return err
	}
	data, err := json.MarshalIndent(l, "", "  ")
	if err != nil {
		return err
	}
	tmp := m.h.Path(limitFile(l.Domain) + ".tmp")
	if err := os.WriteFile(tmp, append(data, '\n'), 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, m.h.Path(limitFile(l.Domain)))
}

// loadLimits 读取 agent 停止时仍在生效的限制；期间已经到期的限制会在
// 第一次采样时结束。
func (m *Monitor) loadLimits(ctx context.Context) error {
	files, err := filepath.Glob(m.h.Path(limitsDir + "/*.json"))
	if err != nil {
		return err
	}
	for _, f := range files {
		data, err := os.ReadFile(f)
		if err != nil {
			return err
		}
		var l Limit
		if err := json.Unmarshal(data, &l); err != nil || site.ValidateDomain(l.Domain) != nil {
			m.log.Warn("ignoring unreadable limit", "file", f)
			continue
		}
		m.mu.Lock()
		m.limits[l.Domain] = &l
		m.mu.Unlock()
	}
	return nil
}

// enforceLimits 结束已到期的限制，并让其余限制继续生效。
func (m *Monitor) enforceLimits(ctx context.Context, now time.Time, procs []proc) {
	m.mu.Lock()
	var expired, active []*Limit
	for _, l := range m.limits {
		if !l.Expires.After(now) {
			expired = append(expired, l)
		} else if l.caps() {
			active = append(active, l)
		}
	}
	m.mu.Unlock()
	for _, l := range expired {
		if err := m.end(ctx, l); err != nil {
			m.log.Error("ending a resource limit", "site", l.Domain, "err", err)
		} else {
			m.log.Info("resource limit ended", "site", l.Domain)
		}
	}
	for _, l := range active {
		m.capUnits(ctx, l)
		m.sweep(ctx, l, procs)
	}
}

// properties 是限制对应的 systemd 资源设置；nil 表示解除它们。
func properties(l *Limit) []string {
	if l == nil {
		return []string{"CPUQuota=", "MemoryMax=infinity"}
	}
	cpu, mem := "CPUQuota=", "MemoryMax=infinity"
	if l.CPU > 0 {
		cpu = fmt.Sprintf("CPUQuota=%d%%", l.CPU)
	}
	if l.MemoryMB > 0 {
		mem = fmt.Sprintf("MemoryMax=%dM", l.MemoryMB)
	}
	return []string{cpu, mem}
}

// sweep 把站点尚未进入其 scope 的 PHP-FPM worker 移入其中；若该 scope
// 不存在，则按限制的各项上限创建它。
func (m *Monitor) sweep(ctx context.Context, l *Limit, procs []proc) {
	scope := scopeName(l.Domain)
	var pids []string
	for _, p := range procs {
		if p.Unit != scope && p.Cmd == "php-fpm: pool "+l.Domain {
			pids = append(pids, itoa(p.PID))
		}
	}
	if len(pids) == 0 {
		return
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"is-active", "--quiet", scope}}); err == nil {
		if err := m.attach(ctx, scope, pids); err != nil {
			m.log.Warn("moving PHP workers into their limit", "site", l.Domain, "err", err)
		}
		return
	}
	// Delegate=yes 允许 agent 自行把后续的 worker 移入。
	args := []string{"call", "org.freedesktop.systemd1", "/org/freedesktop/systemd1", "org.freedesktop.systemd1.Manager",
		"StartTransientUnit", "ssa(sv)a(sa(sv))", scope, "fail"}
	props := [][]string{
		{"Description", "s", "Cpx resource limit of " + l.Domain},
		append([]string{"PIDs", "au", itoa(len(pids))}, pids...),
		{"Delegate", "b", "true"},
		{"CollectMode", "s", "inactive-or-failed"},
	}
	if l.CPU > 0 {
		props = append(props, []string{"CPUQuotaPerSecUSec", "t", itoa(l.CPU * 10000)})
	}
	if l.MemoryMB > 0 {
		props = append(props, []string{"MemoryMax", "t", fmt.Sprint(uint64(l.MemoryMB) << 20)})
	}
	args = append(args, itoa(len(props)))
	for _, p := range props {
		args = append(args, p...)
	}
	args = append(args, "0")
	if _, err := m.h.Run(ctx, host.Command{Name: "busctl", Args: args}); err != nil {
		m.log.Warn("creating the limit scope", "site", l.Domain, "err", err)
		return
	}
	// 该 scope 可能已存在但已停止：确保其上限就是这条限制的上限。
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"set-property", "--runtime", scope}, properties(l)...)})
}

// attach 把进程写入该 scope 的 cgroup，Delegate=yes 会把它交给 agent。
func (m *Monitor) attach(ctx context.Context, scope string, pids []string) error {
	out, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"show", "--property=ControlGroup", "--value", scope}})
	if err != nil {
		return err
	}
	cg := strings.TrimSpace(out)
	if cg == "" || strings.Contains(cg, "..") {
		return fmt.Errorf("%s has no control group", scope)
	}
	file := m.h.Path("/sys/fs/cgroup" + cg + "/cgroup.procs")
	var errs []error
	for _, pid := range pids {
		// 每个进程写一次：期间已退出的进程只会单独失败。
		f, err := os.OpenFile(file, os.O_WRONLY, 0)
		if err != nil {
			return err
		}
		if _, err := f.WriteString(pid); err != nil && !errors.Is(err, os.ErrNotExist) {
			errs = append(errs, fmt.Errorf("pid %s: %w", pid, err))
		}
		f.Close()
	}
	return errors.Join(errs...)
}

// capUnits 给站点尚未施加限制的 Laravel unit 施加该限制的上限。
func (m *Monitor) capUnits(ctx context.Context, l *Limit) {
	units := m.laravelUnits(ctx, l.Domain)
	m.mu.Lock()
	done := m.limitUnits[l.Domain]
	if done == nil {
		done = map[string]bool{}
		m.limitUnits[l.Domain] = done
	}
	var todo []string
	for _, u := range units {
		if !done[u] {
			todo = append(todo, u)
		}
	}
	m.mu.Unlock()
	for _, u := range todo {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"set-property", "--runtime", u}, properties(l)...)}); err != nil {
			m.log.Warn("limiting a Laravel unit", "unit", u, "err", err)
			continue
		}
		m.mu.Lock()
		done[u] = true
		m.mu.Unlock()
	}
}

// uncap 解除该 scope 和站点 Laravel unit 上的上限。
func (m *Monitor) uncap(ctx context.Context, domain string) {
	units := append(m.laravelUnits(ctx, domain), scopeName(domain))
	for _, u := range units {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"is-active", "--quiet", u}}); err != nil {
			continue
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"set-property", "--runtime", u}, properties(nil)...)}); err != nil {
			m.log.Warn("lifting a limit", "unit", u, "err", err)
		}
	}
}

// laravelUnits 列出 systemd 已加载的该站点队列 worker、调度器和进程 unit。
func (m *Monitor) laravelUnits(ctx context.Context, domain string) []string {
	out, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"list-units", "--all", "--plain", "--no-legend", "--full",
		"cpx-queue-" + domain + "_*", "cpx-proc-" + domain + "_*", "cpx-schedule-" + domain + ".service"}})
	if err != nil {
		return nil
	}
	var units []string
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		if len(f) > 0 && strings.HasSuffix(f[0], ".service") && unitSite(f[0]) == domain {
			units = append(units, f[0])
		}
	}
	return units
}

// RestartPool 停止站点的 PHP-FPM worker，用于解开 worker 卡死的进程池；
// PHP-FPM 会在下一个请求到来时启动新的 worker。其他站点不受影响。
// worker 会获得 restartWait 时间来完成当前工作，随后被杀死。
// 它返回停止了多少个 worker。
func (m *Monitor) RestartPool(ctx context.Context, domain string) (int, error) {
	if err := site.ValidateDomain(domain); err != nil {
		return 0, err
	}
	if _, ok := m.siteByDomain(domain); !ok {
		return 0, invalid("site %s does not exist on this server", domain)
	}
	// 只处理当前正在运行的 worker：PHP-FPM 期间可能启动新的 worker。
	alive := func(pids []string) []string {
		var left []string
		for _, pid := range pids {
			b, err := os.ReadFile(m.h.Path("/proc/" + pid + "/cmdline"))
			if err == nil && strings.TrimSpace(strings.ReplaceAll(string(b), "\x00", " ")) == "php-fpm: pool "+domain {
				left = append(left, pid)
			}
		}
		return left
	}
	var pids []string
	for _, p := range readProcs(m.h) {
		if p.Cmd == "php-fpm: pool "+domain {
			pids = append(pids, itoa(p.PID))
		}
	}
	if len(pids) == 0 {
		return 0, nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "kill", Args: append([]string{"-TERM"}, pids...)}); err != nil {
		// 期间已退出的 worker 会让 kill 失败；其余进程已收到信号。
		m.log.Info("stopping PHP workers", "site", domain, "err", err)
	}
	deadline := time.Now().Add(m.restartWait)
	for time.Now().Before(deadline) {
		if len(alive(pids)) == 0 {
			return len(pids), nil
		}
		select {
		case <-ctx.Done():
			return len(pids), ctx.Err()
		case <-time.After(100 * time.Millisecond):
		}
	}
	if left := alive(pids); len(left) > 0 {
		_, _ = m.h.Run(ctx, host.Command{Name: "kill", Args: append([]string{"-KILL"}, left...)})
	}
	return len(pids), nil
}
