package cert

import (
	"bytes"
	"context"
	"crypto"
	"crypto/x509"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"text/template"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cloudflare"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/hostname"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// MaxNames 限定单张证书上的名称数量（Let's Encrypt 允许 100 个）。
const MaxNames = 100

// PanelUnit 是面板自身 Web 服务器的 systemd 单元。
// 面板证书变更后，若该单元存在，则会重新加载它。
const PanelUnit = "cpx-web"

const (
	panelVhost        = "/etc/nginx/sites-available/cpx-panel.conf"
	panelVhostEnabled = "/etc/nginx/sites-enabled/cpx-panel.conf"
)

// ChallengeDNS 在本服务器提供服务的区域中发布 DNS-01 应答
// （dns.Manager）。
type ChallengeDNS interface {
	SetChallenge(ctx context.Context, zone, name string, values []string) error
	ClearChallenge(ctx context.Context, zone, name string) error
}

// Consumer 是除 Nginx 之外从存储读取证书的服务（邮件服务器）。
type Consumer interface {
	UsesCertificate(name string) bool
	// ReloadCertificate 使服务重新读取续期后的文件。
	ReloadCertificate(ctx context.Context) error
}

// Manager 获取并安装证书。各操作串行执行。
type Manager struct {
	h         host.Host
	dns       ChallengeDNS
	issuer    Issuer
	consumers []Consumer
	// PanelChanged 若设置，会在面板证书文件变更之后、面板 Web 服务器
	// 重新加载之前运行（cpx-web 会从自签名证书切换到面板证书）。
	PanelChanged func(context.Context) error
	// localWeb 是本服务器 Nginx 在 80 端口应答的地址。在请求证书颁发机构
	// 进行验证之前，代理会等待 Nginx 在该地址提供应答：刚请求的重载
	// 需要一点时间才能到达工作进程。为空时跳过该检查。
	localWeb string
	// cfBase 是 Cloudflare 的 API（使用模拟主机时为 ""，什么都不发送）；
	// cfLookup 向名称服务器查询 TXT 值；cfWait 限定等待 Cloudflare
	// 名称服务器给出应答的时间。
	cfBase   string
	cfLookup cloudflare.Lookup
	cfWait   time.Duration
	mu       sync.Mutex
}

// NewManager 返回一个 Manager。dnsm 发布 DNS-01 应答；
// issuer 与证书颁发机构通信。
func NewManager(h host.Host, dnsm ChallengeDNS, issuer Issuer) *Manager {
	m := &Manager{h: h, dns: dnsm, issuer: issuer, cfLookup: cloudflare.LookupTXT, cfBase: cloudflare.API, cfWait: 90 * time.Second}
	if _, sim := h.(*host.Simulator); !sim {
		m.localWeb = "http://127.0.0.1"
	} else {
		m.cfBase = ""
	}
	return m
}

// IssueSpec 请求证书颁发机构签发证书。
type IssueSpec struct {
	// Name 是证书存放的目录；站点通过它引用证书。
	Name string `json:"name"`
	// Names 是要覆盖的主机名；"*.example.com" 需要 dns-01。
	Names []string `json:"names"`
	// Challenge 为 http-01（默认）或 dns-01。
	Challenge string `json:"challenge"`
	// DNSZone 是包含所有名称的区域，用于 dns-01：
	// 可以是本服务器的 DNS，或在配置了 Cloudflare 时使用 Cloudflare。
	DNSZone string `json:"dns_zone"`
	// Cloudflare 用于 DNS 托管在 Cloudflare 的区域：
	// 应答通过其 API 在那里发布。
	Cloudflare *cloudflare.Zone `json:"cloudflare"`
	// Email 接收证书颁发机构发来的到期通知。
	Email string `json:"email"`
}

// InstallSpec 安装用户提供的证书。
type InstallSpec struct {
	Name        string `json:"name"`
	Certificate string `json:"certificate"`
	PrivateKey  string `json:"private_key"`
	// Chain 保存中间证书（如果尚未附加到 Certificate）。
	Chain string `json:"chain"`
	// Domain 若设置，则证书必须覆盖该域名。
	Domain string `json:"domain"`
}

// PanelSpec 请求面板自身的证书。
type PanelSpec struct {
	Hostname string `json:"hostname"`
	Email    string `json:"email"`
}

// Result 描述已安装的证书。
type Result struct {
	Info
	// Changed 在已安装相同证书时为 false。
	Changed bool `json:"changed"`
	// Reloaded 在某个 Web 服务器已读取新文件时为 true。
	Reloaded bool `json:"reloaded"`
}

// validateHost 校验主机名，可选带前导的 "*." 标签。
func validateHost(n string, wildcard bool) error {
	h := n
	if wildcard {
		h = strings.TrimPrefix(n, "*.")
	}
	if err := hostname.Validate(h); err != nil {
		return invalid("%s", err.Error())
	}
	return nil
}

func (s *IssueSpec) validate() error {
	if err := ValidateName(s.Name); err != nil {
		return err
	}
	if s.Challenge == "" {
		s.Challenge = HTTP01
	}
	if s.Challenge != HTTP01 && s.Challenge != DNS01 {
		return invalid("challenge must be %s or %s", HTTP01, DNS01)
	}
	if len(s.Names) == 0 || len(s.Names) > MaxNames {
		return invalid("a certificate covers 1 to %d names", MaxNames)
	}
	seen := map[string]bool{}
	for _, n := range s.Names {
		if err := validateHost(n, s.Challenge == DNS01); err != nil {
			return err
		}
		if strings.HasPrefix(n, "*.") && s.Challenge != DNS01 {
			return invalid("wildcard name %s needs dns-01 validation", n)
		}
		if seen[n] {
			return invalid("%s is listed twice", n)
		}
		seen[n] = true
		if s.Challenge == DNS01 {
			base := strings.TrimPrefix(n, "*.")
			if base != s.DNSZone && !strings.HasSuffix(base, "."+s.DNSZone) {
				return invalid("%s is not in DNS zone %q", n, s.DNSZone)
			}
		}
	}
	if s.Challenge == DNS01 {
		if err := validateHost(s.DNSZone, false); err != nil {
			return err
		}
	}
	if s.Cloudflare != nil {
		if s.Challenge != DNS01 {
			return invalid("a Cloudflare zone is only used for %s validation", DNS01)
		}
		if err := s.Cloudflare.Valid(); err != nil {
			return invalid("%s", err.Error())
		}
	}
	if s.Email != "" && (!strings.Contains(s.Email, "@") || strings.ContainsAny(s.Email, " \t\r\n<>")) {
		return invalid("email %q is not valid", s.Email)
	}
	return nil
}

// Issue 从证书颁发机构获取证书并安装到 Name 下。
// 当已有站点使用该名称时会重载 Nginx；
// 若 Nginx 拒绝新文件，则恢复此前的文件。
func (m *Manager) Issue(ctx context.Context, spec IssueSpec) (Result, error) {
	if err := spec.validate(); err != nil {
		return Result{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	if spec.Challenge == HTTP01 {
		if err := m.ensureWebroot(); err != nil {
			return Result{}, &OperationError{err}
		}
	}
	chain, key, err := m.issuer.Obtain(ctx, Request{Names: spec.Names, Challenge: spec.Challenge, Email: spec.Email}, &solver{m: m, zone: spec.DNSZone, cf: spec.Cloudflare})
	if err != nil {
		return Result{}, &OperationError{err}
	}
	full, keyFile := Files(spec.Name)
	return m.store(ctx, spec.Name, full, keyFile, chain, key, m.reloadNginxIfUsed)
}

// Install 存储用户上传的证书，先检查密钥是否匹配、
// 证书是否仍在有效期内，以及（如有要求）是否覆盖 Domain。
func (m *Manager) Install(ctx context.Context, spec InstallSpec) (Result, error) {
	if err := ValidateName(spec.Name); err != nil {
		return Result{}, err
	}
	chain, key, err := parseUpload(spec)
	if err != nil {
		return Result{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	full, keyFile := Files(spec.Name)
	return m.store(ctx, spec.Name, full, keyFile, chain, key, m.reloadNginxIfUsed)
}

// parseUpload 校验上传的证书，并按叶子证书在前排列其证书链。
func parseUpload(spec InstallSpec) ([]*x509.Certificate, crypto.Signer, error) {
	certs, err := parseChain([]byte(spec.Certificate + "\n" + spec.Chain))
	if err != nil {
		return nil, nil, invalid("certificate: %s", err.Error())
	}
	key, err := parseKey([]byte(spec.PrivateKey))
	if err != nil {
		return nil, nil, invalid("private key: %s", err.Error())
	}
	var leaf *x509.Certificate
	for _, c := range certs {
		if publicKeyEqual(c, key) {
			leaf = c
			break
		}
	}
	if leaf == nil {
		return nil, nil, invalid("the private key does not belong to this certificate")
	}
	if time.Now().After(leaf.NotAfter) {
		return nil, nil, invalid("the certificate expired on %s", leaf.NotAfter.UTC().Format("2006-01-02"))
	}
	if spec.Domain != "" {
		if err := leaf.VerifyHostname(spec.Domain); err != nil {
			return nil, nil, invalid("the certificate does not cover %s (it covers %s)", spec.Domain, strings.Join(leaf.DNSNames, ", "))
		}
	}
	chain := []*x509.Certificate{leaf}
	seen := map[string]bool{string(leaf.Raw): true}
	for _, c := range certs {
		if !seen[string(c.Raw)] {
			seen[string(c.Raw)] = true
			chain = append(chain, c)
		}
	}
	return chain, key, nil
}

// Get 返回已安装的证书，不存在时返回 nil。
func (m *Manager) Get(name string) (*Info, error) {
	if err := ValidateName(name); err != nil {
		return nil, err
	}
	full, _ := Files(name)
	return m.read(full, name)
}

func (m *Manager) read(path, name string) (*Info, error) {
	info, err := ReadInfo(m.h.Path(path), name)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, &OperationError{err}
	}
	return &info, nil
}

// DeleteResult 描述被移除的证书。
type DeleteResult struct {
	Name    string `json:"name"`
	Deleted bool   `json:"deleted"`
}

// Delete 移除已安装的证书。仍被某个已启用站点使用的证书会被拒绝；
// 删除不存在的证书则视为成功。
func (m *Manager) Delete(name string) (DeleteResult, error) {
	if err := ValidateName(name); err != nil {
		return DeleteResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if users, err := m.usedBy(name); err != nil {
		return DeleteResult{}, &OperationError{err}
	} else if m.consumerUses(name) {
		return DeleteResult{}, invalid("certificate %s is used by the mail server", name)
	} else if len(users) > 0 {
		return DeleteResult{}, invalid("certificate %s is still used by %s", name, strings.Join(users, ", "))
	}
	dir := m.h.Path(Dir + "/" + name)
	if _, err := os.Lstat(dir); errors.Is(err, os.ErrNotExist) {
		return DeleteResult{Name: name}, nil
	}
	if err := os.RemoveAll(dir); err != nil {
		return DeleteResult{}, &OperationError{err}
	}
	return DeleteResult{Name: name, Deleted: true}, nil
}

// AddConsumer 注册一个服务：当它使用的证书变更时会重新加载，
// 并阻止该证书被删除。
func (m *Manager) AddConsumer(c Consumer) { m.consumers = append(m.consumers, c) }

// IssuePanel 为面板自身的地址获取证书。Nginx（占用 80 端口）
// 通过一个只做此服务的小型虚拟主机应答 HTTP-01 验证；
// 面板自身的 Web 服务器从 PanelDir 读取文件。
func (m *Manager) IssuePanel(ctx context.Context, spec PanelSpec) (Result, error) {
	is := IssueSpec{Name: "panel", Names: []string{spec.Hostname}, Email: spec.Email}
	if err := is.validate(); err != nil {
		return Result{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if err := m.ensureWebroot(); err != nil {
		return Result{}, &OperationError{err}
	}
	if err := m.panelVhost(ctx, spec.Hostname); err != nil {
		return Result{}, &OperationError{err}
	}
	chain, key, err := m.issuer.Obtain(ctx, Request{Names: is.Names, Challenge: HTTP01, Email: spec.Email}, &solver{m: m})
	if err != nil {
		return Result{}, &OperationError{err}
	}
	full, keyFile := PanelFiles()
	return m.store(ctx, "panel", full, keyFile, chain, key, m.reloadPanel)
}

// PanelInstallSpec 安装用户为面板自身地址提供的证书。
type PanelInstallSpec struct {
	Certificate string `json:"certificate"`
	PrivateKey  string `json:"private_key"`
}

// InstallPanel 将上传的证书存储为面板自身的证书，
// 检查项与 Install 相同（密钥匹配、证书仍在有效期内），
// 并重新加载面板的 Web 服务器。
func (m *Manager) InstallPanel(ctx context.Context, spec PanelInstallSpec) (Result, error) {
	chain, key, err := parseUpload(InstallSpec{Name: "panel", Certificate: spec.Certificate, PrivateKey: spec.PrivateKey})
	if err != nil {
		return Result{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	full, keyFile := PanelFiles()
	return m.store(ctx, "panel", full, keyFile, chain, key, m.reloadPanel)
}

// GetPanel 返回面板的证书，不存在时返回 nil。
func (m *Manager) GetPanel() (*Info, error) {
	full, _ := PanelFiles()
	return m.read(full, "panel")
}

var panelVhostTmpl = template.Must(template.New("panel").Parse(`# {{.Marker}}. Manual changes are overwritten.
# Answers Let's Encrypt validation for the panel's own address. The panel
# is served by its own web server, never by this one.
server {
    listen 80;
{{- if .IPv6}}
    listen [::]:80;
{{- end}}
    server_name {{.Hostname}};

    location ^~ /.well-known/acme-challenge/ {
        root {{.Webroot}};
        default_type "text/plain";
        try_files $uri =404;
    }

    location / {
        return 404;
    }
}
`))

// panelVhost 将面板地址的 80 端口指向 ACME 的 webroot。
func (m *Manager) panelVhost(ctx context.Context, hostname string) (err error) {
	var b bytes.Buffer
	_, ipv6 := os.Stat(m.h.Path("/proc/net/if_inet6"))
	if err := panelVhostTmpl.Execute(&b, map[string]any{"Marker": txn.Marker, "Hostname": hostname, "Webroot": Webroot, "IPv6": ipv6 == nil}); err != nil {
		return err
	}
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
				err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
			}
		}
	}()
	if err := t.WriteFile(panelVhost, b.Bytes()); err != nil {
		return err
	}
	if err := t.Symlink(panelVhost, panelVhostEnabled); err != nil {
		return err
	}
	if !t.Changed {
		return nil
	}
	return m.reloadNginx(ctx, t)
}

// store 写入证书与密钥，然后让 reload 读取它们。
// 如果 reload 失败，之前的文件会被恢复。
func (m *Manager) store(ctx context.Context, name, full, keyFile string, chain []*x509.Certificate, key crypto.Signer, reload func(context.Context, *txn.Tx, string) (bool, error)) (res Result, err error) {
	keyPEM, err := encodeKey(key)
	if err != nil {
		return Result{}, &OperationError{err}
	}
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
				err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
			}
			var v *ValidationError
			if !errors.As(err, &v) {
				err = &OperationError{err}
			}
		}
	}()
	dir := filepath.Dir(full)
	for _, d := range parents(dir) {
		mode := os.FileMode(0o755)
		if d == dir {
			mode = 0o750
		}
		if err := t.RootDir(d, mode, 0, 0); err != nil {
			return Result{}, err
		}
	}
	// 先写密钥：Nginx 只在重载时读取这两个文件。
	if err := t.WriteOwned(keyFile, keyPEM, 0o600, 0, 0); err != nil {
		return Result{}, err
	}
	if err := t.WriteOwned(full, encodeChain(chain), 0o644, 0, 0); err != nil {
		return Result{}, err
	}
	res = Result{Info: describe(name, chain[0]), Changed: t.Changed}
	if !t.Changed {
		return res, nil
	}
	res.Reloaded, err = reload(ctx, t, name)
	if err != nil {
		return Result{}, err
	}
	return res, nil
}

// parents 列出 dir 及其 /etc 之下的各级父目录，最外层在前。
func parents(dir string) []string {
	var out []string
	for d := dir; d != "/etc" && d != "/" && d != "."; d = filepath.Dir(d) {
		out = append([]string{d}, out...)
	}
	return out
}

// reloadNginxIfUsed 在某个已启用的虚拟主机使用该证书时重载 Nginx，
// 并重载其他使用该证书的服务。若其中之一失败，
// 则恢复之前的文件并用它们重新加载所有相关服务。
func (m *Manager) reloadNginxIfUsed(ctx context.Context, t *txn.Tx, name string) (bool, error) {
	users, err := m.usedBy(name)
	if err != nil {
		return false, err
	}
	reloaded := false
	if len(users) > 0 {
		if err := m.reloadNginx(ctx, t); err != nil {
			return false, err
		}
		reloaded = true
	}
	for _, c := range m.consumers {
		if !c.UsesCertificate(name) {
			continue
		}
		if err := c.ReloadCertificate(ctx); err != nil {
			bg := context.WithoutCancel(ctx)
			rbErr := t.Rollback(bg)
			_ = c.ReloadCertificate(bg)
			if reloaded {
				_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}})
			}
			return false, errors.Join(fmt.Errorf("reloading the mail server failed: %w", err), rbErr)
		}
		reloaded = true
	}
	return reloaded, nil
}

