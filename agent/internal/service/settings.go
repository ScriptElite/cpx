package service

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"syscall"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/tuning"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	nginxConf   = "/etc/nginx/nginx.conf"
	mysqlTuning = "/etc/mysql/mysql.conf.d/zz-cpx-tuning.cnf"
	mariaTuning = "/etc/mysql/mariadb.conf.d/91-cpx-tuning.cnf"
	postfixMain = "/etc/postfix/main.cf"
	pdnsConf    = "/etc/powerdns/pdns-cpx.conf"
	// apacheEnabled 是已启用的 Cpx Apache 配置。
	apacheEnabled = "/etc/apache2/conf-enabled/cpx.conf"
)

// SettingsSpec 指定要读取或修改其设置的服务；修改时，
// 该服务的对应区段保存新值。
type SettingsSpec struct {
	Unit     string           `json:"unit"`
	Nginx    *tuning.Nginx    `json:"nginx,omitempty"`
	Database *tuning.Database `json:"database,omitempty"`
	Postfix  *tuning.Postfix  `json:"postfix,omitempty"`
	Apache   *tuning.Apache   `json:"apache,omitempty"`
	PowerDNS *tuning.PowerDNS `json:"powerdns,omitempty"`
	// PostgreSQL 是客户集群的调优文件。
	PostgreSQL *PGSettings `json:"postgresql,omitempty"`
	// Memcached 是 /etc/memcached.conf 中的内存与连接限制。
	Memcached *MemcachedSettings `json:"memcached,omitempty"`
}

// Settings 返回某个服务当前可修改的设置。
func (m *Manager) Settings(ctx context.Context, unit string) (SettingsSpec, error) {
	d, _, err := m.find(ctx, unit)
	if err != nil {
		return SettingsSpec{}, err
	}
	s := tuning.Load(m.h)
	out := SettingsSpec{Unit: unit}
	switch d.settings {
	case "nginx":
		n := s.Nginx
		// 以 nginx.conf 中的内容为准：它可能被手工修改过。
		if conf, err := os.ReadFile(m.h.Path(nginxConf)); err == nil {
			if v := directive(conf, "worker_processes"); v != "" {
				n.WorkerProcesses = v
			}
			if v, err := strconv.Atoi(directive(conf, "worker_connections")); err == nil {
				n.WorkerConnections = v
			}
			if v, err := strconv.Atoi(strings.TrimSuffix(directive(conf, "keepalive_timeout"), "s")); err == nil {
				n.KeepaliveTimeout = v
			}
			n.WorkerRlimitNofile, _ = strconv.Atoi(directive(conf, "worker_rlimit_nofile"))
		}
		out.Nginx = &n
	case "database":
		db := s.Database
		out.Database = &db
	case "postfix":
		p := s.Postfix
		out.Postfix = &p
	case "apache":
		a := s.Apache
		out.Apache = &a
	case "powerdns":
		p := s.PowerDNS
		out.PowerDNS = &p
	case "postgresql":
		p := m.pgSettings(ctx, pgVersionOf(unit))
		out.PostgreSQL = &p
	case "memcached":
		conf, _ := os.ReadFile(m.h.Path(memcachedConf))
		mc := parseMemcached(conf).MemcachedSettings
		out.Memcached = &mc
	default:
		return SettingsSpec{}, invalid("%s has no settings to change here", d.name)
	}
	return out, nil
}

// directive 返回 Nginx 配置中第一个未注释的指令 name 的值。
func directive(conf []byte, name string) string {
	re := regexp.MustCompile(`(?m)^\s*` + regexp.QuoteMeta(name) + `\s+([^;#]+);`)
	if m := re.FindSubmatch(conf); m != nil {
		return strings.TrimSpace(string(m[1]))
	}
	return ""
}

// setDirective 替换 Nginx 配置中第一个指令 name（无论是否被注释）。
// 若配置中没有该行，则把它加到 block 顶部（block 为 "" 表示主上下文，
// 或 "events"、"http"）。
func setDirective(conf []byte, block, name, value string) ([]byte, error) {
	re := regexp.MustCompile(`(?m)^([ \t]*)(?:#[ \t]*)?` + regexp.QuoteMeta(name) + `[ \t]+[^;\n]*;`)
	if loc := re.FindSubmatchIndex(conf); loc != nil {
		var out bytes.Buffer
		out.Write(conf[:loc[0]])
		out.Write(conf[loc[2]:loc[3]])
		fmt.Fprintf(&out, "%s %s;", name, value)
		out.Write(conf[loc[1]:])
		return out.Bytes(), nil
	}
	at, indent := 0, ""
	if block != "" {
		open := regexp.MustCompile(`(?m)^([ \t]*)` + regexp.QuoteMeta(block) + `[ \t]*\{[^\n]*\n`)
		loc := open.FindSubmatchIndex(conf)
		if loc == nil {
			return nil, fmt.Errorf("%s has no %s block", nginxConf, block)
		}
		at, indent = loc[1], string(conf[loc[2]:loc[3]])+"    "
	}
	var out bytes.Buffer
	out.Write(conf[:at])
	fmt.Fprintf(&out, "%s%s %s;\n", indent, name, value)
	out.Write(conf[at:])
	return out.Bytes(), nil
}

