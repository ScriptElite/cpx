// database 包负责运行客户的数据库服务器：MySQL 或
// MariaDB（二者之一）以及 PostgreSQL，这些服务器上的数据库和用户，
// 以及面板无需密码即可让客户登录的 Web 数据库管理器（phpMyAdmin 和 Adminer）。
//
// 这些服务器属于客户。面板将自己的数据保存在一个独立的
// PostgreSQL 实例中，本包从不触碰它。
//
// 命名遵循 cPanel：每个数据库和用户都以拥有它的账户开头
// （"acme_shop"、"acme_app"），实时监控也据此归属连接。
// Cpx 为自身创建的名称包含连字符，而客户名称绝不会包含：
// PostgreSQL 数据库由名为 "<database>-owner" 的角色拥有，
// 一键管理器登录使用短生命周期的用户 "cpx-s-<random>"。
//
// 服务器上的目录布局（Ubuntu 24.04）：
//
//	/etc/cpx/databases/state.json          用户的主机和授权、数据库对应的站点、管理器会话，权限 root 0600
//	/etc/cpx/databases/pg_hba.conf         PostgreSQL 客户端认证（hba_file 指向此处）
//	/etc/mysql/mysql.conf.d/zz-cpx.cnf     MySQL 设置（监听地址）
//	/etc/mysql/mariadb.conf.d/90-cpx.cnf   MariaDB 设置（监听地址）
//	/etc/postgresql/<v>/main/conf.d/cpx.conf  PostgreSQL 设置（监听地址、hba_file）
//	/var/lib/cpx/backups/databases/        删除数据库或升级服务器之前所做的转储，权限 root 0700
//	/etc/cpx/databases/upgrade.json        大版本升级后保留的旧版本
//	/etc/cpx/web/                          cpx-web（Nginx）和 cpx-php（PHP-FPM）：Cpx 自己的 Web 栈
//	/var/lib/cpx/dbadmin/                  管理器的登录页面、会话和临时文件
//
// 面板将自己的数据库、用户和授权保存在自身数据库中，
// 并发送到这里。用户以整体方式应用（密码、主机、授权），
// 因此重复发送同一用户不会产生任何变化。
package database

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"regexp"
	"slices"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

const (
	stateDir  = "/etc/cpx/databases"
	stateFile = stateDir + "/state.json"
	// BackupDir 保存删除数据库之前所做的转储。
	BackupDir = "/var/lib/cpx/backups/databases"
	// BackupRetention 是这些转储的保留时长。
	BackupRetention = 30 * 24 * time.Hour

	// MySQL 表示 MySQL 或 MariaDB，取决于安装的是哪一个。
	MySQL = "mysql"
	// PostgreSQL 表示 PostgreSQL。
	PostgreSQL = "postgresql"
	// MariaDB 是按要求安装的产品；它以
	// MySQL 的形式提供服务。
	MariaDB = "mariadb"

	// MaxDatabaseName 为 PostgreSQL 63 字符标识符中的 "-owner"
	// 角色留出空间。
	MaxDatabaseName = 54
	// MaxUserName 是 MySQL 对用户名的限制。
	MaxUserName = 32
)

// 用户在数据库上可拥有的访问级别。
const (
	AccessAll       = "all"
	AccessReadWrite = "readwrite"
	AccessReadOnly  = "readonly"
)

// ValidationError 表示一个按原样永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个在服务器上失败的合法请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// 在未安装的服务器上执行数据库操作时返回 ErrNotInstalled。
var ErrNotInstalled = errors.New("the database server is not installed")

func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) || errors.Is(err, ErrNotInstalled) || errors.Is(err, ErrUpgrading) {
		return err
	}
	return &OperationError{err}
}

var nameRe = regexp.MustCompile(`^[a-z][a-z0-9_]*$`)

// reserved 是服务器自身账户和数据库的名称。
var reserved = []string{
	"root", "mysql", "sys", "information_schema", "performance_schema", "debian_sys_maint",
	"postgres", "template0", "template1", "public", "admin", "phpmyadmin",
}

// ValidateDatabaseName 校验数据库名称。
func ValidateDatabaseName(n string) error {
	if !nameRe.MatchString(n) || len(n) > MaxDatabaseName {
		return invalid("database name %q must start with a letter, contain only a-z, 0-9 and _ and be at most %d characters", n, MaxDatabaseName)
	}
	if slices.Contains(reserved, n) || strings.HasPrefix(n, "pg_") {
		return invalid("%q is reserved", n)
	}
	return nil
}

// ValidateUserName 校验数据库用户名。
func ValidateUserName(n string) error {
	if !nameRe.MatchString(n) || len(n) > MaxUserName {
		return invalid("user name %q must start with a letter, contain only a-z, 0-9 and _ and be at most %d characters", n, MaxUserName)
	}
	if slices.Contains(reserved, n) || strings.HasPrefix(n, "pg_") || strings.HasPrefix(n, "mysql") {
		return invalid("%q is reserved", n)
	}
	return nil
}

func validateServer(s string) error {
	if s != MySQL && s != PostgreSQL {
		return invalid("server must be %q or %q", MySQL, PostgreSQL)
	}
	return nil
}

func validatePassword(p string) error {
	switch {
	case len(p) < 8:
		return invalid("password must be at least 8 characters")
	case len(p) > 128:
		return invalid("password must be at most 128 characters")
	case strings.ContainsAny(p, "\x00\n\r"):
		return invalid("password must not contain line breaks")
	}
	return nil
}

