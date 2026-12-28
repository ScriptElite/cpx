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

// pgEngine 以 postgres 账户通过 psql 运行 PostgreSQL。
//
// 每个客户数据库由无法登录的角色 "<database>-owner" 拥有。
// 拥有完全访问权限的用户是该角色的成员，并通过按数据库的角色设置
// 在该数据库中以其身份行事：其中任何用户创建的表都归属于
// owner 角色，因此每个拥有完全访问权限的用户都能使用它们。
// 读写和只读用户则获得表权限，同样适用于之后创建的表
// （默认权限）。
type pgEngine struct {
	h host.Host
}

func pgIdent(n string) string { return `"` + strings.ReplaceAll(n, `"`, `""`) + `"` }

// pgString 引用字符串字面量；脚本会先开启标准
// 遵循字符串（standard conforming strings）。
func pgString(s string) string { return "'" + strings.ReplaceAll(s, "'", "''") + "'" }

func ownerRole(db string) string { return db + "-owner" }

func (e *pgEngine) exec(ctx context.Context, db, script string) (string, error) {
	return run(ctx, e.h, host.AsUser("postgres", host.Command{
		Name:  "psql",
		Args:  []string{"-X", "-q", "-A", "-t", "-F", "\t", "-v", "ON_ERROR_STOP=1", "-d", db},
		Stdin: []byte("SET standard_conforming_strings = on;\n" + script),
	}))
}

func (e *pgEngine) version(ctx context.Context) (string, error) {
	out, err := e.exec(ctx, "postgres", "SHOW server_version;")
	v, _, _ := strings.Cut(strings.TrimSpace(out), " ")
	return v, err
}

func (e *pgEngine) exists(ctx context.Context, query string) (bool, error) {
	out, err := e.exec(ctx, "postgres", query)
	return strings.TrimSpace(out) == "1", err
}

func (e *pgEngine) createDatabase(ctx context.Context, name string) error {
	owner := ownerRole(name)
	var b strings.Builder
	found, err := e.exists(ctx, "SELECT 1 FROM pg_roles WHERE rolname = "+pgString(owner)+";")
	if err != nil {
		return err
	}
	if !found {
		fmt.Fprintf(&b, "CREATE ROLE %s NOLOGIN;\n", pgIdent(owner))
	}
	if found, err = e.exists(ctx, "SELECT 1 FROM pg_database WHERE datname = "+pgString(name)+";"); err != nil {
		return err
	}
	if !found {
		fmt.Fprintf(&b, "CREATE DATABASE %s OWNER %s TEMPLATE template0 ENCODING 'UTF8';\n", pgIdent(name), pgIdent(owner))
	}
	fmt.Fprintf(&b, "REVOKE ALL ON DATABASE %s FROM PUBLIC;\nGRANT CONNECT, TEMPORARY ON DATABASE %s TO %s;\n", pgIdent(name), pgIdent(name), pgIdent(owner))
	_, err = e.exec(ctx, "postgres", b.String())
	return err
}

func (e *pgEngine) dropDatabase(ctx context.Context, name string) error {
	_, err := e.exec(ctx, "postgres", fmt.Sprintf("DROP DATABASE IF EXISTS %s WITH (FORCE);\nDROP ROLE IF EXISTS %s;\n", pgIdent(name), pgIdent(ownerRole(name))))
	return err
}

func (e *pgEngine) dump(ctx context.Context, name string, w io.Writer, wrap func(host.Command) host.Command) error {
	_, err := e.h.Run(ctx, wrap(host.AsUser("postgres", host.Command{Name: "pg_dump", Args: []string{"--format=plain", "--no-acl", "-d", name}, Stdout: w})))
	return err
}

