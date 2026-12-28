package service

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/monitor"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// PHPMeasurement 是面板为某个 PHP 版本生成优化建议的依据：机器信息、
// OPcache 对其内存的使用情况（该版本的所有站点共享），以及每个站点的
// PHP-FPM pool。计数器从 PHP-FPM（或该 pool）启动时开始累计；面板通过
// 比较多次测量结果来了解期间发生了什么。
type PHPMeasurement struct {
	Unit        string           `json:"unit"`
	Kind        string           `json:"kind"`
	TakenAt     time.Time        `json:"taken_at"`
	Version     string           `json:"version"`
	CPUs        int              `json:"cpus"`
	MemoryMB    int64            `json:"memory_mb"`
	AvailableMB int64            `json:"available_mb"`
	SwapMB      int64            `json:"swap_mb"`
	SwapUsedMB  int64            `json:"swap_used_mb"`
	ProcessesMB map[string]int64 `json:"processes_mb"`
	// 无法读取时 OPcache 为 nil；OPcacheError 说明原因。
	OPcache      *OPcache `json:"opcache"`
	OPcacheError string   `json:"opcache_error,omitempty"`
	Pools        []Pool   `json:"pools"`
}

// OPcache 是该版本的 OPcache：其设置以及使用程度。
type OPcache struct {
	// Enabled 对应 opcache.enable；未加载扩展时 Loaded 为 false。
	Loaded  bool `json:"loaded"`
	Enabled bool `json:"enabled"`
	// MemoryMB 对应 opcache.memory_consumption；UsedMB、FreeMB 和
	// WastedMB 是它的细分。
	MemoryMB int     `json:"memory_mb"`
	UsedMB   float64 `json:"used_mb"`
	FreeMB   float64 `json:"free_mb"`
	WastedMB float64 `json:"wasted_mb"`
	// StringsMB 对应 opcache.interned_strings_buffer。
	StringsMB     int     `json:"strings_mb"`
	StringsUsedMB float64 `json:"strings_used_mb"`
	StringsFreeMB float64 `json:"strings_free_mb"`
	// MaxFiles 对应 opcache.max_accelerated_files；PHP 会将它向上取整
	// 到其哈希表的下一个大小，即 MaxCachedKeys。
	MaxFiles           int   `json:"max_files"`
	CachedScripts      int   `json:"cached_scripts"`
	CachedKeys         int   `json:"cached_keys"`
	MaxCachedKeys      int   `json:"max_cached_keys"`
	Hits               int64 `json:"hits"`
	Misses             int64 `json:"misses"`
	OOMRestarts        int   `json:"oom_restarts"`
	HashRestarts       int   `json:"hash_restarts"`
	ManualRestarts     int   `json:"manual_restarts"`
	StartTime          int64 `json:"start_time"`
	ValidateTimestamps bool  `json:"validate_timestamps"`
	RevalidateFreq     int   `json:"revalidate_freq"`
}

// Pool 是某个站点的 PHP-FPM pool：其设置、状态页面以及
// 各 worker 的内存。
type Pool struct {
	Domain      string `json:"domain"`
	PM          string `json:"pm"`
	MaxChildren int    `json:"max_children"`
	// 来自状态页面；计数器从 StartTime 开始累计。
	StartTime  int64 `json:"start_time"`
	Accepted   int   `json:"accepted"`
	MaxReached int   `json:"max_reached"`
	MaxActive  int   `json:"max_active"`
	MaxQueue   int   `json:"max_queue"`
	Active     int   `json:"active"`
	Idle       int   `json:"idle"`
	// 当前运行的 worker 数量及其内存（私有部分，不含它们共享的
	// 如 OPcache 等）。
	Workers  int     `json:"workers"`
	MemoryMB float64 `json:"memory_mb"`
	// 状态页面无应答时 Read 为 false。
	Read bool `json:"read"`
}

var phpUnitRe = regexp.MustCompile(`^php(\d\.\d)-fpm$`)

// PHPVersionOf 返回 PHP-FPM 单元的版本，或 ""。
func PHPVersionOf(unit string) string {
	if m := phpUnitRe.FindStringSubmatch(unit); m != nil {
		return m[1]
	}
	return ""
}

// 探测用 pool 负责回答 agent 的 OPcache 查询：OPcache 的内存属于
// PHP-FPM 主进程，因此只有该主进程的 worker 才能读取它。它以 nobody
// 身份运行，只在被请求时启动 worker，其套接字仅 root 可访问。
const probeDir = "/opt/cpx/php-probe"

