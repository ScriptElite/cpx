package host

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
)

// Simulator 是一个将所有文件保存在 Root 下并伪造命令的 Host。
//
// 账户命令（useradd、userdel）会编辑 Root/etc/passwd 和
// Root/etc/group。"apt-get install" 会创建 Cpx 在它认识的
// 软件包（simPackages）中检查的文件，以及这些包添加的账户
//（simAccounts）；"sqlite3 FILE" 会创建 FILE。通过 runuser（install -d、rm -rf、
// tee）运行的文件命令会在 Root 下执行。其他一切（nginx -t、systemctl reload）
// 都会成功但什么都不做。每条命令都会被记录。
type Simulator struct {
	Root string
	// Fail 若设置，会在每条命令之前被调用；非 nil 的错误
	// 会使该命令以它失败。
	Fail func(Command) error

	mu       sync.Mutex
	commands []Command
}

// NewSimulator 返回一个以 root 为根的模拟器，并在缺失处创建
// 一个最小系统（root、www-data 和 pdns 账户，Nginx 和 PowerDNS
// 目录，以及 phpVersions 对应的 PHP-FPM 池目录）。
func NewSimulator(root string, phpVersions ...string) (*Simulator, error) {
	s := &Simulator{Root: root}
	dirs := []string{"/etc/nginx/sites-available", "/etc/nginx/sites-enabled", "/etc/powerdns", "/etc/systemd/system", "/home", "/run/php", "/var/lib/powerdns", "/var/log"}
	for _, v := range phpVersions {
		dirs = append(dirs, "/etc/php/"+v+"/fpm/pool.d")
	}
	for _, d := range dirs {
		if err := os.MkdirAll(s.Path(d), 0o755); err != nil {
			return nil, err
		}
	}
	for file, seed := range map[string]string{
		"/etc/passwd": "root:x:0:0:root:/root:/bin/bash\nwww-data:x:33:33:www-data:/var/www:/usr/sbin/nologin\npdns:x:103:105:PowerDNS:/var/spool/powerdns:/usr/sbin/nologin\n",
		"/etc/group":  "root:x:0:\nwww-data:x:33:\npdns:x:105:\n",
		// 发布版；PostgreSQL 的归档按其代号列出。
		"/etc/os-release": "PRETTY_NAME=\"Ubuntu 24.04.3 LTS\"\nNAME=\"Ubuntu\"\nVERSION_ID=\"24.04\"\nVERSION_CODENAME=noble\nID=ubuntu\n",
	} {
		if _, err := os.Stat(s.Path(file)); errors.Is(err, os.ErrNotExist) {
			if err := os.WriteFile(s.Path(file), []byte(seed), 0o644); err != nil {
				return nil, err
			}
		}
	}
	return s, nil
}

// Path 将 abs 映射到 Root 下。
func (s *Simulator) Path(abs string) string { return joinRoot(s.Root, abs) }

// Chown 是空操作：模拟器以非特权方式运行。
func (s *Simulator) Chown(string, int, int) error { return nil }

// LookupUser 读取 Root/etc/passwd。
func (s *Simulator) LookupUser(name string) (User, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return lookupPasswd(s.Path("/etc/passwd"), name)
}

// Commands 返回到目前为止运行过的命令。
func (s *Simulator) Commands() []Command {
	s.mu.Lock()
	defer s.mu.Unlock()
	return append([]Command(nil), s.commands...)
}

// Ran 报告是否运行过渲染结果以 prefix 开头的命令。
func (s *Simulator) Ran(prefix string) bool {
	for _, c := range s.Commands() {
		if strings.HasPrefix(c.String(), prefix) {
			return true
		}
	}
	return false
}

