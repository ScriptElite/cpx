package database

import (
	"context"
	"fmt"
	"io"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// localHosts 是每个 MySQL 用户都会获得的主机：套接字以及
// 回环地址上的 TCP（当关闭名称解析时，Laravel 的 DB_HOST=127.0.0.1 会用到它）。
var localHosts = []string{"localhost", "127.0.0.1"}

// mysqlPrivileges 是各访问级别对应的权限。
var mysqlPrivileges = map[string]string{
	AccessAll:       "ALL PRIVILEGES",
	AccessReadWrite: "SELECT, INSERT, UPDATE, DELETE, EXECUTE, LOCK TABLES, CREATE TEMPORARY TABLES, SHOW VIEW",
	AccessReadOnly:  "SELECT, LOCK TABLES, SHOW VIEW",
}

// mysqlEngine 以 root 身份通过 mysql 客户端运行 MySQL 或 MariaDB，
// 二者在 Ubuntu 上都通过 Unix 套接字认证。
type mysqlEngine struct {
	h host.Host
	// client 是检测到的 SQL 客户端二进制文件（"mysql" 或 "mariadb"）。
	// MariaDB 11+ 只提供 "mariadb"，不再提供 "mysql" 符号链接。
	client string
	// dumper 是检测到的转储二进制文件（"mysqldump" 或 "mariadb-dump"）。
	dumper string
}

// clientBin 返回 SQL 客户端二进制文件名称，只检测一次。MySQL
// 安装 "mysql"；MariaDB 11 及更高版本只安装 "mariadb"。
func (e *mysqlEngine) clientBin(ctx context.Context) string {
	if e.client == "" {
		e.client = e.pickBin(ctx, "mysql", "mariadb")
	}
	return e.client
}

// dumpBin 返回转储二进制文件名称，只检测一次。
func (e *mysqlEngine) dumpBin(ctx context.Context) string {
	if e.dumper == "" {
		e.dumper = e.pickBin(ctx, "mysqldump", "mariadb-dump")
	}
	return e.dumper
}

// pickBin 尝试 primary，若能运行则返回它；否则回退到 alt。
// "--version" 调用打印后即退出，因此即使服务器未运行
// 也可以安全地用作探测。
func (e *mysqlEngine) pickBin(ctx context.Context, primary, alt string) string {
	if _, err := e.h.Run(ctx, host.Command{Name: primary, Args: []string{"--version"}}); err == nil {
		return primary
	}
	return alt
}

// sqlString 引用字符串字面量。脚本会先设置不含
// NO_BACKSLASH_ESCAPES 的 sql_mode，因此反斜杠是转义符。
func sqlString(s string) string {
	r := strings.NewReplacer(`\`, `\\`, `'`, `\'`, "\x00", `\0`, "\x1a", `\Z`)
	return "'" + r.Replace(s) + "'"
}

func mysqlUser(name, host string) string { return sqlString(name) + "@" + sqlString(host) }

// grantTarget 在 GRANT 和 REVOKE 中指明数据库，其中 _ 和 %
// 除非被转义，否则是通配符。
func grantTarget(db string) string {
	return "`" + strings.NewReplacer("_", `\_`, "%", `\%`).Replace(db) + "`.*"
}

const mysqlPrelude = "SET SESSION sql_mode = REPLACE(@@sql_mode, 'NO_BACKSLASH_ESCAPES', '');\n"

func (e *mysqlEngine) exec(ctx context.Context, script string) (string, error) {
	return run(ctx, e.h, host.Command{Name: e.clientBin(ctx), Args: []string{"--batch", "--skip-column-names"}, Stdin: []byte(mysqlPrelude + script)})
}

func (e *mysqlEngine) version(ctx context.Context) (string, error) {
	out, err := e.exec(ctx, "SELECT VERSION();")
	return strings.TrimSpace(out), err
}

func (e *mysqlEngine) mariadb(ctx context.Context) bool {
	v, _ := e.version(ctx)
	return strings.Contains(strings.ToLower(v), "mariadb")
}

func (e *mysqlEngine) createDatabase(ctx context.Context, name string) error {
	_, err := e.exec(ctx, fmt.Sprintf("CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;", name))
	return err
}

func (e *mysqlEngine) dropDatabase(ctx context.Context, name string) error {
	_, err := e.exec(ctx, fmt.Sprintf("DROP DATABASE IF EXISTS `%s`;", name))
	return err
}

func (e *mysqlEngine) dump(ctx context.Context, name string, w io.Writer, wrap func(host.Command) host.Command) error {
	_, err := e.h.Run(ctx, wrap(host.Command{Name: e.dumpBin(ctx), Args: []string{
		"--single-transaction", "--routines", "--triggers", "--events", "--no-tablespaces", "--default-character-set=utf8mb4", name,
	}, Stdout: w}))
	return err
}

// hostsOf 列出用户存在的主机。
func (e *mysqlEngine) hostsOf(ctx context.Context, user string) ([]string, error) {
	out, err := e.exec(ctx, "SELECT Host FROM mysql.user WHERE User = "+sqlString(user)+";")
	if err != nil {
		return nil, err
	}
	var hosts []string
	for _, l := range strings.Split(out, "\n") {
		if l = strings.TrimSpace(l); l != "" {
			hosts = append(hosts, l)
		}
	}
	return hosts, nil
}

// cloneStatement 返回现有 user@from 的 CREATE USER 语句，
// 以便在不知道密码的情况下创建具有相同密码的 user@host。
func (e *mysqlEngine) cloneStatement(ctx context.Context, user, from string) (string, error) {
	q := "SHOW CREATE USER " + mysqlUser(user, from) + ";"
	if !e.mariadb(ctx) {
		// MySQL 的 caching_sha2_password 哈希是二进制形式。
		q = "SET SESSION print_identified_with_as_hex = ON;\n" + q
	}
	out, err := e.exec(ctx, q)
	if err != nil {
		return "", err
	}
	stmt := strings.TrimSpace(out)
	prefix := "CREATE USER `" + user + "`@`" + from + "`"
	if !strings.HasPrefix(stmt, prefix) {
		return "", fmt.Errorf("unexpected SHOW CREATE USER output for %s@%s", user, from)
	}
	return stmt, nil
}

func (e *mysqlEngine) applyUser(ctx context.Context, name, password string, hosts []string, grants []Grant, _ *userState) error {
	current, err := e.hostsOf(ctx, name)
	if err != nil {
		return err
	}
	if len(current) == 0 && password == "" {
		return invalid("a password is required for the new user %s", name)
	}
	want := slices.Clone(localHosts)
	for _, h := range hosts {
		if mh := mysqlHost(h); !slices.Contains(want, mh) {
			want = append(want, mh)
		}
	}

	var b strings.Builder
	var clone, clonePrefix string
	for _, h := range want {
		switch {
		case slices.Contains(current, h) && password != "":
			fmt.Fprintf(&b, "ALTER USER %s IDENTIFIED BY %s;\n", mysqlUser(name, h), sqlString(password))
		case slices.Contains(current, h):
		case password != "":
			fmt.Fprintf(&b, "CREATE USER %s IDENTIFIED BY %s;\n", mysqlUser(name, h), sqlString(password))
		default:
			// 新主机沿用用户已有的密码。
			if clone == "" {
				from := current[0]
				if slices.Contains(current, "localhost") {
					from = "localhost"
				}
				if clone, err = e.cloneStatement(ctx, name, from); err != nil {
					return err
				}
				clonePrefix = "CREATE USER `" + name + "`@`" + from + "`"
			}
			b.WriteString(strings.Replace(clone, clonePrefix, "CREATE USER "+mysqlUser(name, h), 1) + ";\n")
		}
	}
	for _, h := range current {
		if !slices.Contains(want, h) {
			fmt.Fprintf(&b, "DROP USER %s;\n", mysqlUser(name, h))
		}
	}
	for _, h := range want {
		fmt.Fprintf(&b, "REVOKE ALL PRIVILEGES, GRANT OPTION FROM %s;\n", mysqlUser(name, h))
		for _, g := range grants {
			fmt.Fprintf(&b, "GRANT %s ON %s TO %s;\n", mysqlPrivileges[g.Access], grantTarget(g.Database), mysqlUser(name, h))
		}
	}
	_, err = e.exec(ctx, b.String())
	return err
}

func (e *mysqlEngine) dropUser(ctx context.Context, name string, _ userState) error {
	current, err := e.hostsOf(ctx, name)
	if err != nil || len(current) == 0 {
		return err
	}
	var b strings.Builder
	for _, h := range current {
		fmt.Fprintf(&b, "DROP USER %s;\n", mysqlUser(name, h))
	}
	_, err = e.exec(ctx, b.String())
	return err
}

func (e *mysqlEngine) list(ctx context.Context) (Listing, error) {
	q := "SELECT s.SCHEMA_NAME, IFNULL(SUM(t.DATA_LENGTH + t.INDEX_LENGTH), 0), COUNT(t.TABLE_NAME) FROM information_schema.SCHEMATA s " +
		"LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = s.SCHEMA_NAME GROUP BY s.SCHEMA_NAME;\n" +
		"SELECT User, Host FROM mysql.user ORDER BY User, Host;"
	if !e.mariadb(ctx) {
		// MySQL 默认将表统计信息缓存一天。
		q = "SET SESSION information_schema_stats_expiry = 0;\n" + q
	}
	out, err := e.exec(ctx, q)
	if err != nil {
		return Listing{}, err
	}
	l := Listing{Databases: []DatabaseInfo{}, Users: []UserInfo{}}
	users := map[string]int{}
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(line, "\t")
		switch len(f) {
		case 3:
			if !isCustomerName(f[0]) {
				continue
			}
			size, _ := strconv.ParseInt(f[1], 10, 64)
			tables, _ := strconv.Atoi(f[2])
			l.Databases = append(l.Databases, DatabaseInfo{Name: f[0], Size: size, Tables: tables})
		case 2:
			if !isCustomerName(f[0]) {
				continue
			}
			i, ok := users[f[0]]
			if !ok {
				i = len(l.Users)
				users[f[0]] = i
				l.Users = append(l.Users, UserInfo{Name: f[0], Hosts: []string{}})
			}
			if !slices.Contains(localHosts, f[1]) {
				l.Users[i].Hosts = append(l.Users[i].Hosts, f[1])
			}
		}
	}
	return l, nil
}

func (e *mysqlEngine) createSession(ctx context.Context, user, password, database string, _ time.Time) error {
	u := mysqlUser(user, "127.0.0.1")
	_, err := e.exec(ctx, fmt.Sprintf("CREATE USER %s IDENTIFIED BY %s;\nGRANT ALL PRIVILEGES ON %s TO %s;\n", u, sqlString(password), grantTarget(database), u))
	return err
}

func (e *mysqlEngine) dropSession(ctx context.Context, user, _ string) error {
	_, err := e.exec(ctx, "DROP USER IF EXISTS "+mysqlUser(user, "127.0.0.1")+";")
	return err
}

// rowCounts 统计数据库各表的行数：一次查询为每张表生成
// 一条 COUNT(*)，再由第二次调用执行。
func (e *mysqlEngine) rowCounts(ctx context.Context, db string) (map[string]int64, error) {
	q := "SELECT CONCAT('SELECT ', QUOTE(TABLE_NAME), ', COUNT(*) FROM `', REPLACE(TABLE_SCHEMA, '`', '``'), '`.`', REPLACE(TABLE_NAME, '`', '``'), '`;') " +
		"FROM information_schema.TABLES WHERE TABLE_SCHEMA = " + sqlString(db) + " AND TABLE_TYPE IN ('BASE TABLE', 'SYSTEM VERSIONED') ORDER BY TABLE_NAME;"
	// --raw：语句会按原样返回。
	script, err := run(ctx, e.h, host.Command{Name: e.clientBin(ctx), Args: []string{"--batch", "--raw", "--skip-column-names"}, Stdin: []byte(mysqlPrelude + q)})
	if err != nil {
		return nil, err
	}
	if strings.TrimSpace(script) == "" {
		return map[string]int64{}, nil
	}
	out, err := e.h.Run(ctx, host.Command{Name: e.clientBin(ctx), Args: []string{"--batch", "--skip-column-names"}, Stdin: []byte(mysqlPrelude + script)})
	if err != nil {
		return nil, err
	}
	return parseCounts(out)
}

// maintenance 让服务器对客户只读（root 仍可写入）；
// 持有锁超过一分钟的事务会使其失败。
func (e *mysqlEngine) maintenance(ctx context.Context, on bool) error {
	q := "SET GLOBAL read_only = OFF;"
	if on {
		q = "SET SESSION lock_wait_timeout = 60;\nSET GLOBAL read_only = ON;"
	}
	_, err := e.exec(ctx, q)
	return err
}