var workersRe = regexp.MustCompile(`^(auto|[1-9][0-9]{0,2})$`)

// ApplySettings 修改服务的设置。在服务重载或重启前会先检查配置；
// 任何失败都会恢复之前的设置。
func (m *Manager) ApplySettings(ctx context.Context, spec SettingsSpec) (SettingsSpec, error) {
	d, st, err := m.find(ctx, spec.Unit)
	if err != nil {
		return SettingsSpec{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	s := tuning.Load(m.h)
	t := txn.New(m.h)
	var apply func() error
	switch d.settings {
	case "nginx":
		n := spec.Nginx
		switch {
		case n == nil:
			return SettingsSpec{}, invalid("nginx settings are missing")
		case !workersRe.MatchString(n.WorkerProcesses):
			return SettingsSpec{}, invalid("worker_processes must be auto or 1-999")
		case n.WorkerConnections < 128 || n.WorkerConnections > 65535:
			return SettingsSpec{}, invalid("worker_connections must be between 128 and 65535")
		case n.ClientMaxBodyMB < 1 || n.ClientMaxBodyMB > 102400:
			return SettingsSpec{}, invalid("client_max_body_size must be between 1 and 102400 MB")
		case n.KeepaliveTimeout < 0 || n.KeepaliveTimeout > 300:
			return SettingsSpec{}, invalid("keepalive_timeout must be between 0 and 300 seconds")
		case n.WorkerRlimitNofile != 0 && (n.WorkerRlimitNofile < 1024 || n.WorkerRlimitNofile > 1048576):
			return SettingsSpec{}, invalid("worker_rlimit_nofile must be between 1024 and 1048576")
		}
		s.Nginx = *n
		apply = func() error { return m.applyNginx(ctx, t, *n) }
	case "database":
		db := spec.Database
		switch {
		case db == nil:
			return SettingsSpec{}, invalid("database settings are missing")
		case db.MaxConnections < 10 || db.MaxConnections > 10000:
			return SettingsSpec{}, invalid("max_connections must be between 10 and 10000")
		case db.BufferPoolMB < 32 || db.BufferPoolMB > 1048576:
			return SettingsSpec{}, invalid("innodb_buffer_pool_size must be between 32 MB and 1 TB")
		case db.MaxAllowedPacketMB < 1 || db.MaxAllowedPacketMB > 1024:
			return SettingsSpec{}, invalid("max_allowed_packet must be between 1 and 1024 MB")
		case db.TmpTableMB != 0 && (db.TmpTableMB < 16 || db.TmpTableMB > 1024):
			return SettingsSpec{}, invalid("tmp_table_size must be between 16 and 1024 MB")
		case db.TableOpenCache != 0 && (db.TableOpenCache < 400 || db.TableOpenCache > 100000):
			return SettingsSpec{}, invalid("table_open_cache must be between 400 and 100000")
		case db.IOCapacity != 0 && (db.IOCapacity < 100 || db.IOCapacity > 20000):
			return SettingsSpec{}, invalid("innodb_io_capacity must be between 100 and 20000")
		case db.SlowLog && (db.LongQueryTime < 1 || db.LongQueryTime > 60):
			return SettingsSpec{}, invalid("long_query_time must be between 1 and 60 seconds")
		}
		if !db.SlowLog {
			db.LongQueryTime = 0
		}
		old := s.Database
		s.Database = *db
		apply = func() error { return m.applyDatabase(ctx, t, d.unit, old, *db) }
	case "postfix":
		p := spec.Postfix
		if p == nil || p.MessageSizeMB < 1 || p.MessageSizeMB > 2048 {
			return SettingsSpec{}, invalid("message_size_limit must be between 1 and 2048 MB")
		}
		s.Postfix = *p
		apply = func() error { return m.applyPostfix(ctx, t, *p) }
	case "apache":
		a := spec.Apache
		switch {
		case a == nil:
			return SettingsSpec{}, invalid("apache settings are missing")
		case a.MaxRequestWorkers < 25 || a.MaxRequestWorkers > 2000:
			return SettingsSpec{}, invalid("MaxRequestWorkers must be between 25 and 2000")
		case a.Timeout < 10 || a.Timeout > 300:
			return SettingsSpec{}, invalid("Timeout must be between 10 and 300 seconds")
		}
		restart := tuning.ApacheServerLimit(*a) != tuning.ApacheServerLimit(s.Apache)
		s.Apache = *a
		apply = func() error { return m.applyApache(ctx, t, *a, restart) }
	case "powerdns":
		p := spec.PowerDNS
		switch {
		case p == nil:
			return SettingsSpec{}, invalid("powerdns settings are missing")
		case p.CacheTTL < 0 || p.CacheTTL > 86400:
			return SettingsSpec{}, invalid("cache-ttl must be between 0 and 86400 seconds")
		case p.NegativeTTL < 0 || p.NegativeTTL > 86400:
			return SettingsSpec{}, invalid("negquery-cache-ttl must be between 0 and 86400 seconds")
		}
		// 辅助名称服务器通过 dns.secondaries.set 设置，它还会修改
		// 区域文件；这里保持原样。
		p.AXFRAllow, p.Catalog = s.PowerDNS.AXFRAllow, s.PowerDNS.Catalog
		s.PowerDNS = *p
		apply = func() error { return m.applyPowerDNS(ctx, t, *p) }
	case "postgresql":
		p := spec.PostgreSQL
		if p == nil {
			return SettingsSpec{}, invalid("postgresql settings are missing")
		}
		if err := p.validate(); err != nil {
			return SettingsSpec{}, err
		}
		v := pgVersionOf(d.unit)
		old := m.pgFileSettings(v)
		apply = func() error { return m.applyPostgres(ctx, t, d.unit, v, old, *p) }
	case "memcached":
		mc := spec.Memcached
		switch {
		case mc == nil:
			return SettingsSpec{}, invalid("memcached settings are missing")
		case mc.MemoryMB < 16 || mc.MemoryMB > 65536:
			return SettingsSpec{}, invalid("memory must be between 16 and 65536 MB")
		case mc.MaxConnections < 64 || mc.MaxConnections > 65536:
			return SettingsSpec{}, invalid("max connections must be between 64 and 65536")
		}
		apply = func() error { return m.applyMemcached(ctx, t, *mc) }
	default:
		return SettingsSpec{}, invalid("%s has no settings to change here", d.name)
	}
	if st.State != "active" && st.State != "reloading" {
		return SettingsSpec{}, invalid("%s is not running; start it first", d.name)
	}
	if err := tuning.Save(t, s); err != nil {
		return SettingsSpec{}, &OperationError{errors.Join(err, t.Rollback(context.WithoutCancel(ctx)))}
	}
	if err := apply(); err != nil {
		var v *ValidationError
		rb := t.Rollback(context.WithoutCancel(ctx))
		m.recover(context.WithoutCancel(ctx), d)
		if errors.As(err, &v) && rb == nil {
			return SettingsSpec{}, err
		}
		return SettingsSpec{}, &OperationError{errors.Join(err, rb)}
	}
	return m.Settings(ctx, spec.Unit)
}

// recover 在恢复旧设置后让服务重新启动。
func (m *Manager) recover(ctx context.Context, d def) {
	if m.sim {
		return
	}
	verb := "reload-or-restart"
	if d.settings == "database" || d.settings == "powerdns" {
		verb = "restart"
	}
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, d.unit + ".service"}})
}

