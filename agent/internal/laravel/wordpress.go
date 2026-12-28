package laravel

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/sha512"
	_ "embed"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/url"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// WordPress 站点（WordPress 工具集）：将 WordPress 安装到站点 Web 根目录、
// 查找已存在的安装、更新核心、插件和主题（带还原点）、生成一次性的
// 后台登录链接、维护模式以及加固。它们与 Laravel 部署共用本包的账户辅助函数、
// 运行日志和按站点锁。一切都以站点账户、使用站点的 PHP 版本通过 WP-CLI 运行。
//
// 服务器上（root 所有）：
//
//	/opt/cpx/wp-cli/wp-cli.phar                          WP-CLI，按公布的 SHA-512 校验和核对
//	/var/lib/cpx/wordpress/<domain>/runs/<run>.log       安装、更新和还原的输出
//	/var/lib/cpx/wordpress/<domain>/restore/<run>/       还原点（meta.json、files.tar.gz、database.sql.gz）
//	/etc/cpx/nginx/sites/<domain>/wordpress.conf         加固规则（site.ExtraDir）
//
// 在 WordPress 目录中（账户自己所有）：
//
//	wp-content/mu-plugins/cpx-login.php   响应一次性登录链接

const (
	wpStateDir = "/var/lib/cpx/wordpress"
	wpCLIURL   = "https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar"
	// wpCLIMaxAge 是 WP-CLI 在下次操作获取当前版本之前允许达到的陈旧时长。
	wpCLIMaxAge = 30 * 24 * time.Hour
	wpTimeout   = 30 * time.Minute
	// wpLoginTTL 是登录链接的有效时长。
	wpLoginTTL = 2 * time.Minute
	// wpSnippet 是带有加固规则的站点 Nginx 片段。
	wpSnippet = "wordpress.conf"
	// wpLoginPlugin 响应登录链接，相对于该目录。
	wpLoginPlugin = "wp-content/mu-plugins/cpx-login.php"
)

//go:embed wordpress-login.php
var wpLoginPHP []byte

func wpCLIPhar() string               { return toolsDir + "/wp-cli/wp-cli.phar" }
func wpRunDir(domain string) string   { return wpStateDir + "/" + domain + "/runs" }
func wpPointDir(domain string) string { return wpStateDir + "/" + domain + "/restore" }

// WPItem 是一个安装的插件或主题。
type WPItem struct {
	Name    string `json:"name"`
	Title   string `json:"title"`
	Version string `json:"version"`
	// Update 是提供的版本，已是最新时为空 ""。
	Update string `json:"update"`
	// Status 是 active、inactive、must-use、dropin 或 parent（活动主题所基于的主题）。
	Status     string `json:"status"`
	AutoUpdate bool   `json:"auto_update"`
}

// WPStatus 描述一个安装。
type WPStatus struct {
	Version string `json:"version"`
	// CoreUpdate 是提供的最新 WordPress 版本，已是最新时为空 ""。
	CoreUpdate string   `json:"core_update"`
	SiteURL    string   `json:"site_url"`
	HomeURL    string   `json:"home_url"`
	Plugins    []WPItem `json:"plugins"`
	Themes     []WPItem `json:"themes"`
	// Maintenance 是 WordPress 自带的维护模式（.maintenance）。
	Maintenance bool     `json:"maintenance"`
	Admins      []string `json:"admins"`
	// Hardening 是每条加固规则的状态（WPRules）。
	Hardening map[string]bool `json:"hardening"`
	// AutoUpdateCore 是 WP_AUTO_UPDATE_CORE：minor（WordPress 默认）、all 或 off。
	AutoUpdateCore string `json:"auto_update_core"`
	Database       string `json:"database"`
	// 当 WordPress 连同其插件和主题无法加载时（致命错误）会设置 Problem：
	// 列表来自不加载它们的加载结果。
	Problem string `json:"problem,omitempty"`
}

// WPFound 是在站点上找到的一个安装。
type WPFound struct {
	Path    string `json:"path"`
	Version string `json:"version"`
}

