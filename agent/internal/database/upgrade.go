package database

import (
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/aptcache"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 客户数据库服务器的大版本升级。
//
// 服务器在安装时所处的大版本上保持不变，直到
// 管理员将其升级到 Cpx 提供的更新版本（Releases）。升级
// 永不丢失数据，流程如下：
//
//  1. 检查：服务器有响应、新版本尚未存在，且
//     磁盘有足够空间存放数据的第二份副本和一份转储。
//  2. 维护：客户无法再更改数据（PostgreSQL 只允许
//     postgres 账户进入；MySQL 和 MariaDB 转为只读）。
//  3. 统计每个表的行数，并将每个客户数据库转储到
//     BackupDir/upgrade-…，同时包含用户的密码哈希。
//  4. 在数据旁边安装新版本，并保留数据：
//     PostgreSQL 获得一个新集群（pg_upgradecluster，复制模式），
//     旧集群保持停止；MySQL 和 MariaDB 在复制数据目录后
//     原地升级该目录，并保存旧版本的软件包以便回退。
//  5. 面板管理的每个数据库和用户都必须再次存在，且
//     每个表必须有相同的行数；然后客户再次
//     可以进入。
//
// 途中任何失败都会将旧版本恢复原状。
// 旧集群或数据目录会保留 UpgradeKeep 时长，也可
// 提前删除（RemoveOld）；转储遵循 BackupRetention。

const (
	upgradeFile = stateDir + "/upgrade.json"
	// UpgradeKeep 是升级后保留上一版本的时长。
	UpgradeKeep = 7 * 24 * time.Hour
	// upgradeMargin 是升级在副本和转储之外预留的
	// 可用空间。
	upgradeMargin = 1 << 30
)

// ErrUpgrading 在服务器的大版本正在升级期间
// 返回。
var ErrUpgrading = errors.New("the database server is being upgraded to a new major version; try again when it has finished")

// UpgradeOffer 是服务器可升级到的大版本。
type UpgradeOffer struct {
	From string `json:"from"`
	To   string `json:"to"`
}

// Kept 是服务器在升级后保留的上一版本。
type Kept struct {
	Product string `json:"product"`
	From    string `json:"from"`
	To      string `json:"to"`
	// Old 是旧的 PostgreSQL 集群（"16/main"）或
	// MySQL 或 MariaDB 数据目录的副本。
	Old string `json:"old"`
	// Dump 是包含升级前所做转储的目录。
	Dump string `json:"dump"`
	// Packages 保存旧的 MySQL 或 MariaDB 软件包。
	Packages string    `json:"packages,omitempty"`
	Upgraded time.Time `json:"upgraded"`
	Until    time.Time `json:"until"`
}

// MajorOf 是服务器版本的大版本号，按 dpkg 或服务器
// 报告的形式："1:11.8.3+maria~ubu2404" 和 "11.8.3-MariaDB" 是 11.8，
// "16.10-0ubuntu0.24.04.1" 是 16。
func MajorOf(product, version string) string {
	v := aptcache.Upstream(version)
	v, _, _ = strings.Cut(v, "+")
	parts := strings.Split(v, ".")
	if len(parts) == 0 || parts[0] == "" {
		return ""
	}
	for _, p := range parts {
		if _, err := strconv.Atoi(p); err != nil {
			return ""
		}
	}
	if product == PostgreSQL {
		return parts[0]
	}
	if len(parts) < 2 {
		return ""
	}
	return parts[0] + "." + parts[1]
}

// newerMajor 报告大版本 a 是否比 b 更新。
func newerMajor(a, b string) bool {
	pa, pb := strings.Split(a, "."), strings.Split(b, ".")
	for i := 0; i < max(len(pa), len(pb)); i++ {
		var x, y int
		if i < len(pa) {
			x, _ = strconv.Atoi(pa[i])
		}
		if i < len(pb) {
			y, _ = strconv.Atoi(pb[i])
		}
		if x != y {
			return x > y
		}
	}
	return false
}

// UpgradeTarget 是大版本为 from 的服务器要升级到的
// 大版本，若没有则为 ""。PostgreSQL 直接
// 升到 Cpx 提供的最新版本（pg_upgrade 可读取任何旧版本）；MySQL 和
// MariaDB 一次只采用一个提供的版本（MySQL 仅支持
// 从一个 LTS 版本升级到下一个 LTS 版本）。
func UpgradeTarget(product, from string) string {
	list := Releases[product]
	if from == "" || len(list) == 0 {
		return ""
	}
	if product == PostgreSQL {
		if newerMajor(list[0], from) {
			return list[0]
		}
		return ""
	}
	for i := len(list) - 1; i >= 0; i-- {
		if newerMajor(list[i], from) {
			return list[i]
		}
	}
	return ""
}

// Offer 是安装在 version（按 dpkg 报告的版本）
// 的产品可进行的升级，若没有则为 nil。
func (m *Manager) Offer(product, version string) *UpgradeOffer {
	from := MajorOf(product, version)
	if to := UpgradeTarget(product, from); to != "" {
		return &UpgradeOffer{From: from, To: to}
	}
	return nil
}

// KeptVersion 是产品在升级后保留的上一版本，
// 若没有则为 nil。
func (m *Manager) KeptVersion(product string) *Kept {
	kept := m.loadKept()
	if k, ok := kept[product]; ok {
		return &k
	}
	return nil
}

// Upgrading 是正在升级的服务器，若没有则为 ""。
func (m *Manager) Upgrading() string {
	m.umu.Lock()
	defer m.umu.Unlock()
	return m.upgrading
}

// startUpgrading 将 server 标记为正在升级（除非已有另一个在升级）；
// "" 清除标记。
func (m *Manager) startUpgrading(server string) bool {
	m.umu.Lock()
	defer m.umu.Unlock()
	if server != "" && m.upgrading != "" {
		return false
	}
	m.upgrading = server
	return true
}

func (m *Manager) loadKept() map[string]Kept {
	out := map[string]Kept{}
	if b, err := os.ReadFile(m.h.Path(upgradeFile)); err == nil {
		_ = json.Unmarshal(b, &out)
	}
	return out
}

func (m *Manager) saveKept(kept map[string]Kept) error {
	if len(kept) == 0 {
		err := os.Remove(m.h.Path(upgradeFile))
		if errors.Is(err, os.ErrNotExist) {
			return nil
		}
		return err
	}
	if err := os.MkdirAll(m.h.Path(stateDir), 0o755); err != nil {
		return err
	}
	b, _ := json.MarshalIndent(kept, "", "  ")
	tmp := m.h.Path(upgradeFile + ".tmp")
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, m.h.Path(upgradeFile))
}

