// Package php 管理已安装 PHP 版本的服务器级设置（面板的 Services → PHP
// versions 页面）：某个版本的每个站点所基于的 php.ini 默认值，以及哪些
// 扩展被开启。安装和移除版本及扩展包是 component 包的职责；站点自身的
// 设置属于 site 包。
//
// 布局：
//
//	/etc/php/<v>/fpm/conf.d/90-cpx.ini   Cpx 为 PHP-FPM 提供的默认值，在 php.ini 之后读取
//	/etc/php/<v>/cli/conf.d/90-cpx.ini   命令行使用的相同内容，但不含 WebOnly
//	/etc/php/<v>/mods-available/<ext>.ini   扩展，通过 phpenmod 开启
package php

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// ValidationError 报告一个按给定内容永远不会成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 报告一个合法但在服务器上失败的请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// Optional 是 Cpx 提供安装和移除的扩展，各来自 php<v>-<name> 包。
// 其余（mysql、intl、gd 等）随每个版本一同提供。
var Optional = []string{"apcu", "bz2", "gmp", "igbinary", "imagick", "ldap", "memcached", "mongodb", "redis", "soap", "tidy", "xdebug"}

// Installable 是每个版本都应有但可能缺失的扩展（在 Cpx 之前安装的版本，
// 或安装失败的包）。面板提供安装它们；它们从不提供移除，因为版本及其站点
// 依赖于它们。
var Installable = []string{"gd"}

// Defaults 是 Cpx 赋予新 PHP 版本的 php.ini 设置：为 WordPress、Laravel
// 和商店软件提供足够的内存、上传大小和输入变量，错误写入日志而非显示，
// 开启 OPcache。
func Defaults(timezone string) map[string]string {
	if timezone == "" {
		timezone = "UTC"
	}
	return map[string]string{
		"memory_limit":                    "256M",
		"upload_max_filesize":             "64M",
		"post_max_size":                   "64M",
		"max_execution_time":              "60",
		"max_input_time":                  "60",
		"max_input_vars":                  "3000",
		"max_file_uploads":                "20",
		"display_errors":                  "Off",
		"expose_php":                      "Off",
		"allow_url_fopen":                 "On",
		"date.timezone":                   timezone,
		"session.gc_maxlifetime":          "1440",
		"opcache.enable":                  "1",
		"opcache.memory_consumption":      "128",
		"opcache.interned_strings_buffer": "16",
		"opcache.max_accelerated_files":   "20000",
		"opcache.validate_timestamps":     "1",
		"opcache.revalidate_freq":         "2",
	}
}

var (
	versionRe = regexp.MustCompile(`^\d\.\d$`)
	keyRe     = regexp.MustCompile(`^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$`)
	valueRe   = regexp.MustCompile(`^[A-Za-z0-9_.,:/ +*@~=%-]*$`)
	extRe     = regexp.MustCompile(`^[a-z][a-z0-9_]{0,31}$`)
	prioRe    = regexp.MustCompile(`(?m)^;\s*priority\s*=\s*(\d+)`)
)

// reserved 是 Cpx 按站点保留或会加载代码的设置。
var reserved = map[string]bool{
	"open_basedir": true, "upload_tmp_dir": true, "sys_temp_dir": true, "session.save_path": true,
	"error_log": true, "extension": true, "zend_extension": true, "extension_dir": true,
	"disable_functions": true, "disable_classes": true, "auto_prepend_file": true, "auto_append_file": true,
}

// Manager 每次一项地更改 PHP 版本的设置。
type Manager struct {
	h   host.Host
	sim bool
	mu  sync.Mutex
}

// NewManager 返回一个 Manager。
func NewManager(h host.Host) *Manager {
	_, sim := h.(*host.Simulator)
	return &Manager{h: h, sim: sim}
}

// IniFile 是 Cpx 对某个版本的默认值所在文件。
func IniFile(v string) string { return "/etc/php/" + v + "/fpm/conf.d/90-cpx.ini" }

// CLIIniFile 是这些默认值在命令行中的副本：artisan、队列 worker、调度器、
// 定时任务和 Composer 都会读取它。
func CLIIniFile(v string) string { return "/etc/php/" + v + "/cli/conf.d/90-cpx.ini" }