// databases 列出存在的客户数据库。
func (e *pgEngine) databases(ctx context.Context) ([]string, error) {
	out, err := e.exec(ctx, "postgres", "SELECT datname FROM pg_database WHERE NOT datistemplate;")
	if err != nil {
		return nil, err
	}
	var dbs []string
	for _, l := range strings.Split(out, "\n") {
		if l = strings.TrimSpace(l); isCustomerName(l) {
			dbs = append(dbs, l)
		}
	}
	return dbs, nil
}

// revokeIn 收回用户在 db 上的全部权限（在 db 中执行）。
func revokeIn(owner, user string) string {
	o, u := pgIdent(owner), pgIdent(user)
	return fmt.Sprintf(`REVOKE ALL ON ALL TABLES IN SCHEMA public FROM %[2]s;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM %[2]s;
REVOKE ALL ON SCHEMA public FROM %[2]s;
ALTER DEFAULT PRIVILEGES FOR ROLE %[1]s IN SCHEMA public REVOKE ALL ON TABLES FROM %[2]s;
ALTER DEFAULT PRIVILEGES FOR ROLE %[1]s IN SCHEMA public REVOKE ALL ON SEQUENCES FROM %[2]s;
`, o, u)
}

// grantIn 授予用户对 db 的表权限（在 db 中执行）。
func grantIn(owner, user, access string) string {
	tables, seqs := "SELECT, INSERT, UPDATE, DELETE", "USAGE, SELECT, UPDATE"
	if access == AccessReadOnly {
		tables, seqs = "SELECT", "SELECT"
	}
	o, u := pgIdent(owner), pgIdent(user)
	return fmt.Sprintf(`GRANT USAGE ON SCHEMA public TO %[2]s;
GRANT %[3]s ON ALL TABLES IN SCHEMA public TO %[2]s;
GRANT %[4]s ON ALL SEQUENCES IN SCHEMA public TO %[2]s;
ALTER DEFAULT PRIVILEGES FOR ROLE %[1]s IN SCHEMA public GRANT %[3]s ON TABLES TO %[2]s;
ALTER DEFAULT PRIVILEGES FOR ROLE %[1]s IN SCHEMA public GRANT %[4]s ON SEQUENCES TO %[2]s;
`, o, u, tables, seqs)
}

func (e *pgEngine) applyUser(ctx context.Context, name, password string, _ []string, grants []Grant, prev *userState) error {
	found, err := e.exists(ctx, "SELECT 1 FROM pg_roles WHERE rolname = "+pgString(name)+";")
	if err != nil {
		return err
	}
	if !found && password == "" {
		return invalid("a password is required for the new user %s", name)
	}
	existing, err := e.databases(ctx)
	if err != nil {
		return err
	}
	touched := grantsOn(grants)
	if prev != nil {
		touched = append(touched, grantsOn(prev.Grants)...)
	}
	slices.Sort(touched)
	touched = slices.Compact(touched)

	u := pgIdent(name)
	var b strings.Builder
	switch {
	case !found:
		fmt.Fprintf(&b, "CREATE ROLE %s LOGIN PASSWORD %s;\n", u, pgString(password))
	case password != "":
		fmt.Fprintf(&b, "ALTER ROLE %s LOGIN PASSWORD %s;\n", u, pgString(password))
	}
	// 客户用户绝不能看到其他客户的数据库。
	for _, db := range touched {
		if !slices.Contains(existing, db) {
			continue
		}
		fmt.Fprintf(&b, "REVOKE %s FROM %s;\nALTER ROLE %s IN DATABASE %s RESET role;\nREVOKE ALL ON DATABASE %s FROM %s;\n",
			pgIdent(ownerRole(db)), u, u, pgIdent(db), pgIdent(db), u)
	}
	for _, g := range grants {
		if !slices.Contains(existing, g.Database) {
			return invalid("database %s does not exist", g.Database)
		}
		if g.Access == AccessAll {
			fmt.Fprintf(&b, "GRANT %s TO %s;\nALTER ROLE %s IN DATABASE %s SET role = %s;\n", pgIdent(ownerRole(g.Database)), u, u, pgIdent(g.Database), pgString(ownerRole(g.Database)))
		} else {
			fmt.Fprintf(&b, "GRANT CONNECT ON DATABASE %s TO %s;\n", pgIdent(g.Database), u)
		}
	}
	if _, err := e.exec(ctx, "postgres", b.String()); err != nil {
		return err
	}
	// 表权限存在于各数据库内部。
	for _, db := range touched {
		if !slices.Contains(existing, db) {
			continue
		}
		script := revokeIn(ownerRole(db), name)
		for _, g := range grants {
			if g.Database == db && g.Access != AccessAll {
				script += grantIn(ownerRole(db), name, g.Access)
			}
		}
		if _, err := e.exec(ctx, db, script); err != nil {
			return err
		}
	}
	return nil
}

