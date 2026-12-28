package component

import (
	"archive/tar"
	"bufio"
	"compress/gzip"
	"context"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/aptcache"
	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// component 描述一个软件组件以及 Cpx 如何处理它。
// 大多数是带有可选 Cpx 配置的 apt 软件包；Node.js、
// Composer 和数据库服务器则自带安装与移除流程。
type component struct {
	id string
	// packages 通过 apt 安装；extra 添加依赖于
	// 已安装内容的软件包（Redis、Memcached 的 PHP 扩展）。
	packages []string
	extra    func(m *Manager) []string
	// purge 是移除时要清除的 apt 模式（默认：packages）。
	purge func(m *Manager) []string
	// marker 是安装期间存在的文件。
	marker string
	// versionPkg 是用于显示版本的软件包。
	versionPkg string
	// units 在安装后启动、在移除前停止。
	units []string
	// backup 在移除前归档。
	backup []string
	// required 说明它为何永远不能被移除。
	required string
	// 当 Ubuntu 缺少相应软件包时，ppa 会添加 Ondřej Surý 的 PHP 归档源。
	ppa bool

	installed func(m *Manager) bool
	unitList  func(m *Manager) []string
	version   func(ctx context.Context, m *Manager) string
	latest    func(ctx context.Context, m *Manager) (string, error)
	// choices 是数据库服务器可供安装的版本；
	// probe 允许读取 apt 尚未列出的归档源。没有这些字段或
	// versionPkg 的组件，通过 latest 说明安装会带来什么，
	// 其地址来自 from 字段（Node.js、Composer）。
	choices       func(ctx context.Context, m *Manager, probe bool) []database.Release
	from          string
	inUse         func(m *Manager) []string
	isDefault     func(m *Manager) bool
	settings      func(m *Manager) map[string]any
	applySettings func(o *op, s Settings) error

	// apt 流程的钩子，全部可选。configure 必须是幂等的：
	// 它在更新和修复后也会运行。
	beforeInstall func(o *op) error
	configure     func(o *op) error
	check         func(o *op) error
	unconfigure   func(o *op) error

	// 自有流程会替换 apt 流程。
	install func(o *op) error
	remove  func(o *op) error
	update  func(o *op) error
}

func (c *component) isInstalled(m *Manager) bool {
	if c.installed != nil {
		return c.installed(m)
	}
	return c.marker != "" && m.exists(c.marker)
}

func (c *component) pkg(m *Manager) string { return c.versionPkg }

func (c *component) unitsOf(m *Manager) []string {
	if c.unitList != nil {
		return c.unitList(m)
	}
	return c.units
}

func (c *component) allPackages(m *Manager) []string {
	pkgs := append([]string(nil), c.packages...)
	if c.extra != nil {
		pkgs = append(pkgs, c.extra(m)...)
	}
	return pkgs
}

// op 是一次正在执行的操作。
type op struct {
	ctx  context.Context
	m    *Manager
	c    *component
	w    io.Writer
	t    *txn.Tx
	port int
	// version 是数据库服务器安装所用的主版本。
	version string
	// added 是本次操作安装的软件包。
	added []string
	// ppaAdded 是本次操作添加的归档源文件。
	ppaAdded string
}

func (o *op) step(format string, a ...any) {
	fmt.Fprintf(o.w, "▸ "+i18n.Translate(o.ctx, format)+"\n", a...)
}

// failpoint 让测试在指定步骤中断操作。
func (o *op) failpoint(step string) error {
	if o.m.Fail != nil {
		return o.m.Fail(o.c.id, step)
	}
	return nil
}

// run 运行命令，并把输出写入日志。
func (o *op) run(c host.Command) (string, error) {
	fmt.Fprintf(o.w, "$ %s\n", c)
	c.Stream = o.w
	return o.m.h.Run(o.ctx, c)
}

// quiet 运行命令，仅在失败时记录日志。
func (o *op) quiet(c host.Command) (string, error) {
	out, err := o.m.h.Run(o.ctx, c)
	if err != nil {
		fmt.Fprintf(o.w, "$ %s\n%s\n", c, strings.TrimSpace(out))
	}
	return out, err
}

func (o *op) systemctl(args ...string) error {
	_, err := o.run(host.Command{Name: "systemctl", Args: args})
	return err
}

var aptEnv = []string{"DEBIAN_FRONTEND=noninteractive", "NEEDRESTART_MODE=a"}

// aptOpts 保留软件包安装前 Cpx 写入的配置文件
// （Apache 的 ports.conf），并且从不询问。
var aptOpts = []string{"-y", "-q", "--no-install-recommends", "-o", "Dpkg::Options::=--force-confdef", "-o", "Dpkg::Options::=--force-confold"}

// aptInstall 安装缺失的软件包，并记录它们
// 以便回滚。过期的软件包列表会被刷新一次。
func (o *op) aptInstall(pkgs []string) error {
	var missing []string
	for _, p := range pkgs {
		if !o.m.packageInstalled(o.ctx, p) {
			missing = append(missing, p)
		}
	}
	if len(missing) == 0 {
		return nil
	}
	if o.c.ppa {
		if err := o.ensureArchive(missing[0]); err != nil {
			return err
		}
	}
	o.step("Installing packages: %s", strings.Join(missing, " "))
	// 先记录：半途而废的安装也会被清除。
	o.added = append(o.added, missing...)
	inst := host.Command{Name: "apt-get", Args: append(append([]string{"install"}, aptOpts...), missing...), Env: aptEnv}
	if _, err := o.run(inst); err == nil {
		return nil
	}
	o.step("Refreshing package lists")
	if _, err := o.run(host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv}); err != nil {
		return fmt.Errorf("apt-get update failed: %w", err)
	}
	if _, err := o.run(inst); err != nil {
		return fmt.Errorf("installing %s failed: %w", strings.Join(missing, " "), err)
	}
	return nil
}