var (
	wpVersionRe = regexp.MustCompile(`\$wp_version\s*=\s*'([0-9][0-9A-Za-z.\-]*)'`)
	wpSlugRe    = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$`)
	wpLoginRe   = regexp.MustCompile(`^[A-Za-z0-9 _.@-]{1,60}$`)
	wpLocaleRe  = regexp.MustCompile(`^[a-z]{2,3}(_[A-Z]{2})?$`)
)

// wpCmd 以站点账户在 WordPress 目录中运行 WP-CLI。skip 会略过插件和主题，
// 这样损坏的插件不会阻碍它。PHP 的通知输出到错误输出，
// 使标准输出保持纯净以便解析 JSON。
func (m *Manager) wpCmd(a App, stream io.Writer, skip bool, args ...string) host.Command {
	full := []string{"-d", "memory_limit=512M", "-d", "display_errors=stderr", wpCLIPhar(), "--path=" + a.dir(), "--no-color"}
	if skip {
		full = append(full, "--skip-plugins", "--skip-themes")
	}
	extra := []string{"WP_CLI_DISABLE_AUTO_CHECK_UPDATE=1", "WP_CLI_CACHE_DIR=/home/" + a.User + "/.wp-cli/cache"}
	return m.cmdEnv(a.Target, a.dir(), stream, extra, phpBin(a.PHPVersion), append(full, args...)...)
}

// wp 运行一个静默的 WP-CLI 命令并返回其标准输出；
// 出错时错误信息携带其抱怨内容的第一行。
func (m *Manager) wp(ctx context.Context, a App, skip bool, args ...string) (string, error) {
	var out bytes.Buffer
	c := m.wpCmd(a, nil, skip, args...)
	c.Stdout = &out
	stderr, err := m.h.Run(ctx, c)
	if err != nil {
		return out.String(), errors.New(wpError(stderr, out.String(), args))
	}
	return out.String(), nil
}

// wpError 是 WP-CLI 给出的原因，去掉其 "Error: " 前缀。
func wpError(stderr, stdout string, args []string) string {
	for _, s := range []string{stderr, stdout} {
		for _, line := range strings.Split(s, "\n") {
			line = strings.TrimSpace(line)
			if line == "" || strings.HasPrefix(line, "Warning:") {
				continue
			}
			line = strings.TrimPrefix(line, "Error: ")
			if len(line) > 300 {
				line = line[:300] + "…"
			}
			return line
		}
	}
	return "wp " + strings.Join(args, " ") + " failed"
}

// wpJSON 运行一个将 JSON 打印到 v 的 WP-CLI 命令。
// JSON 之前的行（插件输出的内容）会被跳过。
func (m *Manager) wpJSON(ctx context.Context, a App, skip bool, v any, args ...string) error {
	out, err := m.wp(ctx, a, skip, args...)
	if err != nil {
		return err
	}
	return decodeJSON(out, v)
}

func decodeJSON(out string, v any) error {
	i := strings.IndexAny(out, "[{")
	if i < 0 {
		return errors.New("WP-CLI printed no JSON")
	}
	return json.Unmarshal([]byte(strings.TrimSpace(out[i:])), v)
}

// validateWP 检查安装的地址以及 WordPress 是否存在。
func (m *Manager) validateWP(a App) error {
	if err := a.validate(); err != nil {
		return err
	}
	if err := m.requirePHP(a.PHPVersion); err != nil {
		return err
	}
	if !m.exists(a.dir() + "/wp-includes/version.php") {
		return invalid("no WordPress at %s", a.dir())
	}
	return nil
}

// ensureWPCLI 在 WP-CLI 缺失或已有一个月时下载它。
// 无法刷新的旧副本将按原样使用。
func (m *Manager) ensureWPCLI(ctx context.Context, w io.Writer) error {
	fi, err := os.Stat(m.h.Path(wpCLIPhar()))
	if err == nil && time.Since(fi.ModTime()) < wpCLIMaxAge {
		return nil
	}
	if w != nil {
		fmt.Fprintln(w, "▸ "+i18n.T(ctx, "Downloading WP-CLI (wp-cli.org, SHA-512 checked)"))
	}
	if derr := m.InstallWPCLI(ctx); derr != nil {
		if err == nil {
			return nil
		}
		return derr
	}
	return nil
}

// InstallWPCLI 将当前 WP-CLI 下载到 /opt/cpx/wp-cli，
// 并按公布的 SHA-512 校验和核对。
func (m *Manager) InstallWPCLI(ctx context.Context) error {
	data := []byte("<?php // simulated wp-cli.phar\n")
	if !m.sim {
		var err error
		if data, err = m.Download(ctx, wpCLIURL); err != nil {
			return err
		}
		sum, err := m.Download(ctx, wpCLIURL+".sha512")
		if err != nil {
			return err
		}
		got := sha512.Sum512(data)
		if want := firstField(string(sum)); want == "" || !strings.EqualFold(hex.EncodeToString(got[:]), want) {
			return errors.New("wp-cli.phar: SHA-512 checksum does not match the published one")
		}
	}
	t := txn.New(m.h)
	for _, d := range []string{toolsDir, toolsDir + "/wp-cli"} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return err
		}
	}
	return t.WriteOwned(wpCLIPhar(), data, 0o755, 0, 0)
}

// ScanWordPress 在站点的 Web 根目录及其下两层文件夹中查找 WordPress。
func (m *Manager) ScanWordPress(ctx context.Context, t Target, root string) ([]WPFound, error) {
	if err := t.validate(); err != nil {
		return nil, err
	}
	if err := site.ValidateRelPath(root); err != nil {
		return nil, invalid("root: %s", err.Error())
	}
	found := []WPFound{}
	var walk func(rel string, depth int)
	walk = func(rel string, depth int) {
		abs := siteDir(t) + "/" + rel
		if m.exists(abs+"/wp-includes/version.php") && (m.exists(abs+"/wp-config.php") || m.exists(abs+"/../wp-config.php")) {
			v := ""
			if b, err := m.readFile(ctx, t, abs+"/wp-includes/version.php", 64<<10); err == nil {
				if mm := wpVersionRe.FindSubmatch(b); mm != nil {
					v = string(mm[1])
				}
			}
			found = append(found, WPFound{Path: rel, Version: v})
			return
		}
		if depth == 2 {
			return
		}
		entries, err := os.ReadDir(m.h.Path(abs))
		if err != nil {
			return
		}
		for _, e := range entries {
			// 符号链接属于客户；不跟随它们。
			if !e.IsDir() || strings.HasPrefix(e.Name(), ".") || site.ValidateRelPath(e.Name()) != nil {
				continue
			}
			switch e.Name() {
			case "wp-admin", "wp-includes", "wp-content", "node_modules", "vendor", "cgi-bin":
				continue
			}
			walk(rel+"/"+e.Name(), depth+1)
			if len(found) >= 20 {
				return
			}
		}
	}
	walk(root, 0)
	return found, nil
}

// WordPressStatus 读取一个安装：版本与提供的新版本、插件、主题、
// 维护模式、管理员以及加固状态。
func (m *Manager) WordPressStatus(ctx context.Context, a App) (WPStatus, error) {
	if err := m.validateWP(a); err != nil {
		return WPStatus{}, err
	}
	if err := m.ensureWPCLI(ctx, nil); err != nil {
		return WPStatus{}, &OperationError{fmt.Errorf("WP-CLI could not be downloaded: %w", err)}
	}
	ctx, cancel := context.WithTimeout(ctx, shortTimeout)
	defer cancel()
	st := WPStatus{Plugins: []WPItem{}, Themes: []WPItem{}, Admins: []string{}, AutoUpdateCore: "minor"}
	if b, err := m.readFile(ctx, a.Target, a.dir()+"/wp-includes/version.php", 64<<10); err == nil {
		if mm := wpVersionRe.FindSubmatch(b); mm != nil {
			st.Version = string(mm[1])
		}
	}

	// 破坏 WordPress 的插件或主题也会破坏 WP-CLI：其余内容在不加载它们的情况下读取，
	// 并报告原因。
	skip := false
	fields := "--fields=name,title,status,version,update_version,auto_update"
	plugins, err := m.wpItems(ctx, a, false, "plugin", fields)
	if err != nil {
		st.Problem = err.Error()
		skip = true
		if plugins, err = m.wpItems(ctx, a, true, "plugin", fields); err != nil {
			return st, &OperationError{fmt.Errorf("WordPress could not be loaded: %s", st.Problem)}
		}
	}
	st.Plugins = plugins
	if st.Themes, err = m.wpItems(ctx, a, skip, "theme", fields); err != nil {
		st.Themes = []WPItem{}
	}

	var updates []struct {
		Version string `json:"version"`
	}
	if err := m.wpJSON(ctx, a, true, &updates, "core", "check-update", "--format=json", "--fields=version"); err == nil {
		for _, u := range updates {
			if st.CoreUpdate == "" || wpVersionLess(st.CoreUpdate, u.Version) {
				st.CoreUpdate = u.Version
			}
		}
	}
	if st.CoreUpdate != "" && !wpVersionLess(st.Version, st.CoreUpdate) {
		st.CoreUpdate = ""
	}
	if out, err := m.wp(ctx, a, true, "option", "get", "siteurl"); err == nil {
		st.SiteURL = strings.TrimSpace(out)
	}
	if out, err := m.wp(ctx, a, true, "option", "get", "home"); err == nil {
		st.HomeURL = strings.TrimSpace(out)
	}
	st.Maintenance = m.exists(a.dir() + "/.maintenance")
	var admins []struct {
		Login string `json:"user_login"`
	}
	if err := m.wpJSON(ctx, a, true, &admins, "user", "list", "--role=administrator", "--fields=user_login", "--orderby=ID", "--format=json"); err == nil {
		for _, u := range admins {
			st.Admins = append(st.Admins, u.Login)
		}
	}
	config, _ := m.wpConfig(ctx, a)
	switch strings.ToLower(strings.Trim(config["WP_AUTO_UPDATE_CORE"], `'"`)) {
	case "true", "1":
		st.AutoUpdateCore = "all"
	case "false", "0":
		st.AutoUpdateCore = "off"
	}
	if v := strings.ToLower(config["AUTOMATIC_UPDATER_DISABLED"]); v == "true" || v == "1" {
		st.AutoUpdateCore = "off"
	}
	st.Database = strings.Trim(config["DB_NAME"], `'"`)
	st.Hardening = m.wpHardening(a, config)
	return st, nil
}

