package mail

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/tuning"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// Packages 是邮件服务器所需的 Ubuntu 软件包。
var Packages = []string{
	"postfix", "dovecot-core", "dovecot-imapd", "dovecot-pop3d", "dovecot-lmtpd",
	"dovecot-sieve", "dovecot-managesieved", "rspamd", "redis-server",
}

// packageFiles 标记这些软件包已安装。
var packageFiles = []string{
	"/usr/sbin/postfix", "/usr/sbin/dovecot", "/usr/lib/dovecot/imap", "/usr/lib/dovecot/pop3",
	"/usr/lib/dovecot/lmtp", "/usr/bin/sievec", "/usr/lib/dovecot/managesieve", "/usr/bin/rspamd",
	"/usr/bin/redis-server",
}

// debconf 预置答案用于阻止这些软件包自行配置：
// Cpx 会写入 Postfix 的配置和 Roundcube 的数据库。
const preseed = `postfix postfix/main_mailer_type select No configuration
roundcube-core roundcube/dbconfig-install boolean false
`

// SetupSpec 用于配置邮件服务器。
type SetupSpec struct {
	// Hostname 是服务器的邮件名称：SMTP 问候语、邮件客户端连接的
	// 地址以及网页邮箱地址。
	Hostname string `json:"hostname"`
	// Certificate 是证书库中（ssl.issue）覆盖 Hostname 的证书名称；
	// 为空时使用自签名证书。
	Certificate string `json:"certificate"`
	// HourlyLimit 是每个邮箱每小时可发送的邮件数；0 表示不限制。
	HourlyLimit int `json:"hourly_limit"`
	// Webmail 会在 https://<hostname>/ 安装并提供网页邮箱。
	Webmail bool `json:"webmail"`
	// WebmailApp 是要提供的网页邮箱：Roundcube（为空时同样适用）或
	// SnappyMail。切换时各自都会保留自己的设置和联系人。
	WebmailApp string `json:"webmail_app,omitempty"`
}

// server 是 agent 存储的已应用配置。
type server struct {
	SetupSpec
	// MasterPassword 是网页邮箱主用户的密码；DESKey 用于加密
	// Roundcube 会话。
	MasterPassword string `json:"master_password"`
	DESKey         string `json:"des_key"`
	PHPVersion     string `json:"php_version,omitempty"`
	// SnappyMailVersion 是正在使用的 SnappyMail 版本。
	SnappyMailVersion string `json:"snappymail_version,omitempty"`
}

func (s *SetupSpec) validate() error {
	if err := validateDomain(s.Hostname); err != nil {
		return err
	}
	if s.Certificate != "" {
		if err := cert.ValidateName(s.Certificate); err != nil {
			return invalid("%s", err.Error())
		}
	}
	if s.HourlyLimit < 0 || s.HourlyLimit > 100000 {
		return invalid("hourly_limit must be between 0 and 100000")
	}
	if s.WebmailApp != "" && s.WebmailApp != Roundcube && s.WebmailApp != SnappyMail {
		return invalid("webmail_app must be %s or %s", Roundcube, SnappyMail)
	}
	return nil
}

// loadServer 返回已应用的配置，未配置时返回 ErrNotSetUp。
func (m *Manager) loadServer() (*server, error) {
	data, err := os.ReadFile(m.h.Path(serverState))
	if errors.Is(err, os.ErrNotExist) {
		return nil, ErrNotSetUp
	}
	if err != nil {
		return nil, err
	}
	var s server
	if err := json.Unmarshal(data, &s); err != nil {
		return nil, err
	}
	return &s, nil
}

// tlsFiles 返回各服务使用的证书和密钥。
func (s *server) tlsFiles() (string, string) {
	if s.Certificate == "" {
		return selfCert, selfKey
	}
	return cert.Files(s.Certificate)
}

// Status 描述邮件服务器。
type Status struct {
	Installed  bool            `json:"installed"`
	Configured bool            `json:"configured"`
	Running    bool            `json:"running"`
	Services   map[string]bool `json:"services"`
	Hostname   string          `json:"hostname,omitempty"`
	Webmail    string          `json:"webmail_url,omitempty"`
	// WebmailApp 和 WebmailVersion 是所提供的网页邮箱（使用 SnappyMail
	// 时 WebmailVersion 为其版本）；WebmailLatest 在 agent 带来更新的
	// SnappyMail 时设置（由 mail.setup 安装）。
	WebmailApp     string `json:"webmail_app,omitempty"`
	WebmailVersion string `json:"webmail_version,omitempty"`
	WebmailLatest  string `json:"webmail_latest,omitempty"`
	Error          string `json:"error,omitempty"`
}

