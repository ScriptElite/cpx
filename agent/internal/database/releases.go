package database

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/aptcache"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// Releases 是 Cpx 安装的大版本，最新的在前；
// 第一个为默认版本。大版本由 Cpx 决定，与 Plesk 和 cPanel 一样：
// 新的大版本（例如 PostgreSQL 19）由经过测试的 Cpx 发行版加入，
// 绝不会由厂商发布即加入。每个版本都来自其厂商自己的 apt 软件源。
// 之前安装的、已不再列出的版本（Ubuntu 的 MySQL 8.0、MariaDB 10.11、
// PostgreSQL 16）会继续在其中运行，并获得小版本更新。
var Releases = map[string][]string{
	MySQL:      {"9.7", "8.4"},
	MariaDB:    {"12.3", "11.8"},
	PostgreSQL: {"18"},
}

// Release 是产品可安装的某个大版本，以及 apt 为其安装的
// 软件包版本（未知时为 ""）。
type Release struct {
	Major   string `json:"major"`
	Default bool   `json:"default,omitempty"`
	Version string `json:"version,omitempty"`
	// From 是主机和路径形式的软件源（aptcache.Candidate）。
	From string `json:"from,omitempty"`
}

// archive 是大版本所来源的 apt 软件源。
type archive struct {
	// id 是探测目录的名称。
	id string
	// sources 是 /etc/apt/sources.list.d 下的文件。
	sources                string
	uri, suite, components string
	// keyring 是软件源的签名密钥（Signed-By）；设置 keyURLs 时，
	// 表示从哪里下载它（通过 HTTPS，来自厂商）。不存在（404）的密钥
	// 会被跳过，因此轮换后的密钥可以在发布前就列入。
	keyring string
	keyURLs []string
	// pkg 是指定候选版本的软件包。
	pkg string
}

const keyringDir = "/etc/apt/keyrings"

func (m *Manager) archiveFor(product, major string) archive {
	osRelease := m.h.Path("/etc/os-release")
	codename := osCodename(osRelease)
	// Oracle 和 MariaDB 分别为 Ubuntu 与 Debian 提供不同的归档路径。
	distribution := "ubuntu"
	if osID(osRelease) == "debian" {
		distribution = "debian"
	}
	switch product {
	case MySQL:
		return archive{
			id: "mysql-" + major, sources: "/etc/apt/sources.list.d/cpx-mysql.sources",
			uri: "https://repo.mysql.com/apt/" + distribution, suite: codename, components: "mysql-" + major + "-lts",
			keyring: keyringDir + "/cpx-mysql.gpg",
			keyURLs: []string{"https://repo.mysql.com/RPM-GPG-KEY-mysql-2025", "https://repo.mysql.com/RPM-GPG-KEY-mysql-2023"},
			pkg:     "mysql-server",
		}
	case MariaDB:
		return archive{
			id: "mariadb-" + major, sources: "/etc/apt/sources.list.d/cpx-mariadb.sources",
			uri: "https://dlm.mariadb.com/repo/mariadb-server/" + major + "/repo/" + distribution, suite: codename, components: "main",
			keyring: keyringDir + "/cpx-mariadb.gpg",
			keyURLs: []string{"https://supplychain.mariadb.com/mariadb-keyring-2019.gpg"},
			pkg:     "mariadb-server",
		}
	}
	return archive{
		id: "pgdg", sources: pgdgSources,
		uri: "https://apt.postgresql.org/pub/repos/apt", suite: codename + "-pgdg", components: "main",
		keyring: m.pgdgKeyring(), pkg: "postgresql-" + major,
	}
}

func (a archive) source() string {
	return fmt.Sprintf("# %s. Added for the customers' database server.\nTypes: deb\nURIs: %s\nSuites: %s\nComponents: %s\nSigned-By: %s\n", txn.Marker, a.uri, a.suite, a.components, a.keyring)
}

// listed 报告 apt 读取的是否正是该软件源。
func (m *Manager) listed(a archive) bool {
	if a.id == "pgdg" {
		return m.pgdgListed()
	}
	b, err := os.ReadFile(m.h.Path(a.sources))
	return err == nil && string(b) == a.source()
}

