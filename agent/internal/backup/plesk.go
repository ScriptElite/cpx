package backup

import (
	"archive/tar"
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"net/netip"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/hostname"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
)

// 从 Plesk 迁移订阅。Plesk 自身的备份会用备份密码加密密码，并拆分大型归档，
// 因此 agent 改为通过 SSH 登录旧服务器（与 Plesk Migrator 的做法相同），
// 从那里读取一个订阅：设置来自 Plesk 的数据库（plesk db），邮箱密码使用
// mail_auth_view 读取，文件和邮件使用 tar，数据库使用 plesk db dump。旧服务器
// 上的任何内容都不会改变。
//
// 读取的内容会写成一个 cPanel 风格的账户归档（cpanel.go），位于
// migrate/<source>.tar，随后像上传的 cPanel 备份一样被读取和转换：
//
//	cp/<user>                     DNS（主域名）、CONTACTEMAIL、PLAN、CPX_SOURCE=plesk、CPX_IPS
//	userdata/main                 main_domain、addon_domains、parked_domains（主域名的别名）、sub_domains
//	userdata/<domain>             documentroot、homedir、phpversion、cpx_aliases（附加域名的别名）
//	homedir/                      /var/www/vhosts/<domain>，不含 logs/ 和 tmp/
//	homedir/etc/<domain>/         passwd、shadow（以明文读到的密码的 SHA512-CRYPT）、quota
//	homedir/mail/<domain>/<box>/  /var/qmail/mailnames/<domain>/<box>/Maildir
//	mysql/<db>.sql、mysql.sql     转储；用户（SHOW CREATE USER、SHOW GRANTS）
//	psql/<db>                     PostgreSQL 数据库，仅名称
//	dnszones/<zone>.db            各区域，以 BIND 文件形式
//	va/<domain>                   转发器和邮件别名
//	apache_tls/<domain>           正在使用的证书及其私钥和证书链
//	cron/<user>、proftpdpasswd    定时任务和附加 FTP 账户
//	cpx-notes                  未迁移的内容，每行一个代码和一个主题

// remote 在旧服务器上运行命令。
type remote interface {
	// run 以账户的 shell 运行 cmd；其输出写入 w。失败时携带命令写入
	// stderr 的最后一行。
	run(ctx context.Context, cmd string, w io.Writer) error
	close()
}

// PleskConn 是 agent 登录 Plesk 服务器的方式：以 root（或拥有免密码 sudo 的
// 用户）身份，使用密码，或在没有密码时使用 agent 自身的密钥（即 SFTP 目标
// 所用的那个）。
type PleskConn struct {
	Host     string `json:"host"`
	Port     int    `json:"port,omitempty"`
	User     string `json:"user,omitempty"`
	Password string `json:"password,omitempty"`
	// HostKey 是首次连接时服务器给出的密钥，采用 authorized_keys 形式；
	// 不同的密钥会被拒绝。
	HostKey string `json:"host_key,omitempty"`
}

func (c *PleskConn) validate() error {
	c.Host = strings.TrimSuffix(strings.ToLower(strings.TrimSpace(c.Host)), ".")
	if a, err := netip.ParseAddr(c.Host); err == nil {
		c.Host = a.String()
	} else if hostname.Validate(c.Host) != nil {
		return invalid("%q is not a host name or an IP address", c.Host)
	}
	if c.Port == 0 {
		c.Port = 22
	}
	if c.Port < 1 || c.Port > 65535 {
		return invalid("port %d is not valid", c.Port)
	}
	if c.User == "" {
		c.User = "root"
	}
	if !sshUserRe.MatchString(c.User) {
		return invalid("user %q is not valid", c.User)
	}
	if len(c.Password) > 1024 || strings.ContainsAny(c.Password, "\x00\n") {
		return invalid("the password is not valid")
	}
	if c.HostKey != "" {
		if _, err := parseHostKey(c.HostKey); err != nil {
			return invalid("the host key is not valid")
		}
	}
	return nil
}

// PleskServer 是连接 Plesk 服务器后得到的信息。
type PleskServer struct {
	HostKey       string              `json:"host_key"`
	Fingerprint   string              `json:"fingerprint"`
	Hostname      string              `json:"hostname"`
	Version       string              `json:"version"`
	Subscriptions []PleskSubscription `json:"subscriptions"`
}

// PleskSubscription 是 Plesk 服务器上的一个订阅（webspace）。
type PleskSubscription struct {
	ID     int    `json:"id"`
	Domain string `json:"domain"`
	// User 是其系统用户；Owner 是它所属的 Plesk 客户。
	User  string `json:"user"`
	Owner string `json:"owner"`
	// Size 是它使用的磁盘空间，按 Plesk 上次统计的值。
	Size int64 `json:"size"`
	// Domains 统计其附加域名的数量。
	Domains int `json:"domains"`
}

// MigratePleskConnect 登录 Plesk 服务器并列出其订阅。首次（没有 HostKey）
// 会接受任意主机密钥并将其返回，供管理员比对，也供此后的每次调用使用。
func (m *Manager) MigratePleskConnect(ctx context.Context, c PleskConn) (PleskServer, error) {
	if err := c.validate(); err != nil {
		return PleskServer{}, err
	}
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	r, key, err := m.dialPlesk(ctx, c)
	if err != nil {
		return PleskServer{}, err
	}
	defer r.close()
	pr, err := pleskProbe(ctx, r)
	if err != nil {
		return PleskServer{}, err
	}
	rows, err := pleskQuery(ctx, r, "subscriptions", `SELECT d.id, d.name, IFNULL(s.login,''), IFNULL(c.login,''), IFNULL(d.real_size,0),
		(SELECT COUNT(*) FROM domains x WHERE x.webspace_id=d.id AND x.parentDomainId=0)
		FROM domains d JOIN hosting h ON h.dom_id=d.id LEFT JOIN sys_users s ON s.id=h.sys_user_id LEFT JOIN clients c ON c.id=d.cl_id
		WHERE d.webspace_id=0 AND d.parentDomainId=0 ORDER BY d.name`)
	if err != nil {
		return PleskServer{}, opError(fmt.Errorf("Plesk's subscriptions could not be read: %w", err))
	}
	out := PleskServer{HostKey: key, Fingerprint: Fingerprint(key), Hostname: pr.hostname, Version: pr.version, Subscriptions: []PleskSubscription{}}
	for _, row := range rows {
		if len(row) < 6 {
			continue
		}
		out.Subscriptions = append(out.Subscriptions, PleskSubscription{
			ID: atoi(row[0]), Domain: strings.ToLower(row[1]), User: row[2], Owner: row[3], Size: int64(atoi(row[4])), Domains: atoi(row[5]),
		})
	}
	return out, nil
}

// PleskPullSpec 将一个订阅复制到本服务器。
type PleskPullSpec struct {
	PleskConn
	Subscription int `json:"subscription"`
	// Source 从此用于指代该副本，与上传归档的用法相同。
	Source string `json:"source"`
	Run    string `json:"run"`
}

// PleskPull 是已完成的副本。
type PleskPull struct {
	Source string `json:"source"`
	Size   int64  `json:"size"`
}