// PHP 归档源是 packages.sury.org（Ondřej Surý）；本次操作写入
// 密钥和源列表。
const (
	phpRepoFile = "/etc/apt/sources.list.d/sury-php.list"
	phpRepoKey  = "/usr/share/keyrings/sury-php.gpg"
)

// ensureArchive 在 Ubuntu 没有 pkg 的候选版本时
// 添加 packages.sury.org PHP 归档源（发行版自带之外的 PHP 版本）。
func (o *op) ensureArchive(pkg string) error {
	if o.m.sim || o.m.candidates(o.ctx, []string{pkg})[pkg].Version != "" {
		return nil
	}
	if !o.m.exists(phpRepoFile) {
		if !o.m.exists("/usr/bin/curl") {
			if err := o.aptInstall([]string{"curl", "ca-certificates"}); err != nil {
				return err
			}
		}
		o.step("Adding the PHP package repository (packages.sury.org)")
		if _, err := o.run(host.Command{Name: "curl", Args: []string{"-fsSL", "https://packages.sury.org/php/apt.gpg", "-o", o.m.h.Path(phpRepoKey)}, Env: aptEnv}); err != nil {
			return err
		}
		codename := osCodename(o.m.h.Path("/etc/os-release"))
		if codename == "" {
			return fmt.Errorf("the release's codename is unknown, so the PHP archive cannot be added")
		}
		src := fmt.Sprintf("deb [signed-by=%s] https://packages.sury.org/php/ %s main\n", phpRepoKey, codename)
		if err := os.WriteFile(o.m.h.Path(phpRepoFile), []byte(src), 0o644); err != nil {
			return err
		}
		o.ppaAdded = o.m.h.Path(phpRepoFile)
	}
	o.step("Refreshing package lists")
	_, err := o.run(host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv})
	return err
}

// osCodename 从 os-release(5) 读取 VERSION_CODENAME。
func osCodename(path string) string {
	b, err := os.ReadFile(path)
	if err != nil {
		return ""
	}
	for _, line := range strings.Split(string(b), "\n") {
		if k, v, ok := strings.Cut(strings.TrimSpace(line), "="); ok && k == "VERSION_CODENAME" {
			return strings.Trim(v, `"'`)
		}
	}
	return ""
}

// install 运行 apt 流程：软件包、Cpx 的配置、服务
// 和检查。任何失败都会撤销本次操作所做的更改。
func (o *op) install() (err error) {
	c, m := o.c, o.m
	if c.install != nil {
		return c.install(o)
	}
	o.t = txn.New(m.h)
	wasInstalled := c.isInstalled(m)
	defer func() {
		if err != nil {
			o.rollback(wasInstalled)
		}
	}()
	if c.beforeInstall != nil {
		if err := c.beforeInstall(o); err != nil {
			return err
		}
	}
	if err := o.aptInstall(c.allPackages(m)); err != nil {
		return err
	}
	if err := o.failpoint("packages"); err != nil {
		return err
	}
	return o.finish(!wasInstalled || len(o.added) > 0)
}

