package mail

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"regexp"
	"slices"
	"sort"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 站点可以通过 sendmail（PHP 的 mail()）以系统用户身份发信，或者从本
// 服务器通过 SMTP 无需登录地发信。没有登录就发出的邮件正是被入侵站点
// 发送垃圾邮件的特征，因此站点只能像普通邮件客户端一样，用邮箱登录并
// 通过 587 端口发信：
//
//   - login-senders（local_login_sender_maps）拒绝每个站点系统用户使用
//     sendmail；未列出的账户（root、面板、Dovecot 用于 Sieve 的 vmail）
//     不受限制。
//   - main.cf 不会把本服务器未认证的 SMTP 转发到任何地方，而用于
//     local-clients 中客户端的 local-senders 会拒绝把托管域作为发件人，
//     即使目标是本地邮箱：Postfix 无法判断是哪个站点连接的。
//
// 面板会发送每个系统用户及其站点的域，这些域构成托管列表。
const sendersState = stateDir + "/senders.json"

// SendersSpec 指定每个站点的系统用户及其域。
type SendersSpec struct {
	// Logins 把系统用户映射到其站点和邮件域所使用的域。列出的每个
	// 用户都会被拒绝使用 sendmail。
	Logins map[string][]string `json:"logins"`
}

// SendersResult 描述已应用的发件人限制。
type SendersResult struct {
	Changed bool `json:"changed"`
	Logins  int  `json:"logins"`
}

var loginRe = regexp.MustCompile(`^[a-z_][a-z0-9_-]{0,31}$`)

func (s *SendersSpec) normalize() error {
	if s.Logins == nil {
		s.Logins = map[string][]string{}
	}
	for login, domains := range s.Logins {
		if !loginRe.MatchString(login) || login == "root" {
			return invalid("%q is not a site's system user", login)
		}
		clean := make([]string, 0, len(domains))
		for _, d := range domains {
			d = strings.ToLower(strings.TrimSuffix(d, "."))
			if err := validateDomain(d); err != nil {
				return err
			}
			clean = append(clean, d)
		}
		sort.Strings(clean)
		s.Logins[login] = slices.Compact(clean)
	}
	return nil
}

// ApplySenders 存储发件人限制并重写相应映射。
func (m *Manager) ApplySenders(ctx context.Context, spec SendersSpec) (res SendersResult, err error) {
	if err := spec.normalize(); err != nil {
		return SendersResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if _, err := m.loadServer(); err != nil {
		return SendersResult{}, err
	}

	t := txn.New(m.h)
	defer m.finish(ctx, t, &err)

	data, err := json.MarshalIndent(spec, "", "  ")
	if err != nil {
		return SendersResult{}, err
	}
	if err := t.WriteOwned(sendersState, data, 0o600, 0, 0); err != nil {
		return SendersResult{}, err
	}
	if err := m.rebuild(ctx, t); err != nil {
		return SendersResult{}, err
	}
	return SendersResult{Changed: t.Changed, Logins: len(spec.Logins)}, nil
}

// loadSenders 读取已存储的发件人限制；在面板首次发送之前没有存储任何限制。
func (m *Manager) loadSenders() (SendersSpec, error) {
	var s SendersSpec
	data, err := os.ReadFile(m.h.Path(sendersState))
	if errors.Is(err, os.ErrNotExist) {
		return s, nil
	}
	if err != nil {
		return s, err
	}
	if err := json.Unmarshal(data, &s); err != nil {
		return s, err
	}
	return s, s.normalize()
}

// senderMaps 是用于发件人限制的文件。
type senderMaps struct {
	login, clients, local []byte
}

// buildSenderMaps 推导出发件人映射。每个邮件域都算作托管域，即使在面板
// 发送站点的域之前也是如此。
func buildSenderMaps(spec SendersSpec, domains []DomainSpec, addrs []netip.Addr) senderMaps {
	var login, clients, local strings.Builder
	login.WriteString(mapHeader("Site system users, refused sendmail (local_login_sender_maps): they send with a mailbox login on port 587."))
	clients.WriteString(mapHeader("Clients on this server whose unauthenticated SMTP may not use a hosted domain as sender."))
	local.WriteString(mapHeader("Hosted domains, refused as sender of unauthenticated SMTP from this server."))

	logins := make([]string, 0, len(spec.Logins))
	for l := range spec.Logins {
		logins = append(logins, l)
	}
	sort.Strings(logins)
	hosted := map[string]bool{}
	for _, l := range logins {
		// 没有发件人匹配这个地址，因此 postdrop 会拒绝所有发件人。
		fmt.Fprintf(&login, "%s %s\n", l, noSender)
		for _, d := range spec.Logins[l] {
			hosted[d] = true
		}
	}
	for _, d := range domains {
		hosted[d.Domain] = true
	}

	nets := []string{"127.0.0.0/8", "::1/128"}
	for _, a := range addrs {
		if a.IsLoopback() || a.IsLinkLocalUnicast() {
			continue
		}
		nets = append(nets, netip.PrefixFrom(a, a.BitLen()).String())
	}
	sort.Strings(nets)
	for _, n := range slices.Compact(nets) {
		fmt.Fprintf(&clients, "%s %s\n", n, localSendersClass)
	}

	names := make([]string, 0, len(hosted))
	for d := range hosted {
		names = append(names, d)
	}
	sort.Strings(names)
	for _, d := range names {
		// Postfix 的访问映射也会匹配子域。
		fmt.Fprintf(&local, "%s REJECT 5.7.1 Mail from this server may use %s as sender only with a mailbox login on port 587\n", d, d)
	}
	return senderMaps{login: []byte(login.String()), clients: []byte(clients.String()), local: []byte(local.String())}
}

// allMaps 根据已存储的域和发件人限制构建所有映射。
func (m *Manager) allMaps(domains []DomainSpec) (maps, error) {
	spec, err := m.loadSenders()
	if err != nil {
		return maps{}, err
	}
	var addrs []netip.Addr
	if m.Addresses != nil {
		addrs = m.Addresses()
	}
	built := buildMaps(domains)
	built.senders = buildSenderMaps(spec, domains, addrs)
	return built, nil
}

// noSender 是站点系统用户使用 sendmail 时唯一允许的发件人；
// .invalid 永远不会解析，因此没有任何地址能匹配它。
const noSender = "sendmail-is-off@cpx.invalid"

// localSendersClass 是 main.cf 为本地客户端定义的限制类。
const localSendersClass = "cpx_local_senders"

// writeSenderMaps 写入发件人映射。sendmail 的 postdrop 以 postdrop 组
// 身份读取 login-senders。
func (m *Manager) writeSenderMaps(t *txn.Tx, built senderMaps) error {
	postdrop, err := host.LookupGroup(m.h, "postdrop")
	if err != nil {
		return fmt.Errorf("postdrop group: %w", err)
	}
	if err := t.WriteFileMode(postfixMaps+"/login-senders", built.login, 0o640, 0, postdrop); err != nil {
		return err
	}
	if err := t.WriteFile(postfixMaps+"/local-clients", built.clients); err != nil {
		return err
	}
	return t.WriteFile(postfixMaps+"/local-senders", built.local)
}