// WebOnly 是命令行不采用的默认值：长时间运行和繁重的命令保留 PHP 自身的
// 命令行取值（Ubuntu 上无内存或时间限制）并将错误打印到终端。
var WebOnly = map[string]bool{
	"memory_limit": true, "max_execution_time": true, "max_input_time": true, "display_errors": true,
}

func (m *Manager) checkVersion(v string) error {
	if !versionRe.MatchString(v) {
		return invalid("version %q must look like 8.4", v)
	}
	if _, err := os.Stat(m.h.Path("/usr/sbin/php-fpm" + v)); err != nil {
		return invalid("PHP %s is not installed", v)
	}
	return nil
}

// Extension 是某个版本的一个 PHP 扩展。
type Extension struct {
	Name string `json:"name"`
	// Enabled 在 PHP-FPM 加载它时为 true。
	Enabled bool `json:"enabled"`
	// 可选扩展可以安装和移除（Optional）。
	Optional  bool `json:"optional,omitempty"`
	Installed bool `json:"installed"`
}

// Info 是面板显示的某个版本的信息。
type Info struct {
	Version string `json:"version"`
	// Values 是 PHP-FPM 实际生效的 php.ini 设置：php.ini 叠加 Cpx 的默认值。
	Values map[string]string `json:"values"`
	// Managed 在 Cpx 的默认值文件存在之前为 false。
	Managed    bool              `json:"managed"`
	Defaults   map[string]string `json:"defaults"`
	Extensions []Extension       `json:"extensions"`
}

// Info 读取某个版本的设置和扩展。
func (m *Manager) Info(v string) (Info, error) {
	if err := m.checkVersion(v); err != nil {
		return Info{}, err
	}
	info := Info{Version: v, Values: map[string]string{}, Defaults: Defaults(m.timezone())}
	for k, val := range parseINI(m.h.Path("/etc/php/" + v + "/fpm/php.ini")) {
		info.Values[k] = val
	}
	if own := parseINI(m.h.Path(IniFile(v))); own != nil {
		info.Managed = true
		for k, val := range own {
			info.Values[k] = val
		}
	} else if _, err := os.Stat(m.h.Path(IniFile(v))); err == nil {
		info.Managed = true
	}
	info.Extensions = m.extensions(v)
	return info, nil
}

// timezone 是服务器的时区，即默认的 date.timezone。
func (m *Manager) timezone() string {
	if b, err := os.ReadFile(m.h.Path("/etc/timezone")); err == nil {
		if tz := strings.TrimSpace(string(b)); tz != "" && valueRe.MatchString(tz) {
			return tz
		}
	}
	if l, err := os.Readlink(m.h.Path("/etc/localtime")); err == nil {
		if _, tz, ok := strings.Cut(l, "zoneinfo/"); ok && valueRe.MatchString(tz) {
			return tz
		}
	}
	return "UTC"
}