// wpItems 列出插件或主题。
func (m *Manager) wpItems(ctx context.Context, a App, skip bool, kind, fields string) ([]WPItem, error) {
	var rows []struct {
		Name       string `json:"name"`
		Title      string `json:"title"`
		Status     string `json:"status"`
		Version    string `json:"version"`
		Update     string `json:"update_version"`
		AutoUpdate string `json:"auto_update"`
	}
	if err := m.wpJSON(ctx, a, skip, &rows, kind, "list", fields, "--format=json"); err != nil {
		return nil, err
	}
	items := make([]WPItem, 0, len(rows))
	for _, r := range rows {
		items = append(items, WPItem{Name: r.Name, Title: r.Title, Version: r.Version, Update: r.Update, Status: r.Status, AutoUpdate: r.AutoUpdate == "on"})
	}
	sort.SliceStable(items, func(i, j int) bool { return strings.ToLower(items[i].Title) < strings.ToLower(items[j].Title) })
	return items, nil
}

// wpConfig 读取 wp-config.php 中的常量（不含密码）。
func (m *Manager) wpConfig(ctx context.Context, a App) (map[string]string, error) {
	var rows []struct {
		Name  string `json:"name"`
		Value any    `json:"value"`
		Type  string `json:"type"`
	}
	out := map[string]string{}
	if err := m.wpJSON(ctx, a, true, &rows, "config", "list", "--format=json", "--fields=name,value,type"); err != nil {
		return out, err
	}
	for _, r := range rows {
		if r.Type != "constant" || strings.Contains(r.Name, "PASSWORD") || strings.HasSuffix(r.Name, "_KEY") || strings.HasSuffix(r.Name, "_SALT") {
			continue
		}
		out[r.Name] = fmt.Sprint(r.Value)
	}
	return out, nil
}

