// Package quota 限制每个托管账户可占用的磁盘空间，使用文件系统自身的用户
// 配额，因此无论数据以何种方式到达（文件管理器、SFTP、PHP、Git），客户都
// 无法写入超出其套餐的量。
//
// 配额对存放 /home 的文件系统开启一次：
//
//   - ext4：安装配额工具，加载内核的 quota_v2 模块（缺少该模块的云内核上
//     使用 linux-modules-extra），/etc/fstab 条目加上
//     usrjquota=aquota.user,jqfmt=vfsv1（旧文件保留为
//     /etc/fstab.before-cpx-quota），文件系统以相同选项重新挂载，quotacheck
//     统计每个用户已有的用量，quotaon 开始强制执行。无需重启，systemd 会在
//     启动时根据 fstab 选项重新开启配额。
//   - XFS：配额只能在文件系统挂载时开启，因此仅当它已带有 uquota/usrquota
//     时才有效。
//   - 其他（btrfs、ZFS、overlay）没有 Cpx 可用的用户配额；面板会把套餐限制
//     保留为警告。
//
// 每个步骤若后续失败都会被撤销，且不支持配额的内核会被记住，以便面板在
// 内核改变之前不再提供该功能。
//
// 限制通过 setquota 设置，仅作为硬块限制：无软限制、无宽限期，因此任何
// 会越过限制的写入都会立即以 "Disk quota exceeded" 失败。用量通过
// repquota 读取。
//
// 试运行会把开关和限制保存在状态文件中，并测量主目录以报告用量。
package quota

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

const (
	// StateFile 记录配额何时开启，或为何无法开启。
	StateFile = "/etc/cpx/quota.json"
	// FstabBackup 是 Cpx 首次修改之前的 /etc/fstab。
	FstabBackup = "/etc/fstab.before-cpx-quota"
	// ModulesFile 在启动时加载配额格式模块。
	ModulesFile = "/etc/modules-load.d/cpx-quota.conf"
	// ext4Options 是开启带日志用户配额的挂载选项。
	ext4Options = "usrjquota=aquota.user,jqfmt=vfsv1"
	// module 是 vfsv1 配额格式对应的内核模块。
	module = "quota_v2"
)

// Status.State 的取值。
const (
	On          = "on"
	Off         = "off"
	Unsupported = "unsupported"
)

// Status.Reason 的原因。
const (
	// ReasonNotEnabled：文件系统可以启用配额；Enable 会开启它。
	ReasonNotEnabled = "not_enabled"
	// ReasonFSType：该文件系统类型没有 Cpx 可用的用户配额。
	ReasonFSType = "fstype"
	// ReasonXFSMount：XFS 在未带 uquota 的情况下挂载；这需要重启。
	ReasonXFSMount = "xfs_mount"
	// ReasonNoFstab：文件系统没有 /etc/fstab 条目来保存这些选项。
	ReasonNoFstab = "no_fstab"
	// ReasonKernel：正在运行的内核没有 quota_v2 模块。
	ReasonKernel = "kernel"
)

// Status 表示账户磁盘限制是否被强制执行。
type Status struct {
	// State 为 on、off（Enable 可开启配额）或 unsupported。
	State string `json:"state"`
	// Reason 是 off 和 unsupported 的稳定代码。
	Reason string `json:"reason,omitempty"`
	// Detail 是出错原因，为英文，用于 unsupported。
	Detail string `json:"detail,omitempty"`
	// Mount 是存放 /home 的文件系统的挂载点。
	Mount  string `json:"mount"`
	Device string `json:"device"`
	FSType string `json:"fstype"`
	// EnabledAt 是 Cpx 开启配额的时间（RFC 3339），若已开启。
	EnabledAt string `json:"enabled_at,omitempty"`
}

// ValidationError 报告一个按给定内容永远不会成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 报告一个合法但在服务器上失败的请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// Manager 开启配额并设置和读取各账户的限制。
type Manager struct {
	h host.Host
	// Dir 是其文件系统承载配额的目录。
	Dir string
	// Fstab 和 Mountinfo 从这些系统路径读取（Fstab 还会被写入）；
	// 测试会将它们指向别处。
	Fstab     string
	Mountinfo string
	mu        sync.Mutex
}