// Grant 表示用户对一个数据库的访问权限。
type Grant struct {
	Database string `json:"database"`
	Access   string `json:"access"`
}

// userState 是代理关于用户的记忆：PostgreSQL 的客户端认证和
// 监听地址据此构建，以及授权变化时需要收回哪些权限。
type userState struct {
	Hosts  []string `json:"hosts"`
	Grants []Grant  `json:"grants"`
}

// session 表示一次一键管理器登录：一个可访问单个数据库的
// 临时用户。
type session struct {
	Server   string    `json:"server"`
	User     string    `json:"user"`
	Database string    `json:"database"`
	Expires  time.Time `json:"expires"`
}

type state struct {
	// 在 Cpx 设置好 MySQL 服务器后，Flavor 为 "mysql" 或 "mariadb"。
	Flavor string `json:"flavor,omitempty"`
	// Databases 将 "<server>/<name>" 映射到使用它的站点。
	Databases map[string]string    `json:"databases"`
	Users     map[string]userState `json:"users"`
	Sessions  []session            `json:"sessions"`
	// Manager 是 Web 管理器的设置（完成后才有）。
	Manager *ManagerSpec `json:"manager,omitempty"`
	// WebPorts 是 cpx-web 监听的端口，主端口在前
	// （panel.web.ports）；为空表示使用 Manager 的端口，否则使用 DefaultPort。
	WebPorts []int `json:"web_ports,omitempty"`
}

func key(server, name string) string { return server + "/" + name }

// Manager 运行数据库服务器。操作串行执行。
type Manager struct {
	h       host.Host
	engines map[string]engine
	mu      sync.Mutex
	// now 即 time.Now，在测试中被替换。
	now func() time.Time
	// wrap 设置后会包装转储和加载（用于降低备份优先级）。
	wrap func(host.Command) host.Command
	// 设置 Listening 后，测试中用它替代读取其他程序监听的 TCP 端口（ss）。
	Listening func(context.Context) (map[int]bool, error)
	// 设置 Fetch 后，测试中用它替代下载 apt 仓库的签名密钥
	// （缺少密钥时返回 nil）。
	Fetch func(ctx context.Context, url string) ([]byte, error)
	// 设置 FreeSpace 后，测试中用它替代读取保存目录的文件系统所属设备
	// 及其空闲字节数。
	FreeSpace func(dir string) (uint64, int64, error)

	// umu 保护升级过程，以及正在升级大版本的服务器（Upgrade）。
	umu       sync.Mutex
	upgrading string
}

// NewManager 返回用于真实服务器的 Manager。
func NewManager(h host.Host) *Manager {
	return &Manager{h: h, now: time.Now, engines: map[string]engine{
		MySQL:      &mysqlEngine{h: h},
		PostgreSQL: &pgEngine{h: h},
	}}
}

// NewSimulated 返回一个用于演练的 Manager，其服务器将数据库和用户
// 保存在主机根目录下的文件中。
func NewSimulated(h host.Host) *Manager {
	m := NewManager(h)
	for name := range m.engines {
		m.engines[name] = &simEngine{h: h, server: name}
	}
	return m
}

func (m *Manager) loadState() (*state, error) {
	s := &state{Databases: map[string]string{}, Users: map[string]userState{}}
	data, err := os.ReadFile(m.h.Path(stateFile))
	if errors.Is(err, os.ErrNotExist) {
		return s, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(data, s); err != nil {
		return nil, fmt.Errorf("%s: %w", stateFile, err)
	}
	if s.Databases == nil {
		s.Databases = map[string]string{}
	}
	if s.Users == nil {
		s.Users = map[string]userState{}
	}
	return s, nil
}

func (m *Manager) saveState(s *state) error {
	if err := os.MkdirAll(m.h.Path(stateDir), 0o755); err != nil {
		return err
	}
	data, err := json.MarshalIndent(s, "", "  ")
	if err != nil {
		return err
	}
	tmp := m.h.Path(stateFile + ".tmp")
	if err := os.WriteFile(tmp, data, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, m.h.Path(stateFile))
}

// Sites 将（两种服务器的）数据库名称映射到使用它们的站点，
// 供实时监控使用。
func (m *Manager) Sites() map[string]string {
	s, err := m.loadState()
	if err != nil {
		return nil
	}
	out := make(map[string]string, len(s.Databases))
	for k, site := range s.Databases {
		_, name, _ := strings.Cut(k, "/")
		out[name] = site
	}
	return out
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

// hasIPv6 报告内核是否启用了 IPv6。
func (m *Manager) hasIPv6() bool { return m.exists("/proc/net/if_inet6") }

// remoteHosts 列出指定服务器用户的远程主机，并排序。
func (s *state) remoteHosts(server string) []string {
	seen := map[string]bool{}
	for k, u := range s.Users {
		if !strings.HasPrefix(k, server+"/") {
			continue
		}
		for _, h := range u.Hosts {
			seen[h] = true
		}
	}
	out := make([]string, 0, len(seen))
	for h := range seen {
		out = append(out, h)
	}
	sort.Strings(out)
	return out
}

// run 以适合数据库工作的超时时间运行命令。
func run(ctx context.Context, h host.Host, c host.Command) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	return h.Run(ctx, c)
}