// Run 记录命令并模拟其效果。
func (s *Simulator) Run(_ context.Context, c Command) (string, error) {
	s.mu.Lock()
	s.commands = append(s.commands, c)
	s.mu.Unlock()

	if s.Fail != nil {
		if err := s.Fail(c); err != nil {
			if c.Stream != nil {
				_, _ = io.WriteString(c.Stream, err.Error()+"\n")
			}
			return err.Error(), commandError(c, err.Error(), &ExitStatus{Code: 1})
		}
	}

	// 低优先级包装（nice -n N、ionice -c N、systemd-run ... --）
	// 会运行其所包装的命令。
unwrap:
	for {
		switch {
		case c.Name == "nice" && len(c.Args) > 2 && c.Args[0] == "-n":
			c = Command{Name: c.Args[2], Args: c.Args[3:], Stdin: c.Stdin, Env: c.Env, Stream: c.Stream, Stdout: c.Stdout, Input: c.Input}
			continue
		case c.Name == "ionice" && len(c.Args) > 2 && c.Args[0] == "-c":
			c = Command{Name: c.Args[2], Args: c.Args[3:], Stdin: c.Stdin, Env: c.Env, Stream: c.Stream, Stdout: c.Stdout, Input: c.Input}
			continue
		case c.Name == "systemd-run" && slices.Contains(c.Args, "--"):
			i := slices.Index(c.Args, "--")
			if i+1 < len(c.Args) {
				c = Command{Name: c.Args[i+1], Args: c.Args[i+2:], Stdin: c.Stdin, Env: c.Env, Stream: c.Stream, Stdout: c.Stdout, Input: c.Input}
				continue
			}
		}
		break unwrap
	}

	inner := c
	if c.Name == "runuser" {
		// runuser -u USER -- NAME ARGS...
		if len(c.Args) < 4 || c.Args[0] != "-u" || c.Args[2] != "--" {
			return "", fmt.Errorf("simulator: malformed runuser: %s", c)
		}
		inner = Command{Name: c.Args[3], Args: c.Args[4:], Stdin: c.Stdin, Stdout: c.Stdout, Input: c.Input}
	}
	// env [-C DIR] [NAME=VALUE...] NAME ARGS...
	cwd, env := "/", map[string]string{}
	for _, kv := range c.Env {
		if k, v, ok := strings.Cut(kv, "="); ok {
			env[k] = v
		}
	}
	if inner.Name == "env" {
		args := inner.Args
		for len(args) > 0 {
			if args[0] == "-C" && len(args) > 1 {
				cwd, args = args[1], args[2:]
				continue
			}
			k, v, ok := strings.Cut(args[0], "=")
			if !ok || strings.HasPrefix(args[0], "-") {
				break
			}
			env[k] = v
			args = args[1:]
		}
		if len(args) == 0 {
			return "", fmt.Errorf("simulator: env without a command: %s", c)
		}
		inner = Command{Name: args[0], Args: args[1:], Stdin: inner.Stdin, Stdout: inner.Stdout, Input: inner.Input}
	}

	var (
		out string
		err error
	)
	switch inner.Name {
	case "useradd":
		err = s.useradd(inner.Args)
	case "userdel":
		err = s.userdel(inner.Args)
	case "chpasswd":
		err = s.chpasswd(inner.Stdin)
	case "usermod":
		err = s.usermod(inner.Args)
	case "groupadd":
		// groupadd [--system] NAME
		if n := len(inner.Args); n > 0 {
			err = s.addGroup(fmt.Sprintf("%s:x:990:", inner.Args[n-1]))
		}
	case "gpasswd":
		// gpasswd --delete USER GROUP
		if len(inner.Args) == 3 && inner.Args[0] == "--delete" {
			err = s.setMember(inner.Args[2], inner.Args[1], false)
		}
	case "install":
		err = s.install(inner.Args)
	case "rm":
		err = s.rm(inner.Args)
	case "tee":
		err = s.tee(s.abs(cwd, inner.Args), inner.Stdin)
	case "apt-get":
		if len(inner.Args) > 0 && inner.Args[0] == "-s" {
			out = s.aptDryRun(inner.Args[1:])
		} else {
			err = s.aptGet(inner.Args)
		}
	case "dovecot":
		if len(inner.Args) > 0 && inner.Args[0] == "--version" {
			out = "2.3.19.1 (7d74c76d6)\n"
		}
	case "sqlite3":
		// sqlite3 DB < schema：数据库文件会出现。
		if len(inner.Args) == 1 {
			err = os.WriteFile(s.Path(inner.Args[0]), inner.Stdin, 0o600)
		}
	default:
		out, err = s.runTool(inner, cwd, env)
	}
	if c.Stream != nil && out != "" {
		_, _ = io.WriteString(c.Stream, out)
	}
	if err != nil {
		return out + err.Error(), commandError(c, out+err.Error(), &ExitStatus{Code: 1})
	}
	return out, nil
}