// NewManager 返回一个用于存放 /home 的文件系统的管理器。
func NewManager(h host.Host) *Manager {
	return &Manager{h: h, Dir: "/home", Fstab: "/etc/fstab", Mountinfo: "/proc/self/mountinfo"}
}

func (m *Manager) sim() bool {
	_, ok := m.h.(*host.Simulator)
	return ok
}

type state struct {
	EnabledAt string `json:"enabled_at,omitempty"`
	// Unsupported 和 Detail 记录 Enable 放弃的原因；Kernel 是内核原因所
	// 适用的内核版本。
	Unsupported string `json:"unsupported,omitempty"`
	Detail      string `json:"detail,omitempty"`
	Kernel      string `json:"kernel,omitempty"`
	// Limits 是试运行中各用户以字节计的限制。
	Limits map[string]int64 `json:"limits,omitempty"`
}

func (m *Manager) readState() state {
	var s state
	if b, err := os.ReadFile(m.h.Path(StateFile)); err == nil {
		_ = json.Unmarshal(b, &s)
	}
	return s
}

func (m *Manager) writeState(s state) error {
	b, err := json.MarshalIndent(s, "", "  ")
	if err != nil {
		return err
	}
	p := m.h.Path(StateFile)
	if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
		return err
	}
	tmp := p + ".tmp"
	if err := os.WriteFile(tmp, append(b, '\n'), 0o644); err != nil {
		return err
	}
	return os.Rename(tmp, p)
}

// mount 是 /proc/self/mountinfo 的一行。
type mount struct {
	Point, FSType, Source string
	// Options 是每挂载点和超级块选项的合集。
	Options []string
}

func (mt mount) has(prefixes ...string) bool {
	for _, o := range mt.Options {
		for _, p := range prefixes {
			if o == p || (strings.HasSuffix(p, "=") && strings.HasPrefix(o, p)) {
				return true
			}
		}
	}
	return false
}