// Status 报告邮件服务器是否已安装、已配置并正在运行。
func (m *Manager) Status(ctx context.Context) Status {
	st := Status{Installed: m.installed(packageFiles), Services: map[string]bool{}}
	s, err := m.loadServer()
	if errors.Is(err, ErrNotSetUp) {
		return st
	}
	if err != nil {
		st.Error = err.Error()
		return st
	}
	st.Configured, st.Hostname = true, s.Hostname
	if s.Webmail {
		st.Webmail = "https://" + s.Hostname + "/"
		st.WebmailApp = s.webmailApp()
		if st.WebmailApp == SnappyMail {
			st.WebmailVersion = s.SnappyMailVersion
			if s.SnappyMailVersion != SnappyMailRelease.Version {
				st.WebmailLatest = SnappyMailRelease.Version
			}
		}
	}
	st.Running = true
	for _, u := range Units {
		_, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"is-active", "--quiet", u}})
		st.Services[u] = err == nil
		st.Running = st.Running && err == nil
	}
	return st
}

func (m *Manager) installed(files []string) bool {
	for _, f := range files {
		if !m.exists(f) {
			return false
		}
	}
	return true
}

// SetupResult 描述 Setup 所做的工作。
type SetupResult struct {
	Installed bool   `json:"installed"`
	Changed   bool   `json:"changed"`
	Hostname  string `json:"hostname"`
	Webmail   string `json:"webmail_url,omitempty"`
	// WebmailApp 和 WebmailVersion（SnappyMail 的版本）描述网页邮箱。
	WebmailApp     string `json:"webmail_app,omitempty"`
	WebmailVersion string `json:"webmail_version,omitempty"`
}

// templateData 为服务器 s 填充配置模板。
func (m *Manager) templateData(s *server, vmail host.User) tmplData {
	certFile, keyFile := s.tlsFiles()
	return tmplData{
		Hostname: s.Hostname, CertFile: certFile, KeyFile: keyFile, IPv6: m.hasIPv6(),
		VmailUID: vmail.UID, HourlyLimit: s.HourlyLimit, MilterAddr: milterAddr,
		RedisSocket: redisSocket, Maps: postfixMaps, DovecotDir: dovecotDir, VmailDir: VmailDir,
		MasterUser: MasterUser,
		// Services → Postfix 会据此调整。
		MessageSize: int64(tuning.Load(m.h).Postfix.MessageSizeMB) << 20,
	}
}

// parseDovecotConfigVersion 返回 Dovecot 2.4 及更新版本的配置语法
// 版本。更旧的版本会因不认识该设置而拒绝它。
func parseDovecotConfigVersion(out string) (string, error) {
	fields := strings.Fields(out)
	if len(fields) == 0 {
		return "", errors.New("dovecot --version returned no version")
	}
	version := fields[0]
	parts := strings.Split(version, ".")
	if len(parts) < 2 {
		return "", fmt.Errorf("cannot parse Dovecot version %q", version)
	}
	major, majorErr := strconv.Atoi(parts[0])
	minor, minorErr := strconv.Atoi(parts[1])
	if majorErr != nil || minorErr != nil || major < 0 || minor < 0 {
		return "", fmt.Errorf("cannot parse Dovecot version %q", version)
	}
	if major < 2 || (major == 2 && minor < 4) {
		return "", nil
	}
	// 补丁版本补零，避免在补丁升级时启用新的默认值。
	return fmt.Sprintf("%d.%d.0", major, minor), nil
}

func (m *Manager) dovecotConfigVersion(ctx context.Context) (string, error) {
	out, err := m.h.Run(ctx, host.Command{Name: "dovecot", Args: []string{"--version"}})
	if err != nil {
		return "", fmt.Errorf("detecting the Dovecot version: %w", err)
	}
	return parseDovecotConfigVersion(out)
}

