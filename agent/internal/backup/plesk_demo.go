package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"math/big"
	"regexp"
	"slices"
	"sort"
	"strings"
	"sync"
	"time"

	"golang.org/x/crypto/ssh"
)

// demoPlesk 是一个虚构的 Plesk 服务器，会应答 agent 发送给它的命令：试运行
// 会连接到它而不是真实服务器，测试也从它读取订阅（同样通过真实的 SSH
// 服务器）。订阅 1（cafe.com）拥有一个附加域名、一个子域名、别名、邮箱、
// MySQL 和 PostgreSQL 数据库、区域和证书，以及一个 Laravel 应用，Plesk 并
// 未将该应用的数据库列在任何订阅下；订阅 4（workshop.net）只有一个静态站点。
type demoPlesk struct {
	files  map[string]string
	tables map[string][][]string
	// passwords 是 mail_auth_view 打印的内容。
	passwords [][2]string
	// sql 按标记记录被询问的查询。
	mu  sync.Mutex
	sql []string
}

func dialDemoPlesk(_ context.Context, c PleskConn) (remote, string, error) {
	key := demoHostKey()
	if c.HostKey != "" && strings.TrimSpace(c.HostKey) != key {
		return nil, "", invalid("%s", errHostKeyChanged)
	}
	return newDemoPlesk(time.Now()), key, nil
}

var demoSeed = sync.OnceValue(func() ed25519.PrivateKey {
	return ed25519.NewKeyFromSeed(bytes.Repeat([]byte{7}, ed25519.SeedSize))
})

// demoHostKey 是演示服务器的主机密钥。
func demoHostKey() string {
	pk, _ := ssh.NewPublicKey(demoSeed().Public())
	return strings.TrimSpace(string(ssh.MarshalAuthorizedKey(pk)))
}

// demoSigner 以演示服务器身份签名。
func demoSigner() ssh.Signer {
	s, _ := ssh.NewSignerFromKey(demoSeed())
	return s
}