// MigratePleskPull 从 Plesk 服务器读取一个订阅，写入账户归档，随后
// migrate.inspect 和 migrate.convert 会通过 Source 读取它。
func (m *Manager) MigratePleskPull(ctx context.Context, spec PleskPullSpec) (res PleskPull, err error) {
	if err := spec.PleskConn.validate(); err != nil {
		return PleskPull{}, err
	}
	if spec.HostKey == "" {
		return PleskPull{}, invalid("connect to the server first: its host key is not known")
	}
	if spec.Subscription <= 0 {
		return PleskPull{}, invalid("choose a subscription")
	}
	if err := validateKey("source", spec.Source); err != nil {
		return PleskPull{}, err
	}
	if spec.Run != "" {
		if err := validateKey("run", spec.Run); err != nil {
			return PleskPull{}, err
		}
	}
	release, err := m.acquire(ctx)
	if err != nil {
		return PleskPull{}, err
	}
	defer release()
	ctx, cancel := context.WithTimeout(ctx, opTimeout)
	defer cancel()
	log, closeLog := m.logger(spec.Run)
	defer closeLog()
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "Copying stopped: %s", err))
			err = opError(err)
		}
	}()
	if err := m.dirs(); err != nil {
		return PleskPull{}, err
	}
	if err := os.MkdirAll(m.h.Path(migrateDir), 0o700); err != nil {
		return PleskPull{}, err
	}
	out := m.h.Path(migrateDir + "/" + spec.Source + ".tar")
	if _, err := os.Stat(out); err == nil {
		return PleskPull{}, invalid("%s exists already", spec.Source)
	}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Connecting to %s", spec.Host))
	r, _, err := m.dialPlesk(ctx, spec.PleskConn)
	if err != nil {
		return PleskPull{}, err
	}
	defer r.close()
	pr, err := pleskProbe(ctx, r)
	if err != nil {
		return PleskPull{}, err
	}
	p := &pleskPull{r: r, ctx: ctx, log: log, noted: map[string]bool{}, hostname: pr.hostname}
	if err := p.read(spec.Subscription); err != nil {
		return PleskPull{}, err
	}
	p.ips = pleskIPs(append(p.ips, append(pr.ips, spec.Host)...))
	fmt.Fprintf(log, "  %s\n", i18n.T(ctx, "Subscription: %s · system user %s", p.domains[0].name, p.login))
	if need := p.size + 1<<30; freeSpace(m.h.Path(Dir)) < need {
		return PleskPull{}, invalid("there is not enough free disk space to copy the subscription: %s needed", humanSize(need))
	}
	p.work = m.h.Path(workRoot + "/plesk-" + randomHex(8))
	if err := os.MkdirAll(p.work, 0o700); err != nil {
		return PleskPull{}, err
	}
	defer os.RemoveAll(p.work)

	part := out + ".part"
	f, err := os.OpenFile(part, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return PleskPull{}, err
	}
	defer func() {
		f.Close()
		if err != nil {
			os.Remove(part)
		}
	}()
	bw := bufio.NewWriterSize(f, 1<<20)
	p.tw = tar.NewWriter(bw)
	if err := p.write(); err != nil {
		return PleskPull{}, err
	}
	if err := p.tw.Close(); err != nil {
		return PleskPull{}, err
	}
	if err := bw.Flush(); err != nil {
		return PleskPull{}, err
	}
	if err := f.Close(); err != nil {
		return PleskPull{}, err
	}
	if err := os.Rename(part, out); err != nil {
		return PleskPull{}, err
	}
	res = PleskPull{Source: spec.Source, Size: fileSize(out)}
	fmt.Fprintln(log, "✓ "+i18n.T(ctx, "The subscription was copied to this server (%s).", humanSize(res.Size)))
	return res, nil
}

// pleskProbed 是首次查看服务器所得到的信息。
type pleskProbed struct {
	version, hostname string
	ips               []string
}

func pleskProbe(ctx context.Context, r remote) (pleskProbed, error) {
	var b bytes.Buffer
	cmd := `echo "plesk=$(head -n 1 /usr/local/psa/version 2>/dev/null)"; echo "host=$(hostname -f 2>/dev/null || hostname)"; echo "ips=$(hostname -I 2>/dev/null)"`
	if err := r.run(ctx, cmd, limitWriter(&b, 64<<10)); err != nil {
		return pleskProbed{}, opError(fmt.Errorf("the server did not answer: %w", err))
	}
	var p pleskProbed
	for _, line := range strings.Split(b.String(), "\n") {
		k, v, _ := strings.Cut(line, "=")
		switch k {
		case "plesk":
			p.version = strings.TrimSpace(v)
		case "host":
			p.hostname = strings.TrimSpace(v)
		case "ips":
			p.ips = strings.Fields(v)
		}
	}
	if p.version == "" {
		return pleskProbed{}, invalid("the server is not a Plesk server: /usr/local/psa/version is missing")
	}
	// "18.0.63 Ubuntu 22.04 1800240819.10" → "18.0.63 · Ubuntu 22.04"。
	if f := strings.Fields(p.version); len(f) >= 3 {
		p.version = f[0] + " · " + strings.Join(f[1:len(f)-1], " ")
	}
	return p, nil
}

// pleskQuery 以管理员身份在 Plesk 的数据库（psa）上执行查询并返回各行。
// name 用于标记查询（演示服务器据此作答）。
func pleskQuery(ctx context.Context, r remote, name, sql string) ([][]string, error) {
	var b bytes.Buffer
	sql = "/*cpx:" + name + "*/ " + strings.Join(strings.Fields(sql), " ")
	if err := r.run(ctx, "plesk db -B -N -e "+shellQuote(sql), limitWriter(&b, 256<<20)); err != nil {
		// plesk db 可能把 MySQL 的错误输出到标准输出。
		if line := lastLine(b.Bytes()); strings.HasPrefix(line, "ERROR ") {
			return nil, fmt.Errorf("%s (%w)", line, err)
		}
		return nil, err
	}
	return parseTSV(b.Bytes()), nil
}

func lastLine(b []byte) string {
	lines := strings.Split(strings.TrimSpace(string(b)), "\n")
	return strings.TrimSpace(lines[len(lines)-1])
}

// parseTSV 读取 mysql 的批处理输出：由制表符分隔字段的行，其中的制表符、
// 换行、NUL 和反斜杠在值中已转义。
func parseTSV(b []byte) [][]string {
	var out [][]string
	for _, line := range strings.Split(string(b), "\n") {
		if line == "" {
			continue
		}
		fields := strings.Split(line, "\t")
		for i, f := range fields {
			fields[i] = unescapeTSV(f)
		}
		out = append(out, fields)
	}
	return out
}