// finish 写入 Cpx 的配置，(重新)启动服务并检查
// 结果。
func (o *op) finish(restart bool) error {
	c := o.c
	if c.configure != nil {
		o.step("Writing Cpx's settings")
		if err := c.configure(o); err != nil {
			return err
		}
		restart = restart || o.t.Changed
	}
	if err := o.failpoint("configure"); err != nil {
		return err
	}
	if units := c.unitsOf(o.m); len(units) > 0 {
		o.step("Starting service: %s", strings.Join(units, ", "))
		if err := o.systemctl(append([]string{"enable"}, units...)...); err != nil {
			return err
		}
		verb := "start"
		if restart {
			verb = "restart"
		}
		for _, u := range units {
			if err := o.systemctl(verb, u); err != nil {
				return fmt.Errorf("%s did not start (see journalctl -u %s): %w", u, u, err)
			}
		}
	}
	if c.check != nil {
		o.step("Checking that it runs")
		if err := c.check(o); err != nil {
			return err
		}
	}
	return o.failpoint("check")
}

// rollback 撤销失败的安装：Cpx 的文件被恢复，它启动的
// 服务被停止，它新增的软件包被清除。
func (o *op) rollback(wasInstalled bool) {
	bg := context.WithoutCancel(o.ctx)
	o.ctx = bg
	fmt.Fprintln(o.w, "↺ "+i18n.T(o.ctx, "Undoing the changes"))
	if o.t != nil {
		if err := o.t.Rollback(bg); err != nil {
			fmt.Fprintf(o.w, "  %s\n", i18n.T(o.ctx, "undo: %v", err))
		}
	}
	units := o.c.unitsOf(o.m)
	if !wasInstalled {
		for _, u := range units {
			_, _ = o.quiet(host.Command{Name: "systemctl", Args: []string{"disable", "--now", u}})
		}
	}
	if len(o.added) > 0 {
		fmt.Fprintf(o.w, "↺ %s\n", i18n.T(o.ctx, "Removing the installed packages: %s", strings.Join(o.added, " ")))
		_, _ = o.run(host.Command{Name: "apt-get", Args: append([]string{"purge", "-y", "-q"}, o.added...), Env: aptEnv})
		_, _ = o.run(host.Command{Name: "apt-get", Args: []string{"autoremove", "-y", "-q"}, Env: aptEnv})
	}
	if o.ppaAdded != "" {
		_ = os.Remove(o.ppaAdded)
		_, _ = o.quiet(host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv})
	}
	if wasInstalled {
		// 它之前是正常工作的；因此恢复其旧配置。
		for _, u := range units {
			_, _ = o.quiet(host.Command{Name: "systemctl", Args: []string{"restart", u}})
		}
	}
}

// remove 归档配置，移除 Cpx 的配置，
// 停止服务并清除软件包。
func (o *op) remove() (err error) {
	c, m := o.c, o.m
	if c.required != "" {
		return invalid("%s cannot be removed: %s", c.id, c.required)
	}
	if !c.isInstalled(m) {
		return invalid("%s is not installed", c.id)
	}
	if c.inUse != nil {
		if used := c.inUse(m); len(used) > 0 {
			return &InUseError{ID: c.id, UsedBy: used}
		}
	}
	if c.remove != nil {
		return c.remove(o)
	}
	purge := c.packages
	if c.purge != nil {
		purge = c.purge(m)
	}
	if used := o.takenAlong(purge); len(used) > 0 {
		return &InUseError{ID: c.id, UsedBy: used}
	}
	o.t = txn.New(m.h)
	stopped := false
	defer func() {
		if err == nil {
			return
		}
		fmt.Fprintln(o.w, "↺ "+i18n.T(o.ctx, "Undoing the changes"))
		bg := context.WithoutCancel(o.ctx)
		if rbErr := o.t.Rollback(bg); rbErr != nil {
			fmt.Fprintf(o.w, "  %s\n", i18n.T(o.ctx, "undo: %v", rbErr))
		}
		if stopped {
			for _, u := range c.unitsOf(m) {
				_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"enable", "--now", u}})
			}
		}
	}()
	if err := o.archive(); err != nil {
		return err
	}
	if c.unconfigure != nil {
		o.step("Removing Cpx's settings")
		if err := c.unconfigure(o); err != nil {
			return err
		}
	}
	if units := c.unitsOf(m); len(units) > 0 {
		o.step("Stopping service: %s", strings.Join(units, ", "))
		stopped = true
		if err := o.systemctl(append([]string{"disable", "--now"}, units...)...); err != nil {
			return err
		}
	}
	if err := o.failpoint("stop"); err != nil {
		return err
	}
	if len(purge) > 0 {
		o.step("Removing packages: %s", strings.Join(purge, " "))
		if _, err := o.run(host.Command{Name: "apt-get", Args: append([]string{"purge", "-y", "-q"}, purge...), Env: aptEnv}); err != nil {
			return err
		}
		_, _ = o.run(host.Command{Name: "apt-get", Args: []string{"autoremove", "-y", "-q"}, Env: aptEnv})
	}
	return nil
}

