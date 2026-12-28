package component

// 系统软件包（软件管理 → Ubuntu 更新）：即
// 有新版本的 apt 软件包，可一次性全部升级或逐个升级，
// 还包括 Ubuntu 的自动安全更新，以及某些升级所要求的
// 重启。
//
// "update all" 安装的内容与 "apt upgrade" 相同：即 apt 在
// 不移除软件包的前提下能完成的每个升级，以及它们所需的
// 新软件包（如新内核）。Cpx 在更新时从不移除软件包：
// 若某个选择只有移除其他内容才能安装，则会被拒绝。
// 被保持的软件包（apt-mark hold）不处理，Ubuntu 仍在
// 分阶段推送的更新也不处理。服务器上被修改过的
// 配置文件会保留。当升级涉及 Cpx 组件（Nginx、某个
// PHP 版本、某个数据库服务器……）时，Cpx 会再次写入其配置、
// 重启并检查，与组件自身的更新流程相同。
//
// 该列表通过 "apt-get -s" 计算得出（不会安装任何内容），
// 并保存在 packages.json 中；当 dpkg 状态或软件包列表
// 变化时会重新计算，因此由 unattended-upgrades
// 或手动安装的升级无需检查就会显示出来。

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/aptcache"
	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	packagesFile = stateDir + "/packages.json"

	dpkgStatus        = "/var/lib/dpkg/status"
	aptLists          = "/var/lib/apt/lists"
	updateStamp       = "/var/lib/apt/periodic/update-success-stamp"
	unattendedStamp   = "/var/lib/apt/periodic/unattended-upgrades-stamp"
	rebootRequired    = "/run/reboot-required"
	rebootPackages    = "/run/reboot-required.pkgs"
	shutdownScheduled = "/run/systemd/shutdown/scheduled"
	// AutoUpgradesFile 是 Ubuntu（dpkg-reconfigure
	// unattended-upgrades）开关自动更新的位置。
	AutoUpgradesFile = "/etc/apt/apt.conf.d/20auto-upgrades"

	// packagesBusy 是软件包升级的忙碌键。
	packagesBusy = "packages"
	maxPackages  = 500
)

// pkgRe 是 Debian 软件包名，可带架构后缀。
var pkgRe = regexp.MustCompile(`^[a-z0-9][a-z0-9+.-]{0,99}(:[a-z0-9]{1,16})?$`)

// upgradeOpts 从不询问，保留服务器上被修改过的配置文件，
// 并等待 unattended-upgrades 释放锁。
var upgradeOpts = []string{"-y", "-q", "-o", "DPkg::Lock::Timeout=600", "-o", "Dpkg::Options::=--force-confdef", "-o", "Dpkg::Options::=--force-confold"}

// Package 是有更新版本的已安装软件包，或是升级带来的新软件包。
// 随升级一同安装的。
type Package struct {
	aptcache.Change
	// New 标记升级带来的软件包（如新内核的镜像）；
	// 它随升级一同安装，不能单独选择。
	New bool `json:"new,omitempty"`
	// 被保持的软件包（apt-mark hold）永不会被升级；KeptBack 的
	// 因为 apt 需要改动更多内容而被排除在 "update all" 之外
	// （它们可以单独选择）；Phased 是 Ubuntu 仍在分阶段
	// 逐步推送、目前在此服务器上暂缓的更新。
	Held     bool `json:"held,omitempty"`
	KeptBack bool `json:"kept_back,omitempty"`
	Phased   bool `json:"phased,omitempty"`
	// Component 是该软件包所属的 Cpx 组件。
	Component string `json:"component,omitempty"`
}

func (p Package) selectable() bool { return !p.New && !p.Held && !p.Phased }

// Reboot 表示服务器是否需要重启才能使升级生效
// （如新内核或 C 库），以及从面板
// 发起的重启。
type Reboot struct {
	Required bool `json:"required"`
	// Since 是第一个软件包要求重启的时间，Packages 是提出要求的软件包。
	Since    string   `json:"since,omitempty"`
	Packages []string `json:"packages,omitempty"`
	// Scheduled 是使用 Reboot 发起的重启的执行时间。
	Scheduled string `json:"scheduled,omitempty"`
}