// Refresh 根据已应用的配置，重写 Postfix 的配置和映射以及邮件服务器的
// Nginx vhost（网页邮箱），使 Cpx 更新能把在此更新之前配置的服务器
// 迁移到新设置。它报告是否有内容发生变化；在 mail.setup 之前它不做
// 任何事。
func (m *Manager) Refresh(ctx context.Context) (changed bool, err error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	s, err := m.loadServer()
	if errors.Is(err, ErrNotSetUp) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	vmail, err := m.h.LookupUser(VmailUser)
	if err != nil {
		return false, fmt.Errorf("%s account: %w", VmailUser, err)
	}
	t := txn.New(m.h)
	defer m.finish(ctx, t, &err)

	data := m.templateData(s, vmail)
	for path, tmpl := range map[string][]byte{postfixMain: render(postfixMainTmpl, data), postfixMaster: render(postfixMasterTmpl, data)} {
		if err := t.WriteFile(path, tmpl); err != nil {
			return false, err
		}
	}
	// rebuild 仅在映射发生变化时才会检查和重载 Postfix。
	conf := t.Changed
	if err := m.rebuild(ctx, t); err != nil {
		return false, err
	}
	if conf {
		if _, err := m.h.Run(ctx, host.Command{Name: "postfix", Args: []string{"check"}}); err != nil {
			return false, fmt.Errorf("postfix rejected the configuration: %w", err)
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "postfix"}}); err != nil {
			return false, err
		}
	}

	// 仅重写 vhost：网页邮箱的文件和进程池保持 mail.setup 留下的状态。
	web, err := changes(t, func() error {
		return t.WriteFile(mailVhost, render(mailVhostTmpl, m.webmailData(s, data)))
	})
	if err != nil {
		return false, err
	}
	if web {
		if err := m.checkWeb(ctx, ""); err != nil {
			return false, err
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}}); err != nil {
			return false, err
		}
	}
	return t.Changed, nil
}

