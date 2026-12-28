package backup

import (
	"archive/tar"
	"bufio"
	"bytes"
	"compress/gzip"
	"crypto/x509"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"io"
	"os"
	"path"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/hostname"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 从 cPanel 迁移账户。账户归档是 WHM 迁移工具和 pkgacct 生成的
//（cpmove-<user>.tar.gz），或 cPanel 自身的完整备份
//（backup-<date>_<user>.tar.gz）；二者都包含一个目录：
//
//	cp/<user>                  账户信息（DNS=、IP=、CONTACTEMAIL=、PLAN=）
//	userdata/main              其域名：主域名、附加域名、停放域名、子域名
//	userdata/<domain>          单个域名：documentroot、phpversion、ip
//	homedir/（或 homedir.tar）  home 目录：站点、mail/、etc/
//	mysql/<db>.sql             数据库转储；mysql.sql 为用户和授权
//	dnszones/<domain>.db       DNS 区域（BIND）
//	va/<domain>                邮件转发器（valiases）
//	apache_tls/<domain>        SSL 密钥、证书和证书链
//	cron/<user>、proftpdpasswd 定时任务和 FTP 账户
//
// homedir/mail/<domain>/<box>/ 是一个 Maildir++ 邮箱；其密码哈希位于
// homedir/etc/<domain>/shadow，其配额位于 .../quota。

// MigrationNote 是面板向管理员告知迁移情况的一项内容：面板自行措辞的代码，
// 以及它涉及的对象。
type MigrationNote struct {
	Code    string `json:"code"`
	Subject string `json:"subject,omitempty"`
}

// MigrationPlan 是账户归档包含的内容以及它们如何落到本服务器上。
type MigrationPlan struct {
	Source        string                `json:"source"`
	User          string                `json:"user"`
	Contact       string                `json:"contact,omitempty"`
	Package       string                `json:"package,omitempty"`
	MainDomain    string                `json:"main_domain"`
	OldIPs        []string              `json:"old_ips"`
	Sites         []MigrationSite       `json:"sites"`
	Databases     []MigrationDatabase   `json:"databases"`
	DatabaseUsers []MigrationDBUser     `json:"database_users"`
	Mail          []MigrationMailDomain `json:"mail"`
	Zones         []MigrationZone       `json:"zones"`
	Cron          []string              `json:"cron"`
	FTP           []string              `json:"ftp"`
	// Size 是归档的大小；Unpacked 是其解包后的内容大小。
	Size          int64           `json:"size"`
	Unpacked      int64           `json:"unpacked"`
	FilesSize     int64           `json:"files_size"`
	MailSize      int64           `json:"mail_size"`
	DatabasesSize int64           `json:"databases_size"`
	Notes         []MigrationNote `json:"notes"`
}

// MigrationSite 是账户中拥有独立文档根目录的域名：主域名或附加域名。
type MigrationSite struct {
	Domain string `json:"domain"`
	// Kind 为 "main" 或 "addon"。
	Kind string `json:"kind"`
	// DocRoot 相对于 home 目录，例如 public_html。
	DocRoot     string               `json:"docroot"`
	PHP         string               `json:"php,omitempty"`
	Aliases     []string             `json:"aliases"`
	Subdomains  []MigrationSubdomain `json:"subdomains"`
	Certificate *MigrationCert       `json:"certificate,omitempty"`
}

// MigrationSubdomain 是从独立文件夹提供服务的子域名。
type MigrationSubdomain struct {
	Name    string `json:"name"`
	DocRoot string `json:"docroot"`
	// WebRoot 是它在 Cpx 站点中的文件夹，相对于站点目录。
	WebRoot string `json:"web_root"`
}

// MigrationCert 是在此可以使用的证书。
type MigrationCert struct {
	Names    []string  `json:"names"`
	Issuer   string    `json:"issuer"`
	NotAfter time.Time `json:"not_after"`
}

// MigrationDatabase 是一个 MySQL 数据库及其使用的站点。
type MigrationDatabase struct {
	Name string `json:"name"`
	Size int64  `json:"size"`
	Site string `json:"site"`
}

// MigrationDBUser 是一个数据库用户。
type MigrationDBUser struct {
	Name      string   `json:"name"`
	Databases []string `json:"databases"`
	// KeepsPassword 为 false 表示本服务器无法使用已保存的密码：
	// 该用户会获得新密码，并写入站点的设置文件。
	KeepsPassword bool     `json:"keeps_password"`
	RemoteHosts   []string `json:"remote_hosts,omitempty"`
}

// MigrationMailDomain 是一个域名的邮件。
type MigrationMailDomain struct {
	Domain string `json:"domain"`
	// Site 是该域名的邮件所属的站点；Cpx 无法承载时为空（别名或子域名的
	// 邮件）。
	Site       string             `json:"site"`
	Mailboxes  []MigrationMailbox `json:"mailboxes"`
	Forwarders int                `json:"forwarders"`
}

// MigrationMailbox 是一个邮箱。
type MigrationMailbox struct {
	Name          string `json:"name"`
	QuotaMB       int    `json:"quota_mb"`
	Size          int64  `json:"size"`
	KeepsPassword bool   `json:"keeps_password"`
	// Mdbox 邮箱以 Cpx 无法读取的格式保存其邮件。
	Mdbox bool `json:"mdbox,omitempty"`
}

// MigrationZone 是一个 DNS 区域。
type MigrationZone struct {
	Name    string `json:"name"`
	Site    string `json:"site"`
	Records int    `json:"records"`
}

// cpAccount 是从归档中读取的全部内容，包括机密信息。
type cpAccount struct {
	file     string
	homedir  string
	user     string
	cp       map[string]string
	main     cpYAML
	userdata map[string]cpYAML
	zones    map[string][]zoneRR
	mysqlSQL []byte
	dbSizes  map[string]int64
	psql     []string
	valiases map[string][]byte
	shadow   map[string]map[string]string
	quota    map[string]map[string]int64
	passwd   map[string][]string
	boxSize  map[string]map[string]int64
	mdbox    map[string]map[string]bool
	tls      map[string][]byte
	sslCerts [][]byte
	sslKeys  [][]byte
	cron     []string
	ftp      []string
	configs  []cpConfig
	// notes 是 agent 生成的归档（通过 SSH 读取的 Plesk 订阅）对自身的
	// 描述：cpx-notes，每行一个代码和一个主题。
	notes    []MigrationNote
	size     int64
	unpacked int64
	homeSize int64
	mailSize int64
	dbSize   int64
}

// cpConfig 是站点的设置文件（wp-config.php、.env）：其中的单词，用于判断
// 站点使用了哪些数据库。
type cpConfig struct {
	path  string
	words map[string]bool
}

// configNames 是需要读取其中单词的设置文件。
var configNames = map[string]bool{
	"wp-config.php": true, ".env": true, "configuration.php": true, "config.php": true, "settings.php": true,
	"env.php": true, "local.xml": true, "parameters.yml": true, "LocalSettings.php": true, "config.inc.php": true,
	"database.php": true, "db.php": true, "connect.php": true, "settings.inc.php": true, "parameters.php": true,
}

const configLimit = 256 << 10

var wordRe = regexp.MustCompile(`[A-Za-z0-9_]{3,64}`)

// errNotCPanel 在归档不是 cPanel 账户归档时返回。
var errNotCPanel = errors.New("the file is not a cPanel account backup (cpmove or full backup)")

// walkArchive 对 cPanel 归档中的每个条目调用 fn，名称位于归档顶层目录之下。
// homedir.tar 按 homedir/ 读取。
func walkArchive(file string, fn func(name string, hdr *tar.Header, r io.Reader) error) error {
	f, err := os.Open(file)
	if err != nil {
		return err
	}
	defer f.Close()
	br := bufio.NewReaderSize(f, 1<<20)
	var r io.Reader = br
	if head, _ := br.Peek(2); len(head) == 2 && head[0] == 0x1f && head[1] == 0x8b {
		gz, err := gzip.NewReader(br)
		if err != nil {
			return errNotCPanel
		}
		defer gz.Close()
		r = gz
	}
	tr := tar.NewReader(r)
	prefix := ""
	first := true
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			if first {
				return errNotCPanel
			}
			return nil
		}
		if err != nil {
			if first {
				return errNotCPanel
			}
			return errors.New("the archive is damaged: " + err.Error())
		}
		name := strings.TrimPrefix(hdr.Name, "./")
		if first {
			first = false
			top, _, _ := strings.Cut(name, "/")
			prefix = top + "/"
		}
		rel, ok := strings.CutPrefix(name, prefix)
		if !ok || rel == "" {
			continue
		}
		if rel == "homedir.tar" && hdr.Typeflag == tar.TypeReg {
			inner := tar.NewReader(tr)
			for {
				ih, err := inner.Next()
				if errors.Is(err, io.EOF) {
					break
				}
				if err != nil {
					return errors.New("the archive's homedir.tar is damaged: " + err.Error())
				}
				in := strings.TrimPrefix(strings.TrimPrefix(ih.Name, "./"), "/")
				if in == "" || in == "." {
					continue
				}
				if err := fn("homedir/"+in, ih, inner); err != nil {
					return err
				}
			}
			continue
		}
		if err := fn(rel, hdr, tr); err != nil {
			return err
		}
	}
}