func (m *Manager) consumerUses(name string) bool {
	for _, c := range m.consumers {
		if c.UsesCertificate(name) {
			return true
		}
	}
	return false
}

// reloadPanel 在面板 Web 服务器已安装时重新加载它。
func (m *Manager) reloadPanel(ctx context.Context, t *txn.Tx, _ string) (bool, error) {
	found := false
	for _, d := range []string{"/etc/systemd/system", "/usr/lib/systemd/system", "/lib/systemd/system"} {
		if _, err := os.Stat(m.h.Path(d + "/" + PanelUnit + ".service")); err == nil {
			found = true
		}
	}
	if !found {
		return false, nil
	}
	if m.PanelChanged != nil {
		if err := m.PanelChanged(ctx); err != nil {
			return false, errors.Join(fmt.Errorf("pointing %s at the new certificate failed: %w", PanelUnit, err), t.Rollback(context.WithoutCancel(ctx)))
		}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload-or-restart", PanelUnit}}); err != nil {
		rbErr := t.Rollback(context.WithoutCancel(ctx))
		_, _ = m.h.Run(context.WithoutCancel(ctx), host.Command{Name: "systemctl", Args: []string{"reload-or-restart", PanelUnit}})
		return false, errors.Join(fmt.Errorf("reloading %s failed: %w", PanelUnit, err), rbErr)
	}
	return true, nil
}