// UpgradeSpec 请求进行大版本升级。
type UpgradeSpec struct {
	// Product 为 mysql、mariadb 或 postgresql。
	Product string `json:"product"`
	// To 是面板提供的大版本；若服务器将得到另一个版本，
	// 则拒绝升级。
	To string `json:"to,omitempty"`
	// Log 接收进度；为 nil 时丢弃。
	Log io.Writer `json:"-"`
	// Fail 若设置，会在每个步骤前调用；返回错误会使该步骤
	// 失败（用于测试）。
	Fail func(step string) error `json:"-"`
}

// UpgradeResult 描述已完成的升级。
type UpgradeResult struct {
	Product string `json:"product"`
	From    string `json:"from"`
	To      string `json:"to"`
	Version string `json:"version"`
	Kept    Kept   `json:"kept"`
}

// Upgrade 将数据库服务器升级到 Cpx 提供的下一个大版本，
// 如包注释所述。运行期间该服务器的数据库无法
// 使用；针对它的其他数据库调用会返回
// ErrUpgrading。
func (m *Manager) Upgrade(ctx context.Context, spec UpgradeSpec) (res UpgradeResult, err error) {
	p, ok := products[spec.Product]
	if !ok {
		return res, invalid("product must be mysql, mariadb or postgresql")
	}
	log := spec.Log
	if log == nil {
		log = io.Discard
	}
	m.mu.Lock()
	have, ok := m.installedProduct(p.server)
	if !ok || have.name != p.name {
		m.mu.Unlock()
		return res, invalid("%s is not installed", spec.Product)
	}
	if k, ok := m.loadKept()[p.name]; ok {
		m.mu.Unlock()
		return res, invalid("%s %s is still kept from the last upgrade; remove it first", k.Product, k.From)
	}
	if !m.startUpgrading(p.server) {
		m.mu.Unlock()
		return res, ErrUpgrading
	}
	st, err := m.loadState()
	m.mu.Unlock()
	defer m.startUpgrading("")
	if err != nil {
		return res, opError(err)
	}

	u := &upgrader{ctx: ctx, m: m, p: have, st: st, log: log, fail: spec.Fail, t: txn.New(m.h)}
	defer func() {
		if err != nil {
			u.rollback()
			err = opError(err)
		}
	}()
	if err := u.check(spec.To); err != nil {
		return res, err
	}
	if p.server == PostgreSQL {
		err = u.postgres()
	} else {
		err = u.mysql()
	}
	if err != nil {
		return res, err
	}
	kept := m.loadKept()
	kept[p.name] = u.kept
	if err := m.saveKept(kept); err != nil {
		// 升级本身已完成；只缺少删除
		// 旧版本的提醒。
		fmt.Fprintf(log, "  %s: %v\n", upgradeFile, err)
	}
	return UpgradeResult{Product: p.name, From: u.from, To: u.to, Version: u.version, Kept: u.kept}, nil
}

// upgrader 表示一次进行中的升级；其中的标志记录进度，
// 供回滚使用。
type upgrader struct {
	ctx  context.Context
	m    *Manager
	p    product
	st   *state
	log  io.Writer
	fail func(string) error
	// t 保存升级会修改的 Cpx 文件（pg_hba.conf、apt
	// 源、只读设置）。
	t *txn.Tx

	from, to, version string
	dataDir           string
	dir               string
	kept              Kept

	maintenance bool
	// PostgreSQL：旧集群的配置文件、已添加的软件包
	// 以及新集群是否存在。
	checksums  bool
	oldConf    map[string][]byte
	added      []string
	newCluster bool
	// MySQL 和 MariaDB：数据目录的副本、已保存的软件包
	// 以及服务器进行到哪一步。
	debsDir    string
	debs       []string
	stopped    bool
	copyDir    string
	copied     bool
	installing bool
}

func (u *upgrader) step(format string, a ...any) {
	fmt.Fprintln(u.log, "▸ "+i18n.T(u.ctx, format, a...))
}

func (u *upgrader) note(format string, a ...any) {
	fmt.Fprintln(u.log, "  "+i18n.T(u.ctx, format, a...))
}

func (u *upgrader) failpoint(step string) error {
	if u.fail != nil {
		return u.fail(step)
	}
	return nil
}

// run 运行命令，并将其输出写入日志。
func (u *upgrader) run(c host.Command) (string, error) {
	fmt.Fprintf(u.log, "$ %s\n", c)
	c.Stream = u.log
	return u.m.h.Run(u.ctx, c)
}

// quiet 运行命令，仅在失败时记录。
func (u *upgrader) quiet(ctx context.Context, c host.Command) (string, error) {
	out, err := u.m.h.Run(ctx, c)
	if err != nil {
		fmt.Fprintf(u.log, "$ %s\n%s\n", c, strings.TrimSpace(out))
	}
	return out, err
}

func (u *upgrader) engine() engine { return u.m.engines[u.p.server] }