// test 执行配置检查；其失败属于调用方的错误。
func (m *Manager) test(ctx context.Context, name string, args ...string) error {
	if out, err := m.h.Run(ctx, host.Command{Name: name, Args: args}); err != nil {
		return invalid("the service refused the settings, nothing was changed: %s", tail(out, err))
	}
	return nil
}

// legacyBody 是上传限制改为服务器级之前，每个 vhost 各自携带的上限。
var legacyBody = []byte("\n    client_max_body_size 64m;\n")

func (m *Manager) applyNginx(ctx context.Context, t *txn.Tx, n tuning.Nginx) error {
	if err := tuning.WriteNginx(t, n); err != nil {
		return err
	}
	conf, err := os.ReadFile(m.h.Path(nginxConf))
	if err != nil && !m.sim {
		return err
	}
	if err == nil {
		for _, d := range [][3]string{
			{"", "worker_processes", n.WorkerProcesses},
			{"events", "worker_connections", strconv.Itoa(n.WorkerConnections)},
			{"http", "keepalive_timeout", strconv.Itoa(n.KeepaliveTimeout)},
		} {
			if conf, err = setDirective(conf, d[0], d[1], d[2]); err != nil {
				return err
			}
		}
		if n.WorkerRlimitNofile > 0 {
			if conf, err = setDirective(conf, "", "worker_rlimit_nofile", strconv.Itoa(n.WorkerRlimitNofile)); err != nil {
				return err
			}
		} else {
			conf = regexp.MustCompile(`(?m)^[ \t]*worker_rlimit_nofile[ \t]+[^;\n]*;[^\n]*\n`).ReplaceAll(conf, nil)
		}
		if err := t.WriteOwned(nginxConf, conf, 0o644, 0, 0); err != nil {
			return err
		}
	}
	// 较早创建的站点保留着旧限制的副本，这会掩盖服务器级的限制。
	vhosts, _ := filepath.Glob(m.h.Path("/etc/nginx/sites-available/*.conf"))
	for _, f := range vhosts {
		b, err := os.ReadFile(f)
		if err != nil || !txn.HasMarker(b) || !bytes.Contains(b, legacyBody) {
			continue
		}
		abs := "/etc/nginx/sites-available/" + filepath.Base(f)
		if err := t.WriteFile(abs, bytes.ReplaceAll(b, legacyBody, []byte("\n"))); err != nil {
			return err
		}
	}
	if err := m.test(ctx, "nginx", "-t"); err != nil {
		return err
	}
	_, err = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx.service"}})
	return err
}