// readCPanel 读取账户归档的描述（一次遍历，不解包）。
func readCPanel(file string) (*cpAccount, error) {
	a := &cpAccount{
		file: file, cp: map[string]string{}, userdata: map[string]cpYAML{}, zones: map[string][]zoneRR{},
		dbSizes: map[string]int64{}, valiases: map[string][]byte{}, shadow: map[string]map[string]string{},
		quota: map[string]map[string]int64{}, passwd: map[string][]string{}, boxSize: map[string]map[string]int64{},
		mdbox: map[string]map[string]bool{}, tls: map[string][]byte{},
	}
	if fi, err := os.Stat(file); err == nil {
		a.size = fi.Size()
	}
	small := func(r io.Reader, limit int64) []byte {
		b, _ := io.ReadAll(io.LimitReader(r, limit))
		return b
	}
	err := walkArchive(file, func(name string, hdr *tar.Header, r io.Reader) error {
		if hdr.Typeflag == tar.TypeReg {
			a.unpacked += hdr.Size
		}
		dir, base := path.Split(name)
		switch {
		case dir == "cp/" && hdr.Typeflag == tar.TypeReg:
			a.user = base
			for _, line := range strings.Split(string(small(r, 1<<20)), "\n") {
				if k, v, ok := strings.Cut(strings.TrimSpace(line), "="); ok {
					a.cp[k] = v
				}
			}
		case dir == "userdata/" && hdr.Typeflag == tar.TypeReg:
			if base == "main" {
				a.main = parseCPYAML(bytes.NewReader(small(r, 4<<20)))
			} else if hostname.Validate(base) == nil {
				a.userdata[base] = parseCPYAML(bytes.NewReader(small(r, 1<<20)))
			}
		case dir == "dnszones/" && strings.HasSuffix(base, ".db"):
			d := strings.TrimSuffix(base, ".db")
			if hostname.Validate(d) == nil {
				a.zones[d] = parseZone(bytes.NewReader(small(r, 4<<20)), d)
			}
		case name == "mysql.sql":
			a.mysqlSQL = small(r, 16<<20)
		case dir == "mysql/" && strings.HasSuffix(base, ".sql"):
			a.dbSizes[strings.TrimSuffix(base, ".sql")] = hdr.Size
			a.dbSize += hdr.Size
		case dir == "psql/" && hdr.Typeflag == tar.TypeReg:
			a.psql = append(a.psql, strings.TrimSuffix(base, ".tar"))
		case dir == "va/" && hdr.Typeflag == tar.TypeReg:
			a.valiases[base] = small(r, 4<<20)
		case dir == "apache_tls/" && hdr.Typeflag == tar.TypeReg:
			a.tls[base] = small(r, 1<<20)
		case dir == "sslcerts/" && strings.HasSuffix(base, ".crt"):
			a.sslCerts = append(a.sslCerts, small(r, 1<<20))
		case dir == "sslkeys/" && strings.HasSuffix(base, ".key"):
			a.sslKeys = append(a.sslKeys, small(r, 1<<20))
		case dir == "cron/" && hdr.Typeflag == tar.TypeReg:
			for _, line := range strings.Split(string(small(r, 1<<20)), "\n") {
				line = strings.TrimSpace(line)
				if line != "" && !strings.HasPrefix(line, "#") && !strings.Contains(line, "=") {
					a.cron = append(a.cron, line)
				}
			}
		case name == "cpx-notes":
			for _, line := range strings.Split(string(small(r, 1<<20)), "\n") {
				if code, subject, _ := strings.Cut(line, "\t"); code != "" {
					a.notes = append(a.notes, MigrationNote{Code: code, Subject: subject})
				}
			}
		case name == "proftpdpasswd":
			for _, line := range strings.Split(string(small(r, 1<<20)), "\n") {
				if n, _, ok := strings.Cut(line, ":"); ok && n != "" {
					a.ftp = append(a.ftp, n)
				}
			}
		case strings.HasPrefix(name, "homedir/"):
			a.readHome(strings.TrimPrefix(name, "homedir/"), hdr, r)
		}
		return nil
	})
	if err != nil {
		return nil, err
	}
	if a.user == "" || (a.main == nil && len(a.userdata) == 0) {
		return nil, errNotCPanel
	}
	if a.homedir = a.userdataOf(a.mainDomain()).str("homedir"); a.homedir == "" {
		a.homedir = "/home/" + a.user
	}
	// 账户自己的 FTP 登录即其 cPanel 登录，不是 FTP 账户。
	a.ftp = slices.DeleteFunc(a.ftp, func(n string) bool { return n == a.user || strings.HasPrefix(n, a.user+"_logs") })
	return a, nil
}

