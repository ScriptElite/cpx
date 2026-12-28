package backup

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 站点复制：将站点的文件和数据库复制到同一账户下的另一个站点，用于创建
// 预发布副本、将预发布副本更新到最新，或将其发布回正式站点。面板会先创建
// 目标站点及其数据库；这里负责向其中复制。
//
// 文件由账户打包、由账户解包到目标目录旁边的新文件夹（通过管道调用 tar，
// 与备份的做法相同），在那里适配新站点，然后用两次重命名替换过去，因此
// 目标要么提供旧文件，要么提供新文件。它的 logs 文件夹保持自成一体。
// 适配的含义是：
//
//   - 设置文件（wp-config.php、.env、Joomla 的 configuration.php、PHP
//     数组）换成目标的数据库名和主机名；
//   - 原本指向源文件夹的符号链接改为指向目标文件夹；
//   - 删除 Laravel 的缓存配置（bootstrap/cache/config.php），其中保存着
//     源的数据库和地址。
//
// 每个数据库都通过管道转储并载入对应的数据库；目标数据库用户保留其授权。
// WordPress 副本随后会在其数据库中写入新地址（WP-CLI search-replace）。

// CopySite 是复制的一端。
type CopySite struct {
	Domain     string `json:"domain"`
	User       string `json:"user"`
	PHPVersion string `json:"php_version"`
}

func (s CopySite) ref() SiteRef { return SiteRef{Domain: s.Domain, User: s.User} }

// CopyDatabase 将数据库 From 载入数据库 To。
type CopyDatabase struct {
	Server string `json:"server"`
	From   string `json:"from"`
	To     string `json:"to"`
}

// CopySpec 将一个站点复制到另一个站点。
type CopySpec struct {
	Run   string   `json:"run"`
	From  CopySite `json:"from"`
	To    CopySite `json:"to"`
	Files bool     `json:"files"`
	// Databases 按顺序载入；每个目标数据库都会被替换。
	Databases []CopyDatabase `json:"databases"`
	// Hosts 将源的主机名与目标的主机名配对
	//（"www.example.com"、"staging.example.com"）：在设置文件和 WordPress
	// 中，使用旧名称的地址会换成新名称。
	Hosts [][2]string `json:"hosts"`
	// WordPress 是站点 WordPress 的文件夹，相对于站点目录；没有时为空。
	WordPress string `json:"wordpress"`
	// Public 是复制后的 WordPress 告知搜索引擎的内容："0" 不收录，
	// "1" 欢迎收录，"keep" 保持目标在复制前的设置，空表示沿用源的设置。
	Public string `json:"public"`
	// Staging 是预发布副本为自己保留的内容（邮件、WP-Cron）；nil 表示移除
	// 预发布插件，与将副本发布到其正式站点时相同。
	Staging *laravel.WPStaging `json:"staging"`
}

// CopyNote 是复制本身无法完成的事情。Code 为以下之一：
// db_not_in_config（Subject 为数据库）、config_cache（缓存配置被删除的
// Laravel 应用）、links（有多少链接被改为指向目标）以及
// changed_while_reading。
type CopyNote struct {
	Code    string `json:"code"`
	Subject string `json:"subject"`
}

// CopyResult 说明复制做了哪些事。
type CopyResult struct {
	Bytes  int64      `json:"bytes"`
	Notes  []CopyNote `json:"notes"`
	Millis int64      `json:"ms"`
}

const (
	maxCopyDatabases = 50
	maxCopyHosts     = 20
	// copyMargin 是在复制所需空间之外额外保留的磁盘空间。
	copyMargin = 512 << 20
	// copyWalkLimit 限制为查找链接和设置文件而遍历的文件夹与文件数量。
	copyWalkLimit = 300000
	configDepth   = 6
)