func unescapeTSV(s string) string {
	if !strings.Contains(s, `\`) {
		return s
	}
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+1 < len(s) {
			i++
			switch s[i] {
			case 'n':
				b.WriteByte('\n')
			case 't':
				b.WriteByte('\t')
			case '0':
				b.WriteByte(0)
			default:
				b.WriteByte(s[i])
			}
			continue
		}
		b.WriteByte(s[i])
	}
	return b.String()
}

// shellQuote 为 sh 引用 s。
func shellQuote(s string) string { return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'" }

// sqlQuote 将 s 引用为 MySQL 字符串。
func sqlQuote(s string) string {
	return "'" + strings.NewReplacer(`\`, `\\`, `'`, `\'`).Replace(s) + "'"
}

func sqlList(names []string) string {
	q := make([]string, len(names))
	for i, n := range names {
		q[i] = sqlQuote(n)
	}
	return strings.Join(q, ",")
}

func atoi(s string) int {
	n, _ := strconv.Atoi(strings.TrimSpace(s))
	return n
}

// pleskIPs 保留记录可以指向的地址：排除环回、链路本地或未指定的地址，
// 且每个只保留一次。
func pleskIPs(ips []string) []string {
	var out []string
	for _, s := range ips {
		a, err := netip.ParseAddr(strings.TrimSpace(s))
		if err != nil || a.IsLoopback() || a.IsLinkLocalUnicast() || a.IsUnspecified() {
			continue
		}
		if ip := a.Unmap().String(); !slices.Contains(out, ip) {
			out = append(out, ip)
		}
	}
	return out
}

// pleskDomain 是订阅中的一个域名：主域名、附加域名或子域名。
type pleskDomain struct {
	id, parent             int
	name, htype, root, php string
	cert                   int
	aliases                []string
}

// pleskBox 是一个邮件名：一个邮箱（postbox），或仅作转发。
type pleskBox struct {
	dom      int
	name     string
	postbox  bool
	quota    int64
	forwards []string
	aliases  []string
}

type pleskDB struct {
	dom              int
	name, kind, host string
}

// pleskConfigDB 是站点设置文件（.env、wp-config.php）中提到的数据库。Plesk
// 并不总是将其视为该订阅的：它可能注册在另一个订阅下，或在 Plesk 之外创建。
type pleskConfigDB struct {
	file, conn, name, host string
}

// pleskPull 是正在读取的一个订阅。
type pleskPull struct {
	r     remote
	ctx   context.Context
	log   io.Writer
	tw    *tar.Writer
	work  string
	top   string
	notes []MigrationNote
	noted map[string]bool

	login, user, home string
	hostname          string
	sysID             int
	size              int64
	contact, plan     string
	ips               []string
	// domains[0] 是主域名。
	domains []*pleskDomain
	// webspace 保存该订阅每个域名的 id，包括未作为站点迁移的那些：
	// 数据库可能属于其中任意一个。
	webspace  []string
	boxes     []*pleskBox
	dbs       []pleskDB
	configDBs []pleskConfigDB
	passwords map[string]string
}

func (p *pleskPull) remark(code, subject string) {
	if k := code + "\t" + subject; !p.noted[k] {
		p.noted[k] = true
		p.notes = append(p.notes, MigrationNote{Code: code, Subject: subject})
	}
}

// optional 执行一个迁移可以不依赖其结果的查询：失败会写入日志并记录，
// 以免把空的部分误认为旧服务器上本来就是空的。
func (p *pleskPull) optional(name, what, sql string) [][]string {
	rows, err := pleskQuery(p.ctx, p.r, name, sql)
	if err != nil {
		p.readFailed(what, err)
		return nil
	}
	return rows
}

func (p *pleskPull) readFailed(what string, err error) {
	fmt.Fprintf(p.log, "  ! %s\n", i18n.T(p.ctx, "%s could not be read: %s", what, err))
	msg := oneLine(err.Error())
	if len(msg) > 200 {
		msg = msg[:200] + "…"
	}
	p.remark("plesk-read-failed", what+": "+msg)
}

func (p *pleskPull) domainByID(id int) *pleskDomain {
	for _, d := range p.domains {
		if d.id == id {
			return d
		}
	}
	return nil
}

func (p *pleskPull) ids() string {
	var s []string
	for _, d := range p.domains {
		s = append(s, strconv.Itoa(d.id))
	}
	return strings.Join(s, ",")
}

var pleskPHPRe = regexp.MustCompile(`php(\d)(\d{1,2})`)

// read 读取订阅的设置。
func (p *pleskPull) read(sub int) error {
	rows, err := pleskQuery(p.ctx, p.r, "domains", fmt.Sprintf(`SELECT d.id, d.name, d.parentDomainId, d.htype, IFNULL(h.www_root,''), IFNULL(h.php_handler_id,''),
		IFNULL(h.certificate_id,0), IFNULL(d.real_size,0) FROM domains d LEFT JOIN hosting h ON h.dom_id=d.id
		WHERE d.id=%d OR d.webspace_id=%d ORDER BY d.id`, sub, sub))
	if err != nil {
		return opError(fmt.Errorf("the subscription could not be read: %w", err))
	}
	var rest []*pleskDomain
	for _, row := range rows {
		if len(row) < 8 {
			continue
		}
		p.webspace = append(p.webspace, strconv.Itoa(atoi(row[0])))
		d := &pleskDomain{id: atoi(row[0]), name: strings.ToLower(row[1]), parent: atoi(row[2]), htype: row[3], root: path.Clean("/" + row[4]), cert: atoi(row[6])}
		if m := pleskPHPRe.FindStringSubmatch(row[5]); m != nil {
			d.php = "plesk-php" + m[1] + m[2]
		}
		if d.id == sub {
			p.size = int64(atoi(row[7]))
			if d.htype != "vrt_hst" {
				return invalid("the subscription %s has no web hosting", d.name)
			}
			p.domains = append([]*pleskDomain{d}, p.domains...)
			continue
		}
		if hostname.Validate(d.name) != nil {
			p.remark("bad-domain", d.name)
			continue
		}
		if d.htype != "vrt_hst" || row[4] == "" {
			p.remark("plesk-no-hosting", d.name)
			continue
		}
		rest = append(rest, d)
	}
	if len(p.domains) == 0 {
		return invalid("subscription %d is not on the server", sub)
	}
	p.domains = append(p.domains, rest...)

	rows, err = pleskQuery(p.ctx, p.r, "account", fmt.Sprintf(`SELECT s.login, s.home, s.id FROM hosting h JOIN sys_users s ON s.id=h.sys_user_id WHERE h.dom_id=%d`, sub))
	if err != nil || len(rows) == 0 || len(rows[0]) < 3 {
		return opError(fmt.Errorf("the subscription's system user could not be read: %v", err))
	}
	p.login, p.home, p.sysID = rows[0][0], path.Clean("/"+rows[0][1]), atoi(rows[0][2])
	p.user = pleskUser(p.login, sub)
	if p.user != p.login {
		p.remark("renamed-user", p.login)
	}
	p.top = "plesk-" + p.user + "/"

	if rows := p.optional("client", i18n.T(p.ctx, "The customer's details"), fmt.Sprintf(`SELECT IFNULL(c.email,''), IFNULL(c.pname,'') FROM domains d JOIN clients c ON c.id=d.cl_id WHERE d.id=%d`, sub)); len(rows) > 0 && len(rows[0]) > 0 {
		p.contact = rows[0][0]
	}
	if rows := p.optional("plan", i18n.T(p.ctx, "The service plan"), fmt.Sprintf(`SELECT t.name FROM Subscriptions s JOIN PlansSubscriptions ps ON ps.subscription_id=s.id
		JOIN Templates t ON t.id=ps.plan_id WHERE s.object_type='domain' AND s.object_id=%d AND t.type='domain' LIMIT 1`, sub)); len(rows) > 0 && len(rows[0]) > 0 {
		p.plan = rows[0][0]
	}
	for _, row := range p.optional("aliases", i18n.T(p.ctx, "The aliases"), `SELECT a.dom_id, a.name, a.mail FROM domain_aliases a WHERE a.dom_id IN (`+p.ids()+`)`) {
		if len(row) < 3 {
			continue
		}
		d, name := p.domainByID(atoi(row[0])), strings.ToLower(row[1])
		if d == nil || hostname.Validate(name) != nil {
			continue
		}
		if d.parent != 0 {
			// 子域名的别名无处可去。
			p.remark("plesk-no-hosting", name)
			continue
		}
		d.aliases = append(d.aliases, name)
		if row[2] == "true" {
			p.remark("alias-mail", name)
		}
	}
	// Plesk 将表命名为 IP_Addresses（较旧的版本为 ip_addresses），并且有些
	// 版本缺少 public_ip_address（NAT 后面的地址）；无论如何都会读取服务器
	// 自身的地址。
	var ips [][]string
	var ipErr error
	for _, q := range []string{
		`SELECT ip_address, IFNULL(public_ip_address,'') FROM IP_Addresses`,
		`SELECT ip_address FROM IP_Addresses`,
		`SELECT ip_address, IFNULL(public_ip_address,'') FROM ip_addresses`,
		`SELECT ip_address FROM ip_addresses`,
	} {
		if ips, ipErr = pleskQuery(p.ctx, p.r, "ips", q); ipErr == nil {
			break
		}
	}
	if ipErr != nil {
		p.readFailed(i18n.T(p.ctx, "The IP addresses"), ipErr)
	}
	for _, row := range ips {
		p.ips = append(p.ips, row...)
	}

	// 邮件。
	byName := map[string]*pleskBox{}
	for _, row := range p.optional("mail", i18n.T(p.ctx, "The mail accounts"), `SELECT m.dom_id, m.mail_name, m.postbox, IFNULL(m.mbox_quota,-1) FROM mail m WHERE m.dom_id IN (`+p.ids()+`) ORDER BY m.dom_id, m.mail_name`) {
		if len(row) < 4 {
			continue
		}
		b := &pleskBox{dom: atoi(row[0]), name: strings.ToLower(row[1]), postbox: row[2] == "true", quota: int64(atoi(row[3]))}
		d := p.domainByID(b.dom)
		if d == nil {
			continue
		}
		if !validLocal(b.name) {
			p.remark("bad-mailbox", b.name+"@"+d.name)
			continue
		}
		p.boxes = append(p.boxes, b)
		byName[row[0]+"\t"+b.name] = b
	}
	if len(p.boxes) > 0 {
		for _, row := range p.optional("forwards", i18n.T(p.ctx, "The forwarding addresses"), `SELECT m.dom_id, m.mail_name, r.address FROM mail_redir r JOIN mail m ON m.id=r.mn_id WHERE m.dom_id IN (`+p.ids()+`)`) {
			if len(row) >= 3 {
				if b := byName[row[0]+"\t"+strings.ToLower(row[1])]; b != nil {
					b.forwards = append(b.forwards, strings.ToLower(strings.TrimSpace(row[2])))
				}
			}
		}
		for _, row := range p.optional("mailaliases", i18n.T(p.ctx, "The mail aliases"), `SELECT m.dom_id, m.mail_name, a.alias FROM mail_aliases a JOIN mail m ON m.id=a.mn_id WHERE m.dom_id IN (`+p.ids()+`)`) {
			if len(row) >= 3 {
				if b := byName[row[0]+"\t"+strings.ToLower(row[1])]; b != nil && validLocal(strings.ToLower(row[2])) {
					b.aliases = append(b.aliases, strings.ToLower(row[2]))
				}
			}
		}
	}

	rows, err = p.databaseRows()
	if err != nil {
		p.readFailed(i18n.T(p.ctx, "The databases"), err)
	}
	for _, row := range rows {
		if len(row) >= 4 {
			p.dbs = append(p.dbs, pleskDB{dom: atoi(row[0]), name: row[1], kind: row[2], host: strings.ToLower(row[3])})
		}
	}
	return nil
}

// unknownHost 表示 Plesk 的表未能给出的数据库服务器。
const unknownHost = "?"

// databaseRows 列出订阅的数据库及其服务器主机。Plesk 18 将服务器保存在
// DatabaseServers，旧版本保存在 db_servers；两者都读不到时主机未知，
// 数据库将在服务器本机上去查找。
func (p *pleskPull) databaseRows() ([][]string, error) {
	where := ` WHERE db.dom_id IN (` + strings.Join(p.webspace, ",") + `) ORDER BY db.name`
	var first error
	for _, servers := range []string{"DatabaseServers", "db_servers"} {
		rows, err := pleskQuery(p.ctx, p.r, "databases", `SELECT db.dom_id, db.name, db.type, IFNULL(s.host,'localhost') FROM data_bases db LEFT JOIN `+servers+` s ON s.id=db.db_server_id`+where)
		if err == nil {
			return rows, nil
		}
		if first == nil {
			first = err
		}
	}
	rows, err := pleskQuery(p.ctx, p.r, "databases", `SELECT db.dom_id, db.name, db.type, '`+unknownHost+`' FROM data_bases db`+where)
	if err != nil {
		return nil, first
	}
	return rows, nil
}

// pleskUser 将 Plesk 系统用户的名称转换为本服务器可接受的名称：小写、
// 字母、数字、- 和 _，以字母开头，最多 32 个字符。
func pleskUser(login string, sub int) string {
	var b strings.Builder
	for _, c := range strings.ToLower(login) {
		switch {
		case c >= 'a' && c <= 'z', c >= '0' && c <= '9' && b.Len() > 0, (c == '-' || c == '_') && b.Len() > 0:
			b.WriteRune(c)
		case c == '.' && b.Len() > 0:
			b.WriteByte('_')
		}
	}
	u := b.String()
	if len(u) > 32 {
		u = u[:32]
	}
	if u == "" {
		u = "plesk" + strconv.Itoa(sub)
	}
	return u
}

// write 写入账户归档。
func (p *pleskPull) write() error {
	main := p.domains[0]
	cp := fmt.Sprintf("USER=%s\nDNS=%s\nCONTACTEMAIL=%s\nPLAN=%s\nCPX_SOURCE=plesk\nCPX_IPS=%s\n",
		p.user, main.name, oneLine(p.contact), oneLine(p.plan), strings.Join(p.ips, " "))
	if len(p.ips) > 0 {
		cp += "IP=" + p.ips[0] + "\n"
	}
	if err := p.file("cp/"+p.user, []byte(cp)); err != nil {
		return err
	}
	if err := p.userdata(); err != nil {
		return err
	}
	fmt.Fprintf(p.log, "▸ %s\n", i18n.T(p.ctx, "Copying the files: %s", p.home))
	if err := p.files(); err != nil {
		return err
	}
	if err := p.mail(); err != nil {
		return err
	}
	if err := p.databases(); err != nil {
		return err
	}
	fmt.Fprintf(p.log, "▸ %s\n", i18n.T(p.ctx, "Reading DNS, certificates and cron jobs"))
	if err := p.zones(); err != nil {
		return err
	}
	if err := p.certificates(); err != nil {
		return err
	}
	if err := p.cronAndFTP(); err != nil {
		return err
	}
	var notes strings.Builder
	for _, n := range p.notes {
		fmt.Fprintf(&notes, "%s\t%s\n", n.Code, oneLine(n.Subject))
	}
	return p.file("cpx-notes", []byte(notes.String()))
}

func oneLine(s string) string { return strings.NewReplacer("\n", " ", "\r", " ", "\t", " ").Replace(s) }

// file 向归档添加一个文件。
func (p *pleskPull) file(name string, b []byte) error {
	return p.add(name, &tar.Header{Typeflag: tar.TypeReg, Mode: 0o600, Size: int64(len(b)), ModTime: time.Now()}, bytes.NewReader(b))
}

// add 以归档中的名称添加一个条目：仅限普通文件、文件夹和符号链接。
func (p *pleskPull) add(name string, hdr *tar.Header, r io.Reader) error {
	h := &tar.Header{Name: p.top + name, Mode: hdr.Mode & 0o1777, ModTime: hdr.ModTime, Typeflag: hdr.Typeflag, Format: tar.FormatPAX}
	switch hdr.Typeflag {
	case tar.TypeReg:
		h.Size = hdr.Size
	case tar.TypeDir:
		h.Name += "/"
	case tar.TypeSymlink:
		h.Linkname = hdr.Linkname
	default:
		return nil
	}
	if h.ModTime.IsZero() {
		h.ModTime = time.Now()
	}
	if err := p.tw.WriteHeader(h); err != nil {
		return err
	}
	if hdr.Typeflag == tar.TypeReg {
		if _, err := io.CopyN(p.tw, r, hdr.Size); err != nil {
			return fmt.Errorf("the copy from the server broke off: %w", err)
		}
	}
	return nil
}

func yamlQuote(s string) string { return "'" + strings.ReplaceAll(s, "'", "''") + "'" }

// userdata 以 cPanel 的形式写入各域名。
func (p *pleskPull) userdata() error {
	main := p.domains[0]
	var b strings.Builder
	fmt.Fprintf(&b, "---\nmain_domain: %s\naddon_domains:\n", yamlQuote(main.name))
	for _, d := range p.domains[1:] {
		if d.parent == 0 {
			fmt.Fprintf(&b, "  %s: %s\n", yamlQuote(d.name), yamlQuote(d.name))
		}
	}
	b.WriteString("parked_domains:\n")
	for _, a := range main.aliases {
		fmt.Fprintf(&b, "  - %s\n", yamlQuote(a))
	}
	b.WriteString("sub_domains:\n")
	for _, d := range p.domains[1:] {
		if d.parent != 0 {
			fmt.Fprintf(&b, "  - %s\n", yamlQuote(d.name))
		}
	}
	if err := p.file("userdata/main", []byte(b.String())); err != nil {
		return err
	}
	for i, d := range p.domains {
		var u strings.Builder
		fmt.Fprintf(&u, "---\ndocumentroot: %s\nhomedir: %s\n", yamlQuote(d.root), yamlQuote(p.home))
		if d.php != "" {
			fmt.Fprintf(&u, "phpversion: %s\n", yamlQuote(d.php))
		}
		if i > 0 && d.parent == 0 && len(d.aliases) > 0 {
			u.WriteString("cpx_aliases:\n")
			for _, a := range d.aliases {
				fmt.Fprintf(&u, "  - %s\n", yamlQuote(a))
			}
		}
		if err := p.file("userdata/"+d.name, []byte(u.String())); err != nil {
			return err
		}
	}
	return nil
}

// stream 运行一个输出 gzip 压缩 tar 的命令，并为每个条目调用 fn。
func (p *pleskPull) stream(cmd string, fn func(name string, hdr *tar.Header, r io.Reader) error) error {
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		err := p.r.run(p.ctx, cmd, pw)
		pw.CloseWithError(err)
		done <- err
	}()
	err := func() error {
		gz, err := gzip.NewReader(pr)
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return err
		}
		tr := tar.NewReader(gz)
		for {
			hdr, err := tr.Next()
			if errors.Is(err, io.EOF) {
				return nil
			}
			if err != nil {
				return fmt.Errorf("the copy from the server broke off: %w", err)
			}
			name := strings.Trim(strings.TrimPrefix(hdr.Name, "./"), "/")
			if name == "" || name == "." || strings.Contains("/"+name+"/", "/../") {
				continue
			}
			if err := fn(name, hdr, tr); err != nil {
				return err
			}
		}
	}()
	pr.CloseWithError(errors.New("stopped"))
	rerr := <-done
	if err != nil {
		return err
	}
	return rerr
}