// readHome 记录 home 目录中的某个文件关于邮件和站点的信息。
func (a *cpAccount) readHome(rel string, hdr *tar.Header, r io.Reader) {
	parts := strings.Split(strings.TrimSuffix(rel, "/"), "/")
	switch {
	case len(parts) == 3 && parts[0] == "etc" && hdr.Typeflag == tar.TypeReg && hostname.Validate(parts[1]) == nil:
		d := parts[1]
		b, _ := io.ReadAll(io.LimitReader(r, 4<<20))
		for _, line := range strings.Split(string(b), "\n") {
			f := strings.Split(strings.TrimSpace(line), ":")
			if len(f) < 2 || f[0] == "" {
				continue
			}
			switch parts[2] {
			case "shadow":
				if a.shadow[d] == nil {
					a.shadow[d] = map[string]string{}
				}
				a.shadow[d][f[0]] = f[1]
			case "quota":
				if a.quota[d] == nil {
					a.quota[d] = map[string]int64{}
				}
				n, _ := strconv.ParseInt(strings.TrimSpace(f[1]), 10, 64)
				a.quota[d][f[0]] = n
			case "passwd":
				a.passwd[d] = append(a.passwd[d], f[0])
			}
		}
		return
	case len(parts) >= 3 && parts[0] == "mail" && hostname.Validate(parts[1]) == nil && !strings.HasPrefix(parts[1], "."):
		d, box := parts[1], parts[2]
		if hdr.Typeflag == tar.TypeReg {
			if a.boxSize[d] == nil {
				a.boxSize[d] = map[string]int64{}
			}
			a.boxSize[d][box] += hdr.Size
			a.mailSize += hdr.Size
		}
		if len(parts) >= 4 && parts[3] == "storage" {
			if a.mdbox[d] == nil {
				a.mdbox[d] = map[string]bool{}
			}
			a.mdbox[d][box] = true
		}
		return
	}
	if hdr.Typeflag != tar.TypeReg || (len(parts) > 0 && parts[0] == "mail") {
		return
	}
	a.homeSize += hdr.Size
	if configNames[path.Base(rel)] && hdr.Size <= configLimit {
		b, _ := io.ReadAll(io.LimitReader(r, configLimit))
		words := map[string]bool{}
		for _, w := range wordRe.FindAllString(string(b), -1) {
			words[w] = true
		}
		a.configs = append(a.configs, cpConfig{path: rel, words: words})
	}
}

