package mail

import (
	"fmt"
	"sort"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// maps 是每次变更时根据已存储的域重建的文件。
type maps struct {
	// Postfix 查找表，以 /etc/postfix/cpx 下的文件名区分。
	postfix map[string][]byte
	// users 是 Dovecot 的 passwd-file。
	users []byte
	// sieve 按路径存放自动回复脚本。
	sieve map[string][]byte
	// dkim 是 Rspamd 的 dkim_signing.conf。
	dkim []byte
	// senders 限制从本服务器发出的邮件的发件人。
	senders senderMaps
}

// suspendedHash 用来替代被暂停邮箱的密码：任何密码都无法与之匹配的
// crypt 哈希。
const suspendedHash = "{CRYPT}*"

func mapHeader(what string) string {
	return "# " + txn.Marker + ". Manual changes are overwritten.\n# " + what + "\n"
}

// sieveScript 返回某个邮箱自动回复脚本的路径。
func sieveScript(domain, name string) string {
	return sieveDir + "/" + domain + "/" + name + ".sieve"
}

func dkimKey(domain string) string { return dkimDir + "/" + domain + ".key" }

// buildMaps 根据已存储的域推导出所有映射。
func buildMaps(domains []DomainSpec) maps {
	var (
		doms, boxes, aliases, senders, users strings.Builder
		dkim, suspended                      strings.Builder
	)
	doms.WriteString(mapHeader("Mail domains (virtual_mailbox_domains)."))
	boxes.WriteString(mapHeader("Mailboxes (virtual_mailbox_maps)."))
	aliases.WriteString(mapHeader("Forwarders, mailbox forwarding and catch-all addresses (virtual_alias_maps)."))
	senders.WriteString(mapHeader("Which mailbox may send as which address (smtpd_sender_login_maps)."))
	users.WriteString(mapHeader("Mailboxes for Dovecot: address:password hash::::::extra fields."))
	dkim.WriteString(mapHeader("DKIM signing keys of the mail domains."))
	suspended.WriteString(mapHeader("Domains whose incoming mail is deferred: suspended, or their owner's disk quota is full (check_recipient_access)."))
	dkim.WriteString("use_esld = false;\ntry_fallback = false;\nallow_username_mismatch = false;\ndomain {\n")

	out := maps{postfix: map[string][]byte{}, sieve: map[string][]byte{}}
	for _, d := range domains {
		fmt.Fprintf(&doms, "%s OK\n", d.Domain)
		switch {
		case d.Suspended:
			fmt.Fprintf(&suspended, "%s 450 4.2.1 Mailbox temporarily unavailable\n", d.Domain)
		case d.DiskFull:
			fmt.Fprintf(&suspended, "%s 452 4.2.2 Mailbox full: the account's disk quota is used up\n", d.Domain)
		}
		fmt.Fprintf(&dkim, "  %q {\n    selector = %q;\n    path = %q;\n  }\n", d.Domain, DKIMSelector, dkimKey(d.Domain))

		// 为某个地址收信、用于发件人登录和自动回复地址的邮箱。
		owners := map[string][]string{}
		for _, a := range d.Aliases {
			for _, to := range a.To {
				if strings.HasSuffix(to, "@"+d.Domain) && d.mailbox(strings.TrimSuffix(to, "@"+d.Domain)) != nil {
					owners[d.address(a.Name)] = append(owners[d.address(a.Name)], to)
				}
			}
		}

		for _, b := range d.Mailboxes {
			addr := d.address(b.Name)
			fmt.Fprintf(&boxes, "%s %s/%s/\n", addr, d.Domain, b.Name)
			// 每个邮箱都映射到自身，这样 catch-all 永远不会把它吞掉。
			dest := []string{addr}
			if len(b.ForwardTo) > 0 {
				dest = append([]string(nil), b.ForwardTo...)
				if b.KeepCopy {
					dest = append([]string{addr}, dest...)
				}
			}
			fmt.Fprintf(&aliases, "%s %s\n", addr, strings.Join(dest, ", "))
			fmt.Fprintf(&senders, "%s %s\n", addr, addr)

			fields := []string{}
			hash := b.PasswordHash
			if d.Suspended {
				// 暂停期间没有任何密码能匹配，因此 IMAP、POP3 和
				// SMTP AUTH 都会失败（仅 nologin 只能阻止 IMAP 和
				// POP3 登录进程）。解除暂停时会把哈希写回。
				hash = suspendedHash
				fields = append(fields, "nologin=y")
			}
			if b.QuotaMB > 0 {
				// 2.3 读取 quota_rule，2.4 读取 quota_storage_size；每个
				// 版本都会忽略另一个字段，因此两者都写入。
				fields = append(fields,
					fmt.Sprintf("userdb_quota_rule=*:storage=%dM", b.QuotaMB),
					fmt.Sprintf("userdb_quota_storage_size=%dM", b.QuotaMB))
			}
			// 2.4 会运行一个 "before" 存储，其路径来自此字段，空路径会
			// 导致失败，因此没有自有过滤器的用户会得到一个空脚本。
			before := noopSieve
			switch {
			case b.Autoreply != nil:
				path := sieveScript(d.Domain, b.Name)
				var mine []string
				for a, o := range owners {
					for _, x := range o {
						if x == addr {
							mine = append(mine, a)
						}
					}
				}
				sort.Strings(mine)
				out.sieve[path] = autoreplyScript(addr, mine, *b.Autoreply, d.SpamFilter)
				before = path
			case d.SpamFilter:
				before = spamSieve
			}
			fields = append(fields, "userdb_sieve_before="+before)
			fmt.Fprintf(&users, "%s:%s::::::%s\n", addr, hash, strings.Join(fields, " "))
		}
		for _, a := range d.Aliases {
			fmt.Fprintf(&aliases, "%s %s\n", d.address(a.Name), strings.Join(a.To, ", "))
			if o := owners[d.address(a.Name)]; len(o) > 0 {
				fmt.Fprintf(&senders, "%s %s\n", d.address(a.Name), strings.Join(o, ", "))
			}
		}
		if len(d.CatchAll) > 0 {
			fmt.Fprintf(&aliases, "@%s %s\n", d.Domain, strings.Join(d.CatchAll, ", "))
		}
	}
	dkim.WriteString("}\n")

	out.postfix["domains"] = []byte(doms.String())
	out.postfix["mailboxes"] = []byte(boxes.String())
	out.postfix["aliases"] = []byte(aliases.String())
	out.postfix["senders"] = []byte(senders.String())
	out.postfix["suspended"] = []byte(suspended.String())
	out.users = []byte(users.String())
	out.dkim = []byte(dkim.String())
	return out
}

// sieveString 把 s 引用为 Sieve 字符串。
func sieveString(s string) string {
	return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`).Replace(s) + `"`
}

// autoreplyScript 在归档垃圾邮件（这些永不回复）之后，对每个发件人
// 每天回复一次邮件，直到结束日期。
func autoreplyScript(addr string, aliases []string, a Autoreply, spam bool) []byte {
	var b strings.Builder
	b.WriteString("# " + txn.Marker + ". Manual changes are overwritten.\n")
	b.WriteString("# Autoreply of " + addr + ".\n")
	b.WriteString(`require ["fileinto", "vacation", "date", "relational"];` + "\n")
	b.WriteString(`if header :is "X-Spam" "Yes" {` + "\n")
	if spam {
		b.WriteString("  fileinto \"Junk\";\n")
	}
	b.WriteString("  stop;\n}\n")
	addrs := []string{sieveString(addr)}
	for _, x := range aliases {
		addrs = append(addrs, sieveString(x))
	}
	subject := a.Subject
	if subject == "" {
		subject = "Auto-reply"
	}
	vacation := fmt.Sprintf("vacation :days 1 :addresses [%s] :subject %s %s;\n", strings.Join(addrs, ", "), sieveString(subject), sieveString(a.Body))
	if a.Until != "" {
		b.WriteString(fmt.Sprintf("if currentdate :value \"le\" \"date\" %s {\n  %s}\n", sieveString(a.Until), vacation))
	} else {
		b.WriteString(vacation)
	}
	return []byte(b.String())
}