// check 是第 1 步：已安装什么、将变成什么，以及
// 磁盘是否有空间。
func (u *upgrader) check(want string) error {
	u.step("Running the checks")
	ctx, cancel := context.WithTimeout(u.ctx, 10*time.Second)
	v, err := u.engine().version(ctx)
	cancel()
	if err != nil {
		return fmt.Errorf("%s does not answer, so it cannot be upgraded safely: %w", u.p.unit, err)
	}
	if u.p.server == PostgreSQL {
		u.from = u.m.pgMainVersion()
	} else {
		v, _, _ = strings.Cut(v, "-")
		u.from = MajorOf(u.p.name, v)
	}
	u.to = UpgradeTarget(u.p.name, u.from)
	switch {
	case u.from == "":
		return fmt.Errorf("the version of %s (%q) is not understood", u.p.name, v)
	case u.to == "":
		return invalid("%s %s is the newest version Cpx offers", u.p.name, u.from)
	case want != "" && want != u.to:
		return invalid("%s %s is upgraded to %s, not %s", u.p.name, u.from, u.to, want)
	}
	fmt.Fprintf(u.log, "  %s %s → %s\n", label(u.p.name), u.from, u.to)

	if u.p.server == PostgreSQL {
		u.dataDir = u.m.pgDataDir(u.from)
		ctx, cancel := context.WithTimeout(u.ctx, 10*time.Second)
		out := "off"
		if e, ok := u.engine().(*pgEngine); ok {
			out, err = e.exec(ctx, "postgres", "SHOW data_checksums;")
		}
		cancel()
		if err != nil {
			return err
		}
		u.checksums = strings.TrimSpace(out) == "on"
		if u.m.exists("/etc/postgresql/" + u.to + "/main") {
			return invalid("a PostgreSQL %s cluster named main exists already; Cpx does not upgrade over it", u.to)
		}
	} else {
		u.dataDir = u.p.dataDir
		u.copyDir = u.p.dataDir + "-" + u.from
		if u.m.exists(u.copyDir) {
			return invalid("%s exists already; move it away first", u.copyDir)
		}
		if osCodename(u.m.h.Path("/etc/os-release")) == "" {
			return errors.New("the release's codename is unknown, so the new version's archive cannot be added")
		}
	}

	if !u.m.exists(u.dataDir) {
		return fmt.Errorf("the data directory %s was not found; Cpx does not upgrade a server it cannot copy", u.dataDir)
	}
	size, err := dirSize(u.m.h.Path(u.dataDir))
	if err != nil {
		return fmt.Errorf("measuring %s: %w", u.dataDir, err)
	}
	if err := os.MkdirAll(u.m.h.Path(BackupDir), 0o700); err != nil {
		return err
	}
	// 数据的第二份副本放在它旁边，转储放到 BackupDir；
	// 转储最多与数据一样大。
	need := map[uint64]int64{}
	free := map[uint64]int64{}
	for _, d := range []string{filepath.Dir(u.dataDir), BackupDir} {
		dev, avail, err := u.m.freeSpace(d)
		if err != nil {
			return fmt.Errorf("free space of %s: %w", d, err)
		}
		need[dev] += size
		free[dev] = avail
	}
	for dev, n := range need {
		if n += upgradeMargin; free[dev] < n {
			return invalid("not enough disk space: the upgrade needs %s free (twice the %s of data, plus 1 GB), %s is free", humanBytes(n), humanBytes(size), humanBytes(free[dev]))
		}
	}
	u.note("Data: %s; there is enough free space", humanBytes(size))
	return u.failpoint("check")
}

// pgDataDir 是 PostgreSQL 集群的数据目录。
func (m *Manager) pgDataDir(version string) string {
	dir := "/var/lib/postgresql/" + version + "/main"
	b, err := os.ReadFile(m.h.Path("/etc/postgresql/" + version + "/main/postgresql.conf"))
	if err != nil {
		return dir
	}
	for _, line := range strings.Split(string(b), "\n") {
		k, v, ok := strings.Cut(strings.TrimSpace(line), "=")
		if !ok || strings.TrimSpace(k) != "data_directory" {
			continue
		}
		v, _, _ = strings.Cut(v, "#")
		if v = strings.Trim(strings.TrimSpace(v), `'"`); strings.HasPrefix(v, "/") {
			dir = v
		}
	}
	return dir
}

// freeSpace 返回包含 dir 的文件系统所在设备，
// 以及 root 在其上的可用字节数。
func (m *Manager) freeSpace(dir string) (uint64, int64, error) {
	if _, sim := m.h.(*host.Simulator); sim && m.FreeSpace == nil {
		return 1, 100 << 30, nil
	}
	if m.FreeSpace != nil {
		return m.FreeSpace(dir)
	}
	var fs syscall.Statfs_t
	if err := syscall.Statfs(m.h.Path(dir), &fs); err != nil {
		return 0, 0, err
	}
	fi, err := os.Stat(m.h.Path(dir))
	if err != nil {
		return 0, 0, err
	}
	var dev uint64
	if s, ok := fi.Sys().(*syscall.Stat_t); ok {
		dev = uint64(s.Dev)
	}
	return dev, int64(fs.Bfree) * int64(fs.Bsize), nil
}

// dirSize 累加 dir 下各文件的大小。
func dirSize(dir string) (int64, error) {
	var n int64
	err := filepath.WalkDir(dir, func(_ string, d fs.DirEntry, err error) error {
		if err != nil {
			if errors.Is(err, fs.ErrNotExist) {
				return nil
			}
			return err
		}
		if d.Type().IsRegular() {
			if fi, err := d.Info(); err == nil {
				n += fi.Size()
			}
		}
		return nil
	})
	return n, err
}

func humanBytes(n int64) string {
	switch {
	case n >= 1<<30:
		return fmt.Sprintf("%.1f GB", float64(n)/(1<<30))
	case n >= 1<<20:
		return fmt.Sprintf("%.0f MB", float64(n)/(1<<20))
	default:
		return fmt.Sprintf("%d KB", (n+1023)/1024)
	}
}

func label(product string) string {
	return map[string]string{MySQL: "MySQL", MariaDB: "MariaDB", PostgreSQL: "PostgreSQL"}[product]
}

// manifest 是升级用于校验新版本的依据：每个客户数据库
// 中每个表的行数。
type manifest struct {
	Product   string                      `json:"product"`
	From      string                      `json:"from"`
	To        string                      `json:"to"`
	Taken     time.Time                   `json:"taken"`
	Databases map[string]map[string]int64 `json:"databases"`
	Users     []string                    `json:"users"`
}

// backup 是第 3 步：在没有任何变更时统计行数并转储。
func (u *upgrader) backup() (*manifest, error) {
	m := u.m
	u.dir = fmt.Sprintf("%s/upgrade-%s-%s-to-%s-%s", BackupDir, u.p.name, u.from, u.to, m.now().UTC().Format("20060102-150405"))
	if err := os.MkdirAll(m.h.Path(u.dir), 0o700); err != nil {
		return nil, err
	}
	man := &manifest{Product: u.p.name, From: u.from, To: u.to, Taken: m.now().UTC(), Databases: map[string]map[string]int64{}, Users: u.users()}
	dbs, err := u.databases()
	if err != nil {
		return nil, err
	}
	u.step("Counting the rows of every table (%d databases)", len(dbs))
	for _, db := range dbs {
		counts, err := u.engine().rowCounts(u.ctx, db)
		if err != nil {
			return nil, fmt.Errorf("counting the rows of %s: %w", db, err)
		}
		man.Databases[db] = counts
	}
	u.step("Backing up the databases: %s", u.dir)
	var total int64
	for _, db := range dbs {
		path := u.dir + "/" + db + ".sql.gz"
		n, err := u.dumpTo(db, path)
		if err != nil {
			return nil, fmt.Errorf("dumping %s: %w", db, err)
		}
		total += n
	}
	if err := u.dumpUsers(); err != nil {
		return nil, fmt.Errorf("saving the users: %w", err)
	}
	b, _ := json.MarshalIndent(man, "", "  ")
	if err := os.WriteFile(m.h.Path(u.dir+"/manifest.json"), b, 0o600); err != nil {
		return nil, err
	}
	u.note("%d databases, %s of compressed dumps", len(dbs), humanBytes(total))
	return man, u.failpoint("backup")
}

