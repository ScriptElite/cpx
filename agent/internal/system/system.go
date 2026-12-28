// Package system 读取并修改服务器自身的设置：主机名和时区，
// 以及面板展示的机器信息（操作系统、内核、处理器、内存、运行时长）。
//
// 主机名通过 hostnamectl 设置，它会写入 /etc/hostname；
// /etc/hosts 会增加一行 "127.0.1.1 <fqdn> <short>"，使该名称能在本地解析
// （Debian 的惯例）。时区通过 timedatectl 设置，它会让 /etc/localtime
// 指向 /usr/share/zoneinfo。
//
// 试运行会报告一台固定且合理的机器，但会记住运行期间设置的主机名
// 或时区（位于模拟根目录下的 /etc/hostname 和 /etc/timezone 中）。
package system

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"slices"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/hostname"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	hostsFile    = "/etc/hosts"
	hostnameFile = "/etc/hostname"
	timezoneFile = "/etc/timezone"
	localtime    = "/etc/localtime"
	// ZoneInfo 保存时区数据库（tzdata）。
	ZoneInfo = "/usr/share/zoneinfo"
)

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个在服务器上执行失败的合法请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) {
		return err
	}
	return &OperationError{err}
}

// Info 描述机器信息。
type Info struct {
	Hostname      string `json:"hostname"`
	FQDN          string `json:"fqdn,omitempty"`
	OS            string `json:"os"`
	Kernel        string `json:"kernel"`
	CPUs          int    `json:"cpus"`
	MemoryBytes   int64  `json:"memory_bytes"`
	Timezone      string `json:"timezone"`
	UptimeSeconds int64  `json:"uptime_seconds"`
}

// Manager 读取并修改服务器的设置。
type Manager struct {
	h       host.Host
	started time.Time
	mu      sync.Mutex
}

// NewManager 返回一个 manager。
func NewManager(h host.Host) *Manager { return &Manager{h: h, started: time.Now()} }

func (m *Manager) sim() bool {
	_, ok := m.h.(*host.Simulator)
	return ok
}

// 试运行报告的内容。
const (
	simHostname = "srv-sh-01.cpx.test"
	simOS       = "Ubuntu 24.04.3 LTS"
	simKernel   = "6.8.0-85-generic"
	simCPUs     = 8
	simMemory   = 32 << 30
	simTimezone = "Asia/Shanghai"
	// simUptime 是模拟服务器在 agent 启动前已运行的时长：
	// 12 天 5 小时。
	simUptime = 12*24*3600 + 5*3600
)

// simZones 是试运行提供的时区。
var simZones = []string{"America/New_York", "Asia/Dubai", "Asia/Tokyo", "Europe/Berlin", "Asia/Shanghai", "Europe/London", "UTC"}

// Info 报告机器信息。
func (m *Manager) Info() Info {
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.sim() {
		name := readLine(m.h.Path(hostnameFile))
		if name == "" {
			name = simHostname
		}
		tz := readLine(m.h.Path(timezoneFile))
		if tz == "" {
			tz = simTimezone
		}
		in := Info{Hostname: name, OS: simOS, Kernel: simKernel, CPUs: simCPUs, MemoryBytes: simMemory, Timezone: tz,
			UptimeSeconds: simUptime + int64(time.Since(m.started).Seconds())}
		if strings.Contains(name, ".") {
			in.FQDN = name
		}
		return in
	}
	in := Info{CPUs: runtime.NumCPU(), Timezone: m.timezone()}
	in.Hostname, _ = os.Hostname()
	if in.Hostname == "" {
		in.Hostname = readLine(m.h.Path(hostnameFile))
	}
	in.FQDN = m.fqdn(in.Hostname)
	in.OS = osRelease(m.h.Path("/etc/os-release"))
	in.Kernel = readLine(m.h.Path("/proc/sys/kernel/osrelease"))
	in.MemoryBytes = memTotal(m.h.Path("/proc/meminfo"))
	if f := strings.Fields(readLine(m.h.Path("/proc/uptime"))); len(f) > 0 {
		if s, err := strconv.ParseFloat(f[0], 64); err == nil {
			in.UptimeSeconds = int64(s)
		}
	}
	return in
}

// fqdn 是主机的完整名称：主机名本身带点时就用它，
// 否则用 /etc/hosts 为其提供的第一个带点名称。
func (m *Manager) fqdn(name string) string {
	if strings.Contains(name, ".") {
		return name
	}
	data, err := os.ReadFile(m.h.Path(hostsFile))
	if err != nil || name == "" {
		return ""
	}
	for _, line := range strings.Split(string(data), "\n") {
		line, _, _ = strings.Cut(line, "#")
		f := strings.Fields(line)
		if len(f) < 2 {
			continue
		}
		names := f[1:]
		has := false
		for _, n := range names {
			has = has || n == name
		}
		if !has {
			continue
		}
		for _, n := range names {
			if strings.HasPrefix(n, name+".") {
				return n
			}
		}
	}
	return ""
}