// abs 将相对参数解析为相对于工作目录的路径。
func (s *Simulator) abs(cwd string, args []string) []string {
	out := make([]string, len(args))
	for i, a := range args {
		if !strings.HasPrefix(a, "-") && !filepath.IsAbs(a) {
			a = filepath.Join(cwd, a)
		}
		out[i] = a
	}
	return out
}

func (s *Simulator) useradd(args []string) error {
	opts := map[string]string{}
	var name string
	for i := 0; i < len(args); i++ {
		a := args[i]
		switch a {
		case "--home-dir", "--shell", "--comment", "--uid", "--gid", "--groups":
			if i+1 >= len(args) {
				return fmt.Errorf("useradd: %s needs a value", a)
			}
			opts[a] = args[i+1]
			i++
		case "--user-group", "--no-create-home", "--system", "--non-unique":
		default:
			if strings.HasPrefix(a, "-") {
				return fmt.Errorf("useradd: unsupported option %s", a)
			}
			name = a
		}
	}

	s.mu.Lock()
	defer s.mu.Unlock()
	passwd, err := os.ReadFile(s.Path("/etc/passwd"))
	if err != nil {
		return err
	}
	uid := 1000
	for _, line := range strings.Split(string(passwd), "\n") {
		f := strings.Split(line, ":")
		if len(f) != 7 {
			continue
		}
		if f[0] == name {
			return fmt.Errorf("useradd: user '%s' already exists", name)
		}
		if n, _ := strconv.Atoi(f[2]); n >= uid && n < 60000 {
			uid = n + 1
		}
	}
	gid := uid
	if v, ok := opts["--uid"]; ok {
		// --non-unique --uid UID --gid GID：现有账户的别名
		//（SFTP 账户），没有自己的组。
		uid, _ = strconv.Atoi(v)
		gid, _ = strconv.Atoi(opts["--gid"])
	}
	entry := fmt.Sprintf("%s:x:%d:%d:%s:%s:%s\n", name, uid, gid, opts["--comment"], opts["--home-dir"], opts["--shell"])
	if err := appendFile(s.Path("/etc/passwd"), entry); err != nil {
		return err
	}
	if _, ok := opts["--uid"]; ok {
		return nil
	}
	return appendFile(s.Path("/etc/group"), fmt.Sprintf("%s:x:%d:\n", name, uid))
}

func (s *Simulator) userdel(args []string) error {
	if len(args) == 2 && args[0] == "-f" {
		args = args[1:]
	}
	if len(args) != 1 {
		return fmt.Errorf("userdel: expected one user, got %v", args)
	}
	name := args[0]
	s.mu.Lock()
	defer s.mu.Unlock()
	found := false
	for _, file := range []string{"/etc/passwd", "/etc/group"} {
		data, err := os.ReadFile(s.Path(file))
		if err != nil {
			return err
		}
		var keep []string
		for _, line := range strings.Split(strings.TrimRight(string(data), "\n"), "\n") {
			if strings.HasPrefix(line, name+":") {
				found = true
				continue
			}
			keep = append(keep, line)
		}
		if err := os.WriteFile(s.Path(file), []byte(strings.Join(keep, "\n")+"\n"), 0o644); err != nil {
			return err
		}
	}
	if !found {
		return fmt.Errorf("userdel: user '%s' does not exist", name)
	}
	return nil
}