func newDemoPlesk(now time.Time) *demoPlesk {
	chain, key := demoCertificate([]string{"cafe.com", "www.cafe.com"}, now)
	ca := chain[strings.Index(chain, "-----END CERTIFICATE-----")+len("-----END CERTIFICATE-----\n"):]
	leaf := strings.TrimSuffix(chain, ca)
	const v = "/var/www/vhosts/cafe.com"
	d := &demoPlesk{
		files: map[string]string{
			v + "/httpdocs/index.php":                                         "<?php\n// WordPress\nrequire __DIR__ . '/wp-blog-header.php';\n",
			v + "/httpdocs/wp-config.php":                                     "<?php\ndefine( 'DB_NAME', 'cafe_wp' );\ndefine( 'DB_USER', 'cafe_wpu' );\ndefine( 'DB_PASSWORD', 'old-password' );\ndefine( 'DB_HOST', 'localhost:3306' );\ndefine( 'WP_CONTENT_DIR', '/var/www/vhosts/cafe.com/httpdocs/wp-content' );\n",
			v + "/httpdocs/wp-content/uploads/menu.jpg":                       "JPEG",
			v + "/httpdocs/.htaccess":                                         "RewriteEngine On\n",
			v + "/cafemenu.net/index.php":                                     "<?php require 'config.php';",
			v + "/cafemenu.net/config.php":                                    "<?php\nreturn ['database' => 'cafemenu_db', 'username' => 'cafemenu_u', 'password' => 'menu-old'];\n",
			v + "/cafemenu.net/orders/.env":                                  "APP_NAME=Orders\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=\"cafe_orders\" # orders\nDB_USERNAME=cafe_orders\n",
			v + "/cafemenu.net/old/.env":                                     "DB_CONNECTION=mysql\nDB_DATABASE=cafe_old\n",
			v + "/cafemenu.net/orders/vendor/acme/pkg/.env":                  "DB_DATABASE=acme_test\n",
			v + "/blog.cafe.com/index.html":                                "<h1>Blog</h1>",
			v + "/private/notes.txt":                                          "backup notes",
			v + "/error_docs/not_found.html":                                  "<h1>404</h1>",
			v + "/logs":                                                       "->/var/www/vhosts/system/cafe.com/logs",
			v + "/tmp/sess_1":                                                 "session",
			v + "/.ssh/authorized_keys":                                       "ssh-ed25519 AAAA",
			"/var/www/vhosts/workshop.net/httpdocs/index.html":                  "<h1>Workshop</h1>",
			"/usr/local/psa/var/certificates/scfCafe01":                       key + leaf,
			"/var/qmail/mailnames/cafe.com/info/Maildir/cur/1.eml":         "Subject: Reservation\n\nHello",
			"/var/qmail/mailnames/cafe.com/info/Maildir/.Sent/cur/2.eml":   "Subject: Re: Reservation\n\nThank you",
			"/var/qmail/mailnames/cafe.com/info/Maildir/dovecot.index.log": "index",
			"/var/qmail/mailnames/cafe.com/info/.qmail":                    "| /usr/bin/deliver",
			"/var/qmail/mailnames/cafemenu.net/menu/Maildir/new/3.eml":        "Subject: Menu\n\nNew menu",
		},
		tables: map[string][][]string{
			// 每行都以它的键开头：WHERE 必须指明它，该行才会被响应
			//（"" 表示任意）。
			"subscriptions": {{"", "4", "workshop.net", "workshop", "admin", "18874368", "0"}, {"", "1", "cafe.com", "cafeweb", "mehmet", "268435456", "1"}},
			// 订阅；id、name、parent、htype、www_root、PHP handler、certificate、size
			"domains": {
				{"1", "1", "cafe.com", "0", "vrt_hst", v + "/httpdocs", "plesk-php82-fpm", "11", "268435456"},
				{"1", "2", "cafemenu.net", "0", "vrt_hst", v + "/cafemenu.net", "plesk-php74-fastcgi", "0", "0"},
				{"1", "3", "blog.cafe.com", "1", "vrt_hst", v + "/blog.cafe.com", "plesk-php82-fpm", "0", "0"},
				{"1", "6", "oldcafe.com", "0", "std_fwd", "", "", "0", "0"},
				{"4", "4", "workshop.net", "0", "vrt_hst", "/var/www/vhosts/workshop.net/httpdocs", "plesk-php83-fpm", "0", "18874368"},
			},
			"account":      {{"1", "cafeweb", "/var/www/vhosts/cafe.com", "101"}, {"4", "workshop", "/var/www/vhosts/workshop.net", "102"}},
			"client":       {{"1", "mehmet@cafe.com", "Mehmet Demir"}, {"4", "admin@plesk.oldserver.com", "Administrator"}},
			"plan":         {{"1", "Corporate"}, {"4", "Default Domain"}},
			"aliases":      {{"1", "1", "cafe.net", "true"}, {"2", "2", "cafemenu.com", "false"}},
			"ips":          {{"", "192.0.2.10", ""}},
			"mail":         {{"1", "1", "info", "true", "1073741824"}, {"1", "1", "orders", "false", "-1"}, {"2", "2", "menu", "true", "-1"}},
			"forwards":     {{"1", "1", "orders", "info@cafe.com"}, {"1", "1", "orders", "mehmet@gmail.com"}},
			"mailaliases":  {{"1", "1", "info", "contact"}},
			"databases":    {{"1", "1", "cafe_analytics", "postgresql", "localhost"}, {"2", "2", "cafe_report", "mysql", "10.0.0.5"}, {"2", "2", "cafemenu_db", "mysql", "localhost"}, {"1", "1", "cafe_wp", "mysql", "localhost"}},
			"grants":       {{"", "cafe_wpu", "localhost", "cafe_wp"}, {"", "cafemenu_u", "localhost", `cafemenu\_db`}, {"", "cafemenu_u", "%", `cafemenu\_db`}, {"", "other", "localhost", "other_db"}},
			"certificates": {{"1", "1", key, leaf, ca, "scfCafe01"}},
			// MySQL 服务器上的数据库，无论是否由 Plesk 管理。
			"schemas": {{"cafe_wp", "cafe_wp"}, {"cafemenu_db", "cafemenu_db"}, {"cafe_orders", "cafe_orders"}},
			"ftp":     {{"101", "cafe_design"}},
			"dns": {
				{"cafe.com", "cafe.com", "NS", "cafe.com.", "ns1.cafe.com.", ""},
				{"cafe.com", "cafe.com", "NS", "cafe.com.", "ns2.cafe.com.", ""},
				{"cafe.com", "cafe.com", "A", "cafe.com.", "192.0.2.10", ""},
				{"cafe.com", "cafe.com", "AAAA", "cafe.com.", "2001:db8::10", ""},
				{"cafe.com", "cafe.com", "A", "ns1.cafe.com.", "192.0.2.10", ""},
				{"cafe.com", "cafe.com", "CNAME", "www.cafe.com.", "cafe.com.", ""},
				{"cafe.com", "cafe.com", "A", "mail.cafe.com.", "192.0.2.10", ""},
				{"cafe.com", "cafe.com", "A", "webmail.cafe.com.", "192.0.2.10", ""},
				{"cafe.com", "cafe.com", "CNAME", "ftp.cafe.com.", "cafe.com.", ""},
				{"cafe.com", "cafe.com", "A", "blog.cafe.com.", "192.0.2.10", ""},
				{"cafe.com", "cafe.com", "MX", "cafe.com.", "mail.cafe.com.", "10"},
				{"cafe.com", "cafe.com", "TXT", "cafe.com.", "v=spf1 +a +mx +a:plesk.oldserver.com +ip4:192.0.2.10 -all", ""},
				{"cafe.com", "cafe.com", "TXT", "_dmarc.cafe.com.", "v=DMARC1; p=none", ""},
				{"cafe.com", "cafe.com", "CNAME", "orders.cafe.com.", "cafe.myshopify.com.", ""},
				{"cafe.com", "cafe.com", "SRV", "_sip._tcp.cafe.com.", "sip.cafe.com.", "10 5 5060"},
				{"cafe.com", "cafe.com", "CAA", "cafe.com.", "letsencrypt.org", "0 issue"},
				{"cafe.com", "cafe.com", "PTR", "10.2.0.192.in-addr.arpa.", "cafe.com.", ""},
				{"cafemenu.net", "cafemenu.net", "A", "cafemenu.net.", "192.0.2.10", ""},
				{"cafemenu.net", "cafemenu.net", "CNAME", "www.cafemenu.net.", "cafemenu.net.", ""},
				{"cafemenu.net", "cafemenu.net", "MX", "cafemenu.net.", "mx.yandex.net.", "10"},
				{"cafemenu.net", "cafemenu.net", "TXT", "cafemenu.net.", "google-site-verification=abc123", ""},
				{"cafe.net", "cafe.net", "A", "cafe.net.", "192.0.2.10", ""},
				{"cafe.net", "cafe.net", "CNAME", "www.cafe.net.", "cafe.net.", ""},
				{"workshop.net", "workshop.net", "A", "workshop.net.", "192.0.2.10", ""},
			},
		},
		passwords: [][2]string{{"info@cafe.com", "Coffee.2024"}, {"orders@cafe.com", "x"}, {"menu@cafemenu.net", "Menu 2026 |new|"}},
	}
	return d
}

