package database

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"text/template"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// product 是 Cpx 可以安装的数据库服务器。
type product struct {
	name     string
	server   string
	packages []string
	// marker 是软件包安装的文件；PostgreSQL 的 marker 取决于
	// 版本（pgProduct）。
	marker  string
	unit    string
	conf    string
	dataDir string
}

var products = map[string]product{
	MySQL: {
		name: MySQL, server: MySQL, packages: []string{"mysql-server"}, marker: "/usr/sbin/mysqld",
		unit: "mysql", conf: "/etc/mysql/mysql.conf.d/zz-cpx.cnf", dataDir: "/var/lib/mysql",
	},
	MariaDB: {
		name: MariaDB, server: MySQL, packages: []string{"mariadb-server", "mariadb-client"}, marker: "/usr/sbin/mariadbd",
		unit: "mariadb", conf: "/etc/mysql/mariadb.conf.d/90-cpx.cnf", dataDir: "/var/lib/mysql",
	},
	PostgreSQL: {
		name: PostgreSQL, server: PostgreSQL, dataDir: "/var/lib/postgresql",
	},
}

// pgHBA 是 PostgreSQL 的客户端认证文件，由 Cpx 持有。
const pgHBA = stateDir + "/pg_hba.conf"

// installedProduct 返回为 server 提供服务的产品（若已安装）。
// 先检查 MariaDB 再检查 MySQL：前者也会提供 mysqld。
func (m *Manager) installedProduct(server string) (product, bool) {
	if server == PostgreSQL {
		// 这些二进制文件也可能服务于其他集群（Cpx 自己的）；
		// 客户的服务器是 "main" 集群。
		if v := m.pgMainVersion(); v != "" {
			return pgProduct(v), true
		}
		return product{}, false
	}
	for _, name := range []string{MariaDB, MySQL} {
		if p := products[name]; p.server == server && m.exists(p.marker) {
			return p, true
		}
	}
	return product{}, false
}

// pgProduct 是大版本 v 的集群对应的 PostgreSQL 产品。
func pgProduct(v string) product {
	p := products[PostgreSQL]
	p.packages = []string{"postgresql-" + v, "postgresql-client-" + v}
	p.marker = "/usr/lib/postgresql/" + v + "/bin/postgres"
	p.unit = "postgresql@" + v + "-main"
	p.conf = "/etc/postgresql/" + v + "/main/conf.d/cpx.conf"
	return p
}

// pgClusterConf 是主集群的 postgresql.conf。
func pgClusterConf(p product) string {
	return filepath.Dir(filepath.Dir(p.conf)) + "/postgresql.conf"
}

// PGVersion 是客户 PostgreSQL 的大版本，未安装时
// 返回 ""。
func (m *Manager) PGVersion() string { return m.pgMainVersion() }

// ServerStatus 描述一个数据库服务器。
type ServerStatus struct {
	Installed bool `json:"installed"`
	// Product 为 mysql、mariadb 或 postgresql。
	Product string `json:"product,omitempty"`
	Running bool   `json:"running"`
	Version string `json:"version,omitempty"`
	// Remote 在它接受其他机器的连接时为 true。
	Remote bool `json:"remote"`
	// Upgrading 在它正在升级到新大版本期间
	// （component.upgrade）为 true；此时其数据库不可使用。
	Upgrading bool   `json:"upgrading,omitempty"`
	Error     string `json:"error,omitempty"`
}

// Status 描述数据库服务器和 Web 管理器。
type Status struct {
	Servers map[string]ServerStatus `json:"servers"`
	Manager ManagerStatus           `json:"manager"`
}

// Status 报告哪些服务器已安装以及它们是否响应。
func (m *Manager) Status(ctx context.Context) Status {
	st := Status{Servers: map[string]ServerStatus{}}
	saved, _ := m.loadState()
	for _, server := range []string{MySQL, PostgreSQL} {
		p, ok := m.installedProduct(server)
		if !ok {
			st.Servers[server] = ServerStatus{}
			continue
		}
		s := ServerStatus{Installed: true, Product: p.name}
		if m.Upgrading() == server {
			s.Upgrading, s.Error = true, ErrUpgrading.Error()
			st.Servers[server] = s
			continue
		}
		ctx, cancel := context.WithTimeout(ctx, 3*time.Second)
		v, err := m.engines[server].version(ctx)
		cancel()
		if err != nil {
			s.Error = lastLine(err.Error())
		} else {
			s.Running, s.Version = true, v
		}
		if saved != nil {
			s.Remote = len(saved.remoteHosts(server)) > 0
		}
		st.Servers[server] = s
	}
	st.Manager = m.managerStatus(ctx)
	return st
}