// DatabaseContent 是 Cpx 为数据库服务器生成的调优文件。
func DatabaseContent(db tuning.Database) []byte {
	var b bytes.Buffer
	fmt.Fprintf(&b, "# %s. Change these on the panel's Services page.\n[mysqld]\n", txn.Marker)
	fmt.Fprintf(&b, "max_connections = %d\ninnodb_buffer_pool_size = %dM\nmax_allowed_packet = %dM\n", db.MaxConnections, db.BufferPoolMB, db.MaxAllowedPacketMB)
	if db.TmpTableMB > 0 {
		fmt.Fprintf(&b, "tmp_table_size = %dM\nmax_heap_table_size = %dM\n", db.TmpTableMB, db.TmpTableMB)
	}
	if db.TableOpenCache > 0 {
		fmt.Fprintf(&b, "table_open_cache = %d\n", db.TableOpenCache)
	}
	if db.IOCapacity > 0 {
		fmt.Fprintf(&b, "innodb_io_capacity = %d\ninnodb_io_capacity_max = %d\n", db.IOCapacity, 2*db.IOCapacity)
	}
	if db.SlowLog {
		fmt.Fprintf(&b, "slow_query_log = 1\nslow_query_log_file = %s\nlong_query_time = %d\n", tuning.SlowLogFile, db.LongQueryTime)
	}
	return b.Bytes()
}

// DynamicStatements 是一组 SET GLOBAL 语句，可在不重启的情况下把
// 运行中的服务器从 old 调整为 db；Cpx 修改的每项设置都能在运行中
// 修改。恢复为服务器默认值的设置会被设为 DEFAULT。
func DynamicStatements(old, db tuning.Database) []string {
	var out []string
	num := func(name string, from, to int, scale int64) {
		if from == to {
			return
		}
		if to == 0 {
			out = append(out, fmt.Sprintf("SET GLOBAL %s = DEFAULT", name))
			return
		}
		out = append(out, fmt.Sprintf("SET GLOBAL %s = %d", name, int64(to)*scale))
	}
	num("max_connections", old.MaxConnections, db.MaxConnections, 1)
	num("max_allowed_packet", old.MaxAllowedPacketMB, db.MaxAllowedPacketMB, 1<<20)
	num("tmp_table_size", old.TmpTableMB, db.TmpTableMB, 1<<20)
	num("max_heap_table_size", old.TmpTableMB, db.TmpTableMB, 1<<20)
	num("table_open_cache", old.TableOpenCache, db.TableOpenCache, 1)
	if old.IOCapacity != db.IOCapacity {
		// innodb_io_capacity 不得超过 innodb_io_capacity_max：先提高
		// 上限，最后再降低。
		capacity, ceiling := "SET GLOBAL innodb_io_capacity = DEFAULT", "SET GLOBAL innodb_io_capacity_max = DEFAULT"
		if db.IOCapacity > 0 {
			capacity = fmt.Sprintf("SET GLOBAL innodb_io_capacity = %d", db.IOCapacity)
			ceiling = fmt.Sprintf("SET GLOBAL innodb_io_capacity_max = %d", 2*db.IOCapacity)
		}
		if db.IOCapacity > old.IOCapacity && db.IOCapacity > 0 {
			out = append(out, ceiling, capacity)
		} else {
			out = append(out, capacity, ceiling)
		}
	}
	if old.SlowLog != db.SlowLog || old.LongQueryTime != db.LongQueryTime {
		if db.SlowLog {
			out = append(out,
				fmt.Sprintf("SET GLOBAL slow_query_log_file = '%s'", tuning.SlowLogFile),
				fmt.Sprintf("SET GLOBAL long_query_time = %d", db.LongQueryTime),
				"SET GLOBAL slow_query_log = ON")
		} else {
			out = append(out, "SET GLOBAL slow_query_log = OFF", "SET GLOBAL long_query_time = DEFAULT")
		}
	}
	// 缓冲池在后台增长或收缩，因此放在最后处理。
	num("innodb_buffer_pool_size", old.BufferPoolMB, db.BufferPoolMB, 1<<20)
	return out
}