// unescapeMount 解码内核和 fstab 在路径中使用的八进制转义（\040 表示空格）。
func unescapeMount(s string) string {
	if !strings.Contains(s, `\`) {
		return s
	}
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+3 < len(s) {
			if n, err := strconv.ParseUint(s[i+1:i+4], 8, 8); err == nil {
				b.WriteByte(byte(n))
				i += 3
				continue
			}
		}
		b.WriteByte(s[i])
	}
	return b.String()
}

// findMount 返回承载 dir 的挂载：dir 位于其下的最长挂载点
// （在那里最后挂载的胜出）。
func findMount(mountinfo, dir string) (mount, bool) {
	var best mount
	found := false
	s := bufio.NewScanner(strings.NewReader(mountinfo))
	for s.Scan() {
		left, right, ok := strings.Cut(s.Text(), " - ")
		if !ok {
			continue
		}
		lf, rf := strings.Fields(left), strings.Fields(right)
		if len(lf) < 6 || len(rf) < 2 {
			continue
		}
		point := unescapeMount(lf[4])
		if point != "/" && dir != point && !strings.HasPrefix(dir, point+"/") {
			continue
		}
		if found && len(point) < len(best.Point) {
			continue
		}
		opts := strings.Split(lf[5], ",")
		if len(rf) >= 3 {
			opts = append(opts, strings.Split(rf[2], ",")...)
		}
		best = mount{Point: point, FSType: rf[0], Source: unescapeMount(rf[1]), Options: opts}
		found = true
	}
	return best, found
}

// fstabWithQuota 返回将 ext4Options 添加到挂载于 point 的条目的 fstab。
// 当该条目已有配额选项时 changed 为 false；当没有条目挂载在那里时
// found 为 false。
func fstabWithQuota(fstab, point string) (out string, changed, found bool) {
	lines := strings.SplitAfter(fstab, "\n")
	for i, line := range lines {
		trimmed := strings.TrimSpace(line)
		if trimmed == "" || strings.HasPrefix(trimmed, "#") {
			continue
		}
		fields := strings.Fields(trimmed)
		if len(fields) < 4 || unescapeMount(fields[1]) != point {
			continue
		}
		found = true
		opts := strings.Split(fields[3], ",")
		for _, o := range opts {
			if o == "usrquota" || o == "quota" || strings.HasPrefix(o, "usrjquota=") {
				return fstab, false, true
			}
		}
		// 原地替换第四个字段，保留该行的间距。
		loc := fieldSpan(line, 3)
		lines[i] = line[:loc[0]] + fields[3] + "," + ext4Options + line[loc[1]:]
		changed = true
	}
	return strings.Join(lines, ""), changed, found
}

var fieldRe = regexp.MustCompile(`\S+`)

// fieldSpan 返回 line 第 n 个（从 0 起）以空白分隔的字段的起止位置。
func fieldSpan(line string, n int) []int {
	all := fieldRe.FindAllStringIndex(line, n+1)
	return all[n]
}

// Status 报告 Dir 所在文件系统上是否强制执行了配额。它不做任何更改。
func (m *Manager) Status(ctx context.Context) (Status, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.status(ctx)
}

func (m *Manager) status(ctx context.Context) (Status, error) {
	st := m.readState()
	if m.sim() {
		out := Status{State: Off, Reason: ReasonNotEnabled, Mount: "/", Device: "/dev/vda1", FSType: "ext4"}
		if st.EnabledAt != "" {
			out.State, out.Reason, out.EnabledAt = On, "", st.EnabledAt
		}
		return out, nil
	}
	info, err := os.ReadFile(m.h.Path(m.Mountinfo))
	if err != nil {
		return Status{}, &OperationError{fmt.Errorf("reading the mount table: %w", err)}
	}
	mt, ok := findMount(string(info), m.Dir)
	if !ok {
		return Status{}, &OperationError{fmt.Errorf("no file system holds %s", m.Dir)}
	}
	out := Status{Mount: mt.Point, Device: mt.Source, FSType: mt.FSType, EnabledAt: st.EnabledAt}
	switch mt.FSType {
	case "ext4", "ext3":
		if st.Unsupported == ReasonKernel && st.Kernel == m.kernel() {
			out.State, out.Reason, out.Detail = Unsupported, ReasonKernel, st.Detail
			return out, nil
		}
		if st.Unsupported == ReasonNoFstab && !m.inFstab(mt.Point) {
			out.State, out.Reason, out.Detail = Unsupported, ReasonNoFstab, st.Detail
			return out, nil
		}
	case "xfs":
		if !mt.has("usrquota", "uquota", "quota") {
			out.State, out.Reason = Unsupported, ReasonXFSMount
			out.Detail = "XFS turns user quotas on only when it is mounted: add uquota to its /etc/fstab options (rootflags=uquota on the kernel command line for /) and restart the server"
			return out, nil
		}
	default:
		out.State, out.Reason = Unsupported, ReasonFSType
		out.Detail = fmt.Sprintf("%s file systems have no user quotas Cpx can use", mt.FSType)
		return out, nil
	}
	if m.quotaOn(ctx, mt.Point) {
		out.State = On
		return out, nil
	}
	out.State, out.Reason = Off, ReasonNotEnabled
	return out, nil
}

func (m *Manager) kernel() string {
	b, _ := os.ReadFile(m.h.Path("/proc/sys/kernel/osrelease"))
	return strings.TrimSpace(string(b))
}

func (m *Manager) inFstab(point string) bool {
	b, err := os.ReadFile(m.h.Path(m.Fstab))
	if err != nil {
		return false
	}
	_, _, found := fstabWithQuota(string(b), point)
	return found
}

func (m *Manager) haveTools() bool {
	for _, t := range []string{"/usr/sbin/setquota", "/usr/sbin/repquota", "/usr/sbin/quotaon", "/usr/sbin/quotacheck"} {
		if _, err := os.Stat(m.h.Path(t)); err != nil {
			return false
		}
	}
	return true
}

// quotaOn 询问 quotaon point 上是否强制执行了用户配额。
func (m *Manager) quotaOn(ctx context.Context, point string) bool {
	if !m.haveTools() {
		return false
	}
	out, err := m.h.Run(ctx, host.Command{Name: "quotaon", Args: []string{"-p", "-u", point}})
	// quotaon -p 在配额开启时以 1 退出，关闭时以 0 退出（它统计启用配额
	// 的文件系统数），所以要读文本判断。
	_ = err
	// 以 uqnoenforce 挂载的 XFS 只统计用量而不强制执行。
	return strings.Contains(out, " is on") && !strings.Contains(out, "(accounting)")
}

var aptEnv = []string{"DEBIAN_FRONTEND=noninteractive"}

func (m *Manager) aptInstall(ctx context.Context, pkgs ...string) error {
	inst := host.Command{Name: "apt-get", Args: append([]string{"install", "-y", "-q", "--no-install-recommends"}, pkgs...), Env: aptEnv}
	if _, err := m.h.Run(ctx, inst); err == nil {
		return nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv}); err != nil {
		return fmt.Errorf("apt-get update failed: %w", err)
	}
	_, err := m.h.Run(ctx, inst)
	return err
}

// kernelSupport 加载配额格式模块，在缺少时安装内核的额外模块。
func (m *Manager) kernelSupport(ctx context.Context) error {
	rel := m.kernel()
	if b, err := os.ReadFile(m.h.Path("/lib/modules/" + rel + "/modules.builtin")); err == nil && strings.Contains(string(b), "/"+module+".ko") {
		return nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "modprobe", Args: []string{module}}); err == nil {
		return nil
	}
	if rel != "" {
		if err := m.aptInstall(ctx, "linux-modules-extra-"+rel); err == nil {
			if _, err := m.h.Run(ctx, host.Command{Name: "modprobe", Args: []string{module}}); err == nil {
				return nil
			}
		}
	}
	return fmt.Errorf("the running kernel (%s) has no %s module for disk quotas", rel, module)
}

// Enable 为 Dir 所在的文件系统开启用户配额。无法启用配额的文件系统会在
// 状态中报告，而不是作为错误；某个步骤失败会撤销之前的步骤。
func (m *Manager) Enable(ctx context.Context) (Status, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	st := m.readState()
	if m.sim() {
		if st.EnabledAt == "" {
			st.EnabledAt = time.Now().UTC().Format(time.RFC3339)
		}
		if err := m.writeState(st); err != nil {
			return Status{}, &OperationError{err}
		}
		return m.status(ctx)
	}
	// 上次发现不合格的内核或 fstab 会再次尝试。
	st.Unsupported, st.Detail, st.Kernel = "", "", ""
	if err := m.writeState(st); err != nil {
		return Status{}, &OperationError{err}
	}
	cur, err := m.status(ctx)
	if err != nil {
		return cur, err
	}
	if cur.State == Unsupported {
		return cur, nil
	}
	if cur.State == On {
		return m.markEnabled(ctx, st)
	}

	if !m.haveTools() {
		if err := m.aptInstall(ctx, "quota"); err != nil {
			return cur, &OperationError{fmt.Errorf("installing the quota tools failed: %w", err)}
		}
	}
	if cur.FSType == "xfs" {
		// 已带配额挂载（状态已检查），所以只缺工具。
		if m.quotaOn(ctx, cur.Mount) {
			return m.markEnabled(ctx, st)
		}
		return cur, &OperationError{fmt.Errorf("XFS on %s is mounted with quotas but quotaon reports them off", cur.Mount)}
	}

	fstabPath := m.h.Path(m.Fstab)
	before, err := os.ReadFile(fstabPath)
	if err != nil {
		return cur, &OperationError{fmt.Errorf("reading %s: %w", m.Fstab, err)}
	}
	after, changed, found := fstabWithQuota(string(before), cur.Mount)
	if !found {
		st.Unsupported, st.Detail = ReasonNoFstab, fmt.Sprintf("%s has no entry for %s, so quota options would not survive a restart", m.Fstab, cur.Mount)
		return m.giveUp(ctx, st)
	}
	if err := m.kernelSupport(ctx); err != nil {
		st.Unsupported, st.Detail, st.Kernel = ReasonKernel, err.Error(), m.kernel()
		return m.giveUp(ctx, st)
	}
	_ = os.MkdirAll(filepath.Dir(m.h.Path(ModulesFile)), 0o755)
	_ = os.WriteFile(m.h.Path(ModulesFile), []byte("# Written by Cpx: the disk quota format, loaded at boot.\n"+module+"\n"), 0o644)

	restore := func() {}
	if changed {
		if _, err := os.Stat(m.h.Path(FstabBackup)); errors.Is(err, fs.ErrNotExist) {
			if err := os.WriteFile(m.h.Path(FstabBackup), before, 0o644); err != nil {
				return cur, &OperationError{fmt.Errorf("keeping a copy of %s: %w", m.Fstab, err)}
			}
		}
		if err := writeKeepingMode(fstabPath, []byte(after)); err != nil {
			return cur, &OperationError{fmt.Errorf("writing %s: %w", m.Fstab, err)}
		}
		restore = func() { _ = writeKeepingMode(fstabPath, before) }
	}
	fail := func(err error) (Status, error) {
		restore()
		return cur, &OperationError{err}
	}

	if !m.mountHasQuota(cur.Mount) {
		if _, err := m.h.Run(ctx, host.Command{Name: "mount", Args: []string{"-o", "remount," + ext4Options, cur.Mount}}); err != nil {
			return fail(fmt.Errorf("remounting %s with quotas failed: %w", cur.Mount, err))
		}
	}
	// -c 写入新的配额文件，-u 针对用户，-m 不重新挂载为只读（文件系统
	// 正在使用中）。
	if _, err := m.h.Run(ctx, host.Command{Name: "quotacheck", Args: []string{"-c", "-u", "-m", cur.Mount}}); err != nil {
		return fail(fmt.Errorf("counting disk usage (quotacheck) failed: %w", err))
	}
	if out, err := m.h.Run(ctx, host.Command{Name: "quotaon", Args: []string{"-u", cur.Mount}}); err != nil {
		if strings.Contains(err.Error()+out, "not supported in kernel") {
			restore()
			st.Unsupported, st.Detail, st.Kernel = ReasonKernel, "the running kernel cannot read the vfsv1 quota format", m.kernel()
			return m.giveUp(ctx, st)
		}
		return fail(fmt.Errorf("turning quotas on failed: %w", err))
	}
	return m.markEnabled(ctx, st)
}

func (m *Manager) mountHasQuota(point string) bool {
	info, err := os.ReadFile(m.h.Path(m.Mountinfo))
	if err != nil {
		return false
	}
	mt, ok := findMount(string(info), point)
	return ok && mt.Point == point && mt.has("usrjquota=", "usrquota", "quota")
}

func (m *Manager) markEnabled(ctx context.Context, st state) (Status, error) {
	if st.EnabledAt == "" {
		st.EnabledAt = time.Now().UTC().Format(time.RFC3339)
	}
	st.Unsupported, st.Detail, st.Kernel = "", "", ""
	if err := m.writeState(st); err != nil {
		return Status{}, &OperationError{err}
	}
	return m.status(ctx)
}

func (m *Manager) giveUp(ctx context.Context, st state) (Status, error) {
	if err := m.writeState(st); err != nil {
		return Status{}, &OperationError{err}
	}
	return m.status(ctx)
}

func writeKeepingMode(path string, data []byte) error {
	mode := os.FileMode(0o644)
	if fi, err := os.Stat(path); err == nil {
		mode = fi.Mode().Perm()
	}
	tmp := path + ".cpx-tmp"
	if err := os.WriteFile(tmp, data, mode); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// Usage 是一个账户在文件系统上的占用量及其限制，单位为字节；
// Limit 为 0 表示没有限制。
type Usage struct {
	Bytes int64 `json:"bytes"`
	Limit int64 `json:"limit"`
}

// UsersSpec 指定账户。
type UsersSpec struct {
	Users []string `json:"users"`
}

const maxUsers = 5000

func validUsers(users []string) error {
	if len(users) > maxUsers {
		return invalid("at most %d accounts at once", maxUsers)
	}
	for _, u := range users {
		if err := site.ValidateUser(u); err != nil {
			return invalid("%s", err.Error())
		}
	}
	return nil
}

// Report 返回每个存在的账户的用量和限制。它要求配额已开启。
func (m *Manager) Report(ctx context.Context, spec UsersSpec) (map[string]Usage, error) {
	if err := validUsers(spec.Users); err != nil {
		return nil, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	out := map[string]Usage{}
	if m.sim() {
		st := m.readState()
		for _, u := range spec.Users {
			out[u] = Usage{Bytes: simUsage(m.h.Path("/home/" + u)), Limit: st.Limits[u]}
		}
		return out, nil
	}
	cur, err := m.status(ctx)
	if err != nil {
		return nil, err
	}
	if cur.State != On {
		return nil, &OperationError{fmt.Errorf("disk quotas are not on for %s", m.Dir)}
	}
	res, err := m.h.Run(ctx, host.Command{Name: "repquota", Args: []string{"-u", "-n", cur.Mount}})
	if err != nil {
		return nil, &OperationError{fmt.Errorf("reading quotas failed: %w", err)}
	}
	byUID := parseRepquota(res)
	for _, u := range spec.Users {
		acct, err := m.h.LookupUser(u)
		if err != nil {
			continue
		}
		out[u] = byUID[acct.UID]
	}
	return out, nil
}

// parseRepquota 读取 `repquota -u -n` 的输出："#UID -- used soft hard
// [grace] files soft hard [grace]"，块以 KiB 计。
func parseRepquota(out string) map[int]Usage {
	res := map[int]Usage{}
	s := bufio.NewScanner(strings.NewReader(out))
	for s.Scan() {
		f := strings.Fields(s.Text())
		if len(f) < 5 || !strings.HasPrefix(f[0], "#") {
			continue
		}
		uid, err := strconv.Atoi(f[0][1:])
		if err != nil {
			continue
		}
		used, err1 := strconv.ParseInt(f[2], 10, 64)
		hard, err2 := strconv.ParseInt(f[4], 10, 64)
		if err1 != nil || err2 != nil {
			continue
		}
		res[uid] = Usage{Bytes: used * 1024, Limit: hard * 1024}
	}
	return res
}

func simUsage(root string) int64 {
	var n int64
	_ = filepath.WalkDir(root, func(_ string, d fs.DirEntry, err error) error {
		if err == nil && !d.IsDir() {
			if fi, err := d.Info(); err == nil {
				n += fi.Size()
			}
		}
		return nil
	})
	return n
}

// LimitsSpec 设置各账户以字节计的限制；0 表示移除限制。
type LimitsSpec struct {
	Limits map[string]int64 `json:"limits"`
}

// SetResult 列出因在服务器上不存在而被跳过的账户。
type SetResult struct {
	Set     int      `json:"set"`
	Missing []string `json:"missing"`
}

// Set 应用硬块限制。限制向上取整到整 KiB，低于 1 KiB 的限制（已无空间的
// 账户）变为 1 KiB，以便仍然表示「已满」而非「无限制」。
func (m *Manager) Set(ctx context.Context, spec LimitsSpec) (SetResult, error) {
	users := make([]string, 0, len(spec.Limits))
	for u, b := range spec.Limits {
		if b < 0 {
			return SetResult{}, invalid("the limit of %s is negative", u)
		}
		users = append(users, u)
	}
	if err := validUsers(users); err != nil {
		return SetResult{}, err
	}
	sort.Strings(users)
	m.mu.Lock()
	defer m.mu.Unlock()
	res := SetResult{Missing: []string{}}
	if m.sim() {
		st := m.readState()
		if st.Limits == nil {
			st.Limits = map[string]int64{}
		}
		for _, u := range users {
			if spec.Limits[u] == 0 {
				delete(st.Limits, u)
			} else {
				st.Limits[u] = spec.Limits[u]
			}
			res.Set++
		}
		if err := m.writeState(st); err != nil {
			return res, &OperationError{err}
		}
		return res, nil
	}
	cur, err := m.status(ctx)
	if err != nil {
		return res, err
	}
	if cur.State != On {
		return res, &OperationError{fmt.Errorf("disk quotas are not on for %s", m.Dir)}
	}
	var batch strings.Builder
	for _, u := range users {
		if _, err := m.h.LookupUser(u); err != nil {
			res.Missing = append(res.Missing, u)
			continue
		}
		fmt.Fprintf(&batch, "%s 0 %d 0 0\n", u, kib(spec.Limits[u]))
		res.Set++
	}
	if res.Set == 0 {
		return res, nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "setquota", Args: []string{"-u", "-b", cur.Mount}, Stdin: []byte(batch.String())}); err != nil {
		return res, &OperationError{fmt.Errorf("setting disk limits failed: %w", err)}
	}
	return res, nil
}

// kib 将字节限制转换为 setquota 的 KiB 块。
func kib(b int64) int64 {
	if b == 0 {
		return 0
	}
	return max(1, (b+1023)/1024)
}