// AutoUpdates 是 Ubuntu unattended-upgrades 的状态。
type AutoUpdates struct {
	Installed bool `json:"installed"`
	Enabled   bool `json:"enabled"`
	// SecurityOnly 是 Ubuntu 的默认值：仅允许安全源（以及
	// 发行版自身）。
	SecurityOnly bool `json:"security_only"`
	// Reboot 对应 Unattended-Upgrade::Automatic-Reboot（默认关闭）。
	Reboot  bool   `json:"reboot"`
	LastRun string `json:"last_run,omitempty"`
}

// Packages 是该页面的状态。
type Packages struct {
	Packages []Package `json:"packages"`
	// CheckedAt 是软件包列表上次刷新的时间，由
	// component.check 或 Ubuntu 自身的每日 apt 任务触发。
	CheckedAt string      `json:"checked_at,omitempty"`
	Reboot    Reboot      `json:"reboot"`
	Auto      AutoUpdates `json:"auto"`
	// 升级运行时 Busy 为 true。
	Busy bool `json:"busy,omitempty"`
}

type packagesState struct {
	Packages []Package `json:"packages"`
	// Key 是 dpkg 的状态以及得出该列表所依据的
	// 软件包列表。
	Key       string `json:"key"`
	CheckedAt string `json:"checked_at,omitempty"`
}

// Packages 列出有更新的软件包、重启提示以及
// 自动更新设置。不改变任何内容。
func (m *Manager) Packages(ctx context.Context) (Packages, error) {
	m.mu.Lock()
	busy := m.busy[packagesBusy] != ""
	m.mu.Unlock()
	st := m.loadPackages()
	if !busy && st.Key != m.packagesKey() {
		fresh, err := m.computePackages(ctx)
		if err != nil {
			return Packages{}, opError(err)
		}
		fresh.CheckedAt = st.CheckedAt
		st = fresh
		_ = m.savePackages(st)
	}
	out := Packages{Packages: st.Packages, CheckedAt: st.CheckedAt, Busy: busy}
	if out.Packages == nil {
		out.Packages = []Package{}
	}
	if t := m.mtime(updateStamp); t.After(m.parseTime(out.CheckedAt)) {
		out.CheckedAt = t.UTC().Format(time.RFC3339)
	}
	out.Reboot = m.rebootState()
	out.Auto = m.autoUpdates(ctx)
	return out, nil
}

// refreshPackages 在软件包列表刷新后
// 重新计算列表（component.check）。
func (m *Manager) refreshPackages(ctx context.Context) {
	st, err := m.computePackages(ctx)
	if err != nil {
		return
	}
	st.CheckedAt = m.now().UTC().Format(time.RFC3339)
	_ = m.savePackages(st)
}

// computePackages 询问 apt "update all" 会做什么，以及
// 会排除什么。
func (m *Manager) computePackages(ctx context.Context) (packagesState, error) {
	key := m.packagesKey()
	plan, err := m.simulate(ctx, []string{"upgrade", "--with-new-pkgs"})
	if err != nil {
		return packagesState{}, err
	}
	held := map[string]bool{}
	for _, p := range m.held(ctx) {
		held[p] = true
	}
	var rows []Package
	seen := map[string]bool{}
	for _, c := range plan.Changes {
		seen[c.Name] = true
		rows = append(rows, Package{Change: c, New: c.Installed == ""})
	}
	// "update all" 排除的内容，附带 apt-cache 已知的版本。
	var rest []string
	kept := map[string]bool{}
	phased := map[string]bool{}
	for _, n := range plan.KeptBack {
		kept[n] = true
		rest = append(rest, n)
	}
	for _, n := range plan.Phased {
		phased[n] = true
		rest = append(rest, n)
	}
	for n := range held {
		rest = append(rest, n)
	}
	sort.Strings(rest)
	rest = slices.Compact(rest)
	if len(rest) > 0 {
		policy := m.policy(ctx, rest)
		for _, n := range rest {
			c, ok := policy[n]
			if seen[n] || !ok || c.Installed == "" || c.Version == c.Installed {
				continue
			}
			seen[n] = true
			rows = append(rows, Package{
				Change:   aptcache.Change{Name: n, Installed: c.Installed, Version: c.Version, Origin: c.From, Security: c.Security},
				Held:     held[n],
				KeptBack: kept[n] && !held[n],
				Phased:   phased[n] && !held[n],
			})
		}
	}
	names := make([]string, len(rows))
	for i, r := range rows {
		names[i] = r.Name
	}
	owners := m.owners(ctx, names)
	for i := range rows {
		rows[i].Component = owners[rows[i].Name]
	}
	sort.Slice(rows, func(i, j int) bool { return rows[i].Name < rows[j].Name })
	return packagesState{Packages: rows, Key: key}, nil
}