// chpasswd："name:password" 行；Root/etc/shadow 会得到一个假哈希。
func (s *Simulator) chpasswd(stdin []byte) error {
	for _, line := range strings.Split(strings.TrimSpace(string(stdin)), "\n") {
		name, _, ok := strings.Cut(line, ":")
		if !ok {
			return fmt.Errorf("chpasswd: malformed line")
		}
		if err := s.setShadow(name, func(string) string { return "$6$simulated$" + name }); err != nil {
			return err
		}
	}
	return nil
}

// usermod --lock / --unlock 更改 Root/etc/shadow 中哈希前面的
// "!"，--shell 更改 passwd 条目，--append --groups 更改
// 组的成员；其他选项只被记录。
func (s *Simulator) usermod(args []string) error {
	if len(args) == 0 {
		return nil
	}
	name := args[len(args)-1]
	if i := slices.Index(args, "--shell"); i >= 0 && i+1 < len(args)-1 {
		if err := s.setShell(name, args[i+1]); err != nil {
			return err
		}
	}
	if i := slices.Index(args, "--groups"); i >= 0 && i+1 < len(args)-1 && slices.Contains(args, "--append") {
		for _, g := range strings.Split(args[i+1], ",") {
			if err := s.setMember(g, name, true); err != nil {
				return err
			}
		}
	}
	switch {
	case slices.Contains(args, "--lock"):
		return s.setShadow(name, func(h string) string {
			if strings.HasPrefix(h, "!") {
				return h
			}
			return "!" + h
		})
	case slices.Contains(args, "--unlock"):
		return s.setShadow(name, func(h string) string {
			if h == "!" || h == "" {
				return h
			}
			return strings.TrimPrefix(h, "!")
		})
	}
	return nil
}

// setShell 重写 Root/etc/passwd 中 name 的 shell。
func (s *Simulator) setShell(name, shell string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	return rewriteLines(s.Path("/etc/passwd"), func(f []string) []string {
		if len(f) == 7 && f[0] == name {
			f[6] = shell
		}
		return f
	})
}

// setMember 在 Root/etc/group 中将 user 加入 group，或将其移除。
func (s *Simulator) setMember(group, user string, add bool) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	return rewriteLines(s.Path("/etc/group"), func(f []string) []string {
		if len(f) != 4 || f[0] != group {
			return f
		}
		var members []string
		for _, m := range strings.Split(f[3], ",") {
			if m != "" && m != user {
				members = append(members, m)
			}
		}
		if add {
			members = append(members, user)
		}
		f[3] = strings.Join(members, ",")
		return f
	})
}

// rewriteLines 更改账户文件中以冒号分隔的行。
func rewriteLines(path string, f func([]string) []string) error {
	data, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	lines := strings.Split(strings.TrimSuffix(string(data), "\n"), "\n")
	for i, line := range lines {
		if line != "" {
			lines[i] = strings.Join(f(strings.Split(line, ":")), ":")
		}
	}
	return os.WriteFile(path, []byte(strings.Join(lines, "\n")+"\n"), 0o644)
}

// setShadow 重写 Root/etc/shadow 中 name 的密码字段，
// 条目缺失时则添加它（"!"）。
func (s *Simulator) setShadow(name string, f func(string) string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	p := s.Path("/etc/shadow")
	data, err := os.ReadFile(p)
	if err != nil && !os.IsNotExist(err) {
		return err
	}
	var lines []string
	found := false
	for _, line := range strings.Split(strings.TrimRight(string(data), "\n"), "\n") {
		if line == "" {
			continue
		}
		if fields := strings.Split(line, ":"); len(fields) > 1 && fields[0] == name {
			fields[1] = f(fields[1])
			line = strings.Join(fields, ":")
			found = true
		}
		lines = append(lines, line)
	}
	if !found {
		lines = append(lines, name+":"+f("!")+":20000:0:99999:7:::")
	}
	return os.WriteFile(p, []byte(strings.Join(lines, "\n")+"\n"), 0o640)
}