func (d *demoPlesk) close() {}

var demoUserRe = regexp.MustCompile("SHOW CREATE USER '([^']*)'@'([^']*)'")

func (d *demoPlesk) run(ctx context.Context, cmd string, w io.Writer) error {
	if err := ctx.Err(); err != nil {
		return err
	}
	out := func(s string) error {
		_, err := io.WriteString(w, s)
		return err
	}
	f := shellFields(cmd)
	switch {
	case cmd == "id -u":
		return out("0\n")
	case strings.HasPrefix(cmd, `echo "plesk=`):
		return out("plesk=18.0.63 Ubuntu 22.04 1800240819.10\nhost=plesk.oldserver.com\nips=192.0.2.10 10.0.0.12 2001:db8::10\n")
	case strings.Contains(cmd, "mail_auth_view"):
		var b strings.Builder
		b.WriteString("+----------------------+-------+----------------------+\n| address              | flags | password             |\n+----------------------+-------+----------------------+\n")
		for _, p := range d.passwords {
			fmt.Fprintf(&b, "| %-20s |       | %-20s |\n", p[0], p[1])
		}
		b.WriteString("+----------------------+-------+----------------------+\n")
		return out(b.String())
	case len(f) > 4 && f[0] == "plesk" && f[1] == "db" && f[2] == "-B":
		return out(d.query(f[len(f)-1]))
	case strings.HasPrefix(cmd, "(plesk db dump "):
		name := shellFields(strings.TrimPrefix(cmd, "(plesk db dump "))[0]
		return d.gzip(w, func(z io.Writer) error {
			_, err := fmt.Fprintf(z, "-- MySQL dump 10.13  Distrib 8.0.39\n-- Host: localhost    Database: %s\nCREATE TABLE `posts` (`id` int);\nINSERT INTO `posts` VALUES (1);\n-- Dump completed on 2026-10-28 14:00:00\n", name)
			return err
		})
	case len(f) > 2 && f[0] == "tar" && f[1] == "-C":
		return d.tar(w, f)
	case len(f) == 2 && f[0] == "cat":
		body, ok := d.files[f[1]]
		if !ok {
			return fmt.Errorf("cat: %s: No such file or directory (exit status 1)", f[1])
		}
		return out(body)
	case len(f) > 3 && f[0] == "crontab":
		if f[3] == "cafeweb" {
			return out("MAILTO=\"\"\n*/10 * * * * /opt/plesk/php/8.2/bin/php -f /var/www/vhosts/cafe.com/httpdocs/wp-cron.php\n")
		}
		return nil
	case cmd == "sudo -n true":
		return nil
	}
	return fmt.Errorf("sh: 1: %s: not found (exit status 127)", f[0])
}