func (e *pgEngine) dropUser(ctx context.Context, name string, prev userState) error {
	found, err := e.exists(ctx, "SELECT 1 FROM pg_roles WHERE rolname = "+pgString(name)+";")
	if err != nil || !found {
		return err
	}
	existing, err := e.databases(ctx)
	if err != nil {
		return err
	}
	// 用户拥有的对象（按理不应拥有任何对象）会转交给数据库的
	// owner 角色；其权限随 DROP OWNED 一并移除。
	for _, db := range existing {
		if !slices.Contains(grantsOn(prev.Grants), db) {
			continue
		}
		if _, err := e.exec(ctx, db, fmt.Sprintf("REASSIGN OWNED BY %s TO %s;\nDROP OWNED BY %s;\n", pgIdent(name), pgIdent(ownerRole(db)), pgIdent(name))); err != nil {
			return err
		}
	}
	_, err = e.exec(ctx, "postgres", fmt.Sprintf("DROP OWNED BY %s;\nDROP ROLE %s;\n", pgIdent(name), pgIdent(name)))
	return err
}

func (e *pgEngine) list(ctx context.Context) (Listing, error) {
	out, err := e.exec(ctx, "postgres", "SELECT 'd', datname, pg_database_size(datname) FROM pg_database WHERE NOT datistemplate;\n"+
		"SELECT 'u', rolname, '' FROM pg_roles WHERE rolcanlogin ORDER BY rolname;")
	if err != nil {
		return Listing{}, err
	}
	l := Listing{Databases: []DatabaseInfo{}, Users: []UserInfo{}}
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(line, "\t")
		if len(f) != 3 || !isCustomerName(f[1]) {
			continue
		}
		if f[0] == "d" {
			size, _ := strconv.ParseInt(f[2], 10, 64)
			l.Databases = append(l.Databases, DatabaseInfo{Name: f[1], Size: size, Tables: e.tables(ctx, f[1])})
		} else {
			l.Users = append(l.Users, UserInfo{Name: f[1], Hosts: []string{}})
		}
	}
	return l, nil
}

// tables 统计数据库的表数（无法读取时返回 -1）。
func (e *pgEngine) tables(ctx context.Context, db string) int {
	out, err := e.exec(ctx, db, "SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace "+
		"WHERE c.relkind IN ('r', 'p') AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\\_toast%';")
	if err != nil {
		return -1
	}
	n, err := strconv.Atoi(strings.TrimSpace(out))
	if err != nil {
		return -1
	}
	return n
}

func (e *pgEngine) createSession(ctx context.Context, user, password, database string, expires time.Time) error {
	u := pgIdent(user)
	_, err := e.exec(ctx, "postgres", fmt.Sprintf("CREATE ROLE %s LOGIN PASSWORD %s VALID UNTIL %s;\nGRANT %s TO %s;\nALTER ROLE %s IN DATABASE %s SET role = %s;\n",
		u, pgString(password), pgString(expires.UTC().Format(time.RFC3339)), pgIdent(ownerRole(database)), u, u, pgIdent(database), pgString(ownerRole(database))))
	return err
}