func (s *CopySpec) validate() error {
	if err := validateKey("run", s.Run); err != nil {
		return err
	}
	for _, c := range []CopySite{s.From, s.To} {
		if err := c.ref().validate(); err != nil {
			return err
		}
		if err := site.ValidatePHPVersion(c.PHPVersion); err != nil {
			return invalid("%s", err.Error())
		}
	}
	if s.From.User != s.To.User {
		return invalid("both sites must belong to the same account")
	}
	if s.From.Domain == s.To.Domain {
		return invalid("a site cannot be copied onto itself")
	}
	if !s.Files && len(s.Databases) == 0 {
		return invalid("nothing to copy")
	}
	if len(s.Databases) > maxCopyDatabases {
		return invalid("at most %d databases can be copied at once", maxCopyDatabases)
	}
	seen := map[string]bool{}
	for _, d := range s.Databases {
		for _, n := range []string{d.From, d.To} {
			if err := (database.DatabaseSpec{Server: d.Server, Name: n}).Validate(); err != nil {
				return err
			}
		}
		if d.From == d.To || seen[d.Server+"/"+d.To] {
			return invalid("database %s cannot be loaded twice or from itself", d.To)
		}
		seen[d.Server+"/"+d.To] = true
	}
	if len(s.Hosts) > maxCopyHosts {
		return invalid("at most %d host names are allowed", maxCopyHosts)
	}
	for _, h := range s.Hosts {
		for _, n := range h {
			if err := site.ValidateDomain(n); err != nil {
				return invalid("%s", err.Error())
			}
		}
	}
	if s.WordPress != "" {
		if err := site.ValidateRelPath(s.WordPress); err != nil {
			return invalid("wordpress: %s", err.Error())
		}
	}
	if !slices.Contains([]string{"", "0", "1", "keep"}, s.Public) {
		return invalid("public must be 0, 1, keep or empty")
	}
	return nil
}

// Copy 将站点的文件和数据库复制到同一账户下的另一个站点。它会等待正在进行的
// 备份或恢复结束。
func (m *Manager) Copy(ctx context.Context, spec CopySpec) (res CopyResult, err error) {
	if err := spec.validate(); err != nil {
		return CopyResult{}, err
	}
	src, dst := spec.From.ref(), spec.To.ref()
	for _, s := range []SiteRef{src, dst} {
		if !m.isDir(s.webDir()) {
			return CopyResult{}, invalid("site %s does not exist", s.Domain)
		}
	}
	release, err := m.acquire(ctx)
	if err != nil {
		return CopyResult{}, err
	}
	defer release()
	ctx, cancel := context.WithTimeout(ctx, opTimeout)
	defer cancel()
	log, closeLog := m.logger(spec.Run)
	defer closeLog()
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "The copy stopped: %s", err))
			err = opError(err)
		}
	}()
	start := time.Now()
	res.Notes = []CopyNote{}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Copy started: %s → %s", src.Domain, dst.Domain))

	var wp *laravel.App
	if spec.WordPress != "" && m.laravel != nil {
		wp = &laravel.App{Target: laravel.Target{Domain: dst.Domain, User: dst.User, PHPVersion: spec.To.PHPVersion}, Path: spec.WordPress}
	}
	public := spec.Public
	if public == "keep" {
		// 目标在数据库被替换前当前告知搜索引擎的设置；尚无 WordPress 的
		// 目标则沿用源的设置。
		public = ""
		if wp != nil && m.exists(dst.webDir()+"/"+spec.WordPress+"/wp-includes/version.php") {
			if v, err := m.laravel.WPOption(ctx, *wp, "blog_public"); err == nil && (v == "0" || v == "1") {
				public = v
			}
		}
	}

	if spec.Files {
		notes, size, err := m.copyFiles(ctx, spec, log)
		if err != nil {
			return CopyResult{}, fmt.Errorf("files: %w", err)
		}
		res.Notes, res.Bytes = append(res.Notes, notes...), size
	}
	for _, d := range spec.Databases {
		fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Copying database: %s → %s", d.From, d.To))
		if err := m.copyDatabase(ctx, d, dst.Domain); err != nil {
			return CopyResult{}, fmt.Errorf("database %s: %w", d.From, err)
		}
	}
	if wp != nil && m.exists(dst.webDir()+"/"+spec.WordPress+"/wp-includes/version.php") {
		fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Fitting WordPress to its new address"))
		if err := m.laravel.WPMove(ctx, laravel.WPMoveSpec{App: *wp, Replace: spec.Hosts, Public: public}, log); err != nil {
			return CopyResult{}, fmt.Errorf("wordpress: %w", err)
		}
		on, err := m.laravel.WordPressStaging(ctx, laravel.WPStagingSpec{App: *wp, Staging: spec.Staging})
		if err != nil {
			return CopyResult{}, fmt.Errorf("wordpress: %w", err)
		}
		if on {
			var what []string
			if spec.Staging.Mail {
				what = append(what, i18n.T(ctx, "e-mail is not sent"))
			}
			if spec.Staging.Cron {
				what = append(what, i18n.T(ctx, "scheduled tasks (WP-Cron) do not run"))
			}
			fmt.Fprintln(log, "  "+i18n.T(ctx, "Staging copy: %s", strings.Join(what, ", ")))
		}
	}
	res.Millis = time.Since(start).Milliseconds()
	fmt.Fprintln(log, "✓ "+i18n.T(ctx, "The copy is finished."))
	return res, nil
}

