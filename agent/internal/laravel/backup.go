package laravel

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 单个应用的备份：其实时代码、.env、storage 和数据库，
// 每次备份在 /var/lib/cpx/backups/laravel/<domain> 下保存为一个 tar 文件，
// 仅 root 可读。客户账户通过管道生成和读取这些归档（tar、数据库工具），
// 因此客户主目录中的内容绝不会以 root 身份被读取或写入，
// 客户也无法修改或删除备份。
//
// 备份内部：
//
//	manifest.json        包含的内容，以及版本和数据库信息
//	code.tar.gz          当前运行的版本（不含 node_modules）
//	env                  .env 文件
//	storage.tar.gz       storage/，不含缓存、会话和日志
//	database.sql.gz      mysqldump 或 pg_dump 的输出
//	database.sqlite.gz   或 SQLite 数据库文件

const (
	backupDir     = "/var/lib/cpx/backups/laravel"
	backupTimeout = 2 * time.Hour
	readChunkSize = 4 << 20
)

// 备份中可以包含的应用部分。
var backupParts = []string{"code", "env", "storage", "database"}

// BackupSpec 创建一次备份。
type BackupSpec struct {
	App
	ID    string   `json:"id"`
	Parts []string `json:"parts"`
	// Run 若设置，表示进度追加到的运行日志。
	Run string `json:"run"`
}

// BackupResult 描述一次已完成的备份。
type BackupResult struct {
	ID   string `json:"id"`
	Size int64  `json:"size"`
	// Parts 是备份各部分的大小。
	Parts map[string]int64 `json:"parts"`
	// Skipped 是请求但未备份的部分及其原因。
	Skipped  map[string]string `json:"skipped"`
	Release  string            `json:"release"`
	Database string            `json:"database"`
}

// Manifest 对应 manifest.json。
type Manifest struct {
	Version  int              `json:"version"`
	Domain   string           `json:"domain"`
	Path     string           `json:"path"`
	Release  string           `json:"release"`
	Created  time.Time        `json:"created"`
	Parts    map[string]int64 `json:"parts"`
	Database string           `json:"database"`
}

// RestoreSpec 把备份的某些部分恢复回去。
type RestoreSpec struct {
	App
	ID    string   `json:"id"`
	Parts []string `json:"parts"`
	Run   string   `json:"run"`
}

// RestoreResult 说明已恢复的内容。
type RestoreResult struct {
	Restored []string `json:"restored"`
	Current  string   `json:"current"`
}

func validParts(parts []string) error {
	if len(parts) == 0 {
		return invalid("choose at least one of code, env, storage and database")
	}
	for _, p := range parts {
		if !contains(backupParts, p) {
			return invalid("part %q must be code, env, storage or database", p)
		}
	}
	return nil
}

func backupFile(domain, id string) string { return backupDir + "/" + domain + "/" + id + ".tar" }

// BackupFile 是 domain 上应用的备份 id 所存放的位置。
func BackupFile(domain, id string) string { return backupFile(domain, id) }

// envPath 和 storagePath 是应用存放 .env 和 storage 的位置：
// Cpx 部署的版本位于 shared/，其他应用则位于应用目录。
func (a App) envPath() string {
	if a.Path == CurrentPath {
		return baseDir(a.Target) + "/shared/.env"
	}
	return a.dir() + "/.env"
}

func (a App) storagePath() string {
	if a.Path == CurrentPath {
		return baseDir(a.Target) + "/shared/storage"
	}
	return a.dir() + "/storage"
}

// logger 把进度追加到运行日志，或将其丢弃。
func (m *Manager) logger(domain, run string) (io.Writer, func()) {
	if run == "" {
		return io.Discard, func() {}
	}
	f, err := m.openRun(domain, run)
	if err != nil {
		return io.Discard, func() {}
	}
	return f, func() { f.Close() }
}