// databases 列出服务器上的客户数据库（面板管理的
// 以及其他所有）。
func (u *upgrader) databases() ([]string, error) {
	l, err := u.engine().list(u.ctx)
	if err != nil {
		return nil, err
	}
	var out []string
	for _, d := range l.Databases {
		out = append(out, d.Name)
	}
	for k := range u.st.Databases {
		if server, name, _ := strings.Cut(k, "/"); server == u.p.server && !slices.Contains(out, name) {
			return nil, fmt.Errorf("the database %s the panel manages is missing on the server; nothing was changed", name)
		}
	}
	sort.Strings(out)
	return out, nil
}

// users 是服务器上由面板管理的用户。
func (u *upgrader) users() []string {
	var out []string
	for k := range u.st.Users {
		if server, name, _ := strings.Cut(k, "/"); server == u.p.server {
			out = append(out, name)
		}
	}
	sort.Strings(out)
	return out
}

func (u *upgrader) dumpTo(db, path string) (int64, error) {
	f, err := os.OpenFile(u.m.h.Path(path), os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return 0, err
	}
	zw := gzip.NewWriter(f)
	err = u.engine().dump(u.ctx, db, zw, func(c host.Command) host.Command { return c })
	if cerr := zw.Close(); err == nil {
		err = cerr
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return 0, err
	}
	fi, err := os.Stat(u.m.h.Path(path))
	if err != nil {
		return 0, err
	}
	return fi.Size(), nil
}

// dumpUsers 将用户的密码哈希保存在转储文件旁边：
// PostgreSQL 的角色以 pg_dumpall 写入的形式保存，MySQL 和 MariaDB 的
// 则与恢复备份时所用的形式一致。
func (u *upgrader) dumpUsers() error {
	if u.p.server == PostgreSQL {
		f, err := os.OpenFile(u.m.h.Path(u.dir+"/globals.sql"), os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
		if err != nil {
			return err
		}
		_, err = u.m.h.Run(u.ctx, host.AsUser("postgres", host.Command{Name: "pg_dumpall", Args: []string{"--globals-only"}, Stdout: f}))
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		return err
	}
	var users []UserExport
	for _, name := range u.users() {
		c, found, err := u.engine().credential(u.ctx, name)
		if err != nil {
			return err
		}
		if found {
			users = append(users, UserExport{Server: u.p.server, Name: name, Credential: c})
		}
	}
	b, _ := json.MarshalIndent(users, "", "  ")
	return os.WriteFile(u.m.h.Path(u.dir+"/users.json"), b, 0o600)
}

// verify 是第 5 步：新版本所存内容与旧版本一致。
func (u *upgrader) verify(man *manifest) error {
	u.step("Verifying the databases, users and row counts")
	ctx, cancel := context.WithTimeout(u.ctx, 10*time.Second)
	v, err := u.engine().version(ctx)
	cancel()
	if err != nil {
		return fmt.Errorf("the new version does not answer: %w", err)
	}
	if got := MajorOf(u.p.name, strings.SplitN(v, "-", 2)[0]); got != u.to {
		return fmt.Errorf("the server reports version %s, not %s", v, u.to)
	}
	u.version = v
	l, err := u.engine().list(u.ctx)
	if err != nil {
		return err
	}
	have := map[string]bool{}
	for _, d := range l.Databases {
		have[d.Name] = true
	}
	for db := range man.Databases {
		if !have[db] {
			return fmt.Errorf("the database %s is missing after the upgrade", db)
		}
	}
	for _, name := range man.Users {
		if _, found, err := u.engine().credential(u.ctx, name); err != nil {
			return err
		} else if !found {
			return fmt.Errorf("the user %s is missing after the upgrade", name)
		}
	}
	tables := 0
	var rows int64
	for _, db := range sortedKeys(man.Databases) {
		counts, err := u.engine().rowCounts(u.ctx, db)
		if err != nil {
			return fmt.Errorf("counting the rows of %s: %w", db, err)
		}
		want := man.Databases[db]
		for _, t := range sortedKeys(want) {
			got, ok := counts[t]
			if !ok {
				return fmt.Errorf("the table %s.%s is missing after the upgrade", db, t)
			}
			if got != want[t] {
				return fmt.Errorf("the table %s.%s has %d rows after the upgrade, %d before", db, t, got, want[t])
			}
			tables++
			rows += got
		}
		for t := range counts {
			if _, ok := want[t]; !ok {
				return fmt.Errorf("the table %s.%s appeared during the upgrade", db, t)
			}
		}
	}
	u.note("%d databases, %d users, %d tables and %d rows are all there", len(man.Databases), len(man.Users), tables, rows)
	return u.failpoint("verify")
}

// PostgreSQL。

// postgres 使用 pg_upgradecluster（复制模式）升级客户的
// 集群：旧集群的文件不会被改动，它只是移动到
// 另一个端口并保持停止。
func (u *upgrader) postgres() error {
	m := u.m
	if err := u.pgMaintenance(); err != nil {
		return err
	}
	man, err := u.backup()
	if err != nil {
		return err
	}

	newP := pgProduct(u.to)
	if !m.exists(newP.marker) {
		u.step("Installing PostgreSQL %s", u.to)
		if err := m.addArchive(u.ctx, u.t, m.archiveFor(PostgreSQL, u.to), u.to, u.log); err != nil {
			return err
		}
		// 先记录：安装到一半的软件包也会被清除。
		u.added = newP.packages
		if err := installPackages(u.ctx, m.h, newP.packages, "", u.log); err != nil {
			return err
		}
	}
	// pg_upgrade 也需要在新版本中提供数据库所使用的
	// 每个扩展。
	var exts []string
	for _, x := range pgExtensions {
		if m.exists(controlFile(u.from, x.name)) && !m.exists(controlFile(u.to, x.name)) {
			exts = append(exts, x.pkg(u.to))
		}
	}
	if len(exts) > 0 {
		u.added = append(u.added, exts...)
		if err := installPackages(u.ctx, m.h, exts, "", u.log); err != nil {
			return err
		}
	}
	// 该软件包可能自己创建了一个空的 main 集群。
	if m.exists("/etc/postgresql/" + u.to + "/main") {
		if _, err := u.run(host.Command{Name: "pg_dropcluster", Args: []string{"--stop", u.to, "main"}}); err != nil {
			return err
		}
	}
	if err := u.failpoint("install"); err != nil {
		return err
	}

	// pg_upgradecluster 将旧集群移动到另一个端口，并使其
	// 只能手动启动；回滚会将其文件放回。
	if u.oldConf, err = readDir(m.h.Path("/etc/postgresql/" + u.from + "/main")); err != nil {
		return err
	}
	u.step("Moving the data to a PostgreSQL %s cluster (pg_upgrade; the old cluster is kept)", u.to)
	env := []string{"LC_ALL=C.UTF-8"}
	if dir, err := u.pgCommonConf(); err != nil {
		return err
	} else if dir != "" {
		env = append(env, "PGSYSCONFDIR="+dir)
		defer os.RemoveAll(m.h.Path(dir))
	}
	u.newCluster = true
	up := host.Command{Name: "pg_upgradecluster", Args: []string{"-v", u.to, "--method=upgrade", "--no-start", u.from, "main"}, Env: env}
	if out, err := u.run(up); err != nil {
		return fmt.Errorf("pg_upgradecluster failed: %s", pgUpgradeReason(out))
	}
	if err := u.failpoint("upgrade"); err != nil {
		return err
	}

	// 新集群启动前会读取 Cpx 的 pg_hba.conf，此时仍是
	// 维护模式下的那一份。
	if err := u.writePGConf(newP, "localhost"); err != nil {
		return err
	}
	u.step("Starting PostgreSQL %s", u.to)
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{"start", newP.unit}}); err != nil {
		return fmt.Errorf("%s did not start (see journalctl -u %s): %w", newP.unit, newP.unit, err)
	}
	if _, err := m.waitFor(u.ctx, PostgreSQL); err != nil {
		return err
	}
	u.step("Refreshing the query planner's statistics")
	if _, err := u.run(host.AsUser("postgres", host.Command{Name: "vacuumdb", Args: []string{"--all", "--analyze-only", "--quiet"}})); err != nil {
		// 在 autovacuum 跟上之前查询会较慢；不涉及
		// 数据安全问题。
		u.note("The statistics could not be refreshed (autovacuum will do it in time): %v", lastLine(err.Error()))
	}
	if err := u.verify(man); err != nil {
		return err
	}

	u.step("Letting the customers' connections in again")
	if err := u.finish(newP); err != nil {
		return err
	}
	// 旧集群保持停止，重启后也是如此。
	_, _ = u.quiet(u.ctx, host.Command{Name: "systemctl", Args: []string{"disable", u.p.unit}})
	now := m.now().UTC()
	u.kept = Kept{Product: u.p.name, From: u.from, To: u.to, Old: u.from + "/main", Dump: u.dir, Upgraded: now, Until: now.Add(UpgradeKeep)}
	u.note("The old cluster (PostgreSQL %s main) is stopped and kept until %s", u.from, u.kept.Until.Format("2006-01-02"))
	return nil
}