// wpVersionLess 比较 WordPress 版本，如 6.8 与 6.8.3。
func wpVersionLess(a, b string) bool {
	pa, pb := strings.Split(a, "."), strings.Split(b, ".")
	for i := 0; i < len(pa) || i < len(pb); i++ {
		var x, y int
		if i < len(pa) {
			x, _ = strconv.Atoi(strings.SplitN(pa[i], "-", 2)[0])
		}
		if i < len(pb) {
			y, _ = strconv.Atoi(strings.SplitN(pb[i], "-", 2)[0])
		}
		if x != y {
			return x < y
		}
	}
	return false
}

// WPLoginSpec 请求一个登录链接；User 是管理员的登录名，
// 留空表示第一个管理员。
type WPLoginSpec struct {
	App
	User string `json:"wp_user"`
}

// WPLogin 是通往后台的一次性登录链接。
type WPLogin struct {
	URL     string `json:"url"`
	User    string `json:"wp_user"`
	Expires int64  `json:"expires"`
}

// WordPressLogin 生成一个链接，让第一个访问者在 wpLoginTTL 内以管理员身份
// 登录后台。WordPress 中只保存令牌的 SHA-256；链接在首次使用后即失效。
func (m *Manager) WordPressLogin(ctx context.Context, spec WPLoginSpec) (WPLogin, error) {
	if err := m.validateWP(spec.App); err != nil {
		return WPLogin{}, err
	}
	if spec.User != "" && !wpLoginRe.MatchString(spec.User) {
		return WPLogin{}, invalid("wp_user %q is not a WordPress login", spec.User)
	}
	if err := m.ensureWPCLI(ctx, nil); err != nil {
		return WPLogin{}, &OperationError{fmt.Errorf("WP-CLI could not be downloaded: %w", err)}
	}
	ctx, cancel := context.WithTimeout(ctx, shortTimeout)
	defer cancel()
	var admins []struct {
		ID    int    `json:"ID"`
		Login string `json:"user_login"`
	}
	if err := m.wpJSON(ctx, spec.App, true, &admins, "user", "list", "--role=administrator", "--fields=ID,user_login", "--orderby=ID", "--format=json"); err != nil {
		return WPLogin{}, &OperationError{fmt.Errorf("the administrators could not be read: %w", err)}
	}
	var id int
	var login string
	for _, u := range admins {
		if spec.User == "" || u.Login == spec.User {
			id, login = u.ID, u.Login
			break
		}
	}
	if id == 0 {
		return WPLogin{}, invalid("WordPress has no administrator %s", spec.User)
	}
	if err := m.writeLoginPlugin(ctx, spec.App); err != nil {
		return WPLogin{}, &OperationError{err}
	}
	token := make([]byte, 32)
	if _, err := rand.Read(token); err != nil {
		return WPLogin{}, err
	}
	raw := hex.EncodeToString(token)
	sum := sha256.Sum256([]byte(raw))
	expires := time.Now().Add(wpLoginTTL).Unix()
	value, _ := json.Marshal(map[string]any{"hash": hex.EncodeToString(sum[:]), "user": id, "expires": expires})
	if _, err := m.wp(ctx, spec.App, true, "option", "update", "cpx_login", string(value), "--format=json", "--autoload=no"); err != nil {
		return WPLogin{}, &OperationError{fmt.Errorf("the sign-in link could not be saved: %w", err)}
	}
	base, err := m.wp(ctx, spec.App, true, "option", "get", "siteurl")
	if err != nil {
		return WPLogin{}, &OperationError{err}
	}
	u, perr := url.Parse(strings.TrimSpace(base))
	if perr != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
		return WPLogin{}, &OperationError{fmt.Errorf("the site address %q is not a web address", strings.TrimSpace(base))}
	}
	u.Path = strings.TrimSuffix(u.Path, "/") + "/wp-login.php"
	u.RawQuery = "cpx_login=" + raw
	return WPLogin{URL: u.String(), User: login, Expires: expires}, nil
}