// files 复制订阅的 home：每个站点的文件夹以及账户的其他文件。
func (p *pleskPull) files() error {
	var size int64
	count := 0
	cmd := "tar -C " + shellQuote(p.home) + " --numeric-owner --ignore-failed-read --warning=no-file-changed" +
		" --exclude=./logs --exclude=./tmp --exclude=./statistics -cf - . | gzip -1"
	err := p.stream(cmd, func(name string, hdr *tar.Header, r io.Reader) error {
		count++
		if hdr.Typeflag == tar.TypeReg {
			size += hdr.Size
			if configNames[path.Base(name)] && hdr.Size <= configLimit {
				b, err := io.ReadAll(io.LimitReader(r, hdr.Size))
				if err != nil {
					return fmt.Errorf("the copy from the server broke off: %w", err)
				}
				if bytes.Contains(b, []byte("/var/www/vhosts/")) {
					p.remark("old-path", name)
				}
				p.configDB(name, b)
				r = bytes.NewReader(b)
			}
		}
		return p.add("homedir/"+name, hdr, r)
	})
	if err != nil {
		return err
	}
	if count == 0 {
		return fmt.Errorf("%s could not be read on the server", p.home)
	}
	fmt.Fprintf(p.log, "  %s\n", i18n.T(p.ctx, "Files copied (%s)", humanSize(size)))
	return nil
}