// ProbePool 是探测用 pool 的名称（绝不会是有效域名）。
const ProbePool = "cpx_probe"

func probeScript() string { return probeDir + "/opcache.php" }

func probePool(v string) string { return "/etc/php/" + v + "/fpm/pool.d/" + ProbePool + ".conf" }

func probeSocket(v string) string { return "/run/php/" + ProbePool + "-" + v + ".sock" }

func probeScriptContent() []byte {
	return []byte(`<?php // ` + txn.Marker + `. Read by the agent for optimization suggestions; only root can reach it.
header('Content-Type: application/json');
$status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
$config = function_exists('opcache_get_configuration') ? @opcache_get_configuration() : false;
echo json_encode([
    'loaded' => extension_loaded('Zend OPcache'),
    'status' => is_array($status) ? $status : null,
    'directives' => is_array($config) ? ($config['directives'] ?? null) : null,
]);
`)
}

func probePoolContent(v string) []byte {
	return fmt.Appendf(nil, `; %s. Manual changes are overwritten.
; Lets the Cpx agent read OPcache's state for optimization suggestions.
; It starts a worker only when asked and runs nothing else.
[%s]
user = nobody
group = nogroup

listen = %s
listen.owner = root
listen.group = root
listen.mode = 0600

pm = ondemand
pm.max_children = 1
pm.process_idle_timeout = 10s
pm.max_requests = 100

chdir = /
security.limit_extensions = .php
php_admin_value[open_basedir] = %s/
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 32M
php_admin_value[max_execution_time] = 5
`, txn.Marker, ProbePool, probeSocket(v), probeDir)
}

// ensureProbe 在缺少某个版本的探测用 pool 时写入它，并为此
// 重载一次 PHP-FPM。
func (m *Manager) ensureProbe(ctx context.Context, v string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	t := txn.New(m.h)
	err := t.RootDir(probeDir, 0o755, 0, 0)
	if err == nil {
		err = t.WriteFile(probeScript(), probeScriptContent())
	}
	if err == nil {
		err = t.WriteFile(probePool(v), probePoolContent(v))
	}
	if err != nil {
		return errors.Join(err, t.Rollback(context.WithoutCancel(ctx)))
	}
	if !t.Changed {
		return nil
	}
	if out, err := m.h.Run(ctx, host.Command{Name: "php-fpm" + v, Args: []string{"-t"}}); err != nil {
		return errors.Join(fmt.Errorf("PHP-FPM %s rejected the probe pool: %s", v, strings.TrimSpace(out)), t.Rollback(context.WithoutCancel(ctx)))
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "php" + v + "-fpm"}}); err != nil {
		rb := t.Rollback(context.WithoutCancel(ctx))
		_, _ = m.h.Run(context.WithoutCancel(ctx), host.Command{Name: "systemctl", Args: []string{"reload", "php" + v + "-fpm"}})
		return errors.Join(fmt.Errorf("reloading php%s-fpm failed: %w", v, err), rb)
	}
	// 主进程会在重载后稍晚打开新套接字。
	for range 20 {
		if _, err := os.Stat(m.h.Path(probeSocket(v))); err == nil {
			break
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(100 * time.Millisecond):
		}
	}
	return nil
}

// measurePHP 读取运行中的 PHP-FPM 版本。
func (m *Manager) measurePHP(ctx context.Context, unit, v string) (PHPMeasurement, error) {
	if m.sim {
		return demoPHPMeasurement(unit, v, m.now()), nil
	}
	out := PHPMeasurement{Unit: unit, Kind: "php", TakenAt: m.now().UTC(), Version: v, Pools: []Pool{}}
	out.MemoryMB, out.AvailableMB, out.SwapMB, out.SwapUsedMB = readMemory(m.h)
	out.CPUs = countCPUs(m.h)
	out.ProcessesMB = processMemory(m.h)

	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	if err := m.ensureProbe(ctx, v); err != nil {
		out.OPcacheError = err.Error()
	} else {
		cctx, ccancel := context.WithTimeout(ctx, 5*time.Second)
		body, err := monitor.FastCGI(cctx, m.h.Path(probeSocket(v)), probeScript(), "")
		ccancel()
		if err == nil {
			out.OPcache, err = parseOPcache(body)
		}
		if err != nil {
			out.OPcacheError = err.Error()
		}
	}

	memory := poolMemory(m.h)
	for _, p := range readPools(m.h, v) {
		cctx, ccancel := context.WithTimeout(ctx, time.Second)
		st, err := monitor.FetchPoolStatus(cctx, m.h.Path(p.socket))
		ccancel()
		pool := p.Pool
		if err == nil {
			pool.Read = true
			pool.StartTime, pool.Accepted, pool.MaxReached = st.StartTime, st.Accepted, st.MaxReached
			pool.MaxActive, pool.MaxQueue, pool.Active, pool.Idle = st.MaxActive, st.MaxQueue, st.Active, st.Idle
		}
		if mem, ok := memory[pool.Domain]; ok {
			pool.Workers, pool.MemoryMB = mem.workers, round1(mem.mb)
		}
		out.Pools = append(out.Pools, pool)
	}
	return out, nil
}