// install -d -m MODE DIR...
func (s *Simulator) install(args []string) error {
	if len(args) < 4 || args[0] != "-d" || args[1] != "-m" {
		return fmt.Errorf("install: unsupported arguments %v", args)
	}
	mode, err := strconv.ParseUint(args[2], 8, 32)
	if err != nil {
		return fmt.Errorf("install: bad mode %q", args[2])
	}
	for _, d := range args[3:] {
		if err := os.MkdirAll(s.Path(d), 0o755); err != nil {
			return err
		}
		if err := os.Chmod(s.Path(d), os.FileMode(mode)); err != nil {
			return err
		}
	}
	return nil
}

// rm -rf --one-file-system PATH...
func (s *Simulator) rm(args []string) error {
	if len(args) > 1 && args[0] == "-f" {
		for _, p := range args[1:] {
			if err := os.Remove(s.Path(p)); err != nil && !errors.Is(err, os.ErrNotExist) {
				return err
			}
		}
		return nil
	}
	if len(args) < 3 || args[0] != "-rf" || args[1] != "--one-file-system" {
		return fmt.Errorf("rm: unsupported arguments %v", args)
	}
	for _, p := range args[2:] {
		if !filepath.IsAbs(p) {
			return fmt.Errorf("rm: relative path %q", p)
		}
		if err := os.RemoveAll(s.Path(p)); err != nil {
			return err
		}
	}
	return nil
}

// ExitStatus 是一条已失败的模拟命令所返回的错误。
type ExitStatus struct{ Code int }

func (e *ExitStatus) Error() string { return fmt.Sprintf("exit status %d", e.Code) }

// tee PATH（标准输入会被写入 PATH）
func (s *Simulator) tee(args []string, stdin []byte) error {
	if len(args) != 1 {
		return fmt.Errorf("tee: expected one path, got %v", args)
	}
	return os.WriteFile(s.Path(args[0]), stdin, 0o644)
}

func appendFile(path, data string) error {
	f, err := os.OpenFile(path, os.O_APPEND|os.O_WRONLY, 0o644)
	if err != nil {
		return err
	}
	if _, err := f.WriteString(data); err != nil {
		f.Close()
		return err
	}
	return f.Close()
}

