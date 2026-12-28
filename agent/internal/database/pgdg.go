package database

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// PostgreSQL 来自 PostgreSQL 项目自己的软件源
// （apt.postgresql.org，"PGDG"）：Ubuntu 在整个生命周期内每个发行版
// 只提供一个大版本（24.04 上为 16），而该软件源提供所有受支持的版本。
// 客户的服务器会以 Cpx 提供的某个大版本安装（Releases）；之后它固定在
// 该大版本上，并从软件管理获取小版本更新。Cpx 自己的集群（端口 5433）
// 保持 install.sh 赋予它的版本。

// pgdgSources 是列出该软件源的位置；文件名与
// postgresql-common 的 apt.postgresql.org.sh 所写的一致，
// 因此二者能互相找到。
const pgdgSources = "/etc/apt/sources.list.d/pgdg.sources"

// pgdgKeyrings 是 postgresql-common 随附的软件源签名密钥，
// 首选的在前面。
var pgdgKeyrings = []string{
	"/usr/share/postgresql-common/pgdg/apt.postgresql.org.gpg",
	"/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc",
}

// pgCustomerPort 是客户集群的端口；Cpx 自己的集群
// 监听 5433。
const pgCustomerPort = "5432"

// pgMainVersion 是客户集群（"main"）的版本，没有时
// 返回 ""。其二进制文件也必须已安装。
func (m *Manager) pgMainVersion() string {
	confs, _ := filepath.Glob(m.h.Path("/etc/postgresql/*/main/postgresql.conf"))
	best := 0
	for _, c := range confs {
		v := filepath.Base(filepath.Dir(filepath.Dir(c)))
		n, err := strconv.Atoi(v)
		if err != nil || !m.exists("/usr/lib/postgresql/"+v+"/bin/postgres") {
			continue
		}
		best = max(best, n)
	}
	if best == 0 {
		return ""
	}
	return strconv.Itoa(best)
}

func (m *Manager) pgdgListed() bool {
	return m.exists(pgdgSources) || m.exists("/etc/apt/sources.list.d/pgdg.list")
}

func (m *Manager) pgdgKeyring() string {
	for _, k := range pgdgKeyrings {
		if m.exists(k) {
			return k
		}
	}
	return ""
}

func pgdgSource(codename, keyring string) string {
	return fmt.Sprintf("# %s. Added for the customers' PostgreSQL.\nTypes: deb\nURIs: https://apt.postgresql.org/pub/repos/apt\nSuites: %s-pgdg\nComponents: main\nSigned-By: %s\n", txn.Marker, codename, keyring)
}

// ensurePGDG 在尚未列出时向 apt 添加 PostgreSQL 软件源，
// 并刷新软件包列表。失败会让 apt 保持原状。
func (m *Manager) ensurePGDG(ctx context.Context, t *txn.Tx, log io.Writer) error {
	if m.pgdgListed() {
		return nil
	}
	codename := osCodename(m.h.Path("/etc/os-release"))
	if codename == "" {
		return errors.New("the PostgreSQL archive is skipped: the release's codename is unknown")
	}
	keyring := m.pgdgKeyring()
	if keyring == "" {
		// postgresql-common 带有该软件源的密钥。
		if err := installPackages(ctx, m.h, []string{"postgresql-common"}, "", log); err != nil {
			return err
		}
		keyring = m.pgdgKeyring()
	}
	if keyring == "" {
		return errors.New("the PostgreSQL archive is skipped: postgresql-common has no key for it")
	}
	fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Adding the PostgreSQL package archive (apt.postgresql.org)"))
	src := pgdgSource(codename, keyring)
	if err := os.MkdirAll(m.h.Path(filepath.Dir(pgdgSources)), 0o755); err != nil {
		return err
	}
	if err := t.WriteFile(pgdgSources, []byte(src)); err != nil {
		return err
	}
	update := host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv, Stream: log}
	t.OnUndo(func(ctx context.Context) error {
		_, err := m.h.Run(ctx, update)
		return err
	})
	// apt-get update 对无法获取的列表只会警告；
	// --error-on=any 会将其视为失败。
	strict := update
	strict.Args = []string{"update", "-q", "--error-on=any"}
	if _, err := m.h.Run(ctx, strict); err != nil {
		// 无法访问或被拒绝：apt 保持原状。
		_ = os.Remove(m.h.Path(pgdgSources))
		_, _ = m.h.Run(ctx, update)
		return fmt.Errorf("the PostgreSQL archive could not be read: %w", err)
	}
	return nil
}

// osReleaseValue 从 os-release(5) 读取一个字段，不执行它。
func osReleaseValue(path, key string) string {
	b, err := os.ReadFile(path)
	if err != nil {
		return ""
	}
	for _, line := range strings.Split(string(b), "\n") {
		if v, ok := strings.CutPrefix(line, key+"="); ok {
			return strings.Trim(strings.TrimSpace(v), `"'`)
		}
	}
	return ""
}

func osCodename(path string) string { return osReleaseValue(path, "VERSION_CODENAME") }

func osID(path string) string { return osReleaseValue(path, "ID") }