// parseOPcache 解析探测 pool 的应答。
func parseOPcache(body []byte) (*OPcache, error) {
	var r struct {
		Loaded bool `json:"loaded"`
		Status *struct {
			Enabled bool `json:"opcache_enabled"`
			Memory  struct {
				Used   float64 `json:"used_memory"`
				Free   float64 `json:"free_memory"`
				Wasted float64 `json:"wasted_memory"`
			} `json:"memory_usage"`
			Strings struct {
				Size float64 `json:"buffer_size"`
				Used float64 `json:"used_memory"`
				Free float64 `json:"free_memory"`
			} `json:"interned_strings_usage"`
			Stats struct {
				Scripts        int   `json:"num_cached_scripts"`
				Keys           int   `json:"num_cached_keys"`
				MaxKeys        int   `json:"max_cached_keys"`
				Hits           int64 `json:"hits"`
				Misses         int64 `json:"misses"`
				StartTime      int64 `json:"start_time"`
				OOMRestarts    int   `json:"oom_restarts"`
				HashRestarts   int   `json:"hash_restarts"`
				ManualRestarts int   `json:"manual_restarts"`
			} `json:"opcache_statistics"`
		} `json:"status"`
		Directives map[string]any `json:"directives"`
	}
	if err := json.Unmarshal(bytes.TrimSpace(body), &r); err != nil {
		return nil, errors.New("the probe did not answer with OPcache's state")
	}
	o := &OPcache{Loaded: r.Loaded}
	d := r.Directives
	o.Enabled = truthy(d["opcache.enable"])
	// PHP 以字节报告 memory_consumption，字符串缓冲区则以 MB 为单位。
	if n := number(d["opcache.memory_consumption"]); n > 0 {
		o.MemoryMB = int(n / (1 << 20))
	}
	o.StringsMB = int(number(d["opcache.interned_strings_buffer"]))
	o.MaxFiles = int(number(d["opcache.max_accelerated_files"]))
	o.ValidateTimestamps = truthy(d["opcache.validate_timestamps"])
	o.RevalidateFreq = int(number(d["opcache.revalidate_freq"]))
	if s := r.Status; s != nil {
		o.Enabled = s.Enabled
		mb := func(b float64) float64 { return round1(b / (1 << 20)) }
		o.UsedMB, o.FreeMB, o.WastedMB = mb(s.Memory.Used), mb(s.Memory.Free), mb(s.Memory.Wasted)
		o.StringsUsedMB, o.StringsFreeMB = mb(s.Strings.Used), mb(s.Strings.Free)
		o.CachedScripts, o.CachedKeys, o.MaxCachedKeys = s.Stats.Scripts, s.Stats.Keys, s.Stats.MaxKeys
		o.Hits, o.Misses, o.StartTime = s.Stats.Hits, s.Stats.Misses, s.Stats.StartTime
		o.OOMRestarts, o.HashRestarts, o.ManualRestarts = s.Stats.OOMRestarts, s.Stats.HashRestarts, s.Stats.ManualRestarts
	}
	return o, nil
}

func truthy(v any) bool {
	switch x := v.(type) {
	case bool:
		return x
	case float64:
		return x != 0
	case string:
		return x == "1" || strings.EqualFold(x, "on") || strings.EqualFold(x, "true")
	}
	return false
}

func number(v any) float64 {
	switch x := v.(type) {
	case float64:
		return x
	case string:
		f, _ := strconv.ParseFloat(x, 64)
		return f
	case bool:
		if x {
			return 1
		}
	}
	return 0
}

func round1(f float64) float64 { return float64(int64(f*10+0.5)) / 10 }

type poolFile struct {
	Pool
	socket string
}