func (e *pgEngine) dropSession(ctx context.Context, user, _ string) error {
	found, err := e.exists(ctx, "SELECT 1 FROM pg_roles WHERE rolname = "+pgString(user)+";")
	if err != nil || !found {
		return err
	}
	// 它的连接会先行断开；它不拥有任何对象（它以 owner
	// 角色行事）。
	_, err = e.exec(ctx, "postgres", fmt.Sprintf("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = %s;\nDROP ROLE %s;\n", pgString(user), pgIdent(user)))
	return err
}

// rowCounts 以超级用户身份统计数据库各表的行数（分区各自
// 单独统计，分区表本身不计）。
func (e *pgEngine) rowCounts(ctx context.Context, db string) (map[string]int64, error) {
	script := `SELECT format('SELECT %L, count(*) FROM %I.%I;', n.nspname || '.' || c.relname, n.nspname, c.relname)
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE c.relkind = 'r' AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\_toast%' AND n.nspname NOT LIKE 'pg\_temp%'
ORDER BY 1 \gexec
`
	out, err := e.h.Run(ctx, host.AsUser("postgres", host.Command{
		Name:  "psql",
		Args:  []string{"-X", "-q", "-A", "-t", "-F", "\t", "-v", "ON_ERROR_STOP=1", "-d", db},
		Stdin: []byte("SET standard_conforming_strings = on;\n" + script),
	}))
	if err != nil {
		return nil, err
	}
	return parseCounts(out)
}

func (e *pgEngine) maintenance(ctx context.Context, on bool) error {
	if !on {
		return nil
	}
	_, err := e.exec(ctx, "postgres", "SELECT count(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE backend_type = 'client backend' AND usename IS DISTINCT FROM 'postgres' AND pid <> pg_backend_pid();")
	return err
}

// parseCounts 解析 "table<TAB>rows" 形式的行。
func parseCounts(out string) (map[string]int64, error) {
	counts := map[string]int64{}
	for _, line := range strings.Split(out, "\n") {
		if line == "" {
			continue
		}
		i := strings.LastIndexByte(line, '\t')
		if i < 0 {
			return nil, fmt.Errorf("unexpected output: %q", line)
		}
		n, err := strconv.ParseInt(strings.TrimSpace(line[i+1:]), 10, 64)
		if err != nil {
			return nil, fmt.Errorf("unexpected output: %q", line)
		}
		counts[line[:i]] = n
	}
	return counts, nil
}

func (e *pgEngine) hasDatabase(ctx context.Context, db string) (bool, error) {
	return e.exists(ctx, "SELECT 1 FROM pg_database WHERE datname = "+pgString(db)+";")
}

func (e *pgEngine) extensions(ctx context.Context, db string) (map[string]string, error) {
	out, err := e.exec(ctx, db, "SELECT extname, extversion FROM pg_extension;")
	if err != nil {
		return nil, err
	}
	exts := map[string]string{}
	for _, line := range strings.Split(out, "\n") {
		if name, v, ok := strings.Cut(strings.TrimSpace(line), "\t"); ok {
			exts[name] = v
		}
	}
	return exts, nil
}

// createExtension 以超级用户在 public 模式中创建扩展，
// 该模式数据库的每个用户都可使用。
func (e *pgEngine) createExtension(ctx context.Context, db, name string) error {
	_, err := e.exec(ctx, db, fmt.Sprintf("CREATE EXTENSION IF NOT EXISTS %s SCHEMA public;\n", pgIdent(name)))
	return err
}

func (e *pgEngine) dropExtension(ctx context.Context, db, name string) error {
	_, err := e.exec(ctx, db, fmt.Sprintf("DROP EXTENSION IF EXISTS %s RESTRICT;\n", pgIdent(name)))
	if err != nil && strings.Contains(err.Error(), "other objects depend on it") {
		return errInUse
	}
	return err
}