// source 是账户来源的面板："cpanel"，或对于 agent 从 Plesk 订阅生成的归档
// 为 "plesk"。
func (a *cpAccount) source() string {
	if s := a.cp["CPX_SOURCE"]; s == "plesk" {
		return s
	}
	return "cpanel"
}

func (a *cpAccount) mainDomain() string {
	if d := a.main.str("main_domain"); d != "" {
		return strings.ToLower(d)
	}
	return strings.ToLower(a.cp["DNS"])
}

func (a *cpAccount) userdataOf(d string) cpYAML {
	if u, ok := a.userdata[d]; ok {
		return u
	}
	return cpYAML{}
}

// relHome 将旧服务器的路径转换为相对于 home 目录的路径；在目录之外时返回
// false。
func (a *cpAccount) relHome(p string) (string, bool) {
	p = path.Clean(p)
	for _, h := range []string{a.homedir, "/home/" + a.user} {
		if p == h {
			return "", true
		}
		if r, ok := strings.CutPrefix(p, h+"/"); ok {
			return r, true
		}
	}
	return "", false
}

// phpVersion 将 "ea-php81" 或 "alt-php74" 转换为 "8.1"。
func phpVersion(v string) string {
	m := regexp.MustCompile(`php(\d)(\d{1,2})$`).FindStringSubmatch(v)
	if m == nil {
		return ""
	}
	return m[1] + "." + m[2]
}