// writeLoginPlugin 在登录插件缺失或过期时将其放置到位。
func (m *Manager) writeLoginPlugin(ctx context.Context, a App) error {
	abs := a.dir() + "/" + wpLoginPlugin
	if have, err := m.readFile(ctx, a.Target, abs, 64<<10); err == nil && bytes.Equal(have, wpLoginPHP) {
		return nil
	}
	if !m.isDir(a.dir() + "/wp-content") {
		return errors.New("this WordPress has no wp-content folder")
	}
	if _, err := m.userRun(ctx, a.Target, "/", "mkdir", "-p", a.dir()+"/wp-content/mu-plugins"); err != nil {
		return errors.New("creating wp-content/mu-plugins failed")
	}
	return m.writeFile(ctx, a.Target, abs, wpLoginPHP, "0644")
}

// WPMaintenanceSpec 开启或关闭 WordPress 的维护模式。
type WPMaintenanceSpec struct {
	App
	On bool `json:"on"`
}

// WordPressMaintenance 切换维护模式：在关闭之前，访客会看到
// WordPress 的“暂时不可用”页面。
func (m *Manager) WordPressMaintenance(ctx context.Context, spec WPMaintenanceSpec) (WPStatus, error) {
	if err := m.validateWP(spec.App); err != nil {
		return WPStatus{}, err
	}
	if err := m.ensureWPCLI(ctx, nil); err != nil {
		return WPStatus{}, &OperationError{err}
	}
	on := m.exists(spec.dir() + "/.maintenance")
	if on != spec.On {
		action := map[bool]string{true: "activate", false: "deactivate"}[spec.On]
		if _, err := m.wp(ctx, spec.App, true, "maintenance-mode", action); err != nil {
			return WPStatus{}, &OperationError{err}
		}
	}
	return WPStatus{Maintenance: spec.On}, nil
}