// parseINI 读取 key = value 行；文件无法读取时为 nil。
func parseINI(file string) map[string]string {
	f, err := os.Open(file)
	if err != nil {
		return nil
	}
	defer f.Close()
	out := map[string]string{}
	s := bufio.NewScanner(f)
	for s.Scan() {
		line := strings.TrimSpace(s.Text())
		if line == "" || line[0] == ';' || line[0] == '[' || line[0] == '#' {
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		k, v = strings.TrimSpace(k), strings.TrimSpace(v)
		if i := strings.Index(v, " ;"); i >= 0 {
			v = strings.TrimSpace(v[:i])
		}
		out[k] = strings.Trim(v, `"`)
	}
	return out
}

func (m *Manager) extensions(v string) []Extension {
	files, _ := filepath.Glob(m.h.Path("/etc/php/" + v + "/mods-available/*.ini"))
	found := map[string]Extension{}
	for _, f := range files {
		name := strings.TrimSuffix(filepath.Base(f), ".ini")
		if !extRe.MatchString(name) {
			continue
		}
		found[name] = Extension{Name: name, Installed: true, Enabled: m.enabled(v, name)}
	}
	for _, name := range Optional {
		e := found[name]
		e.Name, e.Optional = name, true
		found[name] = e
	}
	for _, name := range Installable {
		if e := found[name]; !e.Installed {
			e.Name, e.Optional = name, true
			found[name] = e
		}
	}
	out := make([]Extension, 0, len(found))
	for _, e := range found {
		out = append(out, e)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out
}

// enabled 报告 v 的 PHP-FPM 是否加载 ext：phpenmod 将
// conf.d/<priority>-<ext>.ini 链接到 mods-available。
func (m *Manager) enabled(v, ext string) bool {
	links, _ := filepath.Glob(m.h.Path("/etc/php/" + v + "/fpm/conf.d/*-" + ext + ".ini"))
	for _, l := range links {
		base := filepath.Base(l)
		if prio, _, ok := strings.Cut(base, "-"); ok && strings.TrimSuffix(base[len(prio)+1:], ".ini") == ext {
			if _, err := strconv.Atoi(prio); err == nil {
				return true
			}
		}
	}
	return false
}

// SettingsSpec 替换某个版本由 Cpx 提供的 php.ini 默认值。
type SettingsSpec struct {
	Version string            `json:"version"`
	Values  map[string]string `json:"values"`
}

// Apply 写入某个版本的默认值并重载其 PHP-FPM；PHP 拒绝的设置会保留先前的值。
func (m *Manager) Apply(ctx context.Context, spec SettingsSpec) (Info, error) {
	if err := m.checkVersion(spec.Version); err != nil {
		return Info{}, err
	}
	if len(spec.Values) > 60 {
		return Info{}, invalid("at most 60 settings are allowed")
	}
	for k, v := range spec.Values {
		if len(k) > 64 || !keyRe.MatchString(k) || reserved[k] {
			return Info{}, invalid("%q cannot be set here", k)
		}
		if len(v) > 200 || !valueRe.MatchString(v) {
			return Info{}, invalid("value of %s may contain letters, digits, spaces and . , : / + * @ ~ = %% _ - only", k)
		}
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	t := txn.New(m.h)
	if err := m.write(t, spec.Version, spec.Values); err != nil {
		return Info{}, &OperationError{errors.Join(err, t.Rollback(context.WithoutCancel(ctx)))}
	}
	if t.Changed {
		if err := m.reload(ctx, spec.Version); err != nil {
			rb := t.Rollback(context.WithoutCancel(ctx))
			_ = m.reload(context.WithoutCancel(ctx), spec.Version)
			return Info{}, &OperationError{errors.Join(err, rb)}
		}
	}
	return m.Info(spec.Version)
}

// WriteDefaults 给新安装的版本赋予 Cpx 的默认值，除非它已有自己的默认值；
// 这些默认值也会传到命令行。
func (m *Manager) WriteDefaults(t *txn.Tx, v string) error {
	if own := parseINI(m.h.Path(IniFile(v))); own != nil {
		return m.writeCLI(t, v, own)
	}
	return m.write(t, v, Defaults(m.timezone()))
}

// SyncCLI 将每个版本的默认值复制到其命令行，用于那些在命令行拥有它们之前
// 就已设置的版本。agent 在启动时会调用它。
func (m *Manager) SyncCLI(ctx context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	files, _ := filepath.Glob(m.h.Path("/etc/php/*/fpm/conf.d/90-cpx.ini"))
	var errs []error
	for _, f := range files {
		v := filepath.Base(filepath.Dir(filepath.Dir(filepath.Dir(f))))
		if !versionRe.MatchString(v) {
			continue
		}
		// 没有标记的文件是别人的。
		if data, err := os.ReadFile(f); err != nil || !txn.HasMarker(data) {
			continue
		}
		t := txn.New(m.h)
		if err := m.writeCLI(t, v, parseINI(f)); err != nil {
			errs = append(errs, fmt.Errorf("PHP %s: %w", v, errors.Join(err, t.Rollback(context.WithoutCancel(ctx)))))
		}
	}
	return errors.Join(errs...)
}

func (m *Manager) write(t *txn.Tx, v string, values map[string]string) error {
	var b strings.Builder
	fmt.Fprintf(&b, "; %s. Change these on the panel's Services → PHP versions page.\n", txn.Marker)
	b.WriteString("; Server-wide defaults of PHP-FPM " + v + "; sites may override some of them.\n")
	writeValues(&b, values, nil)
	if err := t.RootDir("/etc/php/"+v+"/fpm/conf.d", 0o755, 0, 0); err != nil {
		return err
	}
	if err := t.WriteFile(IniFile(v), []byte(b.String())); err != nil {
		return err
	}
	return m.writeCLI(t, v, values)
}

func (m *Manager) writeCLI(t *txn.Tx, v string, values map[string]string) error {
	var b strings.Builder
	fmt.Fprintf(&b, "; %s. Change these on the panel's Services → PHP versions page.\n", txn.Marker)
	b.WriteString("; Server-wide defaults of PHP " + v + " on the command line (artisan, queues, cron, Composer).\n")
	b.WriteString("; Memory and time limits and showing errors stay the command line's own.\n")
	writeValues(&b, values, WebOnly)
	if err := t.RootDir("/etc/php/"+v+"/cli/conf.d", 0o755, 0, 0); err != nil {
		return err
	}
	return t.WriteFile(CLIIniFile(v), []byte(b.String()))
}

func writeValues(b *strings.Builder, values map[string]string, skip map[string]bool) {
	keys := make([]string, 0, len(values))
	for k := range values {
		if !skip[k] {
			keys = append(keys, k)
		}
	}
	sort.Strings(keys)
	for _, k := range keys {
		fmt.Fprintf(b, "%s = %s\n", k, values[k])
	}
}

// reload 检查配置并重载 PHP-FPM。
func (m *Manager) reload(ctx context.Context, v string) error {
	if out, err := m.h.Run(ctx, host.Command{Name: "php-fpm" + v, Args: []string{"-t"}}); err != nil {
		return fmt.Errorf("PHP-FPM %s rejected the settings: %s", v, lastLines(out, err))
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "php" + v + "-fpm"}}); err != nil {
		return fmt.Errorf("reloading php%s-fpm failed: %w", v, err)
	}
	return nil
}

func lastLines(out string, err error) string {
	out = strings.TrimSpace(out)
	if out == "" {
		return err.Error()
	}
	lines := strings.Split(out, "\n")
	if len(lines) > 3 {
		lines = lines[len(lines)-3:]
	}
	return strings.Join(lines, " ")
}

// ExtensionSpec 开启或关闭一个已安装的扩展。
type ExtensionSpec struct {
	Version string `json:"version"`
	Name    string `json:"name"`
	Enabled bool   `json:"enabled"`
}

// SetExtension 为 PHP-FPM 和命令行开启或关闭一个扩展，并重载 PHP-FPM；
// 当 PHP-FPM 拒绝该改动时会被撤销。
func (m *Manager) SetExtension(ctx context.Context, spec ExtensionSpec) (Info, error) {
	if err := m.checkVersion(spec.Version); err != nil {
		return Info{}, err
	}
	if !extRe.MatchString(spec.Name) {
		return Info{}, invalid("extension %q is not valid", spec.Name)
	}
	if _, err := os.Stat(m.h.Path("/etc/php/" + spec.Version + "/mods-available/" + spec.Name + ".ini")); err != nil {
		return Info{}, invalid("extension %s is not installed for PHP %s", spec.Name, spec.Version)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.enabled(spec.Version, spec.Name) == spec.Enabled {
		return m.Info(spec.Version)
	}
	if err := m.toggle(ctx, spec.Version, spec.Name, spec.Enabled); err != nil {
		return Info{}, &OperationError{err}
	}
	if err := m.reload(ctx, spec.Version); err != nil {
		undo := m.toggle(context.WithoutCancel(ctx), spec.Version, spec.Name, !spec.Enabled)
		_ = m.reload(context.WithoutCancel(ctx), spec.Version)
		return Info{}, &OperationError{errors.Join(err, undo)}
	}
	return m.Info(spec.Version)
}

func (m *Manager) toggle(ctx context.Context, v, ext string, on bool) error {
	cmd := "phpdismod"
	if on {
		cmd = "phpenmod"
	}
	if _, err := m.h.Run(ctx, host.Command{Name: cmd, Args: []string{"-v", v, ext}}); err != nil {
		return err
	}
	if m.sim {
		return SimToggle(m.h, v, ext, on)
	}
	return nil
}

// SimToggle 对模拟器执行 phpenmod 和 phpdismod 所做的：链接或取消链接
// 两个 SAPI 的 conf.d/<priority>-<ext>.ini。
func SimToggle(h host.Host, v, ext string, on bool) error {
	prio := "20"
	if b, err := os.ReadFile(h.Path("/etc/php/" + v + "/mods-available/" + ext + ".ini")); err == nil {
		if m := prioRe.FindSubmatch(b); m != nil {
			prio = string(m[1])
		}
	}
	for _, sapi := range []string{"fpm", "cli"} {
		dir := h.Path("/etc/php/" + v + "/" + sapi + "/conf.d")
		link := dir + "/" + prio + "-" + ext + ".ini"
		if !on {
			if err := os.Remove(link); err != nil && !errors.Is(err, os.ErrNotExist) {
				return err
			}
			continue
		}
		if err := os.MkdirAll(dir, 0o755); err != nil {
			return err
		}
		if _, err := os.Lstat(link); err == nil {
			continue
		}
		if err := os.Symlink("/etc/php/"+v+"/mods-available/"+ext+".ini", link); err != nil {
			return err
		}
	}
	return nil
}

// simExtensions 是 Ubuntu 上全新版本所具有的扩展，及其加载优先级。
var simExtensions = map[string]string{
	"opcache": "10", "pdo": "10", "mysqlnd": "10", "xml": "15",
	"bcmath": "20", "calendar": "20", "ctype": "20", "curl": "20", "dom": "20", "exif": "20", "fileinfo": "20",
	"ftp": "20", "gd": "20", "gettext": "20", "iconv": "20", "intl": "20", "mbstring": "20", "mysqli": "20",
	"pdo_mysql": "20", "pdo_pgsql": "20", "pdo_sqlite": "20", "pgsql": "20", "phar": "20", "posix": "20",
	"readline": "20", "simplexml": "20", "sockets": "20", "sqlite3": "20", "tokenizer": "20", "xmlreader": "20",
	"xmlwriter": "20", "xsl": "20", "zip": "20", "sodium": "20", "shmop": "20", "sysvmsg": "20",
	"redis": "20", "igbinary": "20",
}

// simPHPIni 是面板显示的各项设置在 Ubuntu 的 php.ini（生产）中的取值。
const simPHPIni = `[PHP]
memory_limit = 128M
upload_max_filesize = 2M
post_max_size = 8M
max_execution_time = 30
max_input_time = 60
;max_input_vars = 1000
max_file_uploads = 20
display_errors = Off
expose_php = Off
allow_url_fopen = On
session.gc_maxlifetime = 1440
`

// SeedSimulator 给试运行的 PHP 版本补齐 Ubuntu 软件包会提供的内容：
// php.ini、开启的常用扩展以及 Cpx 的默认值。
func SeedSimulator(h host.Host, versions ...string) error {
	m := NewManager(h)
	for _, v := range versions {
		ini := h.Path("/etc/php/" + v + "/fpm/php.ini")
		if _, err := os.Stat(ini); err == nil {
			continue
		}
		if err := os.MkdirAll(filepath.Dir(ini), 0o755); err != nil {
			return err
		}
		if err := os.WriteFile(ini, []byte(simPHPIni), 0o644); err != nil {
			return err
		}
		mods := h.Path("/etc/php/" + v + "/mods-available")
		if err := os.MkdirAll(mods, 0o755); err != nil {
			return err
		}
		for ext, prio := range simExtensions {
			if err := os.WriteFile(mods+"/"+ext+".ini", []byte("; priority="+prio+"\nextension="+ext+".so\n"), 0o644); err != nil {
				return err
			}
			if err := SimToggle(h, v, ext, true); err != nil {
				return err
			}
		}
		t := txn.New(h)
		if err := m.WriteDefaults(t, v); err != nil {
			return err
		}
	}
	return nil
}