func lastLine(s string) string {
	s = strings.TrimSpace(s)
	if i := strings.LastIndex(s, "\n"); i >= 0 {
		return s[i+1:]
	}
	return s
}

// InstallSpec 请求安装一个数据库服务器。
type InstallSpec struct {
	// Product 为 mysql、mariadb 或 postgresql。
	Product string `json:"product"`
	// Version 是新服务器获得的大版本，取自 Releases
	// （"" 表示默认）。已安装的服务器保持其自身版本。
	Version string `json:"version,omitempty"`
	// Log 接收进度（软件管理的运行日志）；为 nil 时丢弃。
	Log io.Writer `json:"-"`
}

// InstallResult 描述 Install 的执行结果。
type InstallResult struct {
	Server    string `json:"server"`
	Product   string `json:"product"`
	Installed bool   `json:"installed"`
	Version   string `json:"version"`
}

// Install 在缺失时安装数据库服务器，为其配置 Cpx
// 并启动它。再次运行会修复已停止的服务器。调用失败时
// 新装的服务器会被再次移除；原本就存在的服务器会恢复
// 之前的配置。
func (m *Manager) Install(ctx context.Context, spec InstallSpec) (res InstallResult, err error) {
	p, ok := products[spec.Product]
	if !ok {
		return InstallResult{}, invalid("product must be mysql, mariadb or postgresql")
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	if have, ok := m.installedProduct(p.server); ok && have.name != p.name {
		return InstallResult{}, invalid("%s is installed; MySQL and MariaDB cannot run on the same server", have.name)
	}
	if m.Upgrading() == p.server {
		return InstallResult{}, ErrUpgrading
	}
	res = InstallResult{Server: p.server, Product: p.name}
	dataExisted := m.exists(p.dataDir)
	log := spec.Log
	if log == nil {
		log = io.Discard
	}
	t := txn.New(m.h)
	defer func() {
		if err == nil {
			return
		}
		bg := context.WithoutCancel(ctx)
		if rbErr := t.Rollback(bg); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		if res.Installed {
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"disable", "--now", p.unit}})
			_, _ = m.h.Run(bg, host.Command{Name: "apt-get", Args: append([]string{"purge", "-y", "-q"}, p.packages...), Env: aptEnv})
			_, _ = m.h.Run(bg, host.Command{Name: "apt-get", Args: []string{"autoremove", "-y", "-q"}, Env: aptEnv})
			if !dataExisted {
				_ = os.RemoveAll(m.h.Path(p.dataDir))
			}
		} else if p.unit != "" {
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", p.unit}})
		}
		err = opError(err)
	}()

	if p.server == PostgreSQL {
		v := m.pgMainVersion()
		if v == "" {
			if v, err = pickRelease(PostgreSQL, spec.Version); err != nil {
				return res, err
			}
			if err := m.addArchive(ctx, t, m.archiveFor(PostgreSQL, v), v, log); err != nil {
				return res, err
			}
		}
		p = pgProduct(v)
		if !m.exists(p.marker) {
			if err := installPackages(ctx, m.h, p.packages, "", log); err != nil {
				return res, err
			}
			res.Installed = true
		}
		if !m.exists(pgClusterConf(p)) {
			// 从未安装过，或被移除操作删除。Cpx 自己的
			// 集群使用 5433。
			fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Creating the customer cluster (PostgreSQL %s main, port %s)", v, pgCustomerPort))
			if _, err := m.h.Run(ctx, host.Command{Name: "pg_createcluster", Args: []string{"--port", pgCustomerPort, v, "main"}, Stream: log}); err != nil {
				return res, err
			}
			t.OnUndo(func(ctx context.Context) error {
				_, err := m.h.Run(ctx, host.Command{Name: "pg_dropcluster", Args: []string{"--stop", v, "main"}})
				return err
			})
		}
		// 在 Cpx 提供扩展之前安装的服务器，会在下次
		// 修复或更新时获得对应的软件包。
		m.ensureExtensionPackages(ctx, v, log)
	} else {
		if !m.exists(p.marker) {
			major, err := pickRelease(p.name, spec.Version)
			if err != nil {
				return res, err
			}
			if err := m.addArchive(ctx, t, m.archiveFor(p.name, major), major, log); err != nil {
				return res, err
			}
			// 如果之前的 MariaDB 安装遗留了 /etc/mysql/mariadb.cnf
			// （其中带有 MySQL 8.4 无法理解的 "feedback=OFF"），
			// 在 MySQL 的 postinst 初始化数据目录之前将其删除。
			if p.name == MySQL {
				_, _ = m.h.Run(ctx, host.Command{Name: "rm", Args: []string{"-rf", "/etc/mysql/mariadb.cnf", "/etc/mysql/mariadb.conf.d"}})
			}
			if err := installPackages(ctx, m.h, p.packages, "", log); err != nil {
				return res, err
			}
			res.Installed = true
		}
		p, _ = m.installedProduct(p.server)
	}

	st, err := m.loadState()
	if err != nil {
		return res, err
	}
	if err := m.writeNetwork(t, p, st); err != nil {
		return res, err
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"enable", p.unit}}); err != nil {
		return res, err
	}
	verb := "start"
	if t.Changed || res.Installed {
		verb = "restart"
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, p.unit}}); err != nil {
		return res, fmt.Errorf("%s did not start (see journalctl -u %s): %w", p.unit, p.unit, err)
	}
	if res.Version, err = m.waitFor(ctx, p.server); err != nil {
		return res, err
	}
	if p.server == MySQL {
		st.Flavor = p.name
	}
	if err := m.saveState(st); err != nil {
		return res, err
	}
	return res, nil
}