// reloadNginx 检查配置并重载 Nginx。失败时会回滚事务，
// 并用旧文件重载 Nginx。
func (m *Manager) reloadNginx(ctx context.Context, t *txn.Tx) error {
	if _, err := m.h.Run(ctx, host.Command{Name: "nginx", Args: []string{"-t"}}); err != nil {
		return fmt.Errorf("nginx rejected the configuration: %w", err)
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}}); err != nil {
		rbErr := t.Rollback(context.WithoutCancel(ctx))
		_, _ = m.h.Run(context.WithoutCancel(ctx), host.Command{Name: "systemctl", Args: []string{"reload", "nginx"}})
		return errors.Join(fmt.Errorf("reloading nginx failed: %w", err), rbErr)
	}
	return nil
}

// usedBy 列出使用证书 name 的已启用 Nginx 配置。
func (m *Manager) usedBy(name string) ([]string, error) {
	dir := m.h.Path("/etc/nginx/sites-enabled")
	entries, err := os.ReadDir(dir)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	needle := []byte(Dir + "/" + name + "/")
	var out []string
	for _, e := range entries {
		path := filepath.Join(dir, e.Name())
		// 已启用的站点是指向 sites-available 的符号链接。
		if target, err := os.Readlink(path); err == nil && filepath.IsAbs(target) {
			path = m.h.Path(target)
		}
		data, err := os.ReadFile(path)
		if err != nil {
			continue
		}
		if bytes.Contains(data, needle) {
			out = append(out, strings.TrimSuffix(e.Name(), ".conf"))
		}
	}
	return out, nil
}