// Setup 在缺少时安装邮件服务器的软件包，写入配置并（重新）启动各服务。
// 再次运行会修复停止或已变更的服务器。若某个服务拒绝了配置改动，
// 这些改动会回滚；已安装的软件包则保留。
func (m *Manager) Setup(ctx context.Context, spec SetupSpec) (res SetupResult, err error) {
	if err := spec.validate(); err != nil {
		return SetupResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	t := txn.New(m.h)
	started := false
	defer func() {
		if err == nil {
			return
		}
		bg := context.WithoutCancel(ctx)
		if rbErr := t.Rollback(bg); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		if started {
			// 用之前的配置把各服务恢复起来。
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}})
			for _, u := range Units {
				_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", u}})
			}
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}})
		}
		err = opError(err)
	}()

	if spec.WebmailApp == "" {
		spec.WebmailApp = Roundcube
	}
	roundcube := spec.Webmail && spec.WebmailApp == Roundcube
	if !m.installed(packageFiles) {
		packages := slices.Clone(Packages)
		if roundcube {
			packages = append(packages, WebmailPackages...)
		}
		if err := m.install(ctx, "the mail server", packages); err != nil {
			return SetupResult{}, err
		}
		res.Installed = true
		// 这些软件包会启动 Cpx 并不使用的默认实例。
		_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"disable", "--now", "redis-server.service"}})
	}
	// 之后选择 Roundcube 时会单独安装它。
	if roundcube && !m.installed(webmailFiles) {
		if err := m.install(ctx, "Roundcube", WebmailPackages); err != nil {
			return SetupResult{}, err
		}
	}

	// 这些软件包是以 "No configuration" 方式引入的，因此 main.cf 可能
	// 缺失；发行版自带的 unit 带有
	// ConditionPathExists=/etc/postfix/main.cf，缺文件时永远不会启动。
	// 在可能失败之前先放入一个最小文件，这样即使配置失败也仍会留下
	// 可启动的 Postfix；完整配置会在下面替换它。
	if err := m.ensurePostfixMain(spec.Hostname); err != nil {
		return SetupResult{}, err
	}

	// 与软件包一样，为网页邮箱安装的 PHP 部分在失败时也会保留。
	php, snappy := "", ""
	if spec.Webmail {
		if php, err = m.webmailPHP(ctx); err != nil {
			return SetupResult{}, err
		}
		if spec.WebmailApp == SnappyMail {
			if snappy, err = m.ensureSnappyMail(ctx); err != nil {
				return SetupResult{}, err
			}
		}
	}

	prev, err := m.loadServer()
	if err != nil && !errors.Is(err, ErrNotSetUp) {
		return SetupResult{}, err
	}
	s := &server{SetupSpec: spec, PHPVersion: php, SnappyMailVersion: snappy}
	if prev != nil {
		s.MasterPassword, s.DESKey = prev.MasterPassword, prev.DESKey
	}
	if s.MasterPassword == "" {
		if s.MasterPassword, err = randomHex(24); err != nil {
			return SetupResult{}, err
		}
	}
	if s.DESKey == "" {
		if s.DESKey, err = randomHex(12); err != nil {
			return SetupResult{}, err
		}
	}

	vmail, err := m.ensureAccount(ctx, VmailUser, VmailDir, "Cpx mail")
	if err != nil {
		return SetupResult{}, err
	}
	for _, d := range []struct {
		path      string
		mode      os.FileMode
		uid, gid  int
		groupUser string
	}{
		{path: "/etc/cpx", mode: 0o755},
		{path: stateDir, mode: 0o755},
		{path: domainsDir, mode: 0o700},
		{path: dkimDir, mode: 0o750, groupUser: "_rspamd"},
		{path: tlsDir, mode: 0o750},
		{path: postfixMaps, mode: 0o755},
		{path: dovecotDir, mode: 0o750, groupUser: "dovecot"},
		{path: sieveDir, mode: 0o755},
		{path: rspamdLocal, mode: 0o755},
		{path: "/etc/systemd/system/rspamd.service.d", mode: 0o755},
		{path: VmailDir, mode: 0o750, uid: vmail.UID, gid: vmail.GID},
	} {
		if d.groupUser != "" {
			u, err := m.h.LookupUser(d.groupUser)
			if err != nil {
				return SetupResult{}, fmt.Errorf("%s account: %w", d.groupUser, err)
			}
			d.gid = u.GID
		}
		if err := t.RootDir(d.path, d.mode, d.uid, d.gid); err != nil {
			return SetupResult{}, err
		}
	}

	if spec.Certificate == "" {
		if err := m.writeSelfSigned(t, spec.Hostname); err != nil {
			return SetupResult{}, err
		}
	} else if certFile, _ := s.tlsFiles(); !m.exists(certFile) {
		return SetupResult{}, invalid("certificate %s is not installed", spec.Certificate)
	}

	dovecot, err := m.h.LookupUser("dovecot")
	if err != nil {
		return SetupResult{}, fmt.Errorf("dovecot account: %w", err)
	}
	data := m.templateData(s, vmail)
	data.DovecotConfigVersion, err = m.dovecotConfigVersion(ctx)
	if err != nil {
		return SetupResult{}, err
	}
	data.Dovecot24 = data.DovecotConfigVersion != ""
	dovecotTemplate := dovecotTmpl
	if data.Dovecot24 {
		dovecotTemplate = dovecot24Tmpl
	}

	// 每个服务仅在其自身文件发生变化时才重启。
	restart := map[string]bool{}
	track := func(unit string, write func() error) error {
		c, err := changes(t, write)
		restart[unit] = restart[unit] || c
		return err
	}

	if err := track("postfix", func() error {
		for path, tmpl := range map[string][]byte{postfixMain: render(postfixMainTmpl, data), postfixMaster: render(postfixMasterTmpl, data)} {
			if err := t.TakeOver(path); err != nil {
				return err
			}
			if err := t.WriteFile(path, tmpl); err != nil {
				return err
			}
		}
		return nil
	}); err != nil {
		return SetupResult{}, err
	}
	if err := track("dovecot", func() error {
		if err := t.TakeOver(dovecotConf); err != nil {
			return err
		}
		if err := t.WriteFile(dovecotConf, render(dovecotTemplate, data)); err != nil {
			return err
		}
		hash, err := m.masterHash(s.MasterPassword)
		if err != nil {
			return err
		}
		line := MasterUser + ":" + hash + "::::::allow_nets=127.0.0.1,::1\n"
		if err := t.WriteFileMode(dovecotMasters, []byte(mapHeader("Webmail's master user (one-click login from the panel).")+line), 0o640, 0, dovecot.GID); err != nil {
			return err
		}
		if err := t.WriteFile(noopSieve, noopSieveTmpl); err != nil {
			return err
		}
		return t.WriteFile(spamSieve, spamSieveTmpl)
	}); err != nil {
		return SetupResult{}, err
	}
	daemonReload := false
	if err := track("rspamd", func() error {
		if err := t.WriteFile(rspamdDropIn, rspamdUnitDropIn); err != nil {
			return err
		}
		daemonReload = t.Changed
		for name, tmpl := range rspamdFiles {
			if err := t.WriteFile(rspamdLocal+"/"+name, render(tmpl, data)); err != nil {
				return err
			}
		}
		return nil
	}); err != nil {
		return SetupResult{}, err
	}
	if err := track(redisUnit, func() error { return t.WriteFile(redisConf, render(redisTmpl, data)) }); err != nil {
		return SetupResult{}, err
	}

	// 映射必须在 Postfix 和 Dovecot 启动之前就存在。
	domains, err := m.loadDomains()
	if err != nil {
		return SetupResult{}, err
	}
	built, err := m.allMaps(domains)
	if err != nil {
		return SetupResult{}, err
	}
	mapChanges, err := m.writeMaps(t, built, dovecot.GID)
	if err != nil {
		return SetupResult{}, err
	}
	for u, c := range mapChanges {
		restart[u] = restart[u] || c
	}

	webChanged, err := m.writeWebmail(ctx, t, s, data)
	if err != nil {
		return SetupResult{}, err
	}
	// Roundcube 的 job drop-in 属于网页邮箱文件的一部分。
	daemonReload = daemonReload || webChanged

	state, err := json.MarshalIndent(s, "", "  ")
	if err != nil {
		return SetupResult{}, err
	}
	if err := t.WriteOwned(serverState, state, 0o600, 0, 0); err != nil {
		return SetupResult{}, err
	}

	res.Changed = t.Changed || res.Installed
	res.Hostname = spec.Hostname
	if spec.Webmail {
		res.Webmail = "https://" + spec.Hostname + "/"
		res.WebmailApp, res.WebmailVersion = spec.WebmailApp, snappy
	}

	// 在触碰正在运行的服务之前，先检查每一项配置。
	for _, c := range []host.Command{
		{Name: "postfix", Args: []string{"check"}},
		{Name: "doveconf", Args: []string{"-n"}},
		{Name: "rspamadm", Args: []string{"configtest"}},
	} {
		if _, err := m.h.Run(ctx, c); err != nil {
			return SetupResult{}, fmt.Errorf("%s rejected the configuration: %w", c.Name, err)
		}
	}
	for _, script := range []string{noopSieve, spamSieve} {
		if err := m.compileSieve(ctx, script); err != nil {
			return SetupResult{}, err
		}
	}
	if webChanged {
		if err := m.checkWeb(ctx, s.PHPVersion); err != nil {
			return SetupResult{}, err
		}
	}

	started = true
	if daemonReload {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}}); err != nil {
			return SetupResult{}, err
		}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"enable"}, Units...)}); err != nil {
		return SetupResult{}, err
	}
	for _, u := range Units {
		verb := "start"
		if restart[u] || res.Installed {
			verb = "restart"
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, u}}); err != nil {
			return SetupResult{}, fmt.Errorf("%s did not start (see journalctl -u %s): %w", u, u, err)
		}
		if u == "rspamd" {
			if err := m.waitRspamd(ctx); err != nil {
				return SetupResult{}, err
			}
		}
	}
	if webChanged {
		if err := m.reloadWeb(ctx, s.PHPVersion); err != nil {
			return SetupResult{}, err
		}
	}
	// 上一个版本会保留下来以便回滚；更旧的版本会删除。
	if snappy != "" {
		before := ""
		if prev != nil {
			before = prev.SnappyMailVersion
		}
		m.pruneSnappyMail(snappy, before)
	}
	return res, nil
}