// 当新集群必须在没有数据校验和的情况下创建时，
// pgCommonConf 返回一份 postgresql-common 供 pg_upgradecluster 使用的
// 设置的副本：从 PostgreSQL 18 起 initdb 会默认开启校验和，而 pg_upgrade
// 拒绝将没有校验和的集群复制到有校验和的集群中。较旧的
// postgresql-common 发行版（Ubuntu 24.04 的）自身不会要求这一点。
// "" 表示不需要。
func (u *upgrader) pgCommonConf() (string, error) {
	if u.checksums || !newerMajor(u.to, "17") {
		return "", nil
	}
	const src = "/etc/postgresql-common"
	// 升级钩子以 postgres 身份运行，因此不放在转储旁边。
	dir := "/run/cpx-pg-upgrade"
	if err := os.RemoveAll(u.m.h.Path(dir)); err != nil {
		return "", err
	}
	if !u.m.exists(src) {
		if err := os.MkdirAll(u.m.h.Path(dir), 0o755); err != nil {
			return "", err
		}
	} else if _, err := u.m.h.Run(u.ctx, host.Command{Name: "cp", Args: []string{"-a", src, dir}}); err != nil {
		return "", fmt.Errorf("copying %s: %w", src, err)
	}
	conf := u.m.h.Path(dir + "/createcluster.conf")
	b, err := os.ReadFile(conf)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return "", err
	}
	var lines []string
	opts := "--no-data-checksums"
	for _, line := range strings.Split(string(b), "\n") {
		k, v, ok := strings.Cut(line, "=")
		if ok && strings.TrimSpace(k) == "initdb_options" {
			opts = strings.Trim(strings.TrimSpace(v), `'"`) + " " + opts
			continue
		}
		lines = append(lines, line)
	}
	lines = append(lines, "# Cpx: the old cluster has no data checksums.", "initdb_options = '"+strings.TrimSpace(opts)+"'", "")
	return dir, os.WriteFile(conf, []byte(strings.Join(lines, "\n")), 0o644)
}

// pgUpgradeReason 从 pg_upgradecluster 的输出中找出原因：
// pg_upgrade 会在 "Failure, exiting" 之前写入它。
func pgUpgradeReason(out string) string {
	lines := strings.Split(strings.TrimSpace(out), "\n")
	for i, l := range lines {
		if strings.TrimSpace(l) == "Failure, exiting" {
			for j := i - 1; j >= 0; j-- {
				if r := strings.TrimSpace(lines[j]); r != "" {
					return r + " (pg_upgrade)"
				}
			}
		}
	}
	for i := len(lines) - 1; i >= 0; i-- {
		if r := strings.TrimSpace(lines[i]); r != "" && !strings.HasPrefix(r, "Starting old cluster") && r != "Cluster is not running." {
			return r
		}
	}
	return "see /var/log/postgresql"
}