// plan 描述账户迁移到本服务器后的情况。
func (a *cpAccount) plan(now time.Time) MigrationPlan {
	p := MigrationPlan{
		Source: a.source(), User: a.user, Contact: a.cp["CONTACTEMAIL"], Package: a.cp["PLAN"],
		MainDomain: a.mainDomain(), Size: a.size, Unpacked: a.unpacked, FilesSize: a.homeSize, MailSize: a.mailSize,
		DatabasesSize: a.dbSize, OldIPs: a.oldIPs(), Cron: a.cron, FTP: a.ftp,
		Sites: []MigrationSite{}, Databases: []MigrationDatabase{}, DatabaseUsers: []MigrationDBUser{},
		Mail: []MigrationMailDomain{}, Zones: []MigrationZone{}, Notes: slices.Clone(a.notes),
	}
	if p.Notes == nil {
		p.Notes = []MigrationNote{}
	}
	if p.Cron == nil {
		p.Cron = []string{}
	}
	if p.FTP == nil {
		p.FTP = []string{}
	}
	remark := func(code, subject string) { p.Notes = append(p.Notes, MigrationNote{Code: code, Subject: subject}) }
	if site.ValidateUser(a.user) != nil {
		remark("bad-user", a.user)
	}

	// 站点：主域名和附加域名。
	addons := a.main.dict("addon_domains")
	linked := map[string]bool{}
	for _, sub := range addons {
		linked[strings.ToLower(sub)] = true
	}
	domains := []string{p.MainDomain}
	addonNames := make([]string, 0, len(addons))
	for d := range addons {
		addonNames = append(addonNames, strings.ToLower(d))
	}
	sort.Strings(addonNames)
	domains = append(domains, addonNames...)
	for i, d := range domains {
		if hostname.Validate(d) != nil {
			remark("bad-domain", d)
			continue
		}
		u := a.userdataOf(d)
		if i > 0 {
			// 附加域名的设置保存在其关联的子域名下。
			if _, ok := a.userdata[d]; !ok {
				u = a.userdataOf(strings.ToLower(addons[d]))
			}
		}
		docroot, ok := a.relHome(u.str("documentroot"))
		if !ok || docroot == "" {
			if i == 0 {
				docroot = "public_html"
			} else {
				remark("no-docroot", d)
				continue
			}
		}
		s := MigrationSite{Domain: d, Kind: "addon", DocRoot: docroot, PHP: phpVersion(u.str("phpversion")), Aliases: []string{}, Subdomains: []MigrationSubdomain{}}
		if i == 0 {
			s.Kind = "main"
			for _, parked := range a.main.list("parked_domains") {
				if parked = strings.ToLower(parked); hostname.Validate(parked) == nil {
					s.Aliases = append(s.Aliases, parked)
				}
			}
		}
		// Plesk 为每个域名提供自己的别名。
		for _, alias := range u.list("cpx_aliases") {
			if alias = strings.ToLower(alias); hostname.Validate(alias) == nil && !slices.Contains(s.Aliases, alias) {
				s.Aliases = append(s.Aliases, alias)
			}
		}
		if c := a.certFor(d, now); c != nil {
			s.Certificate = &MigrationCert{Names: c.leaf.DNSNames, Issuer: issuerName(c.leaf), NotAfter: c.leaf.NotAfter.UTC()}
		}
		p.Sites = append(p.Sites, s)
	}

	// 子域名，挂在以其域名结尾的站点之下。
	subs := a.main.list("sub_domains")
	sort.Strings(subs)
	for _, sub := range subs {
		sub = strings.ToLower(sub)
		if linked[sub] || hostname.Validate(sub) != nil {
			continue
		}
		owner := -1
		for i, s := range p.Sites {
			if strings.HasSuffix(sub, "."+s.Domain) && (owner < 0 || len(s.Domain) > len(p.Sites[owner].Domain)) {
				owner = i
			}
		}
		if owner < 0 {
			remark("subdomain-without-site", sub)
			continue
		}
		s := &p.Sites[owner]
		docroot, ok := a.relHome(a.userdataOf(sub).str("documentroot"))
		if !ok || docroot == "" || isUnder(s.DocRoot, docroot) && s.DocRoot != docroot {
			remark("subdomain-docroot", sub)
			continue
		}
		webRoot := "subdomains/" + strings.TrimSuffix(sub, "."+s.Domain)
		if rest, ok := under(docroot, s.DocRoot); ok {
			webRoot = path.Join(site.DefaultWebRoot, rest)
		}
		s.Subdomains = append(s.Subdomains, MigrationSubdomain{Name: sub, DocRoot: docroot, WebRoot: webRoot})
	}

	// 数据库，以及设置文件中提到它们的站点。
	users := a.dbUsers()
	names := make([]string, 0, len(a.dbSizes))
	for n := range a.dbSizes {
		names = append(names, n)
	}
	sort.Strings(names)
	for _, n := range names {
		if database.ValidateDatabaseName(n) != nil {
			remark("bad-database", n)
			continue
		}
		p.Databases = append(p.Databases, MigrationDatabase{Name: n, Size: a.dbSizes[n], Site: a.siteUsing(p.Sites, n)})
	}
	for _, n := range a.psql {
		remark("postgresql", n)
	}
	for _, u := range users {
		if database.ValidateUserName(u.name) != nil {
			remark("bad-database-user", u.name)
			continue
		}
		mu := MigrationDBUser{Name: u.name, Databases: []string{}, RemoteHosts: u.remote}
		for _, g := range u.grants(p.Databases) {
			mu.Databases = append(mu.Databases, g.Database)
		}
		// 账户自身的 MySQL 登录仅在某个站点使用它时才保留。
		if u.name == a.user && a.siteUsing(p.Sites, u.name) == "" {
			continue
		}
		if len(mu.Databases) == 0 {
			continue
		}
		p.DatabaseUsers = append(p.DatabaseUsers, mu)
	}

	// 邮件。
	mailDomains := map[string]bool{}
	for d := range a.passwd {
		mailDomains[d] = true
	}
	for d := range a.valiases {
		if len(a.forwarders(d)) > 0 {
			mailDomains[d] = true
		}
	}
	mds := make([]string, 0, len(mailDomains))
	for d := range mailDomains {
		mds = append(mds, d)
	}
	sort.Strings(mds)
	for _, d := range mds {
		md := MigrationMailDomain{Domain: d, Mailboxes: []MigrationMailbox{}, Forwarders: len(a.forwarders(d))}
		for _, s := range p.Sites {
			if s.Domain == d {
				md.Site = d
			}
		}
		boxes := slices.Clone(a.passwd[d])
		sort.Strings(boxes)
		for _, b := range boxes {
			if !validLocal(b) {
				remark("bad-mailbox", b+"@"+d)
				continue
			}
			_, keeps := mailHash(a.shadow[d][b])
			md.Mailboxes = append(md.Mailboxes, MigrationMailbox{
				Name: b, QuotaMB: quotaMB(a.quota[d][b]), Size: a.boxSize[d][b], KeepsPassword: keeps, Mdbox: a.mdbox[d][b],
			})
		}
		if md.Site == "" {
			remark("mail-without-site", d)
		}
		p.Mail = append(p.Mail, md)
	}

	// 站点及其别名的区域。
	for _, s := range p.Sites {
		for _, z := range append([]string{s.Domain}, s.Aliases...) {
			if rrs, ok := a.zones[z]; ok {
				p.Zones = append(p.Zones, MigrationZone{Name: z, Site: s.Domain, Records: len(rrs)})
			}
		}
	}
	return p
}