// readPools 读取 Cpx 为某个版本写入的各站点 pool。
func readPools(h host.Host, v string) []poolFile {
	files, _ := filepath.Glob(h.Path("/etc/php/" + v + "/fpm/pool.d/*.conf"))
	var out []poolFile
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil || !txn.HasMarker(b) {
			continue
		}
		p := poolFile{Pool: Pool{PM: "ondemand"}}
		for _, line := range strings.Split(string(b), "\n") {
			line = strings.TrimSpace(line)
			if strings.HasPrefix(line, "[") && strings.HasSuffix(line, "]") {
				p.Domain = line[1 : len(line)-1]
				continue
			}
			k, val, ok := strings.Cut(line, "=")
			if !ok {
				continue
			}
			switch k, val = strings.TrimSpace(k), strings.TrimSpace(val); k {
			case "pm":
				p.PM = val
			case "pm.max_children":
				p.MaxChildren, _ = strconv.Atoi(val)
			case "pm.status_listen":
				p.socket = val
			}
		}
		// 站点的 pool 有状态套接字；webmail 和探测用的 pool
		// 则没有。
		if p.Domain == "" || p.socket == "" || strings.ContainsAny(p.Domain, "_/ ") {
			continue
		}
		out = append(out, p)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Domain < out[j].Domain })
	return out
}

type workerMemory struct {
	workers int
	mb      float64
}

// poolMemory 累加每个 pool 各 worker 的私有内存。
func poolMemory(h host.Host) map[string]workerMemory {
	out := map[string]workerMemory{}
	dirs, _ := filepath.Glob(h.Path("/proc/[0-9]*"))
	page := float64(os.Getpagesize())
	for _, dir := range dirs {
		cmd, err := os.ReadFile(filepath.Join(dir, "cmdline"))
		if err != nil {
			continue
		}
		name, ok := strings.CutPrefix(strings.TrimSpace(strings.ReplaceAll(string(cmd), "\x00", " ")), "php-fpm: pool ")
		if !ok {
			continue
		}
		private, ok := privatePages(filepath.Join(dir, "statm"))
		if !ok {
			continue
		}
		w := out[name]
		w.workers++
		w.mb += float64(private) * page / (1 << 20)
		out[name] = w
	}
	return out
}

// privatePages 是进程的常驻内存中不与其他人共享的部分
// （库、OPcache），来自 /proc/<pid>/statm。
func privatePages(statm string) (int64, bool) {
	b, err := os.ReadFile(statm)
	if err != nil {
		return 0, false
	}
	f := strings.Fields(string(b))
	if len(f) < 3 {
		return 0, false
	}
	resident, _ := strconv.ParseInt(f[1], 10, 64)
	shared, _ := strconv.ParseInt(f[2], 10, 64)
	return max(0, resident-shared), true
}

// demoPHPMeasurement 在模拟器中代替 PHP-FPM：OPcache 几乎写满，
// 且某个商店站点的 pool 每晚都会耗尽 worker。
func demoPHPMeasurement(unit, v string, now time.Time) PHPMeasurement {
	hours := float64(now.Unix()%(7*86400)) / 3600
	start := now.Add(-time.Duration(hours*float64(time.Hour)) - 12*24*time.Hour).Unix()
	return PHPMeasurement{
		Unit: unit, Kind: "php", TakenAt: now.UTC(), Version: v, CPUs: 8, MemoryMB: 32096, AvailableMB: 27400, SwapMB: 4096,
		ProcessesMB: map[string]int64{"mysql": 612, "php-fpm": 1180, "redis": 310, "memcached": 0, "postgresql": 240},
		OPcache: &OPcache{
			Loaded: true, Enabled: true, MemoryMB: 128, UsedMB: 121.4, FreeMB: 2.1, WastedMB: 4.5, StringsMB: 16, StringsUsedMB: 15.6, StringsFreeMB: 0.4,
			MaxFiles: 20000, CachedScripts: 9840, CachedKeys: 12210, MaxCachedKeys: 32531, Hits: int64(48000000 + 410000*hours), Misses: int64(90000 + 1200*hours),
			OOMRestarts: 3 + int(hours/48), StartTime: start, ValidateTimestamps: true, RevalidateFreq: 2,
		},
		Pools: []Pool{
			{Domain: "roifex.com", PM: "ondemand", MaxChildren: 10, StartTime: start, Accepted: int(900000 + 5200*hours), MaxReached: 14 + int(hours/12),
				MaxActive: 10, MaxQueue: 23, Active: 4, Idle: 2, Workers: 6, MemoryMB: 384, Read: true},
			{Domain: "cpx.ai", PM: "dynamic", MaxChildren: 20, StartTime: start, Accepted: int(40000 + 210*hours), MaxActive: 3, Active: 0, Idle: 10, Workers: 10, MemoryMB: 420, Read: true},
		},
	}
}