// ensureWebroot 创建写入 HTTP-01 应答的目录。
func (m *Manager) ensureWebroot() error {
	for _, d := range []string{"/var/lib/cpx", Webroot, Webroot + "/.well-known", ChallengeDir} {
		if err := os.MkdirAll(m.h.Path(d), 0o755); err != nil {
			return err
		}
		if err := os.Chmod(m.h.Path(d), 0o755); err != nil {
			return err
		}
	}
	return nil
}

var tokenRe = regexp.MustCompile(`^[A-Za-z0-9_-]{1,255}$`)

// solver 在本服务器或 Cloudflare 上发布质询应答。
type solver struct {
	m    *Manager
	zone string
	cf   *cloudflare.Zone
	// cfRecords 是在 Cloudflare 添加的 TXT 记录，按名称索引。
	cfRecords map[string][]string
}

func (s *solver) PresentHTTP(ctx context.Context, name, token, keyAuth string) error {
	if !tokenRe.MatchString(token) {
		return fmt.Errorf("unexpected challenge token %q", token)
	}
	if err := os.WriteFile(s.m.h.Path(ChallengeDir+"/"+token), []byte(keyAuth), 0o644); err != nil {
		return err
	}
	if s.m.localWeb != "" {
		s.m.waitServed(ctx, name, "/.well-known/acme-challenge/"+token, keyAuth)
	}
	return nil
}

