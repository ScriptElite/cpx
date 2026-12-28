package database

import (
	"context"
	"io"
	"slices"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// engine 运行一种数据库服务器。
type engine interface {
	// version 返回正在运行的服务器版本，同时也表明它是否响应。
	version(ctx context.Context) (string, error)
	createDatabase(ctx context.Context, name string) error
	dropDatabase(ctx context.Context, name string) error
	// dump 将数据库写成 SQL。
	dump(ctx context.Context, name string, w io.Writer, wrap func(host.Command) host.Command) error
	// applyUser 创建或修改用户：密码非空时设置（新用户必须提供），
	// 除本机外它可连接的主机，以及它的授权，并收回 prev 中
	// 不再需要的权限。
	applyUser(ctx context.Context, name, password string, hosts []string, grants []Grant, prev *userState) error
	dropUser(ctx context.Context, name string, prev userState) error
	list(ctx context.Context) (Listing, error)
	// createSession 为管理器登录创建一个对单个数据库具有完全访问权限的
	// 临时用户；它会在 expires 时失效。
	createSession(ctx context.Context, user, password, database string, expires time.Time) error
	dropSession(ctx context.Context, user, database string) error
	// credential 返回用户存储的密码，以及该用户是否存在。
	credential(ctx context.Context, name string) (Credential, bool, error)
	// createWithCredential 使用存储的密码创建用户（位于本机的主机上）。
	createWithCredential(ctx context.Context, name string, c Credential) error
	// loadDump 在空数据库中执行从 r 读取的 SQL。
	loadDump(ctx context.Context, name string, r io.Reader, wrap func(host.Command) host.Command) error
	// rowCounts 按表名统计数据库中每张表的行数
	// （升级前后会进行对比）。
	rowCounts(ctx context.Context, db string) (map[string]int64, error)
	// maintenance 在升级期间停止（on）或重新允许客户的更改：
	// PostgreSQL 会断开他们的连接（届时 Cpx 的 pg_hba.conf
	// 不允许其他人接入），MySQL 和 MariaDB 转为只读。
	maintenance(ctx context.Context, on bool) error
}

// Listing 表示服务器所持有的内容：客户数据库及其大小，
// 以及客户用户及其可连接的主机。
type Listing struct {
	Databases []DatabaseInfo `json:"databases"`
	Users     []UserInfo     `json:"users"`
}

// DatabaseInfo 描述一个数据库。
type DatabaseInfo struct {
	Name string `json:"name"`
	// Size 以字节为单位。
	Size   int64 `json:"size"`
	Tables int   `json:"tables"`
}

// UserInfo 描述一个用户。
type UserInfo struct {
	Name  string   `json:"name"`
	Hosts []string `json:"hosts"`
}

// isCustomerName 区分客户数据库和用户，与服务器自身的
// 以及 Cpx 的临时对象。
func isCustomerName(n string) bool {
	return nameRe.MatchString(n) && !slices.Contains(reserved, n) && !hasPrefixAny(n, "pg_", "mysql")
}

func hasPrefixAny(s string, prefixes ...string) bool {
	for _, p := range prefixes {
		if len(s) >= len(p) && s[:len(p)] == p {
			return true
		}
	}
	return false
}

// grantsOn 返回各授权涉及的数据库。
func grantsOn(grants []Grant) []string {
	out := make([]string, 0, len(grants))
	for _, g := range grants {
		out = append(out, g.Database)
	}
	return out
}