// install 安装软件包（what 用于在错误信息中标识它们），若首次尝试失败
// 则刷新一次软件包列表。
func (m *Manager) install(ctx context.Context, what string, packages []string) error {
	if _, err := m.h.Run(ctx, host.Command{Name: "debconf-set-selections", Stdin: []byte(preseed)}); err != nil {
		return fmt.Errorf("preparing the mail packages: %w", err)
	}
	env := []string{"DEBIAN_FRONTEND=noninteractive"}
	inst := host.Command{Name: "apt-get", Args: append([]string{"install", "-y", "-q", "--no-install-recommends"}, packages...), Env: env}
	if _, err := m.h.Run(ctx, inst); err == nil {
		return nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: env}); err != nil {
		return fmt.Errorf("installing %s: %w", what, err)
	}
	if _, err := m.h.Run(ctx, inst); err != nil {
		return fmt.Errorf("installing %s: %w", what, err)
	}
	return nil
}

// ensureAccount 创建一个系统账户（不可登录、不创建主目录），或返回
// 已存在的账户。
func (m *Manager) ensureAccount(ctx context.Context, name, home, comment string) (host.User, error) {
	u, err := m.h.LookupUser(name)
	if err == nil {
		return u, nil
	}
	if !errors.Is(err, host.ErrUserNotFound) {
		return host.User{}, err
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "useradd", Args: []string{
		"--system", "--user-group", "--no-create-home", "--home-dir", home, "--shell", "/usr/sbin/nologin", "--comment", comment, name,
	}}); err != nil {
		return host.User{}, err
	}
	return m.h.LookupUser(name)
}