// waitFor 等待服务器能够响应查询。
func (m *Manager) waitFor(ctx context.Context, server string) (string, error) {
	var err error
	for i := 0; i < 60; i++ {
		var v string
		if v, err = m.engines[server].version(ctx); err == nil {
			return v, nil
		}
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(500 * time.Millisecond):
		}
	}
	return "", fmt.Errorf("%s does not answer: %w", server, err)
}

var aptEnv = []string{"DEBIAN_FRONTEND=noninteractive"}

// installPackages 安装软件包，首次尝试失败时会刷新一次软件包列表。
// preseed 保存 debconf 的应答；设置 log 时会接收 apt 的输出。
func installPackages(ctx context.Context, h host.Host, packages []string, preseed string, log io.Writer) error {
	if preseed != "" {
		if _, err := h.Run(ctx, host.Command{Name: "debconf-set-selections", Stdin: []byte(preseed)}); err != nil {
			return err
		}
	}
	if log != nil {
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Installing packages: %s", strings.Join(packages, " ")))
	}
	inst := host.Command{Name: "apt-get", Args: append([]string{"install", "-y", "-q", "--no-install-recommends"}, packages...), Env: aptEnv, Stream: log}
	if _, err := h.Run(ctx, inst); err == nil {
		return nil
	}
	if _, err := h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: aptEnv, Stream: log}); err != nil {
		return fmt.Errorf("installing %s: %w", strings.Join(packages, ", "), err)
	}
	if _, err := h.Run(ctx, inst); err != nil {
		return fmt.Errorf("installing %s: %w", strings.Join(packages, ", "), err)
	}
	return nil
}

var mysqlConfTmpl = template.Must(template.New("mysql").Parse(`# {{.Marker}}. Manual changes are overwritten.
# Cpx listens on other machines only while a database user may
# connect from one (Databases > user > Remote access).
[mysqld]
bind-address = {{.Bind}}
{{- if .MySQLX}}
mysqlx-bind-address = 127.0.0.1
{{- end}}
local-infile = 0
`))

var pgConfTmpl = template.Must(template.New("pg").Parse(`# {{.Marker}}. Manual changes are overwritten.
listen_addresses = '{{.Bind}}'
hba_file = '{{.HBA}}'
password_encryption = 'scram-sha-256'
`))