// Backup 为应用创建一次备份。
func (m *Manager) Backup(ctx context.Context, spec BackupSpec) (res BackupResult, err error) {
	if err := spec.App.validate(); err != nil {
		return BackupResult{}, err
	}
	if err := validateID("backup", spec.ID); err != nil {
		return BackupResult{}, err
	}
	if err := validParts(spec.Parts); err != nil {
		return BackupResult{}, err
	}
	if spec.Run != "" {
		if err := validateID("run", spec.Run); err != nil {
			return BackupResult{}, err
		}
	}
	if err := m.requireApp(spec.App); err != nil {
		return BackupResult{}, err
	}
	ctx, cancel := context.WithTimeout(ctx, backupTimeout)
	defer cancel()
	log, closeLog := m.logger(spec.Domain, spec.Run)
	defer closeLog()
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "Backup failed: %s", err))
			err = &OperationError{err}
		}
	}()

	dir := backupDir + "/" + spec.Domain
	if err := m.backupDirs(spec.Domain); err != nil {
		return BackupResult{}, err
	}
	if m.exists(backupFile(spec.Domain, spec.ID)) {
		return BackupResult{}, fmt.Errorf("backup %s exists already", spec.ID)
	}
	tmp := m.h.Path(dir + "/." + spec.ID + ".parts")
	_ = os.RemoveAll(tmp)
	if err := os.Mkdir(tmp, 0o700); err != nil {
		return BackupResult{}, err
	}
	defer os.RemoveAll(tmp)

	res = BackupResult{ID: spec.ID, Parts: map[string]int64{}, Skipped: map[string]string{}}
	man := Manifest{Version: 1, Domain: spec.Domain, Path: spec.Path, Created: time.Now().UTC(), Parts: res.Parts}
	if spec.Path == CurrentPath {
		res.Release = m.currentRelease(spec.Target)
		man.Release = res.Release
	}
	env := parseEnv(m.envContent(ctx, spec.Target, spec.envPath()))
	var files []string
	for _, part := range backupParts {
		if !contains(spec.Parts, part) {
			continue
		}
		name, skip, err := m.backupPart(ctx, spec.App, part, env, tmp, log, &res)
		if err != nil {
			return BackupResult{}, err
		}
		if skip != "" {
			res.Skipped[part] = skip
			fmt.Fprintf(log, "  %s\n", i18n.T(ctx, "%s skipped: %s", partLabel(ctx, part), skip))
			continue
		}
		fi, err := os.Stat(filepath.Join(tmp, name))
		if err != nil {
			return BackupResult{}, err
		}
		res.Parts[part] = fi.Size()
		files = append(files, name)
	}
	if len(files) == 0 {
		return BackupResult{}, errors.New("there was nothing to back up")
	}
	man.Database = res.Database
	mb, _ := json.MarshalIndent(man, "", "  ")
	if err := os.WriteFile(filepath.Join(tmp, "manifest.json"), mb, 0o600); err != nil {
		return BackupResult{}, err
	}
	out := m.h.Path(backupFile(spec.Domain, spec.ID))
	if err := writeTar(out+".part", tmp, append([]string{"manifest.json"}, files...)); err != nil {
		os.Remove(out + ".part")
		return BackupResult{}, err
	}
	if err := os.Rename(out+".part", out); err != nil {
		return BackupResult{}, err
	}
	fi, err := os.Stat(out)
	if err != nil {
		return BackupResult{}, err
	}
	res.Size = fi.Size()
	fmt.Fprintf(log, "✓ %s\n", i18n.T(ctx, "Backup done: %s", humanSize(res.Size)))
	return res, nil
}

// partLabel 在日志中给出备份某部分的名称。
func partLabel(ctx context.Context, part string) string {
	if l := i18n.T(ctx, map[string]string{"code": "Code", "database": "Database"}[part]); l != "" {
		return l
	}
	return part
}

// backupDirs 创建 /var/lib/cpx/backups/laravel/<domain>，仅 root 可用。
func (m *Manager) backupDirs(domain string) error {
	t := txn.New(m.h)
	for _, d := range []string{"/var/lib/cpx", "/var/lib/cpx/backups", backupDir, backupDir + "/" + domain} {
		mode := os.FileMode(0o700)
		if d == "/var/lib/cpx" {
			mode = 0o755
		}
		if err := t.RootDir(d, mode, 0, 0); err != nil {
			return err
		}
	}
	return nil
}

