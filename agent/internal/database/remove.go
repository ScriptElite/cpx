package database

import (
	"context"
	"fmt"
	"io"
	"os"
	"slices"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// removePackages 是移除产品时要清除的内容：服务器及其引入的
// 版本软件包。PostgreSQL 会保留其软件包，因为机器上的其他集群
// 可能会用到；只删除客户的集群。
var removePackages = map[string][]string{
	MySQL:   {"mysql-server*", "mysql-client*"},
	MariaDB: {"mariadb-server*", "mariadb-client*"},
}

// ComponentBackups 保存被移除服务器遗留的内容。
const ComponentBackups = "/var/lib/cpx/backups/components"

// Remove 卸载不包含任何客户数据库或用户的数据库服务器。
// MySQL 或 MariaDB 的数据目录（此时只剩系统数据库）会移动到
// ComponentBackups，以便之后安装另一个产品；PostgreSQL 的
// 客户集群会被删除。
func (m *Manager) Remove(ctx context.Context, productName string, w io.Writer) (err error) {
	p, ok := products[productName]
	if !ok {
		return invalid("product must be mysql, mariadb or postgresql")
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	have, ok := m.installedProduct(p.server)
	if !ok || have.name != p.name {
		return invalid("%s is not installed", productName)
	}
	if m.Upgrading() == p.server {
		return ErrUpgrading
	}
	if k, ok := m.loadKept()[p.name]; ok {
		return invalid("%s %s is kept from the last upgrade; remove the old version first", label(k.Product), k.From)
	}
	p = have
	st, err := m.loadState()
	if err != nil {
		return opError(err)
	}
	var dbs, users int
	for k := range st.Databases {
		if strings.HasPrefix(k, p.server+"/") {
			dbs++
		}
	}
	for k := range st.Users {
		if strings.HasPrefix(k, p.server+"/") {
			users++
		}
	}
	if dbs > 0 || users > 0 {
		return invalid("%s still has %d customer databases and %d users; delete them first", productName, dbs, users)
	}

	t := txn.New(m.h)
	stopped := false
	defer func() {
		if err == nil {
			return
		}
		bg := context.WithoutCancel(ctx)
		if rbErr := t.Rollback(bg); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		if stopped {
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"enable", "--now", p.unit}})
		}
		err = opError(err)
	}()

	fmt.Fprintln(w, "▸ "+i18n.T(ctx, "Stopping %s", p.unit))
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"disable", "--now", p.unit}, Stream: w}); err != nil {
		return err
	}
	stopped = true
	if err := t.RemoveFile(p.conf); err != nil {
		return err
	}
	if p.server == PostgreSQL {
		if err := t.RemoveFile(pgHBA); err != nil {
			return err
		}
		v := strings.TrimSuffix(strings.TrimPrefix(p.unit, "postgresql@"), "-main")
		fmt.Fprintf(w, "▸ %s\n", i18n.T(ctx, "Removing the customer cluster (PostgreSQL %s main)", v))
		if _, err := m.h.Run(ctx, host.Command{Name: "pg_dropcluster", Args: []string{"--stop", v, "main"}, Stream: w}); err != nil {
			return err
		}
	} else {
		pkgs := removePackages[p.name]
		if p.name == MySQL && m.exists(m.archiveFor(MySQL, Releases[MySQL][0]).sources) {
			// Oracle 的软件包。
			pkgs = append(slices.Clone(pkgs), "mysql-community-server*", "mysql-community-client*")
		}
		fmt.Fprintf(w, "▸ %s\n", i18n.T(ctx, "Removing packages: %s", strings.Join(pkgs, " ")))
		purge := host.Command{Name: "apt-get", Args: append([]string{"purge", "-y", "-q"}, pkgs...), Env: aptEnv, Stream: w}
		if _, err := m.h.Run(ctx, purge); err != nil {
			return err
		}
		_, _ = m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"autoremove", "-y", "-q"}, Env: aptEnv, Stream: w})
		// mariadb-common 可能残留（libmariadb3 将其作为依赖保留），
		// 并留下 /etc/mysql/mariadb.cnf，其中含有 "feedback=OFF"
		// 等仅适用于 MariaDB 的指令。该文件存在时 MySQL 8.4
		// 会拒绝启动，因此将其删除，以便用户之后能安装 MySQL。
		if p.name == MariaDB {
			_, _ = m.h.Run(ctx, host.Command{Name: "rm", Args: []string{"-rf", "/etc/mysql/mariadb.cnf", "/etc/mysql/mariadb.conf.d"}})
		}
		// 下一次安装可能选择另一个大版本，或另一个产品。
		m.dropArchive(ctx, p.name)
		// 至此服务器已不存在；其系统数据库会被移到一旁，
		// 而不是留在原处让另一个产品发生冲突。
		if m.exists(p.dataDir) {
			dest := fmt.Sprintf("%s/%s-%s", ComponentBackups, p.name, m.now().UTC().Format("20060102-150405"))
			fmt.Fprintf(w, "▸ %s\n", i18n.T(ctx, "Moving the data folder to %s", dest))
			if err := os.MkdirAll(m.h.Path(ComponentBackups), 0o700); err == nil {
				_ = os.Rename(m.h.Path(p.dataDir), m.h.Path(dest))
			}
		}
		st.Flavor = ""
	}
	// 服务器不存在后已没有任何可供回滚的内容。
	_ = m.saveState(st)
	return nil
}

// AdminPHP 是 Web 数据库管理器所使用的 PHP 版本，
// 未设置时为 ""。
func (m *Manager) AdminPHP() string { return m.adminPHP() }

// Installed 将已安装的服务器映射到其产品和 systemd 单元：
// "mysql" → ("mariadb", "mariadb")。
func (m *Manager) Installed() map[string][2]string {
	out := map[string][2]string{}
	for _, server := range []string{MySQL, PostgreSQL} {
		if p, ok := m.installedProduct(server); ok {
			out[server] = [2]string{p.name, p.unit}
		}
	}
	return out
}