var pgHBATmpl = template.Must(template.New("hba").Parse(`# {{.Marker}}. Manual changes are overwritten.
# TYPE  DATABASE        USER            ADDRESS                 METHOD
local   all             postgres                                peer
local   all             all                                     scram-sha-256
host    all             all             127.0.0.1/32            scram-sha-256
host    all             all             ::1/128                 scram-sha-256
local   replication     all                                     peer
host    replication     all             127.0.0.1/32            scram-sha-256
host    replication     all             ::1/128                 scram-sha-256
{{- if .Remote}}

# Users that may connect from other machines.
{{- range .Remote}}
host    all             "{{.User}}"{{.Pad}} {{.Network}}{{.NetPad}} scram-sha-256
{{- end}}
{{- end}}
`))

type hbaLine struct {
	User, Network, Pad, NetPad string
}

func render(t *template.Template, data any) []byte {
	var b bytes.Buffer
	if err := t.Execute(&b, data); err != nil {
		panic(err)
	}
	return b.Bytes()
}

// writeNetwork 写入决定谁可以连接的内容：监听地址，以及
// 对 PostgreSQL 而言的客户端认证文件。它报告服务器必须
// 重启（监听地址）还是重载（pg_hba.conf）。
func (m *Manager) writeNetwork(t *txn.Tx, p product, st *state) error {
	remote := st.remoteHosts(p.server)
	bind := "127.0.0.1"
	if len(remote) > 0 {
		bind = "0.0.0.0"
		switch {
		case !m.hasIPv6():
		case p.name == MariaDB:
			// MariaDB 的 "::" 套接字只支持 IPv6；它改为监听一个
			// 列表。
			bind = "0.0.0.0,::"
		default:
			bind = "::"
		}
	}
	if dir := filepath.Dir(p.conf); !m.exists(dir) {
		if err := t.RootDir(dir, 0o755, 0, 0); err != nil {
			return err
		}
	}
	if p.server == MySQL {
		return t.WriteFile(p.conf, render(mysqlConfTmpl, map[string]any{"Marker": txn.Marker, "Bind": bind, "MySQLX": p.name == MySQL}))
	}
	if len(remote) > 0 {
		bind = "*"
	} else {
		bind = "localhost"
	}
	if err := t.RootDir(stateDir, 0o755, 0, 0); err != nil {
		return err
	}
	var lines []hbaLine
	for _, k := range sortedKeys(st.Users) {
		server, user, _ := strings.Cut(k, "/")
		if server != PostgreSQL {
			continue
		}
		for _, h := range st.Users[k].Hosts {
			for _, n := range pgNetworks(h) {
				lines = append(lines, hbaLine{User: user, Network: n, Pad: pad(len(user)+2, 15), NetPad: pad(len(n), 23)})
			}
		}
	}
	pg, err := m.h.LookupUser("postgres")
	if err != nil {
		return fmt.Errorf("postgres account: %w", err)
	}
	if err := t.WriteFileMode(pgHBA, render(pgHBATmpl, map[string]any{"Marker": txn.Marker, "Remote": lines}), 0o640, 0, pg.GID); err != nil {
		return err
	}
	return t.WriteFile(p.conf, render(pgConfTmpl, map[string]any{"Marker": txn.Marker, "Bind": bind, "HBA": pgHBA}))
}

func pad(n, width int) string {
	if n >= width {
		return ""
	}
	return strings.Repeat(" ", width-n)
}

func sortedKeys[V any](m map[string]V) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	return keys
}

// applyNetwork 在服务器用户的主机变化后重写服务器的网络设置：
// 有新的 pg_hba.conf 时 PostgreSQL 重载，新的监听地址会重启服务器。
// 拒绝该更改的服务器会恢复之前的文件。
func (m *Manager) applyNetwork(ctx context.Context, server string, st *state) (err error) {
	p, ok := m.installedProduct(server)
	if !ok {
		return ErrNotInstalled
	}
	t := txn.New(m.h)
	before, _ := os.ReadFile(m.h.Path(p.conf))
	if err := m.writeNetwork(t, p, st); err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return err
	}
	if !t.Changed {
		return nil
	}
	after, _ := os.ReadFile(m.h.Path(p.conf))
	verb := "reload"
	if !bytes.Equal(before, after) {
		verb = "restart"
	}
	if _, err = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, p.unit}}); err == nil {
		_, err = m.waitFor(ctx, server)
	}
	if err != nil {
		bg := context.WithoutCancel(ctx)
		rbErr := t.Rollback(bg)
		_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", p.unit}})
		return errors.Join(fmt.Errorf("%s rejected the new network settings: %w", p.unit, err), rbErr)
	}
	return nil
}