// simulate 使用 args 运行 "apt-get -s"；不会安装任何内容。
func (m *Manager) simulate(ctx context.Context, args []string) (aptcache.Plan, error) {
	if m.sim {
		return aptcache.Simulation(m.simUpgrade(args)), nil
	}
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	out, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: append([]string{"-s", "-q", "-o", "Debug::NoLocking=1"}, args...), Env: aptEnv})
	if err != nil {
		return aptcache.Plan{}, fmt.Errorf("apt-get could not work out the upgrades: %w", err)
	}
	return aptcache.Simulation(out), nil
}

// held 列出被保持的软件包。
func (m *Manager) held(ctx context.Context) []string {
	if m.sim {
		return []string{"cloud-init"}
	}
	out, _ := m.h.Run(ctx, host.Command{Name: "apt-mark", Args: []string{"showhold"}})
	return strings.Fields(out)
}

// policy 是这些软件包的 apt-cache policy。
func (m *Manager) policy(ctx context.Context, pkgs []string) map[string]aptcache.Candidate {
	if m.sim {
		out := map[string]aptcache.Candidate{}
		done := m.simUpgraded()
		for _, p := range pkgs {
			if v, ok := simHeld[p]; ok {
				out[p] = v
			}
			for _, u := range simPackageUpdates {
				if u.name == p && !done[p] {
					out[p] = aptcache.Candidate{Installed: u.from, Version: u.to, From: "archive.ubuntu.com/ubuntu", Security: u.security}
				}
			}
		}
		return out
	}
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	res, _ := m.h.Run(ctx, host.Command{Name: "apt-cache", Args: append([]string{"policy"}, pkgs...)})
	return aptcache.Policy(res)
}

// owners 将软件包映射到其所属的已安装 Cpx 组件：
// 组件自身的一个软件包，或来自同一源码构建的软件包
// （php8.4-common 随 php8.4-fpm 安装，mysql-server-8.0 随
// mysql-server 安装）。
func (m *Manager) owners(ctx context.Context, pkgs []string) map[string]string {
	byName := map[string]string{}
	ids := make([]string, 0, len(m.comps))
	for id := range m.comps {
		ids = append(ids, id)
	}
	sort.Strings(ids)
	for _, id := range ids {
		c := m.comps[id]
		if !c.isInstalled(m) {
			continue
		}
		for _, p := range m.ownPackages(c) {
			if _, ok := byName[p]; !ok {
				byName[p] = id
			}
		}
	}
	all := append(slices.Clone(pkgs), mapKeys(byName)...)
	src := m.sources(ctx, all)
	bySource := map[string][]string{}
	for p, id := range byName {
		if s := src[p]; s != "" && !slices.Contains(bySource[s], id) {
			bySource[s] = append(bySource[s], id)
		}
	}
	out := map[string]string{}
	for _, p := range pkgs {
		if id, ok := byName[p]; ok {
			out[p] = id
		} else if ids := bySource[src[p]]; len(ids) == 1 {
			out[p] = ids[0]
		}
	}
	return out
}

// ownPackages 是组件安装的 apt 软件包。
func (m *Manager) ownPackages(c *component) []string {
	pkgs := c.allPackages(m)
	if c.versionPkg != "" {
		pkgs = append(pkgs, c.versionPkg)
	}
	if c.id == "postgresql" {
		if v := m.db.PGVersion(); v != "" {
			pkgs = append(pkgs, "postgresql-"+v, "postgresql-client-"+v)
		}
		pkgs = append(pkgs, m.db.ExtensionPackages()...)
	}
	return pkgs
}