// backupPart 将某一部分写入 tmp 并返回其文件名，
// 或返回被跳过的原因。
func (m *Manager) backupPart(ctx context.Context, a App, part string, env map[string]string, tmp string, log io.Writer, res *BackupResult) (string, string, error) {
	switch part {
	case "code":
		src := a.dir()
		excludes := []string{"--exclude=./node_modules"}
		if a.Path == CurrentPath {
			if res.Release == "" {
				return "", i18n.T(ctx, "no release is live"), nil
			}
			src = baseDir(a.Target) + "/releases/" + res.Release
		} else {
			excludes = append(excludes, "--exclude=./storage", "--exclude=./.env")
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Archiving code"))
		return "code.tar.gz", "", m.userTar(ctx, a.Target, src, excludes, filepath.Join(tmp, "code.tar.gz"))
	case "env":
		if !m.exists(a.envPath()) {
			return "", i18n.T(ctx, "there is no .env file"), nil
		}
		b, err := m.readFile(ctx, a.Target, a.envPath(), maxEnv)
		if err != nil {
			return "", "", err
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, ".env copied"))
		return "env", "", os.WriteFile(filepath.Join(tmp, "env"), b, 0o600)
	case "storage":
		if !m.isDir(a.storagePath()) {
			return "", "storage directory missing", nil
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Archiving storage (without cache, sessions and logs)"))
		return "storage.tar.gz", "", m.userTar(ctx, a.Target, a.storagePath(),
			[]string{"--exclude=./framework/cache", "--exclude=./framework/sessions", "--exclude=./framework/views", "--exclude=./logs"}, filepath.Join(tmp, "storage.tar.gz"))
	}
	db, err := dbConfig(ctx, a, env)
	if err != nil {
		return "", err.Error(), nil
	}
	res.Database = db.Driver
	if db.Driver == "sqlite" {
		if !m.exists(db.Database) {
			return "", i18n.T(ctx, "there is no SQLite file"), nil
		}
		fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Copying the SQLite database (%s)", strings.TrimPrefix(db.Database, siteDir(a.Target)+"/")))
		return "database.sqlite.gz", "", m.toGzip(ctx, m.cmd(a.Target, "/", nil, "cat", db.Database), "reading the SQLite database", filepath.Join(tmp, "database.sqlite.gz"))
	}
	c, err := m.dumpCommand(ctx, a.Target, db)
	if err != nil {
		return "", err.Error(), nil
	}
	tool := "mysqldump"
	if db.Driver == "pgsql" {
		tool = "pg_dump"
	}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Dumping the database (%s, %s)", db.Driver, db.Database))
	return "database.sql.gz", "", m.toGzip(ctx, c, tool, filepath.Join(tmp, "database.sql.gz"))
}

// userTar 以站点账户身份把 dir 归档到 file。
func (m *Manager) userTar(ctx context.Context, t Target, dir string, excludes []string, file string) error {
	f, err := os.OpenFile(file, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	args := append(append([]string{"-czf", "-"}, excludes...), "-C", dir, ".")
	c := m.cmd(t, "/", nil, "tar", args...)
	c.Stdout = f
	if out, err := m.h.Run(ctx, c); err != nil {
		return fmt.Errorf("tar failed: %s", firstLine(out))
	}
	return f.Close()
}

// toGzip 运行 c 并将其输出压缩写入 file。
func (m *Manager) toGzip(ctx context.Context, c host.Command, what, file string) error {
	f, err := os.OpenFile(file, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	gz := gzip.NewWriter(f)
	c.Stdout = gz
	if out, err := m.h.Run(ctx, c); err != nil {
		return fmt.Errorf("%s failed: %s", what, firstLine(out))
	}
	if err := gz.Close(); err != nil {
		return err
	}
	return f.Close()
}

// DBConfig 是应用 .env 中的数据库连接。
type DBConfig struct {
	Driver   string
	Host     string
	Port     string
	Database string
	Username string
	Password string
}

// dbWordRe 防止连接设置被当作命令行选项读取。
var dbWordRe = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_.@:%-]*$`)

func dbConfig(ctx context.Context, a App, env map[string]string) (DBConfig, error) {
	db := DBConfig{Driver: env["DB_CONNECTION"], Host: env["DB_HOST"], Port: env["DB_PORT"], Database: env["DB_DATABASE"], Username: env["DB_USERNAME"], Password: env["DB_PASSWORD"]}
	switch db.Driver {
	case "sqlite":
		switch {
		case db.Database == "":
			db.Database = a.dir() + "/database/database.sqlite"
		case !strings.HasPrefix(db.Database, "/"):
			db.Database = a.dir() + "/" + db.Database
		}
		if strings.Contains(db.Database, "..") || !strings.HasPrefix(db.Database, "/home/"+a.User+"/") {
			return DBConfig{}, errors.New(i18n.T(ctx, "the SQLite file is not in the site's folder"))
		}
		return db, nil
	case "mysql", "mariadb", "pgsql":
	case "":
		return DBConfig{}, errors.New(i18n.T(ctx, ".env does not define a database connection"))
	default:
		return DBConfig{}, errors.New(i18n.T(ctx, "%s databases cannot be backed up", db.Driver))
	}
	if db.Host == "" || db.Host == "localhost" {
		db.Host = "127.0.0.1"
	}
	if db.Port == "" {
		db.Port = map[string]string{"pgsql": "5432"}[db.Driver]
		if db.Port == "" {
			db.Port = "3306"
		}
	}
	for _, w := range []string{db.Host, db.Port, db.Database, db.Username} {
		if !dbWordRe.MatchString(w) {
			return DBConfig{}, errors.New(i18n.T(ctx, "the database settings in .env could not be read"))
		}
	}
	return db, nil
}

// dumpCommand 是用于 db 的 mysqldump 或 pg_dump，以站点账户身份运行。
// 密码通过环境变量传递，绝不出现在命令行上。
func (m *Manager) dumpCommand(ctx context.Context, t Target, db DBConfig) (host.Command, error) {
	var c host.Command
	switch db.Driver {
	case "pgsql":
		if !m.sim && !m.exists("/usr/bin/pg_dump") {
			return c, errors.New(i18n.T(ctx, "pg_dump is not installed (postgresql-client)"))
		}
		c = m.cmd(t, "/", nil, "pg_dump", "--clean", "--if-exists", "--no-owner", "--no-privileges", "--host="+db.Host, "--port="+db.Port, "--username="+db.Username, "--dbname="+db.Database)
		c.Env = []string{"PGPASSWORD=" + db.Password}
	default:
		bin := m.mysqlDumpBin()
		if !m.sim && !m.exists("/usr/bin/"+bin) {
			return c, errors.New(i18n.T(ctx, "mysqldump is not installed (mysql-client)"))
		}
		c = m.cmd(t, "/", nil, bin, m.mysqldumpArgs(ctx, db)...)
		c.Env = []string{"MYSQL_PWD=" + db.Password}
	}
	return c, nil
}

// mysqldumpArgs 只使用站点用户自身的权限导出单个数据库：
// 一致的 InnoDB 快照（--single-transaction），且不做任何需要
// RELOAD 或 FLUSH_TABLES 的操作。不读取选项文件
// （--no-defaults），因此 [mysqldump] 段中的 source-data 或
// lock-all-tables，或站点用户 ~/.my.cnf 中的同类设置，都无法追加
// FLUSH TABLES WITH READ LOCK。当服务器以 gtid_mode=ON 运行时，
// MySQL 的 mysqldump 也会获取该锁，除非指定 --set-gtid-purged=OFF；
// 而且它写入的 GTID 行站点用户本来也无法恢复。MariaDB 的
// mysqldump 没有该选项，且对普通的 --single-transaction 导出不加锁。
func (m *Manager) mysqldumpArgs(ctx context.Context, db DBConfig) []string {
	args := []string{"--no-defaults", "--single-transaction", "--quick", "--routines", "--triggers", "--no-tablespaces"}
	if !m.mariadbDump(ctx) {
		args = append(args, "--set-gtid-purged=OFF")
	}
	return append(args, "--host="+db.Host, "--port="+db.Port, "--user="+db.Username, "--", db.Database)
}

// mariadbDump 报告导出二进制是否为 MariaDB 的（mariadb-dump）。
// MariaDB 11+ 只提供 "mariadb-dump"，没有 "mysqldump" 符号链接。
func (m *Manager) mariadbDump(ctx context.Context) bool {
	bin := m.mysqlDumpBin()
	out, _ := m.h.Run(ctx, host.Command{Name: bin, Args: []string{"--version"}})
	return strings.Contains(out, "MariaDB")
}

// mysqlClientBin 在存在时返回 "mysql"，否则返回 "mariadb"。
func (m *Manager) mysqlClientBin() string {
	if !m.sim && !m.exists("/usr/bin/mysql") {
		return "mariadb"
	}
	return "mysql"
}

// mysqlDumpBin 在存在时返回 "mysqldump"，否则返回 "mariadb-dump"。
func (m *Manager) mysqlDumpBin() string {
	if !m.sim && !m.exists("/usr/bin/mysqldump") {
		return "mariadb-dump"
	}
	return "mysqldump"
}

// restoreCommand 是从标准输入读取导出的 mysql 或 psql。
func (m *Manager) restoreCommand(t Target, db DBConfig) (host.Command, error) {
	var c host.Command
	switch db.Driver {
	case "pgsql":
		if !m.sim && !m.exists("/usr/bin/psql") {
			return c, errors.New("psql is not installed (postgresql-client)")
		}
		c = m.cmd(t, "/", nil, "psql", "--quiet", "--set=ON_ERROR_STOP=1", "--host="+db.Host, "--port="+db.Port, "--username="+db.Username, "--dbname="+db.Database)
		c.Env = []string{"PGPASSWORD=" + db.Password}
	default:
		bin := m.mysqlClientBin()
		if !m.sim && !m.exists("/usr/bin/"+bin) {
			return c, errors.New("mysql is not installed (mysql-client)")
		}
		c = m.cmd(t, "/", nil, bin, "--host="+db.Host, "--port="+db.Port, "--user="+db.Username, "--", db.Database)
		c.Env = []string{"MYSQL_PWD=" + db.Password}
	}
	return c, nil
}

// writeTar 把 dir 中的文件打包为未压缩的 tar。
func writeTar(out, dir string, files []string) error {
	f, err := os.OpenFile(out, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	tw := tar.NewWriter(f)
	for _, name := range files {
		src, err := os.Open(filepath.Join(dir, name))
		if err != nil {
			return err
		}
		fi, err := src.Stat()
		if err != nil {
			src.Close()
			return err
		}
		hdr := &tar.Header{Name: name, Mode: 0o600, Size: fi.Size(), ModTime: fi.ModTime(), Typeflag: tar.TypeReg}
		if err := tw.WriteHeader(hdr); err != nil {
			src.Close()
			return err
		}
		if _, err := io.Copy(tw, src); err != nil {
			src.Close()
			return err
		}
		src.Close()
	}
	if err := tw.Close(); err != nil {
		return err
	}
	return f.Close()
}

// extractTar 把备份的成员解包到 dir。只接受 Cpx 写入的、
// 名称已知的普通文件。
func extractTar(file, dir string) (Manifest, error) {
	var man Manifest
	f, err := os.Open(file)
	if err != nil {
		return man, err
	}
	defer f.Close()
	known := map[string]bool{"manifest.json": true, "code.tar.gz": true, "env": true, "storage.tar.gz": true, "database.sql.gz": true, "database.sqlite.gz": true}
	tr := tar.NewReader(f)
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return man, fmt.Errorf("the backup is damaged: %w", err)
		}
		if hdr.Typeflag != tar.TypeReg || !known[hdr.Name] {
			continue
		}
		out, err := os.OpenFile(filepath.Join(dir, hdr.Name), os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
		if err != nil {
			return man, err
		}
		if _, err := io.Copy(out, tr); err != nil {
			out.Close()
			return man, fmt.Errorf("the backup is damaged: %w", err)
		}
		if err := out.Close(); err != nil {
			return man, err
		}
	}
	b, err := os.ReadFile(filepath.Join(dir, "manifest.json"))
	if err != nil {
		return man, errors.New("the backup has no manifest.json")
	}
	if err := json.Unmarshal(b, &man); err != nil {
		return man, errors.New("the backup's manifest.json is damaged")
	}
	return man, nil
}

// Restore 把备份中选定的部分恢复回去。代码作为版本恢复，
// 并像部署一样切换过去；storage 解包到当前 storage 旁再替换；
// 数据库导出则加载到 .env 指定的数据库中。
func (m *Manager) Restore(ctx context.Context, spec RestoreSpec) (res RestoreResult, err error) {
	if err := spec.App.validate(); err != nil {
		return RestoreResult{}, err
	}
	if err := validateID("backup", spec.ID); err != nil {
		return RestoreResult{}, err
	}
	if err := validParts(spec.Parts); err != nil {
		return RestoreResult{}, err
	}
	if spec.Run != "" {
		if err := validateID("run", spec.Run); err != nil {
			return RestoreResult{}, err
		}
	}
	if contains(spec.Parts, "code") && spec.Path != CurrentPath {
		return RestoreResult{}, invalid("code can only be restored for applications Cpx deploys")
	}
	if !m.exists(backupFile(spec.Domain, spec.ID)) {
		return RestoreResult{}, invalid("backup %s is no longer on the server", spec.ID)
	}
	if err := m.requirePHP(spec.PHPVersion); err != nil {
		return RestoreResult{}, err
	}
	unlock := m.lock(spec.Domain)
	defer unlock()
	ctx, cancel := context.WithTimeout(ctx, backupTimeout)
	defer cancel()
	log, closeLog := m.logger(spec.Domain, spec.Run)
	defer closeLog()
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "Restore stopped: %s", err))
			err = &OperationError{err}
		}
	}()

	tmp := m.h.Path(backupDir + "/" + spec.Domain + "/." + spec.ID + ".restore")
	_ = os.RemoveAll(tmp)
	if err := os.Mkdir(tmp, 0o700); err != nil {
		return RestoreResult{}, err
	}
	defer os.RemoveAll(tmp)
	man, err := extractTar(m.h.Path(backupFile(spec.Domain, spec.ID)), tmp)
	if err != nil {
		return RestoreResult{}, err
	}
	has := func(name string) bool {
		_, err := os.Stat(filepath.Join(tmp, name))
		return err == nil
	}
	for _, p := range spec.Parts {
		ok := map[string]bool{"code": has("code.tar.gz"), "env": has("env"), "storage": has("storage.tar.gz"), "database": has("database.sql.gz") || has("database.sqlite.gz")}[p]
		if !ok {
			return RestoreResult{}, &ValidationError{fmt.Sprintf("the backup holds no %s", p)}
		}
	}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Restore started · backup %s (%s)", spec.ID, man.Created.Format("2006-01-02 15:04")))

	if contains(spec.Parts, "env") {
		b, err := os.ReadFile(filepath.Join(tmp, "env"))
		if err != nil {
			return RestoreResult{}, err
		}
		if err := m.writeFile(ctx, spec.Target, spec.envPath(), b, "600"); err != nil {
			return RestoreResult{}, err
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, ".env restored"))
		res.Restored = append(res.Restored, "env")
	}
	if contains(spec.Parts, "storage") {
		if err := m.restoreStorage(ctx, spec.App, filepath.Join(tmp, "storage.tar.gz")); err != nil {
			return RestoreResult{}, err
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "storage restored"))
		res.Restored = append(res.Restored, "storage")
	}
	if contains(spec.Parts, "database") {
		if err := m.restoreDatabase(ctx, spec.App, tmp, log); err != nil {
			return RestoreResult{}, err
		}
		res.Restored = append(res.Restored, "database")
	}
	if contains(spec.Parts, "code") {
		release, err := m.restoreCode(ctx, spec.App, man, spec.ID, filepath.Join(tmp, "code.tar.gz"), log)
		if err != nil {
			return RestoreResult{}, err
		}
		if err := m.activate(ctx, spec.Target, release); err != nil {
			return RestoreResult{}, err
		}
		fmt.Fprintf(log, "▸ current → releases/%s\n", release)
		res.Restored = append(res.Restored, "code")
	}
	if spec.Path == CurrentPath {
		// 配置缓存必须与恢复后的 .env 和代码一致。
		if out, err := m.userRun(ctx, spec.Target, spec.dir(), phpBin(spec.PHPVersion), "artisan", "optimize"); err != nil {
			fmt.Fprintf(log, "⚠ %s\n", i18n.T(ctx, "php artisan optimize failed: %s", firstLine(out)))
		}
	}
	m.afterSwitch(ctx, log, spec.Target)
	res.Current = m.currentRelease(spec.Target)
	fmt.Fprintln(log, "✓ "+i18n.T(ctx, "Restore finished."))
	return res, nil
}

// restoreCode 使备份中的版本可用：若仍在磁盘上则直接使用，
// 否则以站点账户身份重新解包。
func (m *Manager) restoreCode(ctx context.Context, a App, man Manifest, id, archive string, log io.Writer) (string, error) {
	release := man.Release
	if release == "" || validateID("release", release) != nil {
		release = "restore-" + id
	}
	dir := baseDir(a.Target) + "/releases/" + release
	if m.isDir(dir) && m.exists(dir+"/artisan") {
		fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "releases/%s is still on the server, using it again", release))
		return release, nil
	}
	if m.exists(dir) {
		if _, err := m.userRun(ctx, a.Target, "/", "rm", "-rf", "--one-file-system", dir); err != nil {
			return "", fmt.Errorf("removing %s failed", dir)
		}
	}
	if _, err := m.userRun(ctx, a.Target, "/", "mkdir", "-p", dir); err != nil {
		return "", fmt.Errorf("creating %s failed", dir)
	}
	if err := m.userUntar(ctx, a.Target, archive, dir); err != nil {
		_, _ = m.userRun(context.WithoutCancel(ctx), a.Target, "/", "rm", "-rf", "--one-file-system", dir)
		return "", err
	}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Code unpacked into releases/%s", release))
	return release, nil
}

// restoreStorage 把 storage 解包到当前 storage 旁并替换它。
func (m *Manager) restoreStorage(ctx context.Context, a App, archive string) error {
	live := a.storagePath()
	next, old := live+".cpx-restore", live+".cpx-old"
	for _, p := range []string{next, old} {
		if m.exists(p) {
			if _, err := m.userRun(ctx, a.Target, "/", "rm", "-rf", "--one-file-system", p); err != nil {
				return fmt.Errorf("removing %s failed", p)
			}
		}
	}
	if _, err := m.userRun(ctx, a.Target, "/", "mkdir", "-p", next); err != nil {
		return fmt.Errorf("creating %s failed", next)
	}
	if err := m.userUntar(ctx, a.Target, archive, next); err != nil {
		_, _ = m.userRun(context.WithoutCancel(ctx), a.Target, "/", "rm", "-rf", "--one-file-system", next)
		return err
	}
	// 备份中省略了这些目录。
	if _, err := m.userRun(ctx, a.Target, "/", "mkdir", "-p", next+"/framework/cache/data", next+"/framework/sessions", next+"/framework/views", next+"/logs", next+"/app/public"); err != nil {
		return errors.New("creating the storage directories failed")
	}
	if m.exists(live) {
		if _, err := m.userRun(ctx, a.Target, "/", "mv", "-T", live, old); err != nil {
			return errors.New("moving the live storage aside failed")
		}
	}
	if _, err := m.userRun(ctx, a.Target, "/", "mv", "-T", next, live); err != nil {
		_, _ = m.userRun(context.WithoutCancel(ctx), a.Target, "/", "mv", "-T", old, live)
		return errors.New("putting the restored storage in place failed")
	}
	if m.exists(old) {
		_, _ = m.userRun(ctx, a.Target, "/", "rm", "-rf", "--one-file-system", old)
	}
	return nil
}

// restoreDatabase 把导出内容加载到当前 .env 指定的数据库中。
func (m *Manager) restoreDatabase(ctx context.Context, a App, tmp string, log io.Writer) error {
	db, err := dbConfig(ctx, a, parseEnv(m.envContent(ctx, a.Target, a.envPath())))
	if err != nil {
		return errors.New(err.Error())
	}
	dump := filepath.Join(tmp, "database.sql.gz")
	if db.Driver == "sqlite" {
		dump = filepath.Join(tmp, "database.sqlite.gz")
	}
	f, err := os.Open(dump)
	if err != nil {
		return fmt.Errorf("the backup has no %s database", db.Driver)
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return fmt.Errorf("the database dump is damaged: %w", err)
	}
	if db.Driver == "sqlite" {
		next := db.Database + ".cpx-restore"
		c := m.cmd(a.Target, "/", nil, "dd", "of="+next, "status=none")
		c.Input = gz
		if _, err := m.h.Run(ctx, c); err != nil {
			return errors.New("writing the SQLite database failed")
		}
		if _, err := m.userRun(ctx, a.Target, "/", "mv", "-T", next, db.Database); err != nil {
			return errors.New("putting the SQLite database in place failed")
		}
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "SQLite database restored"))
		return nil
	}
	c, err := m.restoreCommand(a.Target, db)
	if err != nil {
		return err
	}
	c.Input = gz
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Loading the database dump (%s, %s)", db.Driver, db.Database))
	if out, err := m.h.Run(ctx, c); err != nil {
		return fmt.Errorf("loading the database dump failed: %s", firstLine(out))
	}
	return nil
}

// userUntar 以站点账户身份把 .tar.gz 解包到 dir。
func (m *Manager) userUntar(ctx context.Context, t Target, archive, dir string) error {
	f, err := os.Open(archive)
	if err != nil {
		return err
	}
	defer f.Close()
	c := m.cmd(t, "/", nil, "tar", "-xzf", "-", "--no-same-owner", "-C", dir)
	c.Input = f
	if out, err := m.h.Run(ctx, c); err != nil {
		return fmt.Errorf("unpacking failed: %s", firstLine(out))
	}
	return nil
}

// BackupRef 指定一个备份。
type BackupRef struct {
	Domain string `json:"domain"`
	ID     string `json:"id"`
}

func (r BackupRef) validate() error {
	if err := (Target{Domain: r.Domain, User: "x"}).validate(); err != nil {
		return err
	}
	return validateID("backup", r.ID)
}

// DeleteBackup 从服务器删除一个备份。
func (m *Manager) DeleteBackup(r BackupRef) (map[string]bool, error) {
	if err := r.validate(); err != nil {
		return nil, err
	}
	err := os.Remove(m.h.Path(backupFile(r.Domain, r.ID)))
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil, &OperationError{err}
	}
	return map[string]bool{"deleted": err == nil}, nil
}

// BackupChunk 是备份文件的一部分，供下载使用。
type BackupChunk struct {
	Data   []byte `json:"data"`
	Offset int64  `json:"offset"`
	Size   int64  `json:"size"`
}

// ReadBackup 从 offset 开始返回备份文件最多 4 MB 的内容。
func (m *Manager) ReadBackup(r BackupRef, offset int64) (BackupChunk, error) {
	if err := r.validate(); err != nil {
		return BackupChunk{}, err
	}
	f, err := os.Open(m.h.Path(backupFile(r.Domain, r.ID)))
	if errors.Is(err, os.ErrNotExist) {
		return BackupChunk{}, invalid("backup %s is no longer on the server", r.ID)
	}
	if err != nil {
		return BackupChunk{}, &OperationError{err}
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return BackupChunk{}, &OperationError{err}
	}
	if offset < 0 || offset > fi.Size() {
		return BackupChunk{}, invalid("offset is outside the file")
	}
	buf := make([]byte, readChunkSize)
	n, err := f.ReadAt(buf, offset)
	if err != nil && !errors.Is(err, io.EOF) {
		return BackupChunk{}, &OperationError{err}
	}
	return BackupChunk{Data: buf[:n], Offset: offset + int64(n), Size: fi.Size()}, nil
}

func humanSize(n int64) string {
	switch {
	case n >= 1<<30:
		return fmt.Sprintf("%.1f GB", float64(n)/(1<<30))
	case n >= 1<<20:
		return fmt.Sprintf("%.1f MB", float64(n)/(1<<20))
	case n >= 1<<10:
		return fmt.Sprintf("%.0f KB", float64(n)/(1<<10))
	}
	return fmt.Sprintf("%d B", n)
}