// isUnder 判断 p 是否为 dir 或位于其内部。
func isUnder(p, dir string) bool {
	_, ok := under(p, dir)
	return ok
}

// under 返回 p 相对于 dir 的路径。
func under(p, dir string) (string, bool) {
	if p == dir {
		return "", true
	}
	if dir == "" {
		return p, true
	}
	r, ok := strings.CutPrefix(p, dir+"/")
	return r, ok
}

var localRe = regexp.MustCompile(`^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$`)

func validLocal(n string) bool { return localRe.MatchString(n) && !strings.Contains(n, "..") }

func quotaMB(b int64) int {
	if b <= 0 {
		return 0
	}
	return int(max((b+(1<<20)-1)>>20, 1))
}

// mailHash 将 cPanel shadow 哈希转换为 Dovecot 的形式；在此不可用时返回
// false。
func mailHash(h string) (string, bool) {
	h = strings.TrimPrefix(h, "!")
	scheme := map[string]string{"$6$": "SHA512-CRYPT", "$5$": "SHA256-CRYPT", "$1$": "MD5-CRYPT", "$2y$": "BLF-CRYPT", "$2b$": "BLF-CRYPT", "$2a$": "BLF-CRYPT"}
	for prefix, s := range scheme {
		if strings.HasPrefix(h, prefix) && len(h) >= 20 && len(h) <= 200 && !strings.ContainsAny(h, " \t:") {
			return "{" + s + "}" + h, true
		}
	}
	return "", false
}

// oldIPs 是账户在旧服务器上拥有的地址。
func (a *cpAccount) oldIPs() []string {
	seen := map[string]bool{}
	out := []string{}
	add := func(ip string) {
		ip = strings.TrimSpace(ip)
		if ip != "" && !seen[ip] && regexp.MustCompile(`^[0-9a-fA-F:.]+$`).MatchString(ip) {
			seen[ip] = true
			out = append(out, ip)
		}
	}
	add(a.cp["IP"])
	for _, ip := range strings.Fields(a.cp["CPX_IPS"]) {
		add(ip)
	}
	ds := make([]string, 0, len(a.userdata))
	for d := range a.userdata {
		ds = append(ds, d)
	}
	sort.Strings(ds)
	for _, d := range ds {
		add(a.userdata[d].str("ip"))
		for ip := range a.userdata[d].dict("ipv6") {
			add(ip)
		}
	}
	return out
}

// siteUsing 是设置文件中提到 word 的站点，没有则为 ""。
func (a *cpAccount) siteUsing(sites []MigrationSite, word string) string {
	best, bestLen := "", -1
	for _, c := range a.configs {
		if !c.words[word] {
			continue
		}
		for _, s := range sites {
			if isUnder(c.path, s.DocRoot) && len(s.DocRoot) > bestLen {
				best, bestLen = s.Domain, len(s.DocRoot)
			}
		}
	}
	return best
}