// sources 返回每个软件包所依据的源码包。
func (m *Manager) sources(ctx context.Context, pkgs []string) map[string]string {
	out := map[string]string{}
	if len(pkgs) == 0 {
		return out
	}
	if m.sim {
		for _, p := range pkgs {
			out[p] = p
			if v, _, ok := strings.Cut(p, "-"); ok && phpBinary.MatchString(v) {
				out[p] = v
			}
			if base, ok := strings.CutSuffix(p, "-common"); ok {
				out[p] = base
			}
		}
		return out
	}
	res, _ := m.h.Run(ctx, host.Command{Name: "dpkg-query", Args: append([]string{"-W", "-f=${Package}\t${source:Package}\n"}, pkgs...)})
	s := bufio.NewScanner(strings.NewReader(res))
	for s.Scan() {
		if name, source, ok := strings.Cut(s.Text(), "\t"); ok && source != "" {
			out[name] = source
		}
	}
	return out
}

var phpBinary = regexp.MustCompile(`^php\d\.\d$`)

func mapKeys(m map[string]string) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// packagesKey 在安装软件包或刷新软件包列表时
// 发生变化。
func (m *Manager) packagesKey() string {
	return fmt.Sprintf("%d/%d", m.mtime(dpkgStatus).UnixNano(), m.mtime(aptLists).UnixNano())
}

func (m *Manager) mtime(abs string) time.Time {
	fi, err := os.Stat(m.h.Path(abs))
	if err != nil {
		return time.Time{}
	}
	return fi.ModTime()
}

func (m *Manager) parseTime(s string) time.Time {
	t, _ := time.Parse(time.RFC3339, s)
	return t
}

func (m *Manager) loadPackages() packagesState {
	var st packagesState
	if data, err := os.ReadFile(m.h.Path(packagesFile)); err == nil {
		_ = json.Unmarshal(data, &st)
	}
	return st
}

func (m *Manager) savePackages(st packagesState) error {
	if err := os.MkdirAll(m.h.Path(stateDir), 0o755); err != nil {
		return err
	}
	data, _ := json.MarshalIndent(st, "", "  ")
	return os.WriteFile(m.h.Path(packagesFile), data, 0o644)
}

// rebootState 读取 Ubuntu 的重启提示以及 systemd
// 已计划的重启。
func (m *Manager) rebootState() Reboot {
	var r Reboot
	if t := m.mtime(rebootRequired); !t.IsZero() {
		r.Required = true
		r.Since = t.UTC().Format(time.RFC3339)
		if data, err := os.ReadFile(m.h.Path(rebootPackages)); err == nil {
			for _, p := range strings.Fields(string(data)) {
				if !slices.Contains(r.Packages, p) {
					r.Packages = append(r.Packages, p)
				}
			}
		}
	}
	if data, err := os.ReadFile(m.h.Path(shutdownScheduled)); err == nil {
		var usec int64
		reboot := false
		for _, line := range strings.Split(string(data), "\n") {
			if v, ok := strings.CutPrefix(line, "USEC="); ok {
				usec, _ = strconv.ParseInt(strings.TrimSpace(v), 10, 64)
			}
			if strings.TrimSpace(line) == "MODE=reboot" {
				reboot = true
			}
		}
		if reboot && usec > 0 {
			r.Scheduled = time.UnixMicro(usec).UTC().Format(time.RFC3339)
		}
	}
	return r
}

// autoUpdates 读取 unattended-upgrades 的实际生效设置。
func (m *Manager) autoUpdates(ctx context.Context) AutoUpdates {
	var dump string
	a := AutoUpdates{}
	if m.sim {
		a.Installed = true
		data, err := os.ReadFile(m.h.Path(AutoUpgradesFile))
		if err != nil {
			data = autoUpgradesConf(true)
		}
		dump = string(data) + simUnattendedDefaults
		if t := m.mtime(unattendedStamp); !t.IsZero() {
			a.LastRun = t.UTC().Format(time.RFC3339)
		} else {
			a.LastRun = m.now().Add(-3 * time.Hour).UTC().Format(time.RFC3339)
		}
	} else {
		a.Installed = m.packageInstalled(ctx, "unattended-upgrades")
		dump, _ = m.h.Run(ctx, host.Command{Name: "apt-config", Args: []string{"dump"}})
		if t := m.mtime(unattendedStamp); !t.IsZero() {
			a.LastRun = t.UTC().Format(time.RFC3339)
		}
	}
	conf := aptConfig(dump)
	a.Enabled = a.Installed && conf.on("APT::Periodic::Update-Package-Lists") && conf.on("APT::Periodic::Unattended-Upgrade")
	a.Reboot = conf.on("Unattended-Upgrade::Automatic-Reboot")
	a.SecurityOnly = true
	for _, o := range conf["Unattended-Upgrade::Allowed-Origins::"] {
		suite := o[strings.LastIndexByte(o, ':')+1:]
		if strings.Contains(suite, "-") && !strings.HasSuffix(suite, "-security") {
			a.SecurityOnly = false
		}
	}
	for _, o := range conf["Unattended-Upgrade::Origins-Pattern::"] {
		if !strings.Contains(o, "security") {
			a.SecurityOnly = false
		}
	}
	return a
}