// WPItemSpec 更改一个插件或主题。
type WPItemSpec struct {
	App
	// Kind 是 plugin 或 theme。
	Kind string `json:"kind"`
	Name string `json:"name"`
	// Action 是 activate 或 deactivate（插件）、activate（主题）、
	// auto-update-on 或 auto-update-off。
	Action string `json:"action"`
}

// WordPressItem 启用或停用插件、启用主题，或切换某项的自动更新。
func (m *Manager) WordPressItem(ctx context.Context, spec WPItemSpec) (WPItem, error) {
	if err := m.validateWP(spec.App); err != nil {
		return WPItem{}, err
	}
	if spec.Kind != "plugin" && spec.Kind != "theme" {
		return WPItem{}, invalid("kind must be plugin or theme")
	}
	if !wpSlugRe.MatchString(spec.Name) {
		return WPItem{}, invalid("name %q is not a plugin or theme name", spec.Name)
	}
	var args []string
	// 即使某项正在破坏 WordPress，也可以将其关闭。
	skip := false
	switch {
	case spec.Action == "activate":
		args = []string{spec.Kind, "activate", spec.Name}
	case spec.Action == "deactivate" && spec.Kind == "plugin":
		args, skip = []string{"plugin", "deactivate", spec.Name}, true
	case spec.Action == "auto-update-on" || spec.Action == "auto-update-off":
		args, skip = []string{spec.Kind, "auto-updates", map[bool]string{true: "enable", false: "disable"}[spec.Action == "auto-update-on"], spec.Name}, true
	default:
		return WPItem{}, invalid("action %q is not possible for a %s", spec.Action, spec.Kind)
	}
	if err := m.ensureWPCLI(ctx, nil); err != nil {
		return WPItem{}, &OperationError{err}
	}
	ctx, cancel := context.WithTimeout(ctx, shortTimeout)
	defer cancel()
	if _, err := m.wp(ctx, spec.App, skip, args...); err != nil {
		return WPItem{}, &OperationError{err}
	}
	items, err := m.wpItems(ctx, spec.App, true, spec.Kind, "--fields=name,title,status,version,update_version,auto_update")
	if err != nil {
		return WPItem{}, &OperationError{err}
	}
	for _, it := range items {
		if it.Name == spec.Name {
			return it, nil
		}
	}
	return WPItem{}, invalid("there is no %s %s", spec.Kind, spec.Name)
}

