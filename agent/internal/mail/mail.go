// Package mail 运行 Cpx 的邮件服务器：Postfix 负责 SMTP，Dovecot 负责
// IMAP、POP3、LMTP 投递与 Sieve，Rspamd 负责垃圾邮件过滤、DKIM
// 签名与发信限额，Roundcube 或 SnappyMail 提供网页邮箱。
//
// 邮件域和邮箱都是虚拟的：每个邮箱都归属于唯一的 vmail 账户，
// 因此邮箱永远不需要系统用户。
//
// 服务器上的目录布局（Ubuntu 24.04）：
//
//	/etc/cpx/mail/server.json            agent 应用的服务器设置，root 0600
//	/etc/cpx/mail/domains/<domain>.json  每个邮件域的面板原样数据，root 0600
//	/etc/cpx/mail/senders.json           每个站点系统用户可使用的发信域，root 0600
//	/etc/cpx/mail/dkim/<domain>.key      DKIM 私钥，root:_rspamd 0640
//	/etc/cpx/mail/tls/                   真实证书设置前使用的自签名证书
//	/etc/postfix/main.cf, master.cf         Postfix 配置（原始文件保留为 *.before-cpx）
//	/etc/postfix/cpx/                    域、邮箱、别名与发件人映射（login-senders root:postdrop 0640）
//	/etc/dovecot/dovecot.conf               Dovecot 配置（原始文件保留为 dovecot.conf.before-cpx）
//	/etc/dovecot/cpx/users               邮箱及其密码哈希，root:dovecot 0640
//	/etc/dovecot/cpx/sieve/              垃圾邮件归档与自动回复脚本
//	/etc/rspamd/local.d/                    Rspamd 设置（Rspamd 自带文件保持不动）
//	/etc/redis/redis-cpx-mail.conf       仅供 Rspamd 使用的 Redis 实例，监听 Unix socket
//	/var/vmail/<domain>/<mailbox>/Maildir/  邮件，属主为 vmail
//	/var/lib/cpx/webmail/                网页邮箱数据：Roundcube 数据库、SnappyMail 数据目录
//	/opt/cpx/snappymail/<version>/       使用 SnappyMail 时的各版发布包
//
// 面板把邮件域保存在自己的数据库中，并通过 mail.domain.apply 发送整个
// 域。agent 将其保存下来，根据已保存的域重建所有映射并重载服务，
// 因此同一请求执行两次不会有任何变化，而被服务拒绝的改动会回滚。
package mail

import (
	"context"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"sync"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

const (
	// VmailUser 拥有所有邮箱。
	VmailUser = "vmail"
	// VmailDir 存放邮箱，每个域一个目录。
	VmailDir = "/var/vmail"

	stateDir    = "/etc/cpx/mail"
	serverState = stateDir + "/server.json"
	domainsDir  = stateDir + "/domains"
	dkimDir     = stateDir + "/dkim"
	tlsDir      = stateDir + "/tls"
	selfCert    = tlsDir + "/fullchain.pem"
	selfKey     = tlsDir + "/privkey.pem"

	postfixMain   = "/etc/postfix/main.cf"
	postfixMaster = "/etc/postfix/master.cf"
	postfixMaps   = "/etc/postfix/cpx"

	dovecotConf    = "/etc/dovecot/dovecot.conf"
	dovecotDir     = "/etc/dovecot/cpx"
	dovecotUsers   = dovecotDir + "/users"
	dovecotMasters = dovecotDir + "/master-users"
	sieveDir       = dovecotDir + "/sieve"
	spamSieve      = sieveDir + "/spam.sieve"
	noopSieve      = sieveDir + "/noop.sieve"

	rspamdLocal  = "/etc/rspamd/local.d"
	rspamdDropIn = "/etc/systemd/system/rspamd.service.d/cpx.conf"
	redisConf    = "/etc/redis/redis-cpx-mail.conf"
	redisUnit    = "redis-server@cpx-mail"
	redisSocket  = "/run/redis-cpx-mail/redis-server.sock"
	milterAddr   = "127.0.0.1:11332"

	// DKIMSelector 是 DKIM 密钥在 DNS 中的名称：cpx._domainkey.<domain>。
	DKIMSelector = "cpx"
	// MasterUser 是网页邮箱从面板一键登录后所使用的 Dovecot 主账户；
	// 它仅在本机可用。
	MasterUser = "cpx-webmail"
)

// Units 是邮件服务器的各项服务，按启动顺序排列。
var Units = []string{redisUnit, "rspamd", "dovecot", "postfix"}

// ValidationError 表示一个按原样永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个合法但已在服务器上失败的请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// ErrNotSetUp 会在 mail.setup 运行之前的域操作中返回。
var ErrNotSetUp = errors.New("the mail server is not set up yet")

// Manager 运行邮件服务器。各操作串行执行。
type Manager struct {
	h       host.Host
	webUser string
	mu      sync.Mutex
	sim     bool

	// Download 用于抓取 URL（SnappyMail 发布包）；测试中会被替换。
	Download func(ctx context.Context, url string) ([]byte, error)
	// Addresses 是服务器自身的地址：从这些地址发出的 SMTP 视为本机发出。
	// 为 nil 时仅使用回环地址。
	Addresses func() []netip.Addr
}

// NewManager 返回一个 Manager。webUser 是 Nginx 运行所用的账户；它
// 会连接网页邮箱的 PHP-FPM socket。
func NewManager(h host.Host, webUser string) *Manager {
	_, sim := h.(*host.Simulator)
	return &Manager{h: h, webUser: webUser, sim: sim, Download: download}
}

// opError 将除校验错误外的所有错误包装为 OperationError。
func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) || errors.Is(err, ErrNotSetUp) {
		return err
	}
	return &OperationError{err}
}

// exists 报告 abs 是否存在于主机上。
func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

// hasIPv6 报告内核是否支持 IPv6；在没有 IPv6 时，若要求守护进程
// 监听 ::，它们会拒绝启动。
func (m *Manager) hasIPv6() bool { return m.exists("/proc/net/if_inet6") }