// mail 写入邮箱的密码、配额和转发器，并复制其 Maildir。
func (p *pleskPull) mail() error {
	if len(p.boxes) == 0 {
		return nil
	}
	fmt.Fprintf(p.log, "▸ %s\n", i18n.T(p.ctx, "Copying the mailboxes"))
	p.passwords = p.mailPasswords()
	boxes := map[string]bool{}
	var domains []string
	for _, d := range p.domains {
		var passwd, shadow, quota, va strings.Builder
		for _, b := range p.boxes {
			if b.dom != d.id {
				continue
			}
			addr := b.name + "@" + d.name
			if b.postbox {
				boxes[d.name+"/"+b.name] = true
				fmt.Fprintf(&passwd, "%s:x:0:0::/:/bin/false\n", b.name)
				if pw, ok := p.passwords[addr]; ok {
					fmt.Fprintf(&shadow, "%s:%s:::::::\n", b.name, sha512Crypt(pw))
				}
				if b.quota > 0 {
					fmt.Fprintf(&quota, "%s:%d\n", b.name, b.quota)
				}
			}
			if len(b.forwards) > 0 {
				fmt.Fprintf(&va, "%s: %s\n", addr, strings.Join(b.forwards, ","))
			}
			for _, a := range b.aliases {
				fmt.Fprintf(&va, "%s@%s: %s\n", a, d.name, addr)
			}
		}
		for _, f := range []struct {
			name string
			b    *strings.Builder
		}{{"homedir/etc/" + d.name + "/passwd", &passwd}, {"homedir/etc/" + d.name + "/shadow", &shadow}, {"homedir/etc/" + d.name + "/quota", &quota}, {"va/" + d.name, &va}} {
			if f.b.Len() > 0 {
				if err := p.file(f.name, []byte(f.b.String())); err != nil {
					return err
				}
			}
		}
		if passwd.Len() > 0 {
			domains = append(domains, d.name)
		}
	}
	if len(domains) == 0 {
		return nil
	}
	q := make([]string, len(domains))
	for i, d := range domains {
		q[i] = shellQuote(d)
	}
	var size int64
	cmd := "tar -C /var/qmail/mailnames --numeric-owner --ignore-failed-read --warning=no-file-changed -cf - -- " + strings.Join(q, " ") + " | gzip -1"
	err := p.stream(cmd, func(name string, hdr *tar.Header, r io.Reader) error {
		// <domain>/<box>/Maildir/<rest>；邮箱文件夹的其余部分是 Plesk
		// 自己的。
		parts := strings.SplitN(name, "/", 4)
		if len(parts) < 3 || parts[2] != "Maildir" || !boxes[parts[0]+"/"+parts[1]] {
			return nil
		}
		to := "homedir/mail/" + parts[0] + "/" + parts[1]
		if len(parts) == 4 {
			to += "/" + parts[3]
		}
		if hdr.Typeflag == tar.TypeReg {
			size += hdr.Size
		}
		return p.add(to, hdr, r)
	})
	if err != nil {
		return err
	}
	fmt.Fprintf(p.log, "  %s\n", i18n.T(p.ctx, "Mail copied (%s)", humanSize(size)))
	return nil
}