// copyDatabase 通过管道将一个数据库转储到另一个数据库。
func (m *Manager) copyDatabase(ctx context.Context, d CopyDatabase, site string) error {
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		err := m.db.Dump(ctx, d.Server, d.From, pw)
		pw.CloseWithError(err)
		done <- err
	}()
	err := m.db.Load(ctx, d.Server, d.To, site, pr)
	pr.CloseWithError(errors.New("the load stopped"))
	if dumpErr := <-done; dumpErr != nil && err == nil {
		err = dumpErr
	}
	return err
}

// copyFiles 将源文件夹的副本（不含其 logs）放到目标的位置。它返回提示信息
// 和复制的字节数。
func (m *Manager) copyFiles(ctx context.Context, spec CopySpec, log io.Writer) ([]CopyNote, int64, error) {
	user := spec.To.User
	srcDir, dstDir := spec.From.ref().webDir(), spec.To.ref().webDir()
	parent, base := filepath.Dir(dstDir), filepath.Base(dstDir)
	next, old := parent+"/."+base+".cpx-copy", parent+"/."+base+".cpx-old"
	rm := func(p string) error {
		_, err := m.h.Run(context.WithoutCancel(ctx), host.AsUser(user, host.Command{Name: "rm", Args: []string{"-rf", "--one-file-system", p}}))
		return err
	}
	for _, p := range []string{next, old} {
		if m.exists(p) {
			if err := rm(p); err != nil {
				return nil, 0, fmt.Errorf("removing %s failed", p)
			}
		}
	}
	size := treeSize(m.h.Path(srcDir), "logs")
	if free := freeSpace(m.h.Path(parent)); free > 0 && free < size+copyMargin {
		return nil, 0, errors.New(i18n.T(ctx, "not enough disk space: the copy needs %s, %s is free", humanSize(size+copyMargin), humanSize(free)))
	}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Copying files (%s)", humanSize(size)))
	if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "mkdir", Args: []string{"-p", next}})); err != nil {
		return nil, 0, fmt.Errorf("creating %s failed", next)
	}
	var notes []CopyNote
	warn, err := m.pipeTree(ctx, user, srcDir, next)
	if err != nil {
		_ = rm(next)
		return nil, 0, err
	}
	if warn != "" {
		notes = append(notes, CopyNote{Code: "changed_while_reading", Subject: warn})
	}
	fitted, err := m.fitCopy(ctx, spec, next, log)
	if err != nil {
		_ = rm(next)
		return nil, 0, err
	}
	notes = append(notes, fitted...)

	// 目标保留自己的 logs：PHP 会继续写入原来的位置。
	if m.isDir(dstDir + "/logs") {
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "mv", Args: []string{"-T", dstDir + "/logs", next + "/logs"}})); err != nil {
			_ = rm(next)
			return nil, 0, errors.New("moving the logs folder failed")
		}
	} else if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "mkdir", Args: []string{"-p", next + "/logs"}})); err != nil {
		_ = rm(next)
		return nil, 0, errors.New("creating the logs folder failed")
	}
	if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "mv", Args: []string{"-T", dstDir, old}})); err != nil {
		_, _ = m.h.Run(context.WithoutCancel(ctx), host.AsUser(user, host.Command{Name: "mv", Args: []string{"-T", next + "/logs", dstDir + "/logs"}}))
		_ = rm(next)
		return nil, 0, errors.New("moving the target's files aside failed")
	}
	if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "mv", Args: []string{"-T", next, dstDir}})); err != nil {
		_, _ = m.h.Run(context.WithoutCancel(ctx), host.AsUser(user, host.Command{Name: "mv", Args: []string{"-T", old, dstDir}}))
		_, _ = m.h.Run(context.WithoutCancel(ctx), host.AsUser(user, host.Command{Name: "mv", Args: []string{"-T", next + "/logs", dstDir + "/logs"}}))
		_ = rm(next)
		return nil, 0, errors.New("putting the copied files in place failed")
	}
	_ = rm(old)
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Files put in place"))
	return notes, size, nil
}