// forwarders 读取域名的 valiases：名称和目的地址，仅限邮件地址（管道、
// :fail: 和自动回复会被排除）。
func (a *cpAccount) forwarders(d string) [][2]string {
	var out [][2]string
	for _, line := range strings.Split(string(a.valiases[d]), "\n") {
		from, to, ok := strings.Cut(line, ":")
		if !ok {
			continue
		}
		from = strings.ToLower(strings.TrimSpace(from))
		local, dom, ok := strings.Cut(from, "@")
		if !ok || dom != d || !validLocal(local) {
			continue
		}
		var dests []string
		for _, t := range strings.Split(to, ",") {
			t = strings.ToLower(strings.Trim(strings.TrimSpace(t), `"`))
			if strings.Count(t, "@") == 1 && !strings.ContainsAny(t, " |/:") {
				dests = append(dests, t)
			}
		}
		if len(dests) > 0 {
			out = append(out, [2]string{local, strings.Join(dests, ",")})
		}
	}
	return out
}

// cpDBUser 是来自 mysql.sql 的 MySQL 用户。
type cpDBUser struct {
	name       string
	credential database.Credential
	remote     []string
	// patterns 是以 MySQL 模式表示的、被授权的数据库及其权限。
	patterns [][2]string
}

var (
	userDeclRe = regexp.MustCompile("(?i)(?:GRANT\\s+USAGE\\s+ON\\s+\\*\\.\\*\\s+TO|CREATE\\s+USER(?:\\s+IF\\s+NOT\\s+EXISTS)?)\\s+[`'\"]([^`'\"]+)[`'\"]@[`'\"]([^`'\"]+)[`'\"]\\s+IDENTIFIED\\s+(?:BY\\s+PASSWORD\\s+'([^']*)'|WITH\\s+[`'\"]?(\\w+)[`'\"]?\\s+AS\\s+('(?:[^'\\\\]|\\\\.)*'|0x[0-9A-Fa-f]+)|VIA\\s+(\\w+)\\s+USING\\s+'([^']*)')")
	grantRe    = regexp.MustCompile("(?i)GRANT\\s+(.+?)\\s+ON\\s+[`'\"]?((?:[^`'\"\\s.]|\\\\.)+)[`'\"]?\\.\\*\\s+TO\\s+[`'\"]([^`'\"]+)[`'\"]@[`'\"]([^`'\"]+)[`'\"]")
)

// dbUsers 读取 mysql.sql。
func (a *cpAccount) dbUsers() []*cpDBUser {
	byName := map[string]*cpDBUser{}
	var order []string
	get := func(n string) *cpDBUser {
		if u, ok := byName[n]; ok {
			return u
		}
		u := &cpDBUser{name: n}
		byName[n] = u
		order = append(order, n)
		return u
	}
	local := func(h string) bool { return h == "localhost" || h == "127.0.0.1" || h == "::1" }
	for _, stmt := range strings.Split(string(a.mysqlSQL), ";\n") {
		stmt = strings.TrimSpace(stmt)
		if m := userDeclRe.FindStringSubmatch(stmt); m != nil {
			u := get(m[1])
			if !local(m[2]) {
				if !slices.Contains(u.remote, m[2]) {
					u.remote = append(u.remote, m[2])
				}
			} else if u.credential.Hash == "" {
				switch {
				case m[3] != "":
					u.credential = database.Credential{Plugin: "mysql_native_password", Hash: strings.ToUpper(hex.EncodeToString([]byte(m[3])))}
				case m[4] != "":
					u.credential = database.Credential{Plugin: strings.ToLower(m[4]), Hash: sqlHash(m[5])}
				case m[6] != "":
					u.credential = database.Credential{Plugin: strings.ToLower(m[6]), Hash: strings.ToUpper(hex.EncodeToString([]byte(m[7])))}
				}
			}
		}
		if m := grantRe.FindStringSubmatch(stmt); m != nil && !strings.EqualFold(strings.TrimSpace(m[1]), "USAGE") && local(m[4]) {
			u := get(m[3])
			u.patterns = append(u.patterns, [2]string{m[2], m[1]})
		}
	}
	out := make([]*cpDBUser, 0, len(order))
	for _, n := range order {
		out = append(out, byName[n])
	}
	return out
}