// simPackages 是标记软件包已安装的文件。
var simPackages = map[string][]string{
	"pdns-server":                   {"/usr/sbin/pdns_server"},
	"pdns-backend-lmdb":             {"/usr/lib/x86_64-linux-gnu/pdns/liblmdbbackend.so"},
	"postfix":                       {"/usr/sbin/postfix", "/etc/postfix/master.cf"},
	"dovecot-core":                  {"/usr/sbin/dovecot", "/etc/dovecot/dovecot.conf"},
	"dovecot-imapd":                 {"/usr/lib/dovecot/imap"},
	"dovecot-pop3d":                 {"/usr/lib/dovecot/pop3"},
	"dovecot-lmtpd":                 {"/usr/lib/dovecot/lmtp"},
	"dovecot-sieve":                 {"/usr/bin/sievec"},
	"dovecot-managesieved":          {"/usr/lib/dovecot/managesieve"},
	"rspamd":                        {"/usr/bin/rspamd", "/etc/rspamd/rspamd.conf"},
	"redis-server":                  {"/usr/bin/redis-server", "/etc/redis/redis.conf"},
	"roundcube-core":                {"/usr/share/roundcube/index.php", "/usr/share/roundcube/SQL/sqlite.initial.sql", "/etc/roundcube/defaults.inc.php", "/etc/roundcube/mimetypes.php", "/var/lib/roundcube/plugins/.keep"},
	"roundcube-sqlite3":             {"/etc/php/8.3/mods-available/pdo_sqlite.ini"},
	"roundcube-plugins":             {"/usr/share/roundcube/plugins/managesieve/managesieve.php"},
	"sqlite3":                       {"/usr/bin/sqlite3"},
	"git":                           {"/usr/bin/git"},
	"unzip":                         {"/usr/bin/unzip"},
	"mysql-server":                  {"/usr/sbin/mysqld", "/etc/mysql/mysql.conf.d/mysqld.cnf"},
	"mariadb-server":                {"/usr/sbin/mariadbd", "/usr/sbin/mysqld", "/etc/mysql/mariadb.conf.d/50-server.cnf"},
	"postgresql":                    {"/usr/lib/postgresql/16/bin/postgres", "/etc/postgresql/16/main/postgresql.conf", "/etc/postgresql/16/main/conf.d/.keep"},
	"postgresql-common":             {"/usr/bin/pg_createcluster", "/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc"},
	"nginx":                         {"/usr/sbin/nginx"},
	"php-fpm":                       {"/usr/sbin/php-fpm8.3"},
	"php-cgi":                       {"/usr/bin/php-cgi8.3", "/etc/php/8.3/cgi/php.ini"},
	"php-mbstring":                  {"/etc/php/8.3/mods-available/mbstring.ini"},
	"php-xml":                       {"/etc/php/8.3/mods-available/xml.ini"},
	"php-mysql":                     {"/etc/php/8.3/mods-available/mysqli.ini"},
	"php-pgsql":                     {"/etc/php/8.3/mods-available/pgsql.ini"},
	"phpmyadmin":                    {"/usr/share/phpmyadmin/index.php", "/etc/phpmyadmin/conf.d/.keep"},
	"adminer":                       {"/usr/share/adminer/adminer.php"},
	"apache2":                       {"/usr/sbin/apache2", "/etc/apache2/apache2.conf", "/etc/apache2/sites-available/000-default.conf", "/etc/apache2/sites-enabled/.keep", "/etc/apache2/conf-available/.keep"},
	"memcached":                     {"/usr/bin/memcached", "/etc/memcached.conf"},
	"supervisor":                    {"/usr/bin/supervisord", "/etc/supervisor/supervisord.conf"},
	"fail2ban":                      {"/usr/bin/fail2ban-server", "/etc/fail2ban/jail.conf", "/etc/fail2ban/jail.d/defaults-debian.conf"},
	"clamav-daemon":                 {"/usr/sbin/clamd", "/etc/clamav/clamd.conf"},
	"clamav":                        {"/usr/bin/clamscan"},
	"clamav-freshclam":              {"/usr/bin/freshclam"},
	"python3-pip":                   {"/usr/bin/pip3"},
	"python3-venv":                  {"/usr/lib/python3/dist-packages/venv.keep"},
	"modsecurity-crs":               {"/usr/share/modsecurity-crs/rules/REQUEST-901-INITIALIZATION.conf", "/etc/modsecurity/crs/crs-setup.conf"},
	"libnginx-mod-http-modsecurity": {"/usr/lib/nginx/modules/ngx_http_modsecurity_module.so", "/etc/nginx/modsecurity.conf", "/etc/nginx/modules-enabled/50-mod-http-modsecurity.conf"},
}

// simAccounts 是软件包创建的系统账户，以 passwd 行表示。
var simAccounts = map[string][]string{
	"postfix":        {"postfix:x:104:110::/var/spool/postfix:/usr/sbin/nologin"},
	"dovecot-core":   {"dovecot:x:105:111:Dovecot mail server:/usr/lib/dovecot:/usr/sbin/nologin", "dovenull:x:106:112:Dovecot login user:/nonexistent:/usr/sbin/nologin"},
	"rspamd":         {"_rspamd:x:107:113:rspamd:/var/lib/rspamd:/usr/sbin/nologin"},
	"redis-server":   {"redis:x:108:114::/var/lib/redis:/usr/sbin/nologin"},
	"mysql-server":   {"mysql:x:109:115:MySQL Server:/nonexistent:/bin/false"},
	"mariadb-server": {"mysql:x:109:115:MariaDB Server:/nonexistent:/bin/false"},
	"postgresql":     {"postgres:x:110:116:PostgreSQL administrator:/var/lib/postgresql:/bin/bash"},
}