// simUnattendedDefaults 是 Ubuntu 的 50unattended-upgrades 所设置的内容。
const simUnattendedDefaults = `Unattended-Upgrade::Allowed-Origins:: "${distro_id}:${distro_codename}";
Unattended-Upgrade::Allowed-Origins:: "${distro_id}:${distro_codename}-security";
Unattended-Upgrade::Allowed-Origins:: "${distro_id}ESMApps:${distro_codename}-apps-security";
Unattended-Upgrade::Allowed-Origins:: "${distro_id}ESM:${distro_codename}-infra-security";
`

// aptConf 按名称保存 "apt-config dump" 的值；列表会重复名称。
type aptConf map[string][]string

var aptConfRe = regexp.MustCompile(`^\s*([A-Za-z0-9:_.-]+)\s+"([^"]*)";`)

func aptConfig(dump string) aptConf {
	c := aptConf{}
	for _, line := range strings.Split(dump, "\n") {
		if m := aptConfRe.FindStringSubmatch(line); m != nil {
			c[m[1]] = append(c[m[1]], m[2])
		}
	}
	return c
}

// on 按 apt 的方式读取布尔值或周期值：最后一个
// 生效，且 "0"、"false"、"no" 和 "off" 表示关闭。
func (c aptConf) on(name string) bool {
	v := c[name]
	if len(v) == 0 {
		return false
	}
	switch strings.ToLower(v[len(v)-1]) {
	case "", "0", "false", "no", "off":
		return false
	}
	return true
}

func autoUpgradesConf(on bool) []byte {
	v := "0"
	if on {
		v = "1"
	}
	return []byte("APT::Periodic::Update-Package-Lists \"" + v + "\";\nAPT::Periodic::Unattended-Upgrade \"" + v + "\";\n")
}

// UpgradeSpec 请求升级软件包。
type UpgradeSpec struct {
	// Run 指定进度写入的日志（component.run.read）。
	Run string `json:"run"`
	// Packages 是要升级的软件包；为空时升级
	// "update all" 提供的全部内容。
	Packages []string `json:"packages,omitempty"`
}

// UpgradePackages 安装较新版本，然后检查该升级涉及的
// Cpx 组件。
func (m *Manager) UpgradePackages(ctx context.Context, spec UpgradeSpec) (Packages, error) {
	if !runRe.MatchString(spec.Run) {
		return Packages{}, invalid("run %q must be 1-64 letters, digits, - or _", spec.Run)
	}
	if len(spec.Packages) > maxPackages {
		return Packages{}, invalid("at most %d packages can be upgraded at once", maxPackages)
	}
	for _, p := range spec.Packages {
		if !pkgRe.MatchString(p) {
			return Packages{}, invalid("package name %q is not valid", p)
		}
	}
	if !m.op.TryLock() {
		return Packages{}, ErrBusy
	}
	defer m.op.Unlock()
	w, err := m.openRun(spec.Run)
	if err != nil {
		return Packages{}, opError(err)
	}
	defer w.Close()
	m.setBusy(packagesBusy, "upgrade")
	err = m.upgrade(ctx, w, spec.Packages)
	m.setBusy(packagesBusy, "")
	if err != nil {
		fmt.Fprintf(w, "✗ %s\n", lastLine(err.Error()))
		return Packages{}, opError(err)
	}
	fmt.Fprintln(w, "✓ "+i18n.T(ctx, "Updated"))
	return m.Packages(ctx)
}