// pipeTree 以 user 身份打包 src（不含其 logs 文件夹），并以 user 身份解包到
// dir。若读取过程中文件发生变化，则设置 warn。
func (m *Manager) pipeTree(ctx context.Context, user, src, dir string) (warn string, err error) {
	pr, pw := io.Pipe()
	type packed struct {
		out string
		err error
	}
	done := make(chan packed, 1)
	go func() {
		c := m.slow(host.AsUser(user, host.Command{Name: "tar", Args: []string{"-cf", "-", "--one-file-system", "--exclude=./logs", "-C", src, "."}, Stdout: pw}))
		out, err := m.h.Run(ctx, c)
		pw.CloseWithError(err)
		done <- packed{out, err}
	}()
	c := m.slow(host.AsUser(user, host.Command{Name: "tar", Args: []string{"-xpf", "-", "--no-same-owner", "--delay-directory-restore", "-C", dir}, Input: pr}))
	out, err := m.h.Run(ctx, c)
	pr.CloseWithError(errors.New("unpacking stopped"))
	p := <-done
	if p.err != nil {
		if host.ExitCode(p.err) != 1 {
			return "", fmt.Errorf("packing the files failed: %s", firstLine(p.out))
		}
		warn = firstLine(p.out)
	}
	if err != nil {
		return "", fmt.Errorf("unpacking the files failed: %s", firstLine(out))
	}
	return warn, nil
}

// treeSize 累加 dir 下普通文件的大小，跳过顶层文件夹 skip。root 只读取
// 元数据。
func treeSize(dir, skip string) int64 {
	var n int64
	_ = filepath.WalkDir(dir, func(p string, e fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		if e.IsDir() && p == filepath.Join(dir, skip) {
			return filepath.SkipDir
		}
		if e.Type().IsRegular() {
			if fi, err := e.Info(); err == nil {
				n += fi.Size()
			}
		}
		return nil
	})
	return n
}

// skipFit 是其中的文件绝不会作为站点设置文件的文件夹。
var skipFit = map[string]bool{"node_modules": true, "vendor": true, ".git": true, "uploads": true, "cache": true, "storage": true}

// fitCopy 让 dir 中解包好的副本适配目标站点：链接、设置文件和 Laravel 的
// 缓存配置。
func (m *Manager) fitCopy(ctx context.Context, spec CopySpec, dir string, log io.Writer) ([]CopyNote, error) {
	user := spec.To.User
	srcDir, dstDir := spec.From.ref().webDir(), spec.To.ref().webDir()
	var links, configs, laravelApps []string
	seen := 0
	root := m.h.Path(dir)
	err := filepath.WalkDir(root, func(p string, e fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		if seen++; seen > copyWalkLimit {
			return filepath.SkipAll
		}
		rel, _ := filepath.Rel(root, p)
		depth := strings.Count(rel, string(filepath.Separator))
		switch {
		case e.Type()&fs.ModeSymlink != 0:
			if target, err := os.Readlink(p); err == nil && (target == srcDir || strings.HasPrefix(target, srcDir+"/")) {
				links = append(links, rel)
			}
		case e.IsDir():
			if rel != "." && skipFit[e.Name()] {
				return filepath.SkipDir
			}
		case e.Type().IsRegular() && depth < configDepth:
			if configNames[e.Name()] {
				configs = append(configs, rel)
			}
			if e.Name() == "artisan" {
				laravelApps = append(laravelApps, filepath.Dir(rel))
			}
		}
		return nil
	})
	if err != nil {
		return nil, err
	}

	var notes []CopyNote
	for _, rel := range links {
		target, _ := os.Readlink(filepath.Join(root, rel))
		abs := dir + "/" + rel
		next := dstDir + strings.TrimPrefix(target, srcDir)
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "rm", Args: []string{"-f", abs}})); err != nil {
			return nil, fmt.Errorf("replacing the link %s failed", rel)
		}
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "ln", Args: []string{"-s", next, abs}})); err != nil {
			return nil, fmt.Errorf("replacing the link %s failed", rel)
		}
	}
	if len(links) > 0 {
		notes = append(notes, CopyNote{Code: "links", Subject: fmt.Sprint(len(links))})
	}

	names := map[string]string{}
	for _, d := range spec.Databases {
		names[d.From] = d.To
	}
	used := map[string]bool{}
	for _, rel := range configs {
		abs := dir + "/" + rel
		if fi, err := os.Lstat(m.h.Path(abs)); err != nil || fi.Size() > configLimit {
			continue
		}
		var buf bytes.Buffer
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "cat", Args: []string{abs}, Stdout: &buf})); err != nil {
			continue
		}
		out, hits := fitConfig(buf.Bytes(), names, spec.Hosts)
		for _, n := range hits {
			used[n] = true
		}
		if bytes.Equal(out, buf.Bytes()) {
			continue
		}
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "dd", Args: []string{"of=" + abs, "status=none"}, Stdin: out})); err != nil {
			return nil, fmt.Errorf("writing %s failed", rel)
		}
		fmt.Fprintf(log, "  %s\n", i18n.T(ctx, "%s fitted to the new site", rel))
	}
	for _, d := range spec.Databases {
		if !used[d.From] {
			notes = append(notes, CopyNote{Code: "db_not_in_config", Subject: d.From})
		}
	}
	for _, app := range laravelApps {
		cached := dir + "/" + app + "/bootstrap/cache/config.php"
		if app == "." {
			cached = dir + "/bootstrap/cache/config.php"
		}
		if !m.exists(cached) {
			continue
		}
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "rm", Args: []string{"-f", cached}})); err != nil {
			return nil, fmt.Errorf("removing %s failed", cached)
		}
		notes = append(notes, CopyNote{Code: "config_cache", Subject: app})
	}
	return notes, nil
}