// mailPasswords 使用 Plesk 的 mail_auth_view 读取邮箱密码，该命令输出的
// 表格为：| address | flags | password |。
func (p *pleskPull) mailPasswords() map[string]string {
	out := map[string]string{}
	var b bytes.Buffer
	cmd := `for f in /usr/local/psa/admin/bin/mail_auth_view /usr/local/psa/admin/sbin/mail_auth_view; do if [ -x "$f" ]; then exec "$f"; fi; done; echo "mail_auth_view is missing" >&2; exit 3`
	if err := p.r.run(p.ctx, cmd, limitWriter(&b, 64<<20)); err != nil {
		fmt.Fprintf(p.log, "  ! %s\n", i18n.T(p.ctx, "The mailbox passwords could not be read; the mailboxes get new passwords: %s", err))
		return out
	}
	for _, line := range strings.Split(b.String(), "\n") {
		line = strings.TrimSpace(line)
		if !strings.HasPrefix(line, "|") || !strings.HasSuffix(line, "|") {
			continue
		}
		cells := strings.Split(line[1:len(line)-1], "|")
		if len(cells) < 3 {
			continue
		}
		addr := strings.ToLower(strings.TrimSpace(cells[0]))
		pw := strings.TrimSpace(strings.Join(cells[2:], "|"))
		if strings.Count(addr, "@") == 1 && pw != "" {
			out[addr] = pw
		}
	}
	return out
}

// databases 转储订阅的 MySQL 数据库，以及其站点设置文件中提到的数据库，
// 并读取它们的用户。
func (p *pleskPull) databases() error {
	var dumped []string
	dump := func(name string) error {
		if len(dumped) == 0 {
			fmt.Fprintf(p.log, "▸ %s\n", i18n.T(p.ctx, "Copying the databases"))
		}
		if err := p.dump(name); err != nil {
			return err
		}
		dumped = append(dumped, name)
		return nil
	}
	listed := map[string]bool{}
	for _, db := range p.dbs {
		listed[db.name] = true
		switch {
		case db.kind == "postgresql":
			if err := p.file("psql/"+db.name, nil); err != nil {
				return err
			}
			continue
		case db.kind != "mysql":
			continue
		case db.host == unknownHost:
			// 在下面的服务器本机上查找。
			listed[db.name] = false
			continue
		case !p.localHost(db.host):
			p.remark("remote-database", db.name)
			continue
		case database.ValidateDatabaseName(db.name) != nil:
			p.remark("bad-database", db.name)
			continue
		}
		if err := dump(db.name); err != nil {
			return err
		}
	}
	unknown, extra, err := p.unlisted(listed)
	if err != nil {
		return err
	}
	for _, name := range unknown {
		if err := dump(name); err != nil {
			return err
		}
	}
	for _, name := range extra {
		if err := dump(name); err != nil {
			return err
		}
		p.remark("plesk-unlisted-database", name)
	}
	if len(dumped) == 0 {
		return nil
	}
	return p.file("mysql.sql", []byte(p.mysqlUsers(dumped)))
}

// unlisted 在 Plesk 的数据库服务器上查找订阅中服务器未知的数据库
//（listed 为 false），以及站点设置文件中提到但 Plesk 未列为其订阅的数据库
//（extra）。不在其中的数据库会被记录。
func (p *pleskPull) unlisted(listed map[string]bool) (unknown, extra []string, err error) {
	var names []string
	fromConfig := map[string]bool{}
	for _, db := range p.dbs {
		if db.host != unknownHost || db.kind != "mysql" || slices.Contains(names, db.name) {
			continue
		}
		if database.ValidateDatabaseName(db.name) != nil {
			p.remark("bad-database", db.name)
			continue
		}
		names = append(names, db.name)
	}
	for _, c := range p.configDBs {
		if _, ok := listed[c.name]; ok {
			continue
		}
		listed[c.name] = true
		switch {
		case c.conn == "pgsql" || c.conn == "postgres" || c.conn == "postgresql":
			if err := p.file("psql/"+c.name, nil); err != nil {
				return nil, nil, err
			}
		case c.conn != "" && c.conn != "mysql" && c.conn != "mariadb":
		case !p.localHost(c.host):
			p.remark("remote-database", c.name)
		case database.ValidateDatabaseName(c.name) != nil:
			p.remark("bad-database", c.name)
		default:
			names = append(names, c.name)
			fromConfig[c.name] = true
		}
	}
	if len(names) == 0 {
		return nil, nil, nil
	}
	rows, qerr := pleskQuery(p.ctx, p.r, "schemas", `SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN (`+sqlList(names)+`)`)
	if qerr != nil {
		p.readFailed(i18n.T(p.ctx, "The databases on the database server"), qerr)
		return nil, nil, nil
	}
	there := map[string]bool{}
	for _, row := range rows {
		if len(row) > 0 {
			there[row[0]] = true
		}
	}
	for _, n := range names {
		switch {
		case there[n] && fromConfig[n]:
			extra = append(extra, n)
		case there[n]:
			unknown = append(unknown, n)
		case fromConfig[n]:
			p.remark("plesk-missing-database", n)
		default:
			// Plesk 有它，但它所在的服务器没有：说明在另一台服务器上。
			p.remark("remote-database", n)
		}
	}
	return unknown, extra, nil
}