// simGroups 是软件包创建的、没有自己账户的组，
// 以 group 行表示。
var simGroups = map[string][]string{
	"postfix": {"postdrop:x:120:"},
}

// apt-get install [-OPTIONS] PACKAGE...；apt-get purge|remove PATTERN...
// 会删除匹配软件包的标记文件。
func (s *Simulator) aptGet(args []string) error {
	if len(args) > 0 && (args[0] == "purge" || args[0] == "remove") {
		for _, a := range args[1:] {
			if strings.HasPrefix(a, "-") {
				continue
			}
			if m := simPGServer.FindStringSubmatch(a); m != nil {
				_ = os.Remove(s.Path("/usr/lib/postgresql/" + m[1] + "/bin/postgres"))
				_ = os.Remove(s.Path("/usr/share/postgresql/" + m[1] + "/extension/vector.control"))
				continue
			}
			if m := simPGVector.FindStringSubmatch(a); m != nil {
				_ = os.Remove(s.Path("/usr/share/postgresql/" + m[1] + "/extension/vector.control"))
				continue
			}
			if v, ok := strings.CutSuffix(a, "-*"); ok && phpBinary.MatchString(v) {
				ver := strings.TrimPrefix(v, "php")
				_ = os.Remove(s.Path("/usr/sbin/php-fpm" + ver))
				_ = os.Remove(s.Path("/usr/bin/" + v))
				_ = os.RemoveAll(s.Path("/etc/php/" + ver))
				continue
			}
			for name, files := range simPackages {
				if ok, _ := filepath.Match(a, name); !ok {
					continue
				}
				for _, f := range files {
					_ = os.Remove(s.Path(f))
				}
			}
		}
		return nil
	}
	if len(args) == 0 || args[0] != "install" {
		return nil
	}
	for _, a := range args[1:] {
		if err := s.addAccounts(simAccounts[a]); err != nil {
			return err
		}
		for _, g := range simGroups[a] {
			if err := s.addGroup(g); err != nil {
				return err
			}
		}
		files := simPackages[a]
		if m := simPGServer.FindStringSubmatch(a); m != nil {
			// postgresql-N：二进制文件；集群另行创建。
			files = []string{"/usr/lib/postgresql/" + m[1] + "/bin/postgres", "/usr/bin/pg_createcluster"}
			if err := s.addAccounts(simAccounts["postgresql"]); err != nil {
				return err
			}
		}
		if m := simPGVector.FindStringSubmatch(a); m != nil {
			files = []string{"/usr/share/postgresql/" + m[1] + "/extension/vector.control"}
			if err := os.MkdirAll(filepath.Dir(s.Path(files[0])), 0o755); err != nil {
				return err
			}
			if err := os.WriteFile(s.Path(files[0]), []byte("default_version = '0.8.1'\n"), 0o644); err != nil {
				return err
			}
			continue
		}
		if v, ok := strings.CutSuffix(a, "-cli"); ok && phpBinary.MatchString(v) {
			files = []string{"/usr/bin/" + v}
		}
		if v, ok := strings.CutSuffix(a, "-fpm"); ok && phpBinary.MatchString(v) {
			ver := strings.TrimPrefix(v, "php")
			files = []string{"/usr/sbin/php-fpm" + ver, "/etc/php/" + ver + "/fpm/pool.d/www.conf"}
		}
		if v, ext, ok := strings.Cut(a, "-"); ok && phpBinary.MatchString(v) && ext != "cli" && ext != "fpm" {
			if ext == "mysql" {
				ext = "mysqli"
			}
			files = []string{"/etc/php/" + strings.TrimPrefix(v, "php") + "/mods-available/" + ext + ".ini"}
			if ext == "sqlite3" {
				files = append(files, "/etc/php/"+strings.TrimPrefix(v, "php")+"/mods-available/pdo_sqlite.ini")
			}
		}
		for _, f := range files {
			if err := os.MkdirAll(filepath.Dir(s.Path(f)), 0o755); err != nil {
				return err
			}
			if err := os.WriteFile(s.Path(f), nil, 0o755); err != nil {
				return err
			}
		}
	}
	return nil
}

