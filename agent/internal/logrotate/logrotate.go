// Package logrotate 防止 Cpx 的 Web 服务器写入的日志填满磁盘。每个日志每天
// 轮转一次，从第二天起压缩，并保留面板设置的时长（Tools and Settings →
// Server）。
//
//	/etc/cpx/logs.json             设置
//	/etc/logrotate.d/cpx-sites     每个站点的 Nginx 和 Apache 日志
//	/etc/logrotate.d/cpx-php       每个站点的 PHP 错误日志
//	/etc/logrotate.d/cpx-web       cpx-web 和 cpx-php（面板）
//	/etc/logrotate.d/cpx-webmail   网页邮件的 Nginx、PHP 和 Roundcube 或 SnappyMail 日志
//
// 规则根据服务器上的内容重建（Sync）：站点即 Cpx 写入的 PHP-FPM 池。
// Laravel 和 ModSecurity 的日志有自己的规则（laravel 和 component 包）。
//
// 轮转后 Web 服务器会重新打开其日志，因此不会丢失任何行。最新的轮转文件
// 保持未压缩（delaycompress）：跟随某个日志的读取器（monitor 包）在重命名
// 后会读完它。
package logrotate

import (
	"context"
	"encoding/json"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	// File 保存设置。
	File = "/etc/cpx/logs.json"
	// Dir 是 logrotate 读取其规则的位置。
	Dir = "/etc/logrotate.d"

	SitesRules   = Dir + "/cpx-sites"
	PHPRules     = Dir + "/cpx-php"
	WebRules     = Dir + "/cpx-web"
	WebmailRules = Dir + "/cpx-webmail"

	// DefaultKeepDays 是除非面板另有指定否则保留轮转日志的天数。
	DefaultKeepDays = 14
	// MaxKeepDays 限定该设置：一年的每日文件。
	MaxKeepDays = 365

	sitesLogs   = "/var/log/cpx/sites"
	webLogs     = "/var/log/cpx/web"
	webmailLogs = "/var/log/cpx/webmail"
	webmailUser = "cpx-webmail"
)

// Settings 是面板可更改的轮转设置。
type Settings struct {
	// KeepDays 是保留轮转日志的天数。
	KeepDays int `json:"keep_days"`
}

// ValidationError 报告 agent 拒绝的设置。
type ValidationError struct{ Msg string }

func (e *ValidationError) Error() string { return e.Msg }

// Validate 检查设置。
func (s Settings) Validate() error {
	if s.KeepDays < 1 || s.KeepDays > MaxKeepDays {
		return &ValidationError{fmt.Sprintf("keep_days must be between 1 and %d", MaxKeepDays)}
	}
	return nil
}

// Load 读取设置；缺失时使用默认值。
func Load(h host.Host) Settings {
	s := Settings{KeepDays: DefaultKeepDays}
	if data, err := os.ReadFile(h.Path(File)); err == nil {
		_ = json.Unmarshal(data, &s)
	}
	if s.Validate() != nil {
		s.KeepDays = DefaultKeepDays
	}
	return s
}

// OperationError 报告 logrotate 拒绝的设置。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// Manager 写入规则。
type Manager struct {
	h host.Host
	// mu 防止两次重建交错：最后运行的那一次已看到它启动前写入的每个站点。
	mu sync.Mutex
}

// NewManager 返回一个 Manager。
func NewManager(h host.Host) *Manager { return &Manager{h: h} }

// Settings 返回当前设置。
func (m *Manager) Settings() Settings { return Load(m.h) }