// pgMaintenance 只允许 postgres 账户进入，并结束
// 客户的连接。
func (u *upgrader) pgMaintenance() error {
	u.step("Maintenance mode: closing the customers' connections")
	pg, err := u.m.h.LookupUser("postgres")
	if err != nil {
		return fmt.Errorf("postgres account: %w", err)
	}
	hba := fmt.Sprintf("# %s. Cpx is upgrading PostgreSQL; only the postgres account may connect.\nlocal   all             postgres                                peer\n", txn.Marker)
	if err := u.t.WriteFileMode(pgHBA, []byte(hba), 0o640, 0, pg.GID); err != nil {
		return err
	}
	u.maintenance = true
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{"reload", u.p.unit}}); err != nil {
		return err
	}
	return u.engine().maintenance(u.ctx, true)
}

// writePGConf 写入 Cpx 对未运行集群的设置。
func (u *upgrader) writePGConf(p product, bind string) error {
	if err := os.MkdirAll(u.m.h.Path(filepath.Dir(p.conf)), 0o755); err != nil {
		return err
	}
	return os.WriteFile(u.m.h.Path(p.conf), render(pgConfTmpl, map[string]any{"Marker": txn.Marker, "Bind": bind, "HBA": pgHBA}), 0o644)
}

// finish 让客户进入：在新版本上应用 Cpx 的网络设置（pg_hba.conf
// 以及用户主机的绑定地址）。
func (u *upgrader) finish(p product) error {
	m := u.m
	m.mu.Lock()
	st, err := m.loadState()
	m.mu.Unlock()
	if err != nil {
		return err
	}
	if p.server == MySQL {
		if err := u.t.RemoveFile(readOnlyConf(p)); err != nil {
			return err
		}
	}
	if err := m.writeNetwork(u.t, p, st); err != nil {
		return err
	}
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{"enable", p.unit}}); err != nil {
		return err
	}
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{"restart", p.unit}}); err != nil {
		return fmt.Errorf("%s did not start (see journalctl -u %s): %w", p.unit, p.unit, err)
	}
	if _, err := m.waitFor(u.ctx, p.server); err != nil {
		return err
	}
	if p.server == MySQL {
		// 它已在没有只读设置的情况下重启过；这里只是
		// 再确认一次。
		if err := u.engine().maintenance(u.ctx, false); err != nil {
			return err
		}
	}
	if err := u.failpoint("finish"); err != nil {
		return err
	}
	u.maintenance = false
	return nil
}

// readDir 读取目录中的常规文件。
func readDir(dir string) (map[string][]byte, error) {
	out := map[string][]byte{}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}
	for _, e := range entries {
		if !e.Type().IsRegular() {
			continue
		}
		b, err := os.ReadFile(filepath.Join(dir, e.Name()))
		if err != nil {
			return nil, err
		}
		out[e.Name()] = b
	}
	return out, nil
}

// MySQL 和 MariaDB。

// readOnlyConf 在服务器升级期间使其保持只读，即使
// 新软件包将其启动时也是如此。
func readOnlyConf(p product) string {
	return filepath.Dir(p.conf) + "/zz-cpx-upgrade.cnf"
}

// mysql 原地升级 MySQL 或 MariaDB：先复制数据目录
// 并保存旧软件包，因此回退时可将两者都恢复。
func (u *upgrader) mysql() error {
	m := u.m
	a := m.archiveFor(u.p.name, u.to)
	if err := u.saveDebs(); err != nil {
		return err
	}
	if err := u.mysqlMaintenance(); err != nil {
		return err
	}
	man, err := u.backup()
	if err != nil {
		return err
	}

	u.step("Stopping %s", u.p.unit)
	u.stopped = true
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{"stop", u.p.unit}}); err != nil {
		return err
	}
	u.step("Copying the data directory: %s → %s", u.p.dataDir, u.copyDir)
	if _, err := u.run(host.Command{Name: "cp", Args: []string{"-a", u.p.dataDir, u.copyDir}}); err != nil {
		_ = os.RemoveAll(u.m.h.Path(u.copyDir))
		return fmt.Errorf("copying the data directory: %w", err)
	}
	u.copied = true
	if err := u.failpoint("copy"); err != nil {
		return err
	}

	u.step("Installing %s %s", label(u.p.name), u.to)
	if err := m.addArchive(u.ctx, u.t, a, u.to, u.log); err != nil {
		return err
	}
	pkgs := u.p.packages
	u.installing = true
	inst := host.Command{Name: "apt-get", Args: append([]string{"install", "-y", "-q", "--no-install-recommends", "-o", "Dpkg::Options::=--force-confold"}, pkgs...), Env: aptEnv}
	if _, err := u.run(inst); err != nil {
		return fmt.Errorf("installing %s %s: %w", label(u.p.name), u.to, err)
	}
	if err := u.failpoint("install"); err != nil {
		return err
	}
	p, _ := m.installedProduct(u.p.server)
	u.step("Starting %s (the data dictionary is upgraded to the new version)", p.unit)
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{"restart", p.unit}}); err != nil {
		return fmt.Errorf("%s did not start (see journalctl -u %s): %w", p.unit, p.unit, err)
	}
	if _, err := m.waitFor(u.ctx, MySQL); err != nil {
		return err
	}
	if p.name == MariaDB {
		u.step("Upgrading the system tables (mariadb-upgrade)")
		if _, err := u.run(host.Command{Name: "mariadb-upgrade"}); err != nil {
			return fmt.Errorf("mariadb-upgrade failed: %w", err)
		}
	}
	if err := u.failpoint("upgrade"); err != nil {
		return err
	}
	if err := u.verify(man); err != nil {
		return err
	}
	u.step("Letting the customers' connections in again")
	if err := u.finish(p); err != nil {
		return err
	}
	now := m.now().UTC()
	u.kept = Kept{Product: u.p.name, From: u.from, To: u.to, Old: u.copyDir, Dump: u.dir, Packages: u.debsDir, Upgraded: now, Until: now.Add(UpgradeKeep)}
	u.note("The old data directory (%s) is kept until %s", u.copyDir, u.kept.Until.Format("2006-01-02"))
	return nil
}

// mysqlMaintenance 使服务器只读：客户可以继续读取，
// 但在新版本校验完成之前不会有任何变更。
func (u *upgrader) mysqlMaintenance() error {
	u.step("Maintenance mode: making the databases read-only")
	conf := fmt.Sprintf("# %s. Cpx is upgrading the server; customers cannot change data until it is done.\n[mysqld]\nread_only = ON\n", txn.Marker)
	if err := u.t.WriteFile(readOnlyConf(u.p), []byte(conf)); err != nil {
		return err
	}
	u.maintenance = true
	return u.engine().maintenance(u.ctx, true)
}