// localHost 判断数据库主机是否为旧服务器本身。
func (p *pleskPull) localHost(h string) bool {
	h = strings.ToLower(strings.TrimSpace(h))
	if strings.HasPrefix(h, "[") {
		if i := strings.Index(h, "]"); i > 0 {
			h = h[1:i]
		}
	} else if strings.Count(h, ":") == 1 {
		// host:port，或 localhost:/path/to/mysqld.sock。
		h, _, _ = strings.Cut(h, ":")
	}
	switch h {
	case "", "localhost", "127.0.0.1", "::1", "localhost.localdomain":
		return true
	}
	return h == strings.ToLower(p.hostname) || slices.Contains(p.ips, h)
}

var (
	envLineRe = regexp.MustCompile(`^\s*(?:export\s+)?(DB_CONNECTION|DB_HOST|DB_DATABASE)\s*=\s*(.*?)\s*$`)
	wpDefRe   = regexp.MustCompile(`define\s*\(\s*['"](DB_NAME|DB_HOST)['"]\s*,\s*['"]([^'"]*)['"]\s*\)`)
)

// configDB 读取 Laravel 的 .env 或 WordPress 的 wp-config.php 中提到的
// 数据库。vendor/ 和 node_modules/ 下的副本属于各软件包自身。
func (p *pleskPull) configDB(name string, b []byte) {
	if strings.Contains("/"+name, "/vendor/") || strings.Contains("/"+name, "/node_modules/") {
		return
	}
	c := pleskConfigDB{file: name}
	switch path.Base(name) {
	case ".env":
		for _, line := range strings.Split(string(b), "\n") {
			m := envLineRe.FindStringSubmatch(line)
			if m == nil {
				continue
			}
			v := m[2]
			if len(v) > 0 && (v[0] == '"' || v[0] == '\'') {
				if i := strings.IndexByte(v[1:], v[0]); i >= 0 {
					v = v[1 : i+1]
				}
			} else if i := strings.Index(v, " #"); i >= 0 {
				v = strings.TrimSpace(v[:i])
			}
			switch m[1] {
			case "DB_CONNECTION":
				c.conn = strings.ToLower(v)
			case "DB_HOST":
				c.host = v
			case "DB_DATABASE":
				c.name = v
			}
		}
		if c.conn == "" {
			c.conn = "mysql"
		}
	case "wp-config.php":
		for _, m := range wpDefRe.FindAllStringSubmatch(string(b), -1) {
			if m[1] == "DB_NAME" {
				c.name = m[2]
			} else {
				c.host = m[2]
			}
		}
		c.conn = "mysql"
	default:
		return
	}
	if c.name == "" || strings.ContainsAny(c.name, "${}/ ") {
		return
	}
	p.configDBs = append(p.configDBs, c)
}

// dump 复制数据库的转储：使用 plesk db dump，或在缺失时使用以 Plesk 管理员
// 身份运行的 mysqldump。缺少 mysqldump 最后一行的转储是不完整的。
func (p *pleskPull) dump(name string) error {
	file := filepath.Join(p.work, "dump.sql")
	f, err := os.OpenFile(file, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer os.Remove(file)
	defer f.Close()
	q := shellQuote(name)
	cmd := "(plesk db dump " + q + " 2>/dev/null || MYSQL_PWD=\"$(cat /etc/psa/.psa.shadow)\" mysqldump -uadmin --single-transaction --quick --routines --triggers --events " + q + ") | gzip -1"
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		err := p.r.run(p.ctx, cmd, pw)
		pw.CloseWithError(err)
		done <- err
	}()
	var copyErr error
	gz, err := gzip.NewReader(pr)
	if err == nil {
		_, copyErr = io.Copy(f, gz)
	} else if !errors.Is(err, io.EOF) {
		copyErr = err
	}
	pr.CloseWithError(errors.New("stopped"))
	if rerr := <-done; copyErr == nil {
		copyErr = rerr
	}
	if copyErr != nil {
		return fmt.Errorf("the database %s could not be copied: %w", name, copyErr)
	}
	if err := f.Close(); err != nil {
		return err
	}
	fi, err := os.Stat(file)
	if err != nil {
		return err
	}
	tail := make([]byte, min(fi.Size(), 4096))
	if rf, err := os.Open(file); err == nil {
		_, _ = rf.ReadAt(tail, fi.Size()-int64(len(tail)))
		rf.Close()
	}
	if !bytes.Contains(tail, []byte("-- Dump completed")) {
		return fmt.Errorf("the dump of the database %s is incomplete", name)
	}
	rf, err := os.Open(file)
	if err != nil {
		return err
	}
	defer rf.Close()
	fmt.Fprintf(p.log, "  %s\n", i18n.T(p.ctx, "Database: %s", name))
	return p.add("mysql/"+name+".sql", &tar.Header{Typeflag: tar.TypeReg, Mode: 0o600, Size: fi.Size(), ModTime: time.Now()}, rf)
}

// mysqlUsers 以类似 cPanel 的 mysql.sql 的语句形式，返回有权访问这些数据库
// 的用户及其密码哈希和授权。
func (p *pleskPull) mysqlUsers(dbs []string) string {
	type account struct{ user, host string }
	var accounts []account
	for _, row := range p.optional("grants", i18n.T(p.ctx, "The database users"), `SELECT DISTINCT User, Host, Db FROM mysql.db`) {
		if len(row) < 3 || row[0] == "" {
			continue
		}
		a := account{row[0], row[1]}
		if slices.Contains(accounts, a) {
			continue
		}
		for _, db := range dbs {
			if mysqlLike(row[2], db) {
				accounts = append(accounts, a)
				break
			}
		}
	}
	sort.Slice(accounts, func(i, j int) bool {
		return accounts[i].user+"@"+accounts[i].host < accounts[j].user+"@"+accounts[j].host
	})
	var out strings.Builder
	for _, a := range accounts {
		id := sqlQuote(a.user) + "@" + sqlQuote(a.host)
		show := "SHOW CREATE USER " + id + "; SHOW GRANTS FOR " + id
		// 只有被要求时，MySQL 8 才会以十六进制写出 caching_sha2 哈希。
		rows, err := pleskQuery(p.ctx, p.r, "user", "SET SESSION print_identified_with_as_hex=1; "+show)
		if err != nil {
			if rows, err = pleskQuery(p.ctx, p.r, "user", show); err != nil {
				p.readFailed(a.user, err)
				continue
			}
		}
		for _, row := range rows {
			if len(row) > 0 && row[0] != "" {
				out.WriteString(row[0] + ";\n")
			}
		}
	}
	return out.String()
}