// ensurePostfixMain 修复 postfix 软件包安装后缺少
// /etc/postfix/main.cf 的服务器：发行版自带的 unit 带有
// ConditionPathExists，没有该文件就永远不会启动。只在文件缺失时写入
// （作为 Cpx 管理的最小配置，随后会被下面的完整配置替换）；已存在的
// 文件绝不会被改动。
func (m *Manager) ensurePostfixMain(hostname string) error {
	p := m.h.Path(postfixMain)
	if _, err := os.Lstat(p); err == nil {
		return nil
	} else if !errors.Is(err, os.ErrNotExist) {
		return err
	}
	data := "# " + txn.Marker + ". Manual changes are overwritten.\n" +
		"# Minimal configuration: the postfix package does not start without\n" +
		"# this file. The mail setup replaces it with the full configuration.\n" +
		"compatibility_level = 3.6\n" +
		"myhostname = " + hostname + "\n" +
		"myorigin = $myhostname\n" +
		"mydestination = localhost\n" +
		"inet_interfaces = loopback-only\n"
	if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
		return err
	}
	if err := os.WriteFile(p, []byte(data), 0o644); err != nil {
		return err
	}
	return m.h.Chown(p, 0, 0)
}

// writeSelfSigned 为 hostname 保留一份自签名证书。
func (m *Manager) writeSelfSigned(t *txn.Tx, hostname string) error {
	if data, err := os.ReadFile(m.h.Path(selfCert)); err == nil {
		if names, err := certNames(data); err == nil && slices.Equal(names, []string{hostname}) && m.exists(selfKey) {
			return nil
		}
	}
	certPEM, keyPEM, err := selfSigned(hostname)
	if err != nil {
		return err
	}
	if err := t.WriteOwned(selfKey, keyPEM, 0o600, 0, 0); err != nil {
		return err
	}
	return t.WriteOwned(selfCert, certPEM, 0o644, 0, 0)
}

// masterHash 在已存储的哈希仍与密码匹配时保留它，因此重复执行配置
// 不会有任何变化。
func (m *Manager) masterHash(password string) (string, error) {
	if data, err := os.ReadFile(m.h.Path(dovecotMasters)); err == nil {
		for _, line := range strings.Split(string(data), "\n") {
			if rest, ok := strings.CutPrefix(line, MasterUser+":"); ok {
				hash, _, _ := strings.Cut(rest, ":")
				if checkSSHA512(hash, password) {
					return hash, nil
				}
			}
		}
	}
	return ssha512(password)
}

// compileSieve 预编译脚本，避免在投递时再编译。
func (m *Manager) compileSieve(ctx context.Context, path string) error {
	if _, err := m.h.Run(ctx, host.Command{Name: "sievec", Args: []string{path}}); err != nil {
		return fmt.Errorf("the Sieve script %s does not compile: %w", path, err)
	}
	return nil
}