func (m *Manager) setBusy(id, action string) {
	m.mu.Lock()
	defer m.mu.Unlock()
	if action == "" {
		delete(m.busy, id)
	} else {
		m.busy[id] = action
	}
}

func (m *Manager) upgrade(ctx context.Context, w io.Writer, chosen []string) error {
	step := func(format string, a ...any) { fmt.Fprintf(w, "▸ "+i18n.Translate(ctx, format)+"\n", a...) }
	step("Working out the packages to update")
	st, err := m.computePackages(ctx)
	if err != nil {
		return err
	}
	rows := map[string]Package{}
	for _, p := range st.Packages {
		rows[p.Name] = p
	}
	args := append(append([]string{"upgrade"}, upgradeOpts...), "--with-new-pkgs")
	sim := []string{"upgrade", "--with-new-pkgs"}
	if len(chosen) > 0 {
		for _, n := range chosen {
			p, ok := rows[n]
			switch {
			case !ok:
				return invalid("%s has no update", n)
			case p.Held:
				return invalid("%s is held (apt-mark hold); release it on the server first", n)
			case p.Phased:
				return invalid("Ubuntu is still rolling out the update of %s in phases; it comes on its own", n)
			case p.New:
				return invalid("%s is not installed; it comes with the upgrade that needs it", n)
			}
		}
		args = append(append([]string{"install", "--only-upgrade"}, upgradeOpts...), chosen...)
		sim = append([]string{"install", "--only-upgrade"}, chosen...)
	}
	plan, err := m.simulate(ctx, sim)
	if err != nil {
		return err
	}
	if len(plan.Removed) > 0 {
		return invalid("apt would remove %s to install this; Cpx never removes packages while updating. Update it on the server with apt", strings.Join(plan.Removed, " "))
	}
	if len(plan.Changes) == 0 {
		fmt.Fprintln(w, i18n.T(ctx, "There are no packages to update."))
		return nil
	}
	affected := map[string]bool{}
	for _, c := range plan.Changes {
		if id := rows[c.Name].Component; id != "" {
			affected[id] = true
		}
	}
	// 组件页面会显示它们正在更新。
	for id := range affected {
		m.setBusy(id, "update")
		defer m.setBusy(id, "")
	}
	step("Updating packages: %d packages", len(plan.Changes))
	cmd := host.Command{Name: "apt-get", Args: args, Env: aptEnv, Stream: w}
	fmt.Fprintf(w, "$ %s\n", cmd)
	if m.sim {
		m.simInstall(plan.Changes)
	} else if _, err := m.h.Run(ctx, cmd); err != nil {
		// 中途中断的运行会留下已解包但未配置的软件包。
		step("Finishing interrupted package installs")
		fix := host.Command{Name: "dpkg", Args: []string{"--configure", "-a", "--force-confdef", "--force-confold"}, Env: aptEnv, Stream: w}
		fmt.Fprintf(w, "$ %s\n", fix)
		_, _ = m.h.Run(context.WithoutCancel(ctx), fix)
		return fmt.Errorf("apt-get failed: %w", err)
	}
	if err := m.failCheck("packages"); err != nil {
		return err
	}

	var failed []string
	ids := mapKeysBool(affected)
	for _, id := range ids {
		c := m.comps[id]
		if c == nil || !c.isInstalled(m) {
			continue
		}
		step("Checking %s", id)
		o := &op{ctx: ctx, m: m, c: c, w: w}
		if err := o.afterUpgrade(); err != nil {
			fmt.Fprintf(w, "  %s\n", lastLine(err.Error()))
			failed = append(failed, id)
		}
	}
	if r := m.rebootState(); r.Required {
		fmt.Fprintln(w, i18n.T(ctx, "The server needs a restart for all the new versions to take effect."))
	}
	if len(failed) > 0 {
		return fmt.Errorf("the packages were updated, but %s did not pass its check; its previous configuration is back", strings.Join(failed, ", "))
	}
	return nil
}

// failCheck 让测试在指定步骤中断升级。
func (m *Manager) failCheck(step string) error {
	if m.Fail != nil {
		return m.Fail(packagesBusy, step)
	}
	return nil
}