// dbNameRes 用于在设置文件中查找数据库名：WordPress 和 OpenCart 常量、
// .env、Joomla、PHP 数组（Drupal、Magento、PrestaShop）、PHP 变量以及
// PDO DSN。值位于第二个分组。
var dbNameRes = []*regexp.Regexp{
	regexp.MustCompile(`(define\(\s*['"](?:DB_NAME|DB_DATABASE)['"]\s*,\s*['"])([^'"]+)(['"])`),
	regexp.MustCompile(`(?m)(^\s*DB_DATABASE\s*=\s*["']?)([A-Za-z0-9_$-]+)(["']?)`),
	regexp.MustCompile(`(public\s+\$db\s*=\s*['"])([^'"]+)(['"])`),
	regexp.MustCompile(`(['"](?:database|dbname|db_name|DB_NAME|DB_DATABASE)['"]\s*=>\s*['"])([^'"]+)(['"])`),
	regexp.MustCompile(`(\$(?:db_?name|database|DB_NAME)\s*=\s*['"])([^'"]+)(['"])`),
	regexp.MustCompile(`(dbname=)([A-Za-z0-9_$-]+)()`),
}

// fitConfig 将目标的数据库名和主机名写入设置文件。它返回新内容以及其中
// 找到的源数据库。
func fitConfig(b []byte, names map[string]string, hosts [][2]string) ([]byte, []string) {
	var hits []string
	for _, re := range dbNameRes {
		b = re.ReplaceAllFunc(b, func(m []byte) []byte {
			sub := re.FindSubmatch(m)
			to, ok := names[string(sub[2])]
			if !ok {
				return m
			}
			hits = append(hits, string(sub[2]))
			return append(append(append([]byte{}, sub[1]...), to...), sub[3]...)
		})
	}
	for _, h := range hosts {
		b = replaceHost(b, h[0], h[1])
	}
	return b, hits
}

// replaceHost 仅当 from 是完整主机名时，才将 ://from（以及 :\/\/from）
// 替换为 ://to：://example.com 会被替换，://example.com 不会。
func replaceHost(b []byte, from, to string) []byte {
	if from == to {
		return b
	}
	for _, sep := range []string{"://", `:\/\/`} {
		old := []byte(sep + from)
		var out []byte
		rest := b
		for {
			i := bytes.Index(rest, old)
			if i < 0 {
				out = append(out, rest...)
				break
			}
			end := i + len(old)
			if end < len(rest) && isHostByte(rest[end]) {
				out = append(out, rest[:end]...)
			} else {
				out = append(append(out, rest[:i]...), sep+to...)
			}
			rest = rest[end:]
		}
		b = out
	}
	return b
}

func isHostByte(c byte) bool {
	return c == '.' || c == '-' || c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || c >= '0' && c <= '9'
}