// waitServed 轮询本地 Nginx 最多十秒，直到它连续多次对 host 的 path
// 返回 want，且每次使用新连接：重载刚完成时，仍在运行旧配置的
// 工作进程还会短暂接受连接。它不会失败：最终由证书颁发机构自身的
// 请求决定，并会报告更清晰的错误。
func (m *Manager) waitServed(ctx context.Context, host, path, want string) {
	const inARow = 3
	client := &http.Client{
		Timeout:       2 * time.Second,
		Transport:     &http.Transport{DisableKeepAlives: true},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	good := 0
	deadline := time.Now().Add(10 * time.Second)
	for time.Now().Before(deadline) {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, m.localWeb+path, nil)
		if err != nil {
			return
		}
		req.Host = host
		if resp, err := client.Do(req); err == nil {
			body, _ := io.ReadAll(io.LimitReader(resp.Body, 4096))
			resp.Body.Close()
			if resp.StatusCode == http.StatusOK && string(body) == want {
				good++
			} else {
				good = 0
			}
		} else {
			good = 0
		}
		if good == inARow {
			return
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(200 * time.Millisecond):
		}
	}
}

func (s *solver) CleanupHTTP(token string) {
	if tokenRe.MatchString(token) {
		_ = os.Remove(s.m.h.Path(ChallengeDir + "/" + token))
	}
}