func mapKeysBool(m map[string]bool) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// apt 带来新软件包后，afterUpgrade 会执行组件更新时的操作：
// 再次写入 Cpx 的配置，
// 服务会重启并接受检查；检查失败时恢复之前的
// 配置。数据库服务器由自身的设置流程检查。
func (o *op) afterUpgrade() (err error) {
	c, m := o.c, o.m
	if c.choices != nil {
		_, err := m.db.Install(o.ctx, database.InstallSpec{Product: c.id, Log: o.w})
		return err
	}
	if c.install != nil || c.update != nil {
		// 不是 apt 提供的（Node.js、Composer）。
		return nil
	}
	if err := o.failpoint("after-upgrade"); err != nil {
		return err
	}
	o.t = txn.New(m.h)
	defer func() {
		if err != nil {
			fmt.Fprintln(o.w, "↺ "+i18n.T(o.ctx, "Restoring the configuration"))
			bg := context.WithoutCancel(o.ctx)
			_ = o.t.Rollback(bg)
			for _, u := range c.unitsOf(m) {
				_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", u}})
			}
		}
	}()
	// 较新组件所需的扩展会一并安装。
	if err := o.aptInstall(c.allPackages(m)); err != nil {
		return err
	}
	return o.finish(true)
}

// SetAutoUpdates 开关 Ubuntu 的自动安全更新，
// 在缺失时安装 unattended-upgrades。
func (m *Manager) SetAutoUpdates(ctx context.Context, on bool) (AutoUpdates, error) {
	if !m.op.TryLock() {
		return AutoUpdates{}, ErrBusy
	}
	defer m.op.Unlock()
	if on && !m.sim && !m.packageInstalled(ctx, "unattended-upgrades") {
		inst := host.Command{Name: "apt-get", Args: append(append([]string{"install"}, upgradeOpts...), "unattended-upgrades"), Env: aptEnv}
		if _, err := m.h.Run(ctx, inst); err != nil {
			return AutoUpdates{}, opError(fmt.Errorf("installing unattended-upgrades failed: %w", err))
		}
	}
	if err := os.MkdirAll(m.h.Path("/etc/apt/apt.conf.d"), 0o755); err != nil {
		return AutoUpdates{}, opError(err)
	}
	t := txn.New(m.h)
	if err := t.WriteOwned(AutoUpgradesFile, autoUpgradesConf(on), 0o644, 0, 0); err != nil {
		return AutoUpdates{}, opError(err)
	}
	a := m.autoUpdates(ctx)
	if a.Enabled != on {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return AutoUpdates{}, opError(errors.New("another file in /etc/apt/apt.conf.d sets APT::Periodic differently; change it there"))
	}
	return a, nil
}

// RebootSpec 启动或取消服务器重启。
type RebootSpec struct {
	Cancel bool `json:"cancel,omitempty"`
}

// Reboot 会在一分钟后重启服务器（shutdown -r +1），以便面板
// 仍能应答，并且可以取消重启。
func (m *Manager) Reboot(ctx context.Context, spec RebootSpec) (Reboot, error) {
	if !spec.Cancel {
		m.mu.Lock()
		busy := len(m.busy) > 0
		m.mu.Unlock()
		if busy {
			return Reboot{}, ErrBusy
		}
	}
	if m.sim {
		f := m.h.Path(shutdownScheduled)
		if spec.Cancel {
			_ = os.Remove(f)
		} else {
			if err := os.MkdirAll(m.h.Path("/run/systemd/shutdown"), 0o755); err != nil {
				return Reboot{}, opError(err)
			}
			at := m.now().Add(time.Minute)
			if err := os.WriteFile(f, []byte(fmt.Sprintf("USEC=%d\nWARN_WALL=1\nMODE=reboot\n", at.UnixMicro())), 0o644); err != nil {
				return Reboot{}, opError(err)
			}
		}
		return m.rebootState(), nil
	}
	args := []string{"-r", "+1", "Cpx: restart started from the panel"}
	if spec.Cancel {
		args = []string{"-c"}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "shutdown", Args: args}); err != nil {
		return Reboot{}, opError(err)
	}
	return m.rebootState(), nil
}