// pickRelease 校验请求的大版本；"" 表示默认版本。
func pickRelease(product, major string) (string, error) {
	list := Releases[product]
	if major == "" {
		return list[0], nil
	}
	if !slices.Contains(list, major) {
		return "", invalid("%s %s is not offered; choose one of %s", product, major, strings.Join(list, ", "))
	}
	return major, nil
}

// Choices 列出产品可安装的版本，以及 apt 为每个版本会安装的内容。
// apt 未列出的软件源只在 probe（component.check）时读取，且读取到
// 各自的目录中，保持 apt 原状；否则其版本保持未知。
func (m *Manager) Choices(ctx context.Context, product string, probe bool) []Release {
	var out []Release
	for i, major := range Releases[product] {
		r := Release{Major: major, Default: i == 0}
		a := m.archiveFor(product, major)
		var opts []string
		ok := m.listed(a)
		if !ok && probe {
			if o, err := m.probe(ctx, a); err == nil {
				opts, ok = o, true
			}
		}
		if ok {
			out, _ := m.h.Run(ctx, host.Command{Name: "apt-cache", Args: append(slices.Clone(opts), "policy", a.pkg), Env: []string{"LC_ALL=C"}})
			if c := aptcache.Policy(out)[a.pkg]; ofMajor(c.Version, major) {
				r.Version, r.From = c.Version, c.From
			}
		}
		out = append(out, r)
	}
	return out
}

// ofMajor 报告软件包版本是否属于某个大版本：
// "1:11.8.3+maria~ubu2404" 属于 11.8，"18.1-1.pgdg24.04+2" 属于 18。
func ofMajor(version, major string) bool {
	v := aptcache.Upstream(version)
	return v == major || strings.HasPrefix(v, major+".")
}

// probeDir 保存各软件源软件包列表的探测副本。
const probeDir = "/var/lib/cpx/components/probe"

// probe 刷新某个软件源软件包列表的副本，并返回读取该副本
// 而非 apt 自身列表所需的 apt 选项。
func (m *Manager) probe(ctx context.Context, a archive) ([]string, error) {
	if a.suite == "" || (a.keyring == "" && a.keyURLs == nil) {
		// Cpx 自带的 PostgreSQL 会带来 postgresql-common 和
		// PostgreSQL 软件源的密钥，因此这是 Cpx 不认识的发行版。
		return nil, errors.New("the archive cannot be read here")
	}
	dir := probeDir + "/" + a.id
	if err := os.MkdirAll(m.h.Path(dir+"/sources.list.d"), 0o755); err != nil {
		return nil, err
	}
	if a.keyURLs != nil {
		key, err := m.fetchKeys(ctx, a.keyURLs)
		if err != nil {
			return nil, err
		}
		a.keyring = dir + "/keyring.gpg"
		if err := os.WriteFile(m.h.Path(a.keyring), key, 0o644); err != nil {
			return nil, err
		}
	}
	if err := os.WriteFile(m.h.Path(dir+"/sources.list.d/archive.sources"), []byte(a.source()), 0o644); err != nil {
		return nil, err
	}
	opts := []string{
		"-o", "Dir::Etc::SourceList=/dev/null",
		"-o", "Dir::Etc::SourceParts=" + dir + "/sources.list.d",
		"-o", "Dir::State::Lists=" + dir + "/lists",
		"-o", "Dir::Cache::pkgcache=", "-o", "Dir::Cache::srcpkgcache=",
	}
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	if _, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: append(slices.Clone(opts), "update", "-q", "--error-on=any"), Env: aptEnv}); err != nil {
		return nil, err
	}
	return opts, nil
}