// zones 写入各域名及其别名的区域。
func (p *pleskPull) zones() error {
	var names []string
	for _, d := range p.domains {
		if d.parent == 0 {
			names = append(names, d.name)
			names = append(names, d.aliases...)
		}
	}
	zones := map[string]*strings.Builder{}
	for _, row := range p.optional("dns", i18n.T(p.ctx, "The DNS records"), `SELECT z.name, r.type, r.host, r.val, IFNULL(r.opt,'') FROM dns_recs r JOIN dns_zone z ON z.id=r.dns_zone_id WHERE z.name IN (`+sqlList(names)+`) ORDER BY z.name, r.id`) {
		if len(row) < 5 {
			continue
		}
		zone := strings.ToLower(row[0])
		if !slices.Contains(names, zone) {
			continue
		}
		line, ok := pleskRecord(row[1], row[2], row[3], row[4])
		if !ok {
			continue
		}
		if zones[zone] == nil {
			zones[zone] = &strings.Builder{}
			zones[zone].WriteString("$TTL 3600\n")
		}
		zones[zone].WriteString(line + "\n")
	}
	for _, z := range names {
		if b := zones[z]; b != nil {
			if err := p.file("dnszones/"+z+".db", []byte(b.String())); err != nil {
				return err
			}
		}
	}
	return nil
}

// pleskRecord 将 Plesk dns_recs 中的一行转换为区域文件的一行。主机和目标
// 都是带末尾点的绝对名称；MX 和 SRV 将其数字保存在 opt 中。
func pleskRecord(typ, host, val, opt string) (string, bool) {
	typ = strings.ToUpper(strings.TrimSpace(typ))
	host = strings.ToLower(strings.TrimSpace(host))
	val, opt = strings.TrimSpace(val), strings.TrimSpace(opt)
	if host == "" || strings.ContainsAny(host, " \t;\"()") {
		return "", false
	}
	if !strings.HasSuffix(host, ".") {
		host += "."
	}
	target := func(s string) string {
		s = strings.ToLower(s)
		if !strings.HasSuffix(s, ".") {
			s += "."
		}
		return s
	}
	var data string
	switch typ {
	case "A", "AAAA":
		data = val
	case "CNAME", "NS":
		data = target(val)
	case "MX":
		data = strconv.Itoa(atoiOr(opt, 10)) + " " + target(val)
	case "SRV":
		f := strings.Fields(opt)
		if len(f) != 3 {
			return "", false
		}
		data = strings.Join(f, " ") + " " + target(val)
	case "TXT":
		data = zoneString(val)
	case "CAA":
		f := strings.Fields(opt + " " + val)
		if len(f) < 3 {
			return "", false
		}
		data = f[0] + " " + f[1] + " " + zoneString(strings.Trim(strings.Join(f[2:], " "), `"`))
	default:
		return "", false
	}
	if data == "" || strings.ContainsAny(data, "\n;()") && typ != "TXT" && typ != "CAA" {
		return "", false
	}
	return host + "\tIN\t" + typ + "\t" + data, true
}

// zoneString 为区域文件引用文本，分成每段至多 255 的字符串。
func zoneString(s string) string {
	esc := strings.NewReplacer(`\`, `\\`, `"`, `\"`)
	var parts []string
	for len(s) > 255 {
		parts = append(parts, `"`+esc.Replace(s[:255])+`"`)
		s = s[255:]
	}
	return strings.Join(append(parts, `"`+esc.Replace(s)+`"`), " ")
}

// certificates 写入每个域名使用的证书及其私钥和证书链。当 Plesk 表中的
// 私钥不是纯 PEM（Plesk 可能在其中保存加密形式）时，改为读取证书文件。
func (p *pleskPull) certificates() error {
	var ids []string
	for _, d := range p.domains {
		if d.cert > 0 && d.parent == 0 {
			ids = append(ids, strconv.Itoa(d.id))
		}
	}
	if len(ids) == 0 {
		return nil
	}
	for _, row := range p.optional("certificates", i18n.T(p.ctx, "The certificates"), `SELECT h.dom_id, IFNULL(c.pvt_key,''), IFNULL(c.cert,''), IFNULL(c.ca_cert,''), IFNULL(c.cert_file,'') FROM hosting h JOIN certificates c ON c.id=h.certificate_id WHERE h.dom_id IN (`+strings.Join(ids, ",")+`)`) {
		if len(row) < 5 {
			continue
		}
		d := p.domainByID(atoi(row[0]))
		if d == nil {
			continue
		}
		bundle := row[1] + "\n" + row[2] + "\n" + row[3] + "\n"
		if !strings.Contains(row[1], "PRIVATE KEY-----") || !strings.Contains(row[2], "CERTIFICATE-----") {
			bundle = p.certFile(row[4], d.name)
			if bundle == "" {
				continue
			}
			bundle += "\n" + row[3] + "\n"
		}
		if err := p.file("apache_tls/"+d.name, []byte(bundle)); err != nil {
			return err
		}
	}
	return nil
}

var certFileRe = regexp.MustCompile(`^[A-Za-z0-9._-]{1,128}$`)

// certFile 从 Plesk 的证书文件夹读取证书文件：其私钥和证书，PEM 格式。
func (p *pleskPull) certFile(name, domain string) string {
	name = path.Base(name)
	if !certFileRe.MatchString(name) || strings.HasPrefix(name, ".") {
		return ""
	}
	var b bytes.Buffer
	if err := p.r.run(p.ctx, "cat /usr/local/psa/var/certificates/"+shellQuote(name), limitWriter(&b, 1<<20)); err != nil {
		p.readFailed(i18n.T(p.ctx, "The certificate of %s", domain), err)
		return ""
	}
	if !strings.Contains(b.String(), "PRIVATE KEY-----") {
		return ""
	}
	return b.String()
}

// cronAndFTP 写入系统用户的定时任务和附加 FTP 账户，后者只列出、不迁移。
func (p *pleskPull) cronAndFTP() error {
	var b bytes.Buffer
	if err := p.r.run(p.ctx, "crontab -l -u "+shellQuote(p.login)+" 2>/dev/null || true", limitWriter(&b, 1<<20)); err == nil && b.Len() > 0 {
		if err := p.file("cron/"+p.user, b.Bytes()); err != nil {
			return err
		}
	}
	var ftp strings.Builder
	for _, row := range p.optional("ftp", i18n.T(p.ctx, "The FTP accounts"), fmt.Sprintf(`SELECT login FROM sys_users WHERE mapped_to=%d`, p.sysID)) {
		if len(row) > 0 && row[0] != "" && row[0] != p.login {
			fmt.Fprintf(&ftp, "%s:x:0:0::/:/bin/false\n", oneLine(strings.ReplaceAll(row[0], ":", "")))
		}
	}
	if ftp.Len() > 0 {
		return p.file("proftpdpasswd", []byte(ftp.String()))
	}
	return nil
}

// limitWriter 向 w 写入至多 n 个字节，超出后失败。
func limitWriter(w io.Writer, n int64) io.Writer { return &limited{w: w, n: n} }

type limited struct {
	w io.Writer
	n int64
}

func (l *limited) Write(b []byte) (int, error) {
	if int64(len(b)) > l.n {
		return 0, errors.New("the server's answer is too long")
	}
	l.n -= int64(len(b))
	return l.w.Write(b)
}