// query 应答一个带标记的查询：返回其表中键出现在查询 WHERE 中的那些行。
func (d *demoPlesk) query(sql string) string {
	tag, _, _ := strings.Cut(strings.TrimPrefix(sql, "/*cpx:"), "*/")
	d.mu.Lock()
	d.sql = append(d.sql, tag)
	d.mu.Unlock()
	if tag == "user" {
		m := demoUserRe.FindStringSubmatch(sql)
		if m == nil {
			return ""
		}
		id := "`" + m[1] + "`@`" + m[2] + "`"
		switch m[1] {
		case "cafe_wpu":
			return "CREATE USER " + id + " IDENTIFIED WITH 'mysql_native_password' AS '*0A1B2C3D4E5F60718293A4B5C6D7E8F901234567' REQUIRE NONE PASSWORD EXPIRE DEFAULT ACCOUNT UNLOCK\n" +
				"GRANT USAGE ON *.* TO " + id + "\nGRANT ALL PRIVILEGES ON `cafe_wp`.* TO " + id + "\n"
		case "cafemenu_u":
			return "CREATE USER " + id + " IDENTIFIED WITH 'caching_sha2_password' AS 0x244124303035017A7A7A REQUIRE NONE\n" +
				"GRANT USAGE ON *.* TO " + id + "\nGRANT SELECT, INSERT, UPDATE, DELETE ON `cafemenu\\\\_db`.* TO " + id + "\n"
		}
		return ""
	}
	rows, ok := d.tables[tag]
	if !ok {
		return ""
	}
	keys := map[string]bool{}
	where := ""
	if _, w, ok := strings.Cut(sql, " WHERE "); ok {
		where = w
		for _, m := range regexp.MustCompile(`'([^']*)'|\b(\d+)\b`).FindAllStringSubmatch(w, -1) {
			keys[m[1]+m[2]] = true
		}
	}
	var b strings.Builder
	for _, row := range rows {
		if where != "" && row[0] != "" && !keys[row[0]] {
			continue
		}
		cells := make([]string, len(row)-1)
		for i, c := range row[1:] {
			cells[i] = strings.NewReplacer(`\`, `\\`, "\n", `\n`, "\t", `\t`).Replace(c)
		}
		b.WriteString(strings.Join(cells, "\t") + "\n")
	}
	return b.String()
}

func (d *demoPlesk) gzip(w io.Writer, fn func(io.Writer) error) error {
	z := gzip.NewWriter(w)
	if err := fn(z); err != nil {
		return err
	}
	return z.Close()
}

// tar 应答 "tar -C <dir> [options] -cf - <members> | gzip -1"。
func (d *demoPlesk) tar(w io.Writer, f []string) error {
	dir := strings.TrimSuffix(f[2], "/")
	var excludes, members []string
	for i, a := range f {
		switch {
		case strings.HasPrefix(a, "--exclude=./"):
			excludes = append(excludes, strings.TrimPrefix(a, "--exclude=./"))
		case a == "-" && i > 0 && f[i-1] == "-cf":
		case i > 2 && !strings.HasPrefix(a, "-") && a != "|" && a != "gzip" && f[i-1] != "-C":
			members = append(members, a)
		}
	}
	var names []string
	dirs := map[string]bool{}
	for p := range d.files {
		rel, ok := strings.CutPrefix(p, dir+"/")
		if !ok {
			continue
		}
		top, _, _ := strings.Cut(rel, "/")
		if slices.Contains(excludes, top) || !slices.Contains(members, ".") && !slices.Contains(members, top) {
			continue
		}
		names = append(names, rel)
		for p := rel; strings.Contains(p, "/"); {
			p = p[:strings.LastIndex(p, "/")]
			dirs[p] = true
		}
	}
	for p := range dirs {
		names = append(names, p+"/")
	}
	sort.Strings(names)
	if len(names) == 0 {
		return errors.New("tar: Cannot open: No such file or directory")
	}
	return d.gzip(w, func(z io.Writer) error {
		tw := tar.NewWriter(z)
		prefix := ""
		if slices.Contains(members, ".") {
			prefix = "./"
		}
		for _, n := range names {
			h := &tar.Header{Name: prefix + n, Mode: 0o644, ModTime: time.Date(2026, 10, 1, 9, 0, 0, 0, time.UTC), Uid: 10001, Gid: 1003}
			body := d.files[dir+"/"+n]
			switch {
			case strings.HasSuffix(n, "/"):
				h.Typeflag, h.Mode = tar.TypeDir, 0o755
			case strings.HasPrefix(body, "->"):
				h.Typeflag, h.Linkname = tar.TypeSymlink, strings.TrimPrefix(body, "->")
			default:
				h.Typeflag, h.Size = tar.TypeReg, int64(len(body))
			}
			if err := tw.WriteHeader(h); err != nil {
				return err
			}
			if h.Typeflag == tar.TypeReg {
				if _, err := io.WriteString(tw, body); err != nil {
					return err
				}
			}
		}
		return tw.Close()
	})
}

// shellFields 按 sh 的方式拆分命令，针对 agent 发送的命令：单词，以及用
// '\'' 引用并以 '\' 连接的片段。
func shellFields(s string) []string {
	var out []string
	var cur strings.Builder
	in, word := false, false
	for i := 0; i < len(s); i++ {
		c := s[i]
		switch {
		case in && c == '\'':
			in = false
		case in:
			cur.WriteByte(c)
		case c == '\'':
			in, word = true, true
		case c == '\\' && i+1 < len(s):
			i++
			cur.WriteByte(s[i])
			word = true
		case c == ' ' || c == '\t' || c == '\n':
			if word {
				out = append(out, cur.String())
				cur.Reset()
				word = false
			}
		default:
			cur.WriteByte(c)
			word = true
		}
	}
	if word {
		out = append(out, cur.String())
	}
	if len(out) == 0 {
		out = []string{""}
	}
	return out
}

// demoCertificate 是由虚构的 "Let's Encrypt" 机构为给定名称签发的证书，
// 包含证书链及其私钥。
func demoCertificate(names []string, now time.Time) (chain, key string) {
	caKey, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	ca := &x509.Certificate{
		SerialNumber: big.NewInt(1), Subject: pkix.Name{Organization: []string{"Let's Encrypt"}, CommonName: "E6"},
		NotBefore: now.Add(-24 * time.Hour), NotAfter: now.Add(365 * 24 * time.Hour), IsCA: true, BasicConstraintsValid: true,
		KeyUsage: x509.KeyUsageCertSign,
	}
	caDER, _ := x509.CreateCertificate(rand.Reader, ca, ca, &caKey.PublicKey, caKey)
	caCert, _ := x509.ParseCertificate(caDER)
	leafKey, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	leaf := &x509.Certificate{
		SerialNumber: big.NewInt(2), Subject: pkix.Name{CommonName: names[0]}, DNSNames: names,
		NotBefore: now.Add(-24 * time.Hour), NotAfter: now.Add(75 * 24 * time.Hour), KeyUsage: x509.KeyUsageDigitalSignature,
		ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	leafDER, _ := x509.CreateCertificate(rand.Reader, leaf, caCert, &leafKey.PublicKey, caKey)
	kb, _ := x509.MarshalECPrivateKey(leafKey)
	return string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: leafDER})) + string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: caDER})),
		string(pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: kb}))
}
