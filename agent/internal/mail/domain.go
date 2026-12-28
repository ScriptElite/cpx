package mail

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/ScriptElite/cpx/agent/internal/hostname"
)

// MaxMailboxes 限制单个域的邮箱与别名数量。
const MaxMailboxes = 5000

// DomainSpec 是一个邮件域的全部信息。
type DomainSpec struct {
	Domain string `json:"domain"`
	// SpamFilter 会把 Rspamd 判定为垃圾的邮件归档到 Junk。对于所有域，
	// 明确为垃圾（评分 15 及以上）的邮件都会被拒收。
	SpamFilter bool      `json:"spam_filter"`
	Mailboxes  []Mailbox `json:"mailboxes"`
	Aliases    []Alias   `json:"aliases"`
	// CatchAll 接收发往不存在地址的邮件；为空时拒收这些邮件。
	CatchAll []string `json:"catch_all"`
	// Suspended 保留该域的邮件但停止服务：来信会被延迟（发件方会重试
	// 数天），邮箱无法登录，因此既不能读信也不能发信。
	Suspended bool `json:"suspended"`
	// DiskFull 在属主的磁盘配额用尽时以临时的“邮箱已满”拒收来信；
	// 发件方会重试数天，因此只要及时腾出空间就不会丢失邮件。邮箱仍可正常使用。
	DiskFull bool `json:"disk_full"`
}

// Mailbox 是某个域的一个邮箱。
type Mailbox struct {
	// Name 是 @ 之前的部分。
	Name string `json:"name"`
	// PasswordHash 是 Dovecot 密码哈希，例如
	// {SHA512-CRYPT}$6$...；agent 永远不会看到明文密码。
	PasswordHash string `json:"password_hash"`
	// QuotaMB 限制邮箱大小；0 表示不限制。
	QuotaMB int `json:"quota_mb"`
	// ForwardTo 会把每封邮件的副本发送到这些地址。
	ForwardTo []string `json:"forward_to"`
	// KeepCopy 表示被转发的邮件也保留在邮箱中。
	KeepCopy  bool       `json:"keep_copy"`
	Autoreply *Autoreply `json:"autoreply"`
}

// Autoreply 自动回复来信，对每个发件人每天至多回复一次。
type Autoreply struct {
	Subject string `json:"subject"`
	Body    string `json:"body"`
	// Until 是进行回复的最后一天（YYYY-MM-DD，服务器时间）；为空时
	// 一直回复，直到被关闭。
	Until string `json:"until"`
}

// Alias 把域中的一个地址转发到其他地址。
type Alias struct {
	Name string   `json:"name"`
	To   []string `json:"to"`
}

var (
	localRe = regexp.MustCompile(`^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$`)
	hashRe  = regexp.MustCompile(`^\{(SHA512-CRYPT|SHA256-CRYPT|MD5-CRYPT|BLF-CRYPT|ARGON2ID)\}\$[^\s:]{10,200}$`)
	dateRe  = regexp.MustCompile(`^\d{4}-\d{2}-\d{2}$`)
)

func validateLocal(n string) error {
	if !localRe.MatchString(n) || strings.Contains(n, "..") {
		return invalid("%q is not a valid mailbox name (lowercase letters, digits, dot, hyphen and underscore)", n)
	}
	return nil
}

// validateAddress 检查用作目标的完整地址。
func validateAddress(a string) error {
	local, domain, ok := strings.Cut(a, "@")
	if !ok || local == "" || len(local) > 64 || strings.ContainsAny(local, " \t\r\n,:<>()[]\\\"") {
		return invalid("%q is not a valid e-mail address", a)
	}
	if err := hostname.Validate(domain); err != nil {
		return invalid("%q is not a valid e-mail address", a)
	}
	return nil
}

func validateDestinations(what string, to []string) error {
	if len(to) > 50 {
		return invalid("%s has more than 50 destinations", what)
	}
	seen := map[string]bool{}
	for _, a := range to {
		if err := validateAddress(a); err != nil {
			return err
		}
		if seen[a] {
			return invalid("%s lists %s twice", what, a)
		}
		seen[a] = true
	}
	return nil
}

func validateDomain(d string) error {
	if err := hostname.Validate(d); err != nil {
		return invalid("%s", err.Error())
	}
	return nil
}