// WPAutoUpdateSpec 设置哪些 WordPress 版本会自动安装。
type WPAutoUpdateSpec struct {
	App
	// Core 是 minor（安全和维护版本，WordPress 默认）、all 或 off。
	Core string `json:"core"`
}

// WordPressAutoUpdate 将 WP_AUTO_UPDATE_CORE 写入 wp-config.php。
func (m *Manager) WordPressAutoUpdate(ctx context.Context, spec WPAutoUpdateSpec) (WPStatus, error) {
	if err := m.validateWP(spec.App); err != nil {
		return WPStatus{}, err
	}
	value, ok := map[string]string{"minor": "'minor'", "all": "true", "off": "false"}[spec.Core]
	if !ok {
		return WPStatus{}, invalid("core must be minor, all or off")
	}
	if err := m.ensureWPCLI(ctx, nil); err != nil {
		return WPStatus{}, &OperationError{err}
	}
	ctx, cancel := context.WithTimeout(ctx, shortTimeout)
	defer cancel()
	if _, err := m.wp(ctx, spec.App, true, "config", "set", "WP_AUTO_UPDATE_CORE", value, "--raw", "--type=constant"); err != nil {
		return WPStatus{}, &OperationError{err}
	}
	// 先前的 "off" 可能来自更新程序被禁用。
	if spec.Core != "off" {
		if _, err := m.wp(ctx, spec.App, true, "config", "has", "AUTOMATIC_UPDATER_DISABLED", "--type=constant"); err == nil {
			if _, err := m.wp(ctx, spec.App, true, "config", "delete", "AUTOMATIC_UPDATER_DISABLED", "--type=constant"); err != nil {
				return WPStatus{}, &OperationError{err}
			}
		}
	}
	return WPStatus{AutoUpdateCore: spec.Core}, nil
}

// WordPressDetach 停止管理一个安装：移除登录插件、加固规则和还原点；
// WordPress 本身保留。
func (m *Manager) WordPressDetach(ctx context.Context, a App) error {
	if err := a.validate(); err != nil {
		return err
	}
	unlock := m.lock(a.Domain)
	defer unlock()
	if m.exists(a.dir() + "/" + wpLoginPlugin) {
		if _, err := m.userRun(ctx, a.Target, "/", "rm", "-f", a.dir()+"/"+wpLoginPlugin); err != nil {
			return &OperationError{errors.New("removing the sign-in plugin failed")}
		}
	}
	if m.Snippet != nil {
		if err := m.Snippet(ctx, a.Domain, wpSnippet, nil); err != nil {
			return &OperationError{err}
		}
	}
	if err := os.RemoveAll(m.h.Path(wpStateDir + "/" + a.Domain + "/restore")); err != nil {
		return &OperationError{err}
	}
	return nil
}

// ReadWordPressRun 返回安装、更新或还原的日志。
func (m *Manager) ReadWordPressRun(domain, run string, offset int64) (RunChunk, error) {
	if err := (Target{Domain: domain, User: "x"}).validate(); err != nil {
		return RunChunk{}, err
	}
	if err := validateID("run", run); err != nil {
		return RunChunk{}, err
	}
	return m.readChunk(wpRunDir(domain)+"/"+run+".log", offset, false)
}
