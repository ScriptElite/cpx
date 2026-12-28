package monitor

import (
	"context"
	"os"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

const (
	mysqlSocket    = "/run/mysqld/mysqld.sock"
	postgresSocket = "/run/postgresql/.s.PGSQL.5432"
)

// readDatabases 列出运行在本机上、属于客户的数据库服务器的连接。客户
// 数据库和用户按账户命名（cPanel 风格："<account>" 或
// "<account>_<name>"），并据此归因到站点。
func readDatabases(ctx context.Context, h host.Host) ([]dbConn, []string) {
	var conns []dbConn
	var servers []string
	if _, err := os.Stat(h.Path(mysqlSocket)); err == nil {
		// MariaDB 11+ 只提供 "mariadb"，没有 "mysql" 符号链接。
		for _, bin := range []string{"mysql", "mariadb"} {
			c, err := query(ctx, h, host.Command{Name: bin, Args: []string{"--batch", "--skip-column-names", "-e",
				"SELECT USER, IFNULL(DB, ''), COMMAND, TIME FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()"}}, "mysql")
			if err == nil {
				conns = append(conns, c...)
				servers = append(servers, "mysql")
				break
			}
		}
	}
	if _, err := os.Stat(h.Path(postgresSocket)); err == nil {
		c, err := query(ctx, h, asPostgres(host.Command{Name: "psql", Args: []string{"-XAtq", "-F", "\t", "-c",
			"SELECT usename, datname, CASE WHEN state = 'active' THEN 'Query' ELSE 'Sleep' END, " +
				"COALESCE(EXTRACT(EPOCH FROM now() - query_start)::int, 0) FROM pg_stat_activity " +
				"WHERE backend_type = 'client backend' AND pid <> pg_backend_pid()"}}), "postgresql")
		if err == nil {
			conns = append(conns, c...)
			servers = append(servers, "postgresql")
		}
	}
	return conns, servers
}

// asPostgres 以 postgres 账户运行 c，效果与 runuser 类似，但不打开 PAM
// 登录会话：runuser 每次采样都会打开并关闭一个，于是每两秒 agent 的
// journal 里就会多出一对 "session opened/closed for user postgres"。
func asPostgres(c host.Command) host.Command {
	return host.Command{Name: "setpriv", Args: append([]string{"--reuid=postgres", "--regid=postgres", "--init-groups", "--reset-env", "--", c.Name}, c.Args...)}
}

func query(ctx context.Context, h host.Host, c host.Command, server string) ([]dbConn, error) {
	ctx, cancel := context.WithTimeout(ctx, time.Second)
	defer cancel()
	out, err := h.Run(ctx, c)
	if err != nil {
		return nil, err
	}
	var conns []dbConn
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(line, "\t")
		if len(f) != 4 || f[0] == "" {
			continue
		}
		cmd := f[2]
		if cmd == "Daemon" || cmd == "Binlog Dump" {
			continue
		}
		secs, _ := strconv.Atoi(f[3])
		active := cmd != "Sleep"
		if !active {
			secs = 0
		}
		conns = append(conns, dbConn{Server: server, User: f[0], DB: f[1], Active: active, Seconds: secs})
	}
	return conns, nil
}

// ownsDatabase 报告某个数据库用户或名称是否属于 account。
func ownsDatabase(account, name string) bool {
	return name == account || strings.HasPrefix(name, account+"_")
}