func (s *solver) PresentDNS(ctx context.Context, name string, values []string) error {
	if s.cf != nil {
		return s.presentCloudflare(ctx, name, values)
	}
	if s.zone == "" {
		return errors.New("dns-01 validation needs a DNS zone on this server")
	}
	if err := s.m.dns.SetChallenge(ctx, s.zone, name, values); err != nil {
		return fmt.Errorf("publishing %s: %w", name, err)
	}
	return nil
}

func (s *solver) CleanupDNS(ctx context.Context, name string) {
	if s.cf != nil {
		s.cleanupCloudflare(ctx, name)
		return
	}
	_ = s.m.dns.ClearChallenge(ctx, s.zone, name)
}

// presentCloudflare 将应答作为 TXT 记录添加到 Cloudflare，并等待
// 该区域的名称服务器给出它们。使用模拟主机时什么都不发送。
func (s *solver) presentCloudflare(ctx context.Context, name string, values []string) error {
	if s.m.cfBase == "" {
		return nil
	}
	c := cloudflare.NewClient(s.cf.Token)
	c.Base = s.m.cfBase
	if s.cfRecords == nil {
		s.cfRecords = map[string][]string{}
	}
	for _, v := range values {
		id, err := c.AddTXT(ctx, s.cf.ZoneID, name, v)
		if err != nil {
			return fmt.Errorf("publishing %s at Cloudflare: %w", name, err)
		}
		s.cfRecords[name] = append(s.cfRecords[name], id)
	}
	cloudflare.Await(ctx, s.m.cfLookup, s.cf.Nameservers, name, values, s.m.cfWait)
	return nil
}

func (s *solver) cleanupCloudflare(ctx context.Context, name string) {
	if s.m.cfBase == "" {
		return
	}
	c := cloudflare.NewClient(s.cf.Token)
	c.Base = s.m.cfBase
	for _, id := range s.cfRecords[name] {
		_ = c.Delete(ctx, s.cf.ZoneID, id)
	}
	delete(s.cfRecords, name)
}