// dependents 是 apt 会随清除一起移除的软件：清除
// PHP 8.5 的软件包时，也会移除 Roundcube，因为 Ubuntu 的 php 包
// （Roundcube 依赖于它）指向 PHP 8.5。
var dependents = map[string]string{
	"roundcube-core": "webmail (Roundcube)",
	"phpmyadmin":     "phpMyAdmin",
	"adminer":        "Adminer",
}

// takenAlong 询问 apt（试运行）清除这些模式时
// 除模式自身的软件包外还会移除哪些依赖项。
func (o *op) takenAlong(purge []string) []string {
	if len(purge) == 0 {
		return nil
	}
	out, err := o.m.h.Run(o.ctx, host.Command{Name: "apt-get", Args: append([]string{"-s", "purge"}, purge...), Env: aptEnv})
	if err != nil {
		// 清除操作本身也会以同样的方式失败。
		return nil
	}
	var used []string
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		if len(f) < 2 || (f[0] != "Purg" && f[0] != "Remv") {
			continue
		}
		label, ok := dependents[f[1]]
		if !ok || slices.Contains(used, label) || slices.ContainsFunc(purge, func(p string) bool { ok, _ := filepath.Match(p, f[1]); return ok }) {
			continue
		}
		used = append(used, label)
	}
	return used
}