// addArchive 向 apt 列出产品某个大版本的软件源（替换另一个大版本的），
// 刷新软件包列表，然后检查 apt 是否确实会安装该大版本。
// 撤销 t 会再次将其移除。
func (m *Manager) addArchive(ctx context.Context, t *txn.Tx, a archive, major string, log io.Writer) error {
	if a.id == "pgdg" {
		if err := m.ensurePGDG(ctx, t, log); err != nil {
			return err
		}
	} else if !m.listed(a) {
		if a.suite == "" {
			return errors.New("the release's codename is unknown")
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Adding the package archive (%s)", strings.TrimPrefix(a.uri, "https://")))
		key, err := m.fetchKeys(ctx, a.keyURLs)
		if err != nil {
			return err
		}
		update := host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv, Stream: log}
		// 最后撤销：文件恢复后再刷新列表。
		t.OnUndo(func(ctx context.Context) error {
			_, err := m.h.Run(ctx, update)
			return err
		})
		for _, d := range []string{keyringDir, filepath.Dir(a.sources)} {
			if err := t.RootDir(d, 0o755, 0, 0); err != nil {
				return err
			}
		}
		if err := t.WriteOwned(a.keyring, key, 0o644, 0, 0); err != nil {
			return err
		}
		if err := t.WriteFile(a.sources, []byte(a.source())); err != nil {
			return err
		}
		strict := update
		strict.Args = []string{"update", "-q", "--error-on=any"}
		if _, err := m.h.Run(ctx, strict); err != nil {
			return fmt.Errorf("the archive %s could not be read: %w", a.uri, err)
		}
	}
	out, _ := m.h.Run(ctx, host.Command{Name: "apt-cache", Args: []string{"policy", a.pkg}, Env: []string{"LC_ALL=C"}})
	if c := aptcache.Policy(out)[a.pkg]; !ofMajor(c.Version, major) {
		return fmt.Errorf("apt offers %s %q, not version %s; is %s reachable?", a.pkg, c.Version, major, a.uri)
	}
	return nil
}

// dropArchive 将已移除产品的软件源从 apt 中删除。
func (m *Manager) dropArchive(ctx context.Context, product string) {
	a := m.archiveFor(product, Releases[product][0])
	if a.id == "pgdg" || !m.exists(a.sources) {
		return
	}
	t := txn.New(m.h)
	if err := t.RemoveFile(a.sources); err == nil {
		_ = os.Remove(m.h.Path(a.keyring))
		_, _ = m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv})
	}
}

// fetchKeys 将软件源的签名密钥下载合并为一个二进制钥匙环。
func (m *Manager) fetchKeys(ctx context.Context, urls []string) ([]byte, error) {
	fetch := m.Fetch
	if fetch == nil {
		fetch = httpFetch
		if _, sim := m.h.(*host.Simulator); sim {
			fetch = func(_ context.Context, url string) ([]byte, error) { return []byte("simulated key from " + url), nil }
		}
	}
	var ring []byte
	var errs []error
	for _, u := range urls {
		b, err := fetch(ctx, u)
		if err != nil {
			errs = append(errs, err)
			continue
		}
		if b == nil {
			continue // 未发布（404）
		}
		if bytes.HasPrefix(bytes.TrimSpace(b), []byte("-----BEGIN PGP")) {
			var bin bytes.Buffer
			if _, err := m.h.Run(ctx, host.Command{Name: "gpg", Args: []string{"--dearmor"}, Stdin: b, Stdout: &bin}); err != nil || bin.Len() == 0 {
				errs = append(errs, fmt.Errorf("%s is not a usable key: %v", u, err))
				continue
			}
			b = bin.Bytes()
		}
		ring = append(ring, b...)
	}
	if len(ring) == 0 {
		return nil, fmt.Errorf("no signing key could be downloaded: %w", errors.Join(errs...))
	}
	return ring, nil
}

// httpFetch 下载一个小文件；缺失（404）时返回 nil。
func httpFetch(ctx context.Context, url string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, err
	}
	res, err := http.DefaultClient.Do(req)
	if err != nil {
		return nil, err
	}
	defer res.Body.Close()
	if res.StatusCode == http.StatusNotFound {
		return nil, nil
	}
	if res.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("%s: %s", url, res.Status)
	}
	return io.ReadAll(io.LimitReader(res.Body, 1<<20))
}