// simDefaultPHP 是 Ubuntu 的 php 软件包（php-fpm、
// php-cgi，Roundcube 和 phpMyAdmin 所依赖的那些）所指向的 PHP 版本。
const simDefaultPHP = "8.3"

// apt-get -s purge|remove PATTERN... 会列出（"Purg NAME"）清除操作
// 会移除的已安装软件包；清除默认 PHP 版本会连同依赖
// Ubuntu 的 php 软件包的软件一起移除。
func (s *Simulator) aptDryRun(args []string) string {
	if len(args) == 0 || (args[0] != "purge" && args[0] != "remove") {
		return ""
	}
	var b strings.Builder
	for _, a := range args[1:] {
		if v, ok := strings.CutSuffix(a, "-*"); ok && phpBinary.MatchString(v) {
			ver := strings.TrimPrefix(v, "php")
			if _, err := os.Stat(s.Path("/usr/sbin/php-fpm" + ver)); err == nil {
				b.WriteString("Purg " + v + "-fpm\n")
			}
			if ver == simDefaultPHP {
				for _, dep := range []string{"roundcube-core", "phpmyadmin", "adminer"} {
					if s.PackageInstalled(dep) {
						b.WriteString("Purg " + dep + "\n")
					}
				}
			}
			continue
		}
		for name := range simPackages {
			if ok, _ := filepath.Match(a, name); ok && s.PackageInstalled(name) {
				b.WriteString("Purg " + name + "\n")
			}
		}
	}
	return b.String()
}

// addAccounts 为尚不存在的账户添加 passwd 行
//（以及同名同 id 的组）。
func (s *Simulator) addAccounts(lines []string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	for _, line := range lines {
		f := strings.Split(line, ":")
		if _, err := lookupPasswd(s.Path("/etc/passwd"), f[0]); err == nil {
			continue
		}
		if err := appendFile(s.Path("/etc/passwd"), line+"\n"); err != nil {
			return err
		}
		if err := appendFile(s.Path("/etc/group"), fmt.Sprintf("%s:x:%s:\n", f[0], f[3])); err != nil {
			return err
		}
	}
	return nil
}

func (s *Simulator) addGroup(line string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	group, err := os.ReadFile(s.Path("/etc/group"))
	if err != nil {
		return err
	}
	if strings.Contains("\n"+string(group), "\n"+strings.Split(line, ":")[0]+":") {
		return nil
	}
	return appendFile(s.Path("/etc/group"), line+"\n")
}

// PackageInstalled 报告模拟软件包的文件是否存在。
// 模拟器不认识的软件包，一旦被
// "apt-get install" 点名，就算作已安装。
func (s *Simulator) PackageInstalled(name string) bool {
	files := simPackages[name]
	if v, ok := strings.CutSuffix(name, "-fpm"); ok && phpBinary.MatchString(v) {
		files = []string{"/usr/sbin/php-fpm" + strings.TrimPrefix(v, "php")}
	}
	if len(files) == 0 {
		for _, c := range s.Commands() {
			if c.Name == "apt-get" && len(c.Args) > 0 && c.Args[0] == "install" {
				for _, a := range c.Args[1:] {
					if a == name {
						return true
					}
				}
			}
		}
		return false
	}
	for _, f := range files {
		if _, err := os.Stat(s.Path(f)); err != nil {
			return false
		}
	}
	return true
}