// saveDebs 下载已安装版本的软件包，回滚时会把它们再次
// 安装（旧版本无法读取较新大版本的数据目录，
// 且 apt 不会保留旧版本）。
func (u *upgrader) saveDebs() error {
	u.step("Saving the installed version's packages for a way back")
	pkgs, err := u.installedPackages()
	if err != nil {
		return err
	}
	if len(pkgs) == 0 {
		return errors.New("the installed packages could not be listed")
	}
	dir := fmt.Sprintf("%s/upgrade-%s-%s-packages-%s", BackupDir, u.p.name, u.from, u.m.now().UTC().Format("20060102-150405"))
	if err := os.MkdirAll(u.m.h.Path(dir), 0o700); err != nil {
		return err
	}
	// apt-get download 获取候选版本，即已安装大版本的
	// 最新小版本（此时仓库尚未切换）。
	if _, err := u.run(host.Command{Name: "env", Args: append([]string{"-C", dir, "apt-get", "download", "-q"}, pkgs...), Env: aptEnv}); err != nil {
		_ = os.RemoveAll(u.m.h.Path(dir))
		return fmt.Errorf("the packages of %s %s could not be downloaded, so there would be no way back; nothing was changed: %w", label(u.p.name), u.from, err)
	}
	matches, _ := filepath.Glob(u.m.h.Path(dir + "/*.deb"))
	for _, f := range matches {
		u.debs = append(u.debs, dir+"/"+filepath.Base(f))
	}
	if len(u.debs) == 0 && !u.sim() {
		_ = os.RemoveAll(u.m.h.Path(dir))
		return errors.New("no packages were downloaded, so there would be no way back; nothing was changed")
	}
	u.debsDir = dir
	return nil
}

func (u *upgrader) sim() bool {
	_, ok := u.m.h.(*host.Simulator)
	return ok
}

// installedPackages 列出该产品已安装的软件包。
func (u *upgrader) installedPackages() ([]string, error) {
	if sim, ok := u.m.h.(*host.Simulator); ok {
		var out []string
		for _, p := range u.p.packages {
			if sim.PackageInstalled(p) || u.m.exists(u.p.marker) {
				out = append(out, p)
			}
		}
		return out, nil
	}
	patterns := []string{"mysql-*", "mariadb-*", "libmariadb*", "libmysqlclient*", "galera-*"}
	out, err := u.m.h.Run(u.ctx, host.Command{Name: "dpkg-query", Args: append([]string{"-W", "-f=${Package}\t${db:Status-Status}\n"}, patterns...)})
	if err != nil && strings.TrimSpace(out) == "" {
		return nil, err
	}
	var pkgs []string
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(line, "\t")
		if len(f) == 2 && f[1] == "installed" {
			pkgs = append(pkgs, f[0])
		}
	}
	return pkgs, nil
}

// 回滚。

// rollback 将旧版本恢复到升级之前的状态。检查阶段
// 的拒绝没有做任何更改。
func (u *upgrader) rollback() {
	ctx := context.WithoutCancel(u.ctx)
	u.ctx = ctx
	if !u.maintenance && len(u.added) == 0 && u.debsDir == "" {
		_ = u.t.Rollback(ctx)
		return
	}
	fmt.Fprintln(u.log, "↺ "+i18n.T(ctx, "Going back to the old version"))
	var errs []error
	if u.p.server == PostgreSQL {
		errs = u.pgRollback(ctx)
	} else {
		errs = u.mysqlRollback(ctx)
	}
	if u.dir != "" && len(errs) == 0 {
		u.note("The dump taken before the upgrade is kept: %s", u.dir)
	}
	for _, err := range errs {
		fmt.Fprintf(u.log, "  %s\n", i18n.T(ctx, "undo: %v", err))
	}
}

func (u *upgrader) pgRollback(ctx context.Context) []error {
	var errs []error
	m := u.m
	newP := pgProduct(u.to)
	if u.newCluster {
		_, _ = u.quiet(ctx, host.Command{Name: "systemctl", Args: []string{"stop", newP.unit}})
	}
	// 在新集群的文件仍然存在时，Cpx 的 pg_hba.conf（以及
	// 添加过的仓库）会被恢复。
	if err := u.t.Rollback(ctx); err != nil {
		errs = append(errs, err)
	}
	if u.newCluster && m.exists("/etc/postgresql/"+u.to+"/main") {
		if _, err := u.run(host.Command{Name: "pg_dropcluster", Args: []string{"--stop", u.to, "main"}}); err != nil {
			errs = append(errs, err)
		}
		m.pgForget(u.to, "main")
	}
	if len(u.added) > 0 {
		fmt.Fprintf(u.log, "↺ %s\n", i18n.T(ctx, "Removing the installed packages: %s", strings.Join(u.added, " ")))
		_, _ = u.run(host.Command{Name: "apt-get", Args: append([]string{"purge", "-y", "-q"}, u.added...), Env: aptEnv})
	}
	// 旧集群的端口和启动模式会被恢复。
	dir := m.h.Path("/etc/postgresql/" + u.from + "/main")
	changed := false
	for name, b := range u.oldConf {
		if cur, err := os.ReadFile(filepath.Join(dir, name)); err == nil && string(cur) == string(b) {
			continue
		}
		changed = true
		if err := os.WriteFile(filepath.Join(dir, name), b, 0o644); err != nil {
			errs = append(errs, err)
		}
	}
	if _, had := u.oldConf["start.conf"]; u.oldConf != nil && !had {
		// 没有它时，集群会再次随机器启动。
		if err := os.Remove(filepath.Join(dir, "start.conf")); err == nil {
			changed = true
		}
	}
	verb := "reload"
	if u.newCluster || changed {
		// pg_upgradecluster 将其停止了。
		verb = "restart"
		_, _ = u.quiet(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}})
		_, _ = u.quiet(ctx, host.Command{Name: "systemctl", Args: []string{"enable", u.p.unit}})
	}
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{verb, u.p.unit}}); err != nil {
		errs = append(errs, err)
	} else if _, err := m.waitFor(ctx, PostgreSQL); err != nil {
		errs = append(errs, err)
	}
	return errs
}