// sqlHash 将带引号的 SQL 字符串或 0x 字面量转换为大写十六进制。
func sqlHash(lit string) string {
	if h, ok := strings.CutPrefix(strings.ToLower(lit), "0x"); ok {
		return strings.ToUpper(h)
	}
	s := strings.TrimSuffix(strings.TrimPrefix(lit, "'"), "'")
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+1 < len(s) {
			i++
			switch s[i] {
			case '0':
				b.WriteByte(0)
			case 'n':
				b.WriteByte('\n')
			case 'r':
				b.WriteByte('\r')
			case 't':
				b.WriteByte('\t')
			case 'Z':
				b.WriteByte(26)
			default:
				b.WriteByte(s[i])
			}
			continue
		}
		b.WriteByte(s[i])
	}
	return strings.ToUpper(hex.EncodeToString([]byte(b.String())))
}

// grants 是该用户在被迁移数据库上的授权，使用 Cpx 的访问级别。
func (u *cpDBUser) grants(dbs []MigrationDatabase) []database.Grant {
	var out []database.Grant
	for _, d := range dbs {
		for _, p := range u.patterns {
			if mysqlLike(p[0], d.Name) {
				out = append(out, database.Grant{Database: d.Name, Access: accessOf(p[1])})
				break
			}
		}
	}
	return out
}

// mysqlLike 将数据库名与 GRANT 的模式匹配（% 和 _ 通配符，\ 转义）。
func mysqlLike(pattern, name string) bool {
	var re strings.Builder
	re.WriteString("^")
	for i := 0; i < len(pattern); i++ {
		c := pattern[i]
		switch {
		case c == '\\' && i+1 < len(pattern):
			i++
			re.WriteString(regexp.QuoteMeta(string(pattern[i])))
		case c == '%':
			re.WriteString(".*")
		case c == '_':
			re.WriteString(".")
		default:
			re.WriteString(regexp.QuoteMeta(string(c)))
		}
	}
	re.WriteString("$")
	ok, _ := regexp.MatchString(re.String(), name)
	return ok
}

// accessOf 将 MySQL 权限映射为 Cpx 的访问级别。
func accessOf(privs string) string {
	p := strings.ToUpper(privs)
	if strings.Contains(p, "ALL") {
		return database.AccessAll
	}
	has := func(s string) bool { return strings.Contains(p, s) }
	if has("CREATE") || has("DROP") || has("ALTER") || has("INDEX") || has("REFERENCES") || has("TRIGGER") {
		return database.AccessAll
	}
	if has("INSERT") || has("UPDATE") || has("DELETE") {
		return database.AccessReadWrite
	}
	return database.AccessReadOnly
}

// cpCert 是带私钥的证书。
type cpCert struct {
	leaf  *x509.Certificate
	chain string
	key   string
}

func issuerName(c *x509.Certificate) string {
	if len(c.Issuer.Organization) > 0 {
		return c.Issuer.Organization[0]
	}
	return c.Issuer.CommonName
}

// certFor 查找浏览器信任、且至少还能再用一天的 domain 证书及其私钥。
func (a *cpAccount) certFor(domain string, now time.Time) *cpCert {
	var bundles [][]byte
	if b, ok := a.tls[domain]; ok {
		bundles = append(bundles, b)
	}
	for _, c := range a.sslCerts {
		for _, k := range a.sslKeys {
			bundles = append(bundles, append(append(slices.Clone(k), '\n'), c...))
		}
	}
	for _, b := range bundles {
		c := parseBundle(b)
		if c == nil || c.leaf.VerifyHostname(domain) != nil || now.Add(24*time.Hour).After(c.leaf.NotAfter) || c.leaf.CheckSignatureFrom(c.leaf) == nil {
			continue
		}
		return c
	}
	return nil
}

// parseBundle 读取由私钥、证书及其证书链组成的 PEM 包；除非私钥与证书匹配，
// 否则返回 nil。
func parseBundle(b []byte) *cpCert {
	var key []byte
	var certs []*x509.Certificate
	var pems [][]byte
	for {
		var blk *pem.Block
		blk, b = pem.Decode(b)
		if blk == nil {
			break
		}
		switch {
		case strings.HasSuffix(blk.Type, "PRIVATE KEY"):
			if key == nil {
				key = pem.EncodeToMemory(blk)
			}
		case blk.Type == "CERTIFICATE":
			c, err := x509.ParseCertificate(blk.Bytes)
			if err != nil {
				continue
			}
			certs = append(certs, c)
			pems = append(pems, pem.EncodeToMemory(blk))
		}
	}
	if key == nil || len(certs) == 0 {
		return nil
	}
	for i, c := range certs {
		if !cert.KeyMatches(c, key) {
			continue
		}
		chain := string(pems[i])
		for j, p := range pems {
			if j != i {
				chain += string(p)
			}
		}
		return &cpCert{leaf: c, chain: chain, key: string(key)}
	}
	return nil
}