// timezone 是系统的时区：优先看 /etc/localtime 指向的位置，
// 其次是 /etc/timezone，最后是 UTC。
func (m *Manager) timezone() string {
	if target, err := os.Readlink(m.h.Path(localtime)); err == nil {
		if _, zone, ok := strings.Cut(target, "zoneinfo/"); ok && validZoneName(zone) {
			return zone
		}
	}
	if tz := readLine(m.h.Path(timezoneFile)); validZoneName(tz) {
		return tz
	}
	return "UTC"
}

// readLine 返回文件的第一行，并去除首尾空白。
func readLine(p string) string {
	data, err := os.ReadFile(p)
	if err != nil {
		return ""
	}
	line, _, _ := strings.Cut(string(data), "\n")
	return strings.TrimSpace(line)
}

// osRelease 读取 os-release(5) 中的 PRETTY_NAME，不执行它。
func osRelease(p string) string {
	f, err := os.Open(p)
	if err != nil {
		return ""
	}
	defer f.Close()
	s := bufio.NewScanner(f)
	for s.Scan() {
		v, ok := strings.CutPrefix(strings.TrimSpace(s.Text()), "PRETTY_NAME=")
		if !ok {
			continue
		}
		if len(v) >= 2 && (v[0] == '"' || v[0] == '\'') && v[len(v)-1] == v[0] {
			v = v[1 : len(v)-1]
		}
		return strings.NewReplacer(`\"`, `"`, `\\`, `\`, `\$`, `$`, "\\`", "`").Replace(v)
	}
	return ""
}

// memTotal 从 /proc/meminfo 读取 MemTotal，单位为字节。
func memTotal(p string) int64 {
	data, err := os.ReadFile(p)
	if err != nil {
		return 0
	}
	for _, line := range strings.Split(string(data), "\n") {
		if rest, ok := strings.CutPrefix(line, "MemTotal:"); ok {
			f := strings.Fields(rest)
			if len(f) > 0 {
				kb, _ := strconv.ParseInt(f[0], 10, 64)
				return kb * 1024
			}
		}
	}
	return 0
}

var labelRe = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)

// ValidateHostname 检查主机名：可以是完整名称如
// srv1.example.com，也可以是单个标签如 srv1。
func ValidateHostname(name string) error {
	if strings.Contains(name, ".") {
		if err := hostname.Validate(name); err != nil {
			return invalid("%s", strings.Replace(err.Error(), "domain", "host name", 1))
		}
		return nil
	}
	if !labelRe.MatchString(name) {
		return invalid("host name %q may contain only a-z, 0-9 and - (1-63 characters, not starting or ending with -)", name)
	}
	return nil
}

// HostnameSpec 用于设置主机名。
type HostnameSpec struct {
	Hostname string `json:"hostname"`
}

// SetHostname 设置主机名及其 /etc/hosts 行。若 hostnamectl 失败，
// 则把 /etc/hosts 恢复原状。
func (m *Manager) SetHostname(ctx context.Context, spec HostnameSpec) (map[string]string, error) {
	name := strings.TrimSuffix(strings.ToLower(strings.TrimSpace(spec.Hostname)), ".")
	if err := ValidateHostname(name); err != nil {
		return nil, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if err := m.setHostname(ctx, name); err != nil {
		return nil, opError(err)
	}
	return map[string]string{"hostname": name}, nil
}

func (m *Manager) setHostname(ctx context.Context, name string) (err error) {
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
				err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
			}
		}
	}()
	old, err := os.ReadFile(m.h.Path(hostsFile))
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if hosts := HostsWithName(string(old), name); hosts != string(old) {
		if err := t.WriteOwned(hostsFile, []byte(hosts), 0o644, 0, 0); err != nil {
			return err
		}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "hostnamectl", Args: []string{"set-hostname", name}}); err != nil {
		return fmt.Errorf("setting the host name failed: %w", err)
	}
	if m.sim() {
		// 在真实服务器上由 hostnamectl 完成。
		return os.WriteFile(m.h.Path(hostnameFile), []byte(name+"\n"), 0o644)
	}
	return nil
}

// HostsWithName 返回一个 hosts（/etc/hosts）内容，其 127.0.1.1 行
// 指向该主机："127.0.1.1 <fqdn> <short>"，若为单个标签则为
// "127.0.1.1 <name>"。已有的 127.0.1.1 行会被替换，否则该行
// 插到 localhost 行之后（或最前面）。
func HostsWithName(hosts, name string) string {
	entry := "127.0.1.1\t" + name
	if short, _, ok := strings.Cut(name, "."); ok {
		entry += " " + short
	}
	var lines, out []string
	if hosts != "" {
		lines = strings.Split(strings.TrimRight(hosts, "\n"), "\n")
	}
	replaced := false
	for _, line := range lines {
		if f := strings.Fields(line); len(f) > 0 && f[0] == "127.0.1.1" {
			if !replaced {
				out, replaced = append(out, entry), true
			}
			continue
		}
		out = append(out, line)
	}
	if !replaced {
		at := 0
		for i, line := range out {
			if f := strings.Fields(line); len(f) > 1 && f[0] == "127.0.0.1" {
				at = i + 1
				break
			}
		}
		out = slices.Insert(out, at, entry)
	}
	return strings.Join(out, "\n") + "\n"
}

// TimezoneSpec 用于设置时区。
type TimezoneSpec struct {
	Timezone string `json:"timezone"`
}

var zoneRe = regexp.MustCompile(`^[A-Za-z0-9_+-]+(/[A-Za-z0-9_+-]+)*$`)

func validZoneName(tz string) bool {
	return len(tz) <= 100 && zoneRe.MatchString(tz) && !strings.Contains(tz, "..")
}

// SetTimezone 设置系统的时区。
func (m *Manager) SetTimezone(ctx context.Context, spec TimezoneSpec) (map[string]string, error) {
	tz := strings.TrimSpace(spec.Timezone)
	if !validZoneName(tz) {
		return nil, invalid("time zone %q is not a valid name such as Asia/Shanghai", tz)
	}
	if !m.zoneExists(tz) {
		return nil, invalid("time zone %s is unknown", tz)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if _, err := m.h.Run(ctx, host.Command{Name: "timedatectl", Args: []string{"set-timezone", tz}}); err != nil {
		return nil, opError(fmt.Errorf("setting the time zone failed: %w", err))
	}
	if m.sim() {
		// 在真实服务器上由 timedatectl 完成。
		if err := os.MkdirAll(filepath.Dir(m.h.Path(timezoneFile)), 0o755); err != nil {
			return nil, opError(err)
		}
		if err := os.WriteFile(m.h.Path(timezoneFile), []byte(tz+"\n"), 0o644); err != nil {
			return nil, opError(err)
		}
	}
	return map[string]string{"timezone": tz}, nil
}

// zoneExists 报告时区数据库中是否存在 tz 的 TZif 文件。
// 没有数据库的试运行则使用已知的 simZones。
func (m *Manager) zoneExists(tz string) bool {
	if _, err := os.Stat(m.h.Path(ZoneInfo)); err != nil && m.sim() {
		return slices.Contains(simZones, tz)
	}
	f, err := os.Open(m.h.Path(ZoneInfo + "/" + tz))
	if err != nil {
		return false
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() {
		return false
	}
	magic := make([]byte, 4)
	n, _ := f.Read(magic)
	return n == 4 && string(magic) == "TZif"
}

// zoneAreas 是时区数据库中存放 Area/Location 名称的顶层目录；
// 其他目录存放旧别名（US/Eastern、Etc/GMT+3）或副本（posix/、right/）。
var zoneAreas = []string{"Africa", "America", "Antarctica", "Arctic", "Asia", "Atlantic", "Australia", "Europe", "Indian", "Pacific"}

// Timezones 列出服务器已知的时区，已排序，包含 UTC。
func (m *Manager) Timezones() ([]string, error) {
	root := m.h.Path(ZoneInfo)
	if _, err := os.Stat(root); err != nil {
		if m.sim() {
			return append([]string(nil), simZones...), nil
		}
		return nil, opError(fmt.Errorf("the time zone database is missing (%s): %w", ZoneInfo, err))
	}
	out := []string{"UTC"}
	for _, area := range zoneAreas {
		_ = filepath.WalkDir(filepath.Join(root, area), func(p string, d fs.DirEntry, err error) error {
			if err != nil {
				return nil
			}
			if d.IsDir() {
				return nil
			}
			rel, err := filepath.Rel(root, p)
			if err != nil {
				return nil
			}
			rel = filepath.ToSlash(rel)
			if !validZoneName(rel) || !strings.Contains(rel, "/") {
				return nil
			}
			fi, err := os.Stat(p)
			if err != nil || !fi.Mode().IsRegular() {
				return nil
			}
			out = append(out, rel)
			return nil
		})
	}
	sort.Strings(out)
	return out, nil
}