func (u *upgrader) mysqlRollback(ctx context.Context) []error {
	var errs []error
	m := u.m
	if !u.stopped {
		// 没有替换任何内容：服务器只是重新变为可写。
		if err := u.t.Rollback(ctx); err != nil {
			errs = append(errs, err)
		}
		if u.maintenance {
			if err := u.engine().maintenance(ctx, false); err != nil {
				errs = append(errs, err)
			}
		}
		u.dropDebs()
		return errs
	}
	unit := u.p.unit
	if p, ok := m.installedProduct(u.p.server); ok {
		unit = p.unit
	}
	_, _ = u.quiet(ctx, host.Command{Name: "systemctl", Args: []string{"stop", unit}})
	failed := ""
	if u.copied && m.exists(u.copyDir) {
		// 副本是原来的数据；升级后的那份先移到一边，
		// 直到旧版本再次运行。
		failed = fmt.Sprintf("%s-failed-%s", u.p.dataDir, u.to)
		_ = os.RemoveAll(m.h.Path(failed))
		if _, err := u.run(host.Command{Name: "mv", Args: []string{"-T", u.p.dataDir, failed}}); err != nil {
			errs = append(errs, err)
			failed = ""
		} else if _, err := u.run(host.Command{Name: "mv", Args: []string{"-T", u.copyDir, u.p.dataDir}}); err != nil {
			errs = append(errs, err)
		}
	}
	// Cpx 的文件和旧仓库会被恢复，然后是旧软件包，
	// 它们会用自身的数据启动旧版本。
	if err := u.t.Rollback(ctx); err != nil {
		errs = append(errs, err)
	}
	if u.installing && len(u.debs) > 0 {
		fmt.Fprintf(u.log, "↺ %s\n", i18n.T(ctx, "Installing the %s %s packages again", label(u.p.name), u.from))
		args := append([]string{"install", "-y", "-q", "--allow-downgrades", "-o", "Dpkg::Options::=--force-confold"}, u.debs...)
		if _, err := u.run(host.Command{Name: "apt-get", Args: args, Env: aptEnv}); err != nil {
			errs = append(errs, err)
		}
	}
	p, _ := m.installedProduct(u.p.server)
	if p.unit == "" {
		p = u.p
	}
	if _, err := u.run(host.Command{Name: "systemctl", Args: []string{"restart", p.unit}}); err != nil {
		errs = append(errs, err)
	} else if _, err := m.waitFor(ctx, MySQL); err != nil {
		errs = append(errs, err)
	} else if err := u.engine().maintenance(ctx, false); err != nil {
		errs = append(errs, err)
	} else if failed != "" && len(errs) == 0 {
		// 客户无法向升级后的副本写入：删除它不会丢失
		// 任何内容。
		_ = os.RemoveAll(m.h.Path(failed))
	}
	if len(errs) == 0 {
		u.dropDebs()
	} else if failed != "" {
		u.note("The upgraded data directory is kept for inspection: %s", failed)
	}
	return errs
}

func (u *upgrader) dropDebs() {
	if u.debsDir != "" {
		_ = os.RemoveAll(u.m.h.Path(u.debsDir))
	}
}

// 删除旧版本。

// RemoveOld 删除升级保留的旧版本：PostgreSQL 的旧
// 集群（当没有其他集群使用其软件包时也删除这些软件包），或
// MySQL 或 MariaDB 数据目录的副本以及已保存的软件包。
// 转储保留到 BackupRetention。
func (m *Manager) RemoveOld(ctx context.Context, product string, log io.Writer) error {
	if log == nil {
		log = io.Discard
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	kept := m.loadKept()
	k, ok := kept[product]
	if !ok {
		return invalid("no old version of %s is kept", product)
	}
	if err := m.removeOld(ctx, k, log); err != nil {
		return opError(err)
	}
	delete(kept, product)
	return opError(m.saveKept(kept))
}

func (m *Manager) removeOld(ctx context.Context, k Kept, log io.Writer) error {
	run := func(c host.Command) error {
		fmt.Fprintf(log, "$ %s\n", c)
		c.Stream = log
		_, err := m.h.Run(ctx, c)
		return err
	}
	if k.Product == PostgreSQL {
		v, name, _ := strings.Cut(k.Old, "/")
		if v == m.pgMainVersion() {
			return fmt.Errorf("PostgreSQL %s is the version in use", v)
		}
		if m.exists("/etc/postgresql/" + v + "/" + name) {
			fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Deleting the old cluster (PostgreSQL %s %s)", v, name))
			if err := run(host.Command{Name: "pg_dropcluster", Args: []string{"--stop", v, name}}); err != nil {
				return err
			}
			m.pgForget(v, name)
		}
		// Cpx 自有的集群可能运行在同一版本上。
		if entries, _ := os.ReadDir(m.h.Path("/etc/postgresql/" + v)); len(entries) == 0 {
			pkgs := pgProduct(v).packages
			fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Removing packages: %s", strings.Join(pkgs, " ")))
			if err := run(host.Command{Name: "apt-get", Args: append([]string{"purge", "-y", "-q"}, pkgs...), Env: aptEnv}); err != nil {
				return err
			}
		}
		return nil
	}
	for _, dir := range []string{k.Old, k.Packages} {
		if dir == "" || !m.exists(dir) {
			continue
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Deleting %s", dir))
		if err := os.RemoveAll(m.h.Path(dir)); err != nil {
			return err
		}
	}
	return nil
}

// pgForget 删除 pg_dropcluster 留下的集群残余：Cpx 自有的
// 设置及其所在目录。
func (m *Manager) pgForget(version, name string) {
	dir := "/etc/postgresql/" + version + "/" + name
	if m.exists(dir + "/postgresql.conf") {
		return
	}
	_ = os.Remove(m.h.Path(dir + "/conf.d/cpx.conf"))
	for _, d := range []string{dir + "/conf.d", dir, "/etc/postgresql/" + version} {
		// 只删除空目录。
		_ = os.Remove(m.h.Path(d))
	}
}

// keeps 报告某个保留的旧版本是否仍需要 dir。
func (m *Manager) keeps(dir string) bool {
	for _, k := range m.loadKept() {
		if k.Dump == dir || k.Packages == dir || k.Old == dir {
			return true
		}
	}
	return false
}

// PruneKept 删除保留时间超过 UpgradeKeep 的旧版本。
func (m *Manager) PruneKept(ctx context.Context, log io.Writer) {
	if log == nil {
		log = io.Discard
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	kept := m.loadKept()
	changed := false
	for product, k := range kept {
		if m.now().Before(k.Until) {
			continue
		}
		if err := m.removeOld(ctx, k, log); err != nil {
			continue
		}
		delete(kept, product)
		changed = true
	}
	if changed {
		_ = m.saveKept(kept)
	}
}