// archive 在移除前保存组件的配置，
// 以 tar.gz 形式存放在 BackupDir。
func (o *op) archive() error {
	var dirs []string
	for _, d := range o.c.backup {
		if o.m.exists(d) {
			dirs = append(dirs, d)
		}
	}
	if len(dirs) == 0 {
		return nil
	}
	if err := os.MkdirAll(o.m.h.Path(BackupDir), 0o700); err != nil {
		return err
	}
	file := fmt.Sprintf("%s/%s-%s.tar.gz", BackupDir, o.c.id, o.m.now().UTC().Format("20060102-150405"))
	o.step("Backing up the configuration: %s", file)
	f, err := os.OpenFile(o.m.h.Path(file), os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	gz := gzip.NewWriter(f)
	tw := tar.NewWriter(gz)
	for _, d := range dirs {
		root := o.m.h.Path(d)
		err := filepath.Walk(root, func(path string, fi os.FileInfo, err error) error {
			if err != nil {
				return err
			}
			rel, _ := filepath.Rel(root, path)
			name := strings.TrimPrefix(filepath.Join(d, rel), "/")
			link := ""
			if fi.Mode()&os.ModeSymlink != 0 {
				link, _ = os.Readlink(path)
			}
			hdr, err := tar.FileInfoHeader(fi, link)
			if err != nil {
				return err
			}
			hdr.Name = name
			if err := tw.WriteHeader(hdr); err != nil {
				return err
			}
			if fi.Mode().IsRegular() {
				src, err := os.Open(path)
				if err != nil {
					return err
				}
				_, err = io.Copy(tw, src)
				src.Close()
				return err
			}
			return nil
		})
		if err != nil {
			f.Close()
			return fmt.Errorf("archiving %s: %w", d, err)
		}
	}
	if err := tw.Close(); err != nil {
		f.Close()
		return err
	}
	if err := gz.Close(); err != nil {
		f.Close()
		return err
	}
	return f.Close()
}

// update 安装较新的软件包，再次写入配置并
// 重启服务。软件包无法降级，因此检查失败时
// 只会恢复配置。
func (o *op) update() (err error) {
	c, m := o.c, o.m
	if !c.isInstalled(m) {
		return invalid("%s is not installed", c.id)
	}
	if c.update != nil {
		return c.update(o)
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
	var have []string
	for _, p := range c.allPackages(m) {
		if m.packageInstalled(o.ctx, p) {
			have = append(have, p)
		}
	}
	o.step("Installing the new version: %s", strings.Join(have, " "))
	args := append(append([]string{"install", "--only-upgrade"}, aptOpts...), have...)
	if _, err := o.run(host.Command{Name: "apt-get", Args: args, Env: aptEnv}); err != nil {
		return err
	}
	// 较新组件所需的扩展（例如新 PHP 的 php-redis）
	// 会一并安装。
	if err := o.aptInstall(c.allPackages(m)); err != nil {
		return err
	}
	return o.finish(true)
}

// upgrade 将数据库服务器迁移到下一个主版本；
// database 包负责检查、备份、验证和回滚。
func (o *op) upgrade() error {
	if o.c.choices == nil {
		return invalid("%s has no major versions to upgrade to", o.c.id)
	}
	if !o.c.isInstalled(o.m) {
		return invalid("%s is not installed", o.c.id)
	}
	_, err := o.m.db.Upgrade(o.ctx, database.UpgradeSpec{Product: o.c.id, To: o.version, Log: o.w, Fail: o.failpoint})
	return err
}

// removeOld 删除数据库服务器升级时保留的旧版本。
func (o *op) removeOld() error {
	if o.c.choices == nil {
		return invalid("%s keeps no old versions", o.c.id)
	}
	return o.m.db.RemoveOld(o.ctx, o.c.id, o.w)
}

// packageInstalled 向 dpkg 查询软件包是否已安装。
func (m *Manager) packageInstalled(ctx context.Context, pkg string) bool {
	if sim, ok := m.h.(*host.Simulator); ok {
		return sim.PackageInstalled(pkg)
	}
	out, err := m.h.Run(ctx, host.Command{Name: "dpkg-query", Args: []string{"-W", "-f=${db:Status-Status}", pkg}})
	return err == nil && strings.TrimSpace(out) == "installed"
}

// versions 返回每个软件包的已安装版本。
func (m *Manager) versions(ctx context.Context, pkgs []string) map[string]string {
	out := map[string]string{}
	if len(pkgs) == 0 {
		return out
	}
	if m.sim {
		upgraded := m.simUpgraded()
		for _, p := range pkgs {
			out[p] = simVersions[p]
			if v := simCandidates[p]; v != "" && upgraded[p] {
				out[p] = v
			}
			if product, ok := strings.CutSuffix(p, "-server"); ok {
				if v := database.SimVersion(m.h, product); v != "" {
					out[p] = v
				}
			}
		}
		return out
	}
	// dpkg-query 在某个软件包未知时会失败，但仍会打印
	// 其它软件包。
	res, _ := m.h.Run(ctx, host.Command{Name: "dpkg-query", Args: append([]string{"-W", "-f=${Package}\t${Version}\t${db:Status-Status}\n"}, pkgs...)})
	s := bufio.NewScanner(strings.NewReader(res))
	for s.Scan() {
		f := strings.Split(s.Text(), "\t")
		if len(f) == 3 && f[2] == "installed" {
			out[f[0]] = f[1]
		}
	}
	return out
}

// candidates 返回 apt 会为每个软件包及其归档源安装的版本；
// 没有候选版本的软件包会被略过。
func (m *Manager) candidates(ctx context.Context, pkgs []string) map[string]aptcache.Candidate {
	out := map[string]aptcache.Candidate{}
	if len(pkgs) == 0 {
		return out
	}
	if m.sim {
		for _, p := range pkgs {
			v := simCandidates[p]
			if v == "" {
				v = simVersions[p]
			}
			if v != "" {
				out[p] = aptcache.Candidate{Version: v, From: simArchive(v)}
			}
		}
		return out
	}
	ctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	res, _ := m.h.Run(ctx, host.Command{Name: "apt-cache", Args: append([]string{"policy"}, pkgs...), Env: []string{"LC_ALL=C"}})
	return aptcache.Policy(res)
}

// active 通过一次 systemctl 调用报告哪些单元处于活动状态。
func (m *Manager) active(ctx context.Context, units []string) map[string]bool {
	out := map[string]bool{}
	if len(units) == 0 {
		return out
	}
	if m.sim {
		for _, u := range units {
			out[u] = true
		}
		return out
	}
	res, _ := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"is-active"}, units...)})
	lines := strings.Split(strings.TrimSpace(res), "\n")
	for i, u := range units {
		out[u] = i < len(lines) && strings.TrimSpace(lines[i]) == "active"
	}
	return out
}
