package security

import (
	"bufio"
	"context"
	"errors"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/files"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 严重级别，按严重程度从高到低。
const (
	SeverityCritical = "critical"
	SeverityHigh     = "high"
	SeverityMedium   = "medium"
	SeverityLow      = "low"
)

// 发现项来自的检查类型。
const (
	CheckMalware    = "malware"    // ClamAV 发现病毒特征
	CheckWebShell   = "webshell"   // PHP 后门特征
	CheckSuspicious = "suspicious" // 值得一看的可疑代码
	CheckWritable   = "writable"   // 服务器上任何人都可修改它
	CheckOwner      = "owner"      // 不属于站点账户
	CheckExposed    = "exposed"    // Web 根目录下的密钥或备份
	CheckOutdated   = "outdated"   // 软件已超出安全支持期
	CheckDebug      = "debug"      // 生产环境中的 Laravel 调试模式
)

// 面板为发现项提供的修复方式。
const (
	FixQuarantine  = "quarantine"  // 移入站点回收站，可恢复
	FixPermissions = "permissions" // 移除其他人的写权限
	FixOwner       = "owner"       // 改为站点账户所有
	FixDeny        = "deny"        // Nginx 拒绝该路径
)

// 单个站点扫描的限制。
const (
	maxEntries   = 300000
	maxContent   = 2 << 20
	perCheckList = 50
)

// 支持的最低版本；更旧的版本会产生“已过时”的发现项。
var (
	// WordPress 仅在近期的分支中修复安全问题。
	wordPressMinimum = []int{6, 6}
	// Laravel 11 的安全支持已于 2026 年 3 月结束。
	laravelMinimum = 12
	// PHP 8.1 已于 2025 年底停止支持。
	phpMinimum = []int{8, 2}
)

// ScanSite 是一个待扫描的站点。
type ScanSite struct {
	Domain     string `json:"domain"`
	User       string `json:"user"`
	PHPVersion string `json:"php_version"`
	// WebRoot 是 Nginx 提供的目录，相对于站点目录
	// （public_html、laravel/current/public）。
	WebRoot string `json:"web_root"`
}

// ScanSpec 列出要扫描的站点。
type ScanSpec struct {
	Sites []ScanSite `json:"sites"`
}

// Finding 表示一个问题。
type Finding struct {
	Check    string `json:"check"`
	Code     string `json:"code"`
	Severity string `json:"severity"`
	// Path 相对于站点目录；空字符串表示目录本身。
	Path string `json:"path"`
	// URL 是访客会请求的路径，适用于 Web 根目录下的文件。
	URL    string   `json:"url,omitempty"`
	Detail string   `json:"detail,omitempty"`
	Fixes  []string `json:"fixes"`
	// Count 是汇总型发现项所代表的条目数。
	Count int `json:"count,omitempty"`
}

// SiteScan 是单个站点的结果。
type SiteScan struct {
	Domain   string    `json:"domain"`
	Files    int       `json:"files"`
	Findings []Finding `json:"findings"`
	Error    string    `json:"error,omitempty"`
	// 当站点的条目数超过扫描数量时，Truncated 会被置位。
	Truncated bool `json:"truncated,omitempty"`
}

// ScanResult 是一次扫描的结果。
type ScanResult struct {
	ClamAV     bool       `json:"clamav"`
	Sites      []SiteScan `json:"sites"`
	StartedAt  time.Time  `json:"started_at"`
	FinishedAt time.Time  `json:"finished_at"`
}

// Scan 依次检查各个站点。无法扫描的站点会记录一个错误；
// 其他站点仍会继续扫描。
func (m *Manager) Scan(ctx context.Context, spec ScanSpec) (ScanResult, error) {
	if len(spec.Sites) == 0 {
		return ScanResult{}, invalid("no sites to scan")
	}
	for _, s := range spec.Sites {
		if err := site.ValidateDomain(s.Domain); err != nil {
			return ScanResult{}, err
		}
		if err := site.ValidateUser(s.User); err != nil {
			return ScanResult{}, err
		}
		if s.WebRoot != "" {
			if err := site.ValidateRelPath(s.WebRoot); err != nil {
				return ScanResult{}, err
			}
		}
	}
	m.scan.Lock()
	defer m.scan.Unlock()
	res := ScanResult{ClamAV: m.clamAvailable(), StartedAt: m.Now().UTC(), Sites: []SiteScan{}}
	for _, s := range spec.Sites {
		if ctx.Err() != nil {
			return res, &OperationError{ctx.Err()}
		}
		res.Sites = append(res.Sites, m.scanSite(ctx, s, res.ClamAV))
	}
	res.FinishedAt = m.Now().UTC()
	return res, nil
}

func (m *Manager) clamAvailable() bool {
	return m.exists("/usr/bin/clamdscan") && m.exists("/run/clamav/clamd.ctl")
}

type walker struct {
	m        *Manager
	ctx      context.Context
	s        ScanSite
	root     string // 站点目录的主机路径
	docroot  string // 相对的 Web 根目录，"public_html"
	uid, gid int
	owners   bool
	skip     string // 除 current 之外的 laravel/releases/<n> 目录
	res      SiteScan
	counts   map[string]int
	apps     []string // Laravel 应用的目录
}

func (m *Manager) scanSite(ctx context.Context, s ScanSite, clam bool) SiteScan {
	w := &walker{m: m, ctx: ctx, s: s, root: m.h.Path(files.SiteDir(s.User, s.Domain)), docroot: s.WebRoot, counts: map[string]int{}}
	w.res = SiteScan{Domain: s.Domain, Findings: []Finding{}}
	if w.docroot == "" {
		w.docroot = site.DefaultWebRoot
	}
	if fi, err := os.Lstat(w.root); err != nil || !fi.IsDir() {
		w.res.Error = "the site folder is missing"
		return w.res
	}
	if u, err := m.h.LookupUser(s.User); err == nil && !m.sim {
		w.uid, w.gid, w.owners = u.UID, u.GID, true
	}
	if target, err := os.Readlink(filepath.Join(w.root, "laravel", "current")); err == nil {
		w.skip = path.Clean(path.Join("laravel", target))
	}
	if err := filepath.WalkDir(w.root, w.visit); err != nil && !errors.Is(err, errStop) {
		w.res.Error = err.Error()
	}
	for _, check := range []string{CheckWritable, CheckOwner} {
		if n := w.counts[check]; n > perCheckList {
			f := Finding{Check: check, Code: check + "-more", Severity: SeverityMedium, Count: n - perCheckList, Fixes: []string{}}
			if check == CheckWritable {
				f.Fixes = []string{FixPermissions}
			} else {
				f.Severity, f.Fixes = SeverityLow, []string{FixOwner}
			}
			w.res.Findings = append(w.res.Findings, f)
		}
	}
	w.laravelChecks()
	if v, ok := parseVersion(s.PHPVersion, 2); ok && less(v, phpMinimum) {
		w.add(Finding{Check: CheckOutdated, Code: "php", Severity: SeverityMedium, Detail: "PHP " + s.PHPVersion, Fixes: []string{}})
	}
	if clam {
		w.clamScan()
	}
	sortFindings(w.res.Findings)
	return w.res
}

var errStop = errors.New("stop")

func (w *walker) rel(p string) string {
	r, err := filepath.Rel(w.root, p)
	if err != nil || r == "." {
		return ""
	}
	return filepath.ToSlash(r)
}

// webPath 返回 rel 位于 Web 根目录下时的 URL，否则为空字符串。
func (w *walker) webPath(rel string) string {
	prefix := w.docroot + "/"
	if w.skip != "" && strings.HasPrefix(w.docroot, "laravel/current/") {
		// Web 根目录经由 current 符号链接，而遍历不会跟随它；
		// 实际到达的是发布目录。
		prefix = w.skip + "/" + strings.TrimPrefix(w.docroot, "laravel/current/") + "/"
	}
	if !strings.HasPrefix(rel, prefix) {
		return ""
	}
	return "/" + strings.TrimPrefix(rel, prefix)
}

func (w *walker) add(f Finding) {
	if f.Fixes == nil {
		f.Fixes = []string{}
	}
	w.res.Findings = append(w.res.Findings, f)
}

func (w *walker) visit(p string, d fs.DirEntry, err error) error {
	if w.ctx.Err() != nil {
		return w.ctx.Err()
	}
	if err != nil {
		return nil // 跳过不可读的条目
	}
	rel := w.rel(p)
	w.res.Files++
	if w.res.Files > maxEntries {
		w.res.Truncated = true
		return errStop
	}
	name := d.Name()
	if d.IsDir() && rel != "" {
		switch {
		case rel == "logs":
			return fs.SkipDir
		case strings.HasPrefix(rel, "laravel/releases/") && strings.Count(rel, "/") == 2 && w.skip != "" && rel != w.skip:
			return fs.SkipDir // 较旧的发布版本：不对外提供
		}
	}
	fi, err := d.Info()
	if err != nil {
		return nil
	}
	symlink := fi.Mode()&fs.ModeSymlink != 0
	if !symlink {
		w.checkMode(rel, fi)
	}
	url := w.webPath(rel)
	if d.IsDir() {
		if name == ".git" {
			if url != "" {
				w.exposed(rel, url, url+"/HEAD", "git", true)
			}
			return fs.SkipDir
		}
		return nil
	}
	if symlink || !fi.Mode().IsRegular() {
		return nil
	}
	if url != "" {
		w.checkExposed(rel, url, name, fi.Size())
	}
	w.checkContent(p, rel, name, fi.Size())
	return nil
}

func (w *walker) checkMode(rel string, fi fs.FileInfo) {
	if fi.Mode().Perm()&0o002 != 0 && fi.Mode()&fs.ModeSticky == 0 {
		w.counts[CheckWritable]++
		if w.counts[CheckWritable] <= perCheckList {
			w.add(Finding{Check: CheckWritable, Code: kindOf(fi), Severity: SeverityMedium, Path: rel, Detail: modeText(fi), Fixes: []string{FixPermissions}})
		}
	}
	if !w.owners {
		return
	}
	if st, ok := fi.Sys().(*syscall.Stat_t); ok && (int(st.Uid) != w.uid) {
		w.counts[CheckOwner]++
		if w.counts[CheckOwner] <= perCheckList {
			w.add(Finding{Check: CheckOwner, Code: kindOf(fi), Severity: SeverityLow, Path: rel, Detail: "uid " + strconv.Itoa(int(st.Uid)), Fixes: []string{FixOwner}})
		}
	}
}

func kindOf(fi fs.FileInfo) string {
	if fi.IsDir() {
		return "dir"
	}
	return "file"
}

func modeText(fi fs.FileInfo) string {
	return "0" + strconv.FormatUint(uint64(fi.Mode().Perm()), 8)
}

var backupExt = regexp.MustCompile(`(?i)(?:\.(?:sql|sql\.gz|sql\.zip|sql\.bz2|dump|zip|tar|tar\.gz|tgz|tar\.bz2|rar|7z|bak|backup|old|orig|save|swp)|~)$`)

func (w *walker) checkExposed(rel, url, name string, size int64) {
	switch {
	case strings.HasPrefix(name, ".env") && name != ".env.example" && name != ".env.sample":
		w.exposed(rel, url, url, "env", true)
	case size > 0 && backupExt.MatchString(name):
		w.exposed(rel, url, url, "backup", false)
	}
}

// exposed 记录 Web 根目录下的敏感文件：Web 服务器确实
// 发送它时更严重。dot 表示 Nginx 默认拒绝它。
func (w *walker) exposed(rel, url, probe, code string, dot bool) {
	served := !dot
	if w.m.Fetch != nil {
		c := w.m.Fetch(w.ctx, w.s.Domain, probe)
		served = c == 200 || c == 206
		if c == 0 {
			served = !dot
		}
	}
	f := Finding{Check: CheckExposed, Code: code, Path: rel, URL: url, Fixes: []string{FixQuarantine}}
	switch {
	case served && code == "backup":
		f.Severity = SeverityHigh
		f.Fixes = []string{FixQuarantine, FixDeny}
	case served:
		f.Severity = SeverityCritical
		f.Fixes = []string{FixQuarantine, FixDeny}
	default:
		f.Severity, f.Detail = SeverityLow, "not served"
	}
	w.add(f)
}

var phpInfoOnly = regexp.MustCompile(`(?is)^\s*<\?php\s+(?:@?phpinfo\s*\(\s*(?:-?\d+|INFO_\w+)?\s*\)\s*;?\s*)+(?:\?>)?\s*$`)

func (w *walker) checkContent(abs, rel, name string, size int64) {
	ext := strings.ToLower(path.Ext(name))
	php, image := phpExtensions[ext], imageExtensions[ext]
	wp := strings.HasSuffix(rel, "wp-includes/version.php")
	laravel := strings.HasSuffix(rel, "vendor/laravel/framework/src/Illuminate/Foundation/Application.php")
	if !php && !image || size > maxContent || size == 0 {
		return
	}
	content, err := readNoFollow(abs, maxContent)
	if err != nil {
		return
	}
	third := strings.Contains("/"+rel, "/vendor/") || strings.Contains("/"+rel, "/node_modules/")
	switch {
	case image:
		if hasPHP(content) {
			w.add(Finding{Check: CheckWebShell, Code: "php-in-image", Severity: SeverityHigh, Path: rel, URL: w.webPath(rel), Fixes: []string{FixQuarantine}})
		}
		return
	case wp:
		w.wordPress(rel, content)
	case laravel:
		w.laravelVersion(rel, content)
	}
	if sig, ok := match(content, third, size); ok {
		check := CheckWebShell
		if !sig.strong {
			check = CheckSuspicious
		}
		w.add(Finding{Check: check, Code: sig.code, Severity: sig.severity, Path: rel, URL: w.webPath(rel), Fixes: []string{FixQuarantine}})
		return
	}
	url := w.webPath(rel)
	if url != "" && size < 512 && phpInfoOnly.Match(content) {
		w.add(Finding{Check: CheckExposed, Code: "phpinfo", Severity: SeverityMedium, Path: rel, URL: url, Fixes: []string{FixQuarantine, FixDeny}})
		return
	}
	if !third && strings.Contains("/"+rel, "/uploads/") {
		w.add(Finding{Check: CheckSuspicious, Code: "php-in-uploads", Severity: SeverityMedium, Path: rel, URL: url, Fixes: []string{FixQuarantine}})
	}
}

// readNoFollow 最多读取文件的 n 个字节，拒绝在遍历看到它
// 之后被替换上去的符号链接。
func readNoFollow(abs string, n int64) ([]byte, error) {
	f, err := os.OpenFile(abs, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	if fi, err := f.Stat(); err != nil || !fi.Mode().IsRegular() {
		return nil, errors.New("not a regular file")
	}
	return io.ReadAll(io.LimitReader(f, n))
}

var (
	wpVersionRe      = regexp.MustCompile(`\$wp_version\s*=\s*'([0-9][0-9.]*)'`)
	laravelVersionRe = regexp.MustCompile(`const\s+VERSION\s*=\s*'([0-9][0-9.]*)'`)
	appDebugRe       = regexp.MustCompile(`(?m)^\s*APP_DEBUG\s*=\s*["']?(true|1|on|yes)["']?\s*$`)
	appEnvRe         = regexp.MustCompile(`(?m)^\s*APP_ENV\s*=\s*["']?([A-Za-z0-9_-]+)`)
)

func (w *walker) wordPress(rel string, content []byte) {
	m := wpVersionRe.FindSubmatch(content)
	if m == nil {
		return
	}
	v, ok := parseVersion(string(m[1]), 2)
	if ok && less(v, wordPressMinimum) {
		w.add(Finding{Check: CheckOutdated, Code: "wordpress", Severity: SeverityHigh, Path: path.Dir(path.Dir(rel)), Detail: "WordPress " + string(m[1]), Fixes: []string{}})
	}
}

func (w *walker) laravelVersion(rel string, content []byte) {
	app := strings.TrimSuffix(rel, "/vendor/laravel/framework/src/Illuminate/Foundation/Application.php")
	if app == rel {
		app = ""
	}
	w.apps = append(w.apps, app)
	m := laravelVersionRe.FindSubmatch(content)
	if m == nil {
		return
	}
	if v, ok := parseVersion(string(m[1]), 1); ok && v[0] < laravelMinimum {
		w.add(Finding{Check: CheckOutdated, Code: "laravel", Severity: SeverityMedium, Path: app, Detail: "Laravel " + string(m[1]), Fixes: []string{}})
	}
}

// laravelChecks 检查每个应用的 .env：调试模式会在
// 每个错误页面上暴露代码、设置和密钥。
func (w *walker) laravelChecks() {
	seen := map[string]bool{}
	for _, app := range w.apps {
		env := path.Join(app, ".env")
		if w.skip != "" && app == w.skip {
			env = "laravel/shared/.env"
		}
		if seen[env] {
			continue
		}
		seen[env] = true
		content, err := readNoFollow(filepath.Join(w.root, filepath.FromSlash(env)), 256<<10)
		if err != nil || !appDebugRe.Match(content) {
			continue
		}
		mode := "production"
		if m := appEnvRe.FindSubmatch(content); m != nil {
			mode = strings.ToLower(string(m[1]))
		}
		if mode == "local" || mode == "development" || mode == "testing" {
			continue
		}
		w.add(Finding{Check: CheckDebug, Code: "app-debug", Severity: SeverityHigh, Path: env, Detail: "APP_ENV=" + mode, Fixes: []string{}})
	}
}

// clamScan 让 ClamAV 守护进程检查整个站点目录。守护进程
// 通过扫描器传入的描述符读取每个文件，因此无需访问该
// 账户的文件。
func (w *walker) clamScan() {
	out, err := w.m.h.Run(w.ctx, host.Command{Name: "nice", Args: []string{"-n", "19", "ionice", "-c", "3",
		"clamdscan", "--fdpass", "--multiscan", "--infected", "--no-summary", "--stdout", files.SiteDir(w.s.User, w.s.Domain)}})
	if err != nil && host.ExitCode(err) != 1 {
		w.res.Error = "ClamAV: " + lastLines(out, 2)
		return
	}
	for _, f := range parseClam(out, w.m.h.Path(files.SiteDir(w.s.User, w.s.Domain)), files.SiteDir(w.s.User, w.s.Domain)) {
		w.addMalware(f)
	}
}

// addMalware 替换关于同一文件的模式发现项。
func (w *walker) addMalware(f Finding) {
	out := w.res.Findings[:0]
	for _, old := range w.res.Findings {
		if old.Path == f.Path && (old.Check == CheckWebShell || old.Check == CheckSuspicious) {
			continue
		}
		out = append(out, old)
	}
	w.res.Findings = append(out, f)
}

var clamLine = regexp.MustCompile(`^(.+): (.+) FOUND$`)

func parseClam(out string, roots ...string) []Finding {
	var res []Finding
	sc := bufio.NewScanner(strings.NewReader(out))
	for sc.Scan() {
		m := clamLine.FindStringSubmatch(strings.TrimSpace(sc.Text()))
		if m == nil {
			continue
		}
		rel := m[1]
		for _, r := range roots {
			if strings.HasPrefix(rel, r+"/") {
				rel = strings.TrimPrefix(rel, r+"/")
				break
			}
		}
		if filepath.IsAbs(rel) {
			continue
		}
		res = append(res, Finding{Check: CheckMalware, Code: "clamav", Severity: SeverityCritical, Path: rel, Detail: m[2], Fixes: []string{FixQuarantine}})
	}
	return res
}

func sortFindings(f []Finding) {
	sort.SliceStable(f, func(i, j int) bool {
		if a, b := rank(f[i].Severity), rank(f[j].Severity); a != b {
			return a > b
		}
		if f[i].Check != f[j].Check {
			return f[i].Check < f[j].Check
		}
		return f[i].Path < f[j].Path
	})
}

func parseVersion(s string, parts int) ([]int, bool) {
	f := strings.Split(s, ".")
	if len(f) < parts {
		return nil, false
	}
	out := make([]int, parts)
	for i := 0; i < parts; i++ {
		n, err := strconv.Atoi(f[i])
		if err != nil {
			return nil, false
		}
		out[i] = n
	}
	return out, true
}

func less(a, b []int) bool {
	for i := range a {
		if i >= len(b) {
			return false
		}
		if a[i] != b[i] {
			return a[i] < b[i]
		}
	}
	return false
}

// --- 上传后的单个文件 ---------------------------------------------------

// FileSpec 指定站点中的一个文件。
type FileSpec struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
	// Paths 相对于站点目录。
	Paths []string `json:"paths"`
}

// ScanFiles 检查单个文件（刚刚通过文件管理器上传的）。
func (m *Manager) ScanFiles(ctx context.Context, spec FileSpec) ([]Finding, error) {
	if err := site.ValidateDomain(spec.Domain); err != nil {
		return nil, err
	}
	if err := site.ValidateUser(spec.User); err != nil {
		return nil, err
	}
	if len(spec.Paths) > 100 {
		return nil, invalid("at most 100 files at a time")
	}
	w := &walker{m: m, ctx: ctx, s: ScanSite{Domain: spec.Domain, User: spec.User}, root: m.h.Path(files.SiteDir(spec.User, spec.Domain)), docroot: site.DefaultWebRoot, counts: map[string]int{}}
	w.res.Findings = []Finding{}
	clam := m.clamAvailable()
	for _, rel := range spec.Paths {
		rel, err := cleanRel(rel)
		if err != nil || rel == "" {
			return nil, invalid("path %q is not valid", rel)
		}
		abs := filepath.Join(w.root, filepath.FromSlash(rel))
		fi, err := os.Lstat(abs)
		if err != nil || !fi.Mode().IsRegular() {
			continue
		}
		w.checkContent(abs, rel, path.Base(rel), fi.Size())
		if clam {
			out, err := m.h.Run(ctx, host.Command{Name: "clamdscan", Args: []string{"--fdpass", "--infected", "--no-summary", "--stdout", files.SiteDir(spec.User, spec.Domain) + "/" + rel}})
			if err == nil || host.ExitCode(err) == 1 {
				for _, f := range parseClam(out, m.h.Path(files.SiteDir(spec.User, spec.Domain)), files.SiteDir(spec.User, spec.Domain)) {
					w.addMalware(f)
				}
			}
		}
	}
	// 这里只统计真正会让文件变得危险的问题。
	out := []Finding{}
	for _, f := range w.res.Findings {
		if f.Check == CheckMalware || f.Check == CheckWebShell || f.Check == CheckSuspicious {
			out = append(out, f)
		}
	}
	sortFindings(out)
	return out, nil
}

func cleanRel(rel string) (string, error) {
	if strings.ContainsRune(rel, 0) || len(rel) > 4096 {
		return "", errors.New("invalid")
	}
	for _, p := range strings.Split(rel, "/") {
		if p == ".." {
			return "", errors.New("invalid")
		}
	}
	return strings.TrimPrefix(path.Clean("/"+rel), "/"), nil
}