// normalize 检查 spec 并排序，使相同的域逐字节一致地存储。
func (s *DomainSpec) normalize() error {
	// 下面的排序不能重排调用方传入的切片。
	s.Mailboxes, s.Aliases = slices.Clone(s.Mailboxes), slices.Clone(s.Aliases)
	if err := validateDomain(s.Domain); err != nil {
		return err
	}
	if len(s.Mailboxes)+len(s.Aliases) > MaxMailboxes {
		return invalid("a domain has at most %d mailboxes and aliases", MaxMailboxes)
	}
	names := map[string]string{}
	for i := range s.Mailboxes {
		b := &s.Mailboxes[i]
		if err := validateLocal(b.Name); err != nil {
			return err
		}
		if names[b.Name] != "" {
			return invalid("%s@%s is listed twice", b.Name, s.Domain)
		}
		names[b.Name] = "mailbox"
		if !hashRe.MatchString(b.PasswordHash) {
			return invalid("the password of %s@%s must be a Dovecot hash such as {SHA512-CRYPT}$6$...", b.Name, s.Domain)
		}
		if b.QuotaMB < 0 || b.QuotaMB > 10<<20 {
			return invalid("the quota of %s@%s is out of range", b.Name, s.Domain)
		}
		if err := validateDestinations(b.Name+"@"+s.Domain, b.ForwardTo); err != nil {
			return err
		}
		if b.ForwardTo == nil {
			b.ForwardTo = []string{}
		}
		if len(b.ForwardTo) == 0 {
			b.KeepCopy = false
		}
		if a := b.Autoreply; a != nil {
			if strings.TrimSpace(a.Body) == "" {
				return invalid("the autoreply of %s@%s has no text", b.Name, s.Domain)
			}
			if utf8.RuneCountInString(a.Subject) > 200 || utf8.RuneCountInString(a.Body) > 5000 {
				return invalid("the autoreply of %s@%s is too long", b.Name, s.Domain)
			}
			if !utf8.ValidString(a.Subject+a.Body) || strings.ContainsAny(a.Subject, "\r\n") {
				return invalid("the autoreply of %s@%s has invalid characters", b.Name, s.Domain)
			}
			if a.Until != "" {
				if _, err := time.Parse("2006-01-02", a.Until); err != nil || !dateRe.MatchString(a.Until) {
					return invalid("the autoreply end date %q is not a date (YYYY-MM-DD)", a.Until)
				}
			}
		}
	}
	for i := range s.Aliases {
		a := &s.Aliases[i]
		if err := validateLocal(a.Name); err != nil {
			return err
		}
		if names[a.Name] != "" {
			return invalid("%s@%s is already a %s", a.Name, s.Domain, names[a.Name])
		}
		names[a.Name] = "forwarder"
		if len(a.To) == 0 {
			return invalid("forwarder %s@%s has no destination", a.Name, s.Domain)
		}
		if err := validateDestinations(a.Name+"@"+s.Domain, a.To); err != nil {
			return err
		}
		for _, to := range a.To {
			if to == a.Name+"@"+s.Domain {
				return invalid("forwarder %s@%s points at itself", a.Name, s.Domain)
			}
		}
	}
	if err := validateDestinations("the catch-all address", s.CatchAll); err != nil {
		return err
	}
	if s.CatchAll == nil {
		s.CatchAll = []string{}
	}
	if s.Mailboxes == nil {
		s.Mailboxes = []Mailbox{}
	}
	if s.Aliases == nil {
		s.Aliases = []Alias{}
	}
	sort.Slice(s.Mailboxes, func(i, j int) bool { return s.Mailboxes[i].Name < s.Mailboxes[j].Name })
	sort.Slice(s.Aliases, func(i, j int) bool { return s.Aliases[i].Name < s.Aliases[j].Name })
	return nil
}

// address 返回 name@domain。
func (s *DomainSpec) address(name string) string { return name + "@" + s.Domain }

func (s *DomainSpec) mailbox(name string) *Mailbox {
	for i := range s.Mailboxes {
		if s.Mailboxes[i].Name == name {
			return &s.Mailboxes[i]
		}
	}
	return nil
}

func domainFile(domain string) string { return domainsDir + "/" + domain + ".json" }

// loadDomains 读取所有已存储的域，按名称排序。
func (m *Manager) loadDomains() ([]DomainSpec, error) {
	entries, err := os.ReadDir(m.h.Path(domainsDir))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out []DomainSpec
	for _, e := range entries {
		name, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok || validateDomain(name) != nil {
			continue
		}
		data, err := os.ReadFile(filepath.Join(m.h.Path(domainsDir), e.Name()))
		if err != nil {
			return nil, err
		}
		var d DomainSpec
		if err := json.Unmarshal(data, &d); err != nil {
			return nil, err
		}
		if d.Domain != name {
			continue
		}
		out = append(out, d)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Domain < out[j].Domain })
	return out, nil
}

// loadDomain 读取一个已存储的域，不存在时返回 nil。
func (m *Manager) loadDomain(domain string) (*DomainSpec, error) {
	data, err := os.ReadFile(m.h.Path(domainFile(domain)))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var d DomainSpec
	if err := json.Unmarshal(data, &d); err != nil {
		return nil, err
	}
	return &d, nil
}