// Sync 根据服务器上的站点和服务重建规则。在未安装 logrotate 的地方，
// 或在 nil Manager 上，它什么都不做。
func (m *Manager) Sync(ctx context.Context) error {
	if m == nil {
		return nil
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if !isDir(m.h, Dir) {
		return nil
	}
	t := txn.New(m.h)
	if err := write(ctx, t, Load(m.h)); err != nil {
		_ = t.Rollback(ctx)
		return &OperationError{err}
	}
	return nil
}

// Run 每小时重建规则，用于在 agent 启动之后才建立的服务（面板的 Web
// 服务器、网页邮件）。
func (m *Manager) Run(ctx context.Context, log *slog.Logger) {
	tick := time.NewTicker(time.Hour)
	defer tick.Stop()
	for {
		if err := m.Sync(ctx); err != nil {
			log.Error("writing log rotation rules", "err", err)
		}
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

// Set 保存设置并按它们重写规则。
func (m *Manager) Set(ctx context.Context, s Settings) (Settings, error) {
	if err := s.Validate(); err != nil {
		return Settings{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	t := txn.New(m.h)
	fail := func(err error) (Settings, error) {
		_ = t.Rollback(ctx)
		return Settings{}, &OperationError{err}
	}
	if err := t.RootDir("/etc/cpx", 0o755, 0, 0); err != nil {
		return fail(err)
	}
	data, _ := json.MarshalIndent(s, "", "  ")
	if err := t.WriteOwned(File, append(data, '\n'), 0o644, 0, 0); err != nil {
		return fail(err)
	}
	if isDir(m.h, Dir) {
		if err := write(ctx, t, s); err != nil {
			return fail(err)
		}
	}
	return s, nil
}

// write 放置每个规则文件，并让 logrotate 检查有改动的那些；它拒绝的规则会
// 连同其余规则一起被撤销。
func write(ctx context.Context, t *txn.Tx, s Settings) error {
	var check []string
	for _, f := range Rules(t.H, s) {
		before := t.Changed
		t.Changed = false
		var err error
		if f.Content == nil {
			err = t.RemoveFile(f.Path)
		} else {
			err = t.WriteFile(f.Path, f.Content)
		}
		if err != nil {
			return err
		}
		if t.Changed && f.Content != nil {
			check = append(check, f.Path)
		}
		t.Changed = t.Changed || before
	}
	for _, path := range check {
		// --debug 读取规则但不轮转任何内容。
		if out, err := t.H.Run(ctx, host.Command{Name: "logrotate", Args: []string{"--debug", path}}); err != nil {
			return fmt.Errorf("logrotate refused %s: %s", path, strings.TrimSpace(out))
		}
	}
	return nil
}

// RuleFile 是 /etc/logrotate.d 中的一个文件；Content 为 nil 表示移除它。
type RuleFile struct {
	Path    string
	Content []byte
}

// Rules 返回服务器需要的规则文件。
func Rules(h host.Host, s Settings) []RuleFile {
	files := []RuleFile{{Path: SitesRules}, {Path: PHPRules}, {Path: WebRules}, {Path: WebmailRules}}
	if isDir(h, sitesLogs) {
		files[0].Content = rules(s, rule{
			paths:   []string{sitesLogs + "/*/*.log"},
			reopen:  []string{reopenNginx, reloadApache},
			comment: "Every site's Nginx access and error logs and Apache error log.",
		})
	}
	if sites := Sites(h); len(sites) > 0 {
		var rs []rule
		for _, si := range sites {
			// 该目录属于站点的用户，因此 logrotate 以该用户身份在其中
			// 工作：在那里放置的链接无法触及其他任何东西。
			rs = append(rs, rule{paths: []string{phpLog(si)}, su: si.User})
		}
		rs[0].comment = "Every site's PHP error log. PHP opens the file for each message, so nothing reopens it."
		files[1].Content = rules(s, rs...)
	}
	if isDir(h, webLogs) {
		files[2].Content = rules(s, rule{
			paths:   []string{webLogs + "/*.log"},
			reopen:  []string{reopen("cpx-web"), reopen("cpx-php")},
			comment: "cpx-web and cpx-php: the panel's own web server and PHP.",
		})
	}
	if isDir(h, webmailLogs) {
		if _, err := h.LookupUser(webmailUser); err == nil {
			files[3].Content = rules(s, rule{
				paths:   []string{webmailLogs + "/*.log"},
				su:      webmailUser,
				reopen:  []string{reopenNginx},
				comment: "The webmail: Nginx, PHP and Roundcube or SnappyMail.",
			})
		}
	}
	return files
}

// Site 是一个其 PHP 错误日志会被轮转的站点。
type Site struct {
	Domain, User string
}

func phpLog(si Site) string { return "/home/" + si.User + "/web/" + si.Domain + "/logs/php-error.log" }

// Sites 从 Cpx 写入的 PHP-FPM 池读取站点：每个站点一个。账户或日志目录
// 缺失的站点会被排除，因为 logrotate 会因一个未知用户而拒绝整个文件。
func Sites(h host.Host) []Site {
	files, _ := filepath.Glob(h.Path("/etc/php/*/fpm/pool.d/*.conf"))
	seen := map[string]bool{}
	var sites []Site
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil || !txn.HasMarker(b) {
			continue
		}
		var si Site
		for _, line := range strings.Split(string(b), "\n") {
			line = strings.TrimSpace(line)
			if strings.HasPrefix(line, "[") && strings.HasSuffix(line, "]") {
				si.Domain = line[1 : len(line)-1]
				continue
			}
			if k, v, ok := strings.Cut(line, "="); ok && strings.TrimSpace(k) == "user" {
				si.User = strings.TrimSpace(v)
			}
		}
		if seen[si.Domain] || site.ValidateDomain(si.Domain) != nil || site.ValidateUser(si.User) != nil {
			continue
		}
		if _, err := h.LookupUser(si.User); err != nil || !isDir(h, filepath.Dir(phpLog(si))) {
			continue
		}
		seen[si.Domain] = true
		sites = append(sites, si)
	}
	sort.Slice(sites, func(i, j int) bool { return sites[i].Domain < sites[j].Domain })
	return sites
}

// 让服务器重新打开其日志的命令。未运行的服务器没有打开任何东西。
const (
	reopenNginx  = "if systemctl -q is-active nginx; then systemctl kill --kill-whom=main --signal=USR1 nginx; fi"
	reloadApache = "if systemctl -q is-active apache2; then systemctl reload apache2; fi"
)

// reopen 向某单元的主进程发送 USR1：Nginx 和 PHP-FPM 都会据此重新打开
// 它们的日志。
func reopen(unit string) string {
	return "if systemctl -q is-active " + unit + "; then systemctl kill --kill-whom=main --signal=USR1 " + unit + "; fi"
}

type rule struct {
	paths   []string
	su      string
	reopen  []string
	comment string
}

// rules 渲染一个规则文件。每条规则都重复其选项：在规则之外设置的选项会
// 也改变在其之后读取的文件的规则。
func rules(s Settings, list ...rule) []byte {
	var b strings.Builder
	b.WriteString("# " + txn.Marker + ". Manual changes are overwritten.\n")
	for _, r := range list {
		if r.comment != "" {
			b.WriteString("# " + r.comment + "\n")
		}
		b.WriteString(strings.Join(r.paths, " ") + " {\n")
		fmt.Fprintf(&b, "\tdaily\n\trotate %d\n\tmissingok\n\tnotifempty\n\tcompress\n\tdelaycompress\n", s.KeepDays)
		if r.su != "" {
			// 该用户无法赋予新文件 root 或 Nginx 的所有者；由写入者
			// 重新创建它。
			fmt.Fprintf(&b, "\tsu %s %s\n\tnocreate\n", r.su, r.su)
		} else {
			b.WriteString("\tcreate\n")
		}
		if len(r.reopen) > 0 {
			b.WriteString("\tsharedscripts\n\tpostrotate\n")
			for _, c := range r.reopen {
				b.WriteString("\t\t" + c + "\n")
			}
			b.WriteString("\tendscript\n")
		}
		b.WriteString("}\n")
	}
	return []byte(b.String())
}

func isDir(h host.Host, abs string) bool {
	fi, err := os.Stat(h.Path(abs))
	return err == nil && fi.IsDir()
}