func (m *Manager) applyDatabase(ctx context.Context, t *txn.Tx, unit string, old, db tuning.Database) error {
	file := mysqlTuning
	if unit == "mariadb" {
		file = mariaTuning
	}
	if err := t.RootDir(filepath.Dir(file), 0o755, 0, 0); err != nil {
		return err
	}
	if err := t.WriteFile(file, DatabaseContent(db)); err != nil {
		return err
	}
	if !t.Changed || m.sim {
		return nil
	}
	// 运行中的服务器会立即采用新值；文件则使其在重启后仍然有效。
	// 只有在此失败时才会重启服务器。
	if stmts := DynamicStatements(old, db); len(stmts) > 0 {
		// MariaDB 11+ 只提供 "mariadb"，没有 "mysql" 符号链接。
		for _, bin := range []string{"mysql", "mariadb"} {
			if _, err := m.h.Run(ctx, host.Command{Name: bin, Args: []string{"--batch", "-e", strings.Join(stmts, "; ")}}); err == nil {
				return nil
			}
		}
	}
	if unit == "mysql" {
		if err := m.test(ctx, "mysqld", "--validate-config"); err != nil {
			return err
		}
	}
	if out, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"restart", unit + ".service"}}); err != nil {
		return fmt.Errorf("%s did not start with the new settings: %s", unit, tail(out, err))
	}
	return nil
}

func (m *Manager) applyPostfix(ctx context.Context, t *txn.Tx, p tuning.Postfix) error {
	main, err := os.ReadFile(m.h.Path(postfixMain))
	if err != nil {
		return err
	}
	re := regexp.MustCompile(`(?m)^message_size_limit\s*=.*$`)
	line := fmt.Appendf(nil, "message_size_limit = %d", int64(p.MessageSizeMB)<<20)
	if re.Match(main) {
		main = re.ReplaceAll(main, line)
	} else {
		main = append(append(main, line...), '\n')
	}
	if err := t.WriteOwned(postfixMain, main, 0o644, 0, 0); err != nil {
		return err
	}
	if err := m.test(ctx, "postfix", "check"); err != nil {
		return err
	}
	_, err = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "postfix.service"}})
	return err
}

func (m *Manager) applyApache(ctx context.Context, t *txn.Tx, a tuning.Apache, restart bool) error {
	if err := t.WriteFile(tuning.ApacheConf, tuning.ApacheContent(a)); err != nil {
		return err
	}
	if err := m.test(ctx, "apache2ctl", "configtest"); err != nil {
		return err
	}
	// 平滑重载会保留旧的进程槽数量。
	verb := "reload"
	if restart {
		verb = "restart"
	}
	_, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, "apache2.service"}})
	return err
}

func (m *Manager) applyPowerDNS(ctx context.Context, t *txn.Tx, p tuning.PowerDNS) error {
	path := m.h.Path(pdnsConf)
	conf, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	// 该文件保存 API 密钥：会保留其权限模式和所属组。
	gid := 0
	if fi, err := os.Stat(path); err == nil {
		if st, ok := fi.Sys().(*syscall.Stat_t); ok {
			gid = int(st.Gid)
		}
	}
	if err := t.WriteFileMode(pdnsConf, tuning.SetPowerDNS(conf, p), 0o640, 0, gid); err != nil {
		return err
	}
	if err := m.test(ctx, "pdns_server", "--config-name=cpx", "--config=check"); err != nil {
		return err
	}
	// PowerDNS 无法重载设置；重启需要一点时间。
	if out, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"restart", "pdns@cpx.service"}}); err != nil {
		return fmt.Errorf("PowerDNS did not start with the new settings: %s", tail(out, err))
	}
	return nil
}
