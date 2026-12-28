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
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cron"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 域名改名：站点在同一账户下迁移到另一个域名（site.Manager.Rename 会移动
// 其文件夹和 Web 服务器文件）。这里在备份名额内进行，因此迁移期间不会有
// 备份、恢复或复制去读取该站点：
//
//   - 站点的队列 worker、调度器、进程和 Redis 停止（面板会在新名称下
//     重新启动它们）；
//   - 站点的 Laravel 运行记录、日志和备份、Git 状态、WordPress 恢复点、
//     Redis 数据和任务历史都随新名称迁移；
//   - 站点的增量备份状态被丢弃，因此在新名称下进行的下一次备份是完整
//     备份（面板按名称串联归档）；
//   - 设置文件（.env、wp-config.php、config.php 等）换成新地址
//    （https://old → https://new）和新文件夹路径；
//   - Laravel 应用的缓存配置会被重新生成；
//   - WordPress 会在其数据库中写入新地址（search-replace）。
//
// 某一步失败时一切都会还原，包括设置文件和 WordPress 数据库。

// RenameSpec 是 site.rename 的请求。
type RenameSpec struct {
	Run  string `json:"run"`
	From string `json:"from"`
	// Site 是站点在新名称下的 site.apply 规格。
	Site site.Spec `json:"site"`
	// Hosts 将旧主机名与新主机名配对（"www.old.com"、
	// "www.new.com"），最长的在前。
	Hosts [][2]string `json:"hosts"`
	// WordPress 是站点 WordPress 的文件夹，相对于站点目录；没有时为空。
	WordPress string `json:"wordpress"`
}

// RenameResult 说明改名做了哪些事。Notes 使用 CopyNote 的代码：
// configs（Subject 为被改动的文件）、config_cache（缓存配置被重新生成的
// 应用）、config_cache_removed（缓存无法生成因而被删除的应用）、
// links（现在指向新文件夹的链接数量）以及 wordpress。
type RenameResult struct {
	site.RenameResult
	Notes  []CopyNote `json:"notes"`
	Millis int64      `json:"ms"`
}

func (s *RenameSpec) validate() error {
	if err := validateKey("run", s.Run); err != nil {
		return err
	}
	if err := site.ValidateDomain(s.From); err != nil {
		return invalid("%s", err.Error())
	}
	if err := site.ValidateDomain(s.Site.Domain); err != nil {
		return invalid("%s", err.Error())
	}
	if err := site.ValidateUser(s.Site.User); err != nil {
		return invalid("%s", err.Error())
	}
	if err := site.ValidatePHPVersion(s.Site.PHPVersion); err != nil {
		return invalid("%s", err.Error())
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
	return nil
}

// Rename 将站点迁移到其新域名。它会等待正在进行的备份、恢复或复制结束。
func (m *Manager) Rename(ctx context.Context, spec RenameSpec) (res RenameResult, err error) {
	if err := spec.validate(); err != nil {
		return RenameResult{}, err
	}
	if m.Sites == nil {
		return RenameResult{}, errors.New("renaming sites is not available")
	}
	release, err := m.acquire(ctx)
	if err != nil {
		return RenameResult{}, err
	}
	defer release()
	ctx, cancel := context.WithTimeout(ctx, opTimeout)
	defer cancel()
	log, closeLog := m.logger(spec.Run)
	defer closeLog()
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "The domain could not be changed; everything was put back: %s", err))
			err = opError(err)
		}
	}()
	start := time.Now()
	from, to, user := spec.From, spec.Site.Domain, spec.Site.User
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Changing the domain: %s → %s", from, to))
	res.Notes = []CopyNote{}

	r := site.RenameSpec{
		From:   from,
		Site:   spec.Site,
		Remove: []string{cron.CronFile(from)},
		Before: func(ctx context.Context) ([][2]string, error) {
			fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Stopping the queue workers, the scheduler and Redis"))
			moves := laravel.RenamePaths(from, to)
			if m.laravel != nil {
				if err := m.laravel.StopForRename(ctx, from); err != nil {
					return nil, fmt.Errorf("stopping the queue workers failed: %w", err)
				}
			}
			if m.StopRedis != nil {
				mv, err := m.StopRedis(ctx, from, to)
				if err != nil {
					return nil, fmt.Errorf("stopping Redis failed: %w", err)
				}
				moves = append(moves, mv...)
			}
			moves = append(moves, [2]string{cron.SitesDir(user, from), cron.SitesDir(user, to)})
			// 面板会在新名称下重新写入任务。
			if err := os.Remove(m.h.Path(cron.StateFile(from))); err != nil && !errors.Is(err, os.ErrNotExist) {
				return nil, err
			}
			// 归档按名称串联：下一个归档从头开始。
			snars, _ := filepath.Glob(m.h.Path(stateDir + "/" + from + ".*.snar"))
			for _, f := range snars {
				_ = os.Remove(f)
			}
			fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Moving the folder: %s → %s", "~/web/"+from, "~/web/"+to))
			return moves, nil
		},
		Fit: func(ctx context.Context) (func(context.Context), error) {
			undo, notes, err := m.fitRename(ctx, spec, log)
			res.Notes = append(res.Notes, notes...)
			return undo, err
		},
	}
	renamed, err := m.Sites.Rename(ctx, r)
	if err != nil {
		return RenameResult{}, err
	}
	res.RenameResult = renamed
	if renamed.Links > 0 {
		res.Notes = append(res.Notes, CopyNote{Code: "links", Subject: fmt.Sprint(renamed.Links)})
	}
	res.Millis = time.Since(start).Milliseconds()
	fmt.Fprintln(log, "✓ "+i18n.T(ctx, "The site now opens as %s.", to))
	return res, nil
}

// fitRename 让已移到新文件夹的站点文件适配新名称。返回的 undo 用于将文件
// 和 WordPress 数据库还原。
func (m *Manager) fitRename(ctx context.Context, spec RenameSpec, log io.Writer) (undo func(context.Context), notes []CopyNote, err error) {
	user := spec.Site.User
	oldDir := "/home/" + user + "/web/" + spec.From
	dir := "/home/" + user + "/web/" + spec.Site.Domain
	write := func(ctx context.Context, abs string, b []byte) error {
		_, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "dd", Args: []string{"of=" + abs, "status=none"}, Stdin: b}))
		return err
	}
	type saved struct {
		abs string
		b   []byte
	}
	var files []saved
	wpMoved := false
	var wp laravel.App
	undo = func(ctx context.Context) {
		if wpMoved {
			back := make([][2]string, 0, len(spec.Hosts))
			for _, h := range spec.Hosts {
				back = append(back, [2]string{h[1], h[0]})
			}
			_ = m.laravel.WPMove(ctx, laravel.WPMoveSpec{App: wp, Replace: back}, io.Discard)
		}
		for i := len(files) - 1; i >= 0; i-- {
			_ = write(ctx, files[i].abs, files[i].b)
		}
	}
	defer func() {
		if err != nil {
			undo(context.WithoutCancel(ctx))
		}
	}()

	var configs, apps []string
	seen := 0
	root := m.h.Path(dir)
	_ = filepath.WalkDir(root, func(p string, e fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		if seen++; seen > copyWalkLimit {
			return filepath.SkipAll
		}
		rel, _ := filepath.Rel(root, p)
		depth := strings.Count(rel, string(filepath.Separator))
		switch {
		case e.IsDir():
			if rel != "." && (skipFit[e.Name()] || rel == "logs") {
				return filepath.SkipDir
			}
		case e.Type().IsRegular() && depth < configDepth:
			if configNames[e.Name()] {
				configs = append(configs, rel)
			}
			if e.Name() == "artisan" {
				apps = append(apps, filepath.Dir(rel))
			}
		}
		return nil
	})

	read := func(abs string) ([]byte, bool) {
		if fi, err := os.Lstat(m.h.Path(abs)); err != nil || !fi.Mode().IsRegular() || fi.Size() > configLimit {
			return nil, false
		}
		var buf bytes.Buffer
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "cat", Args: []string{abs}, Stdout: &buf})); err != nil {
			return nil, false
		}
		return buf.Bytes(), true
	}
	var changed []string
	for _, rel := range configs {
		abs := dir + "/" + rel
		b, ok := read(abs)
		if !ok {
			continue
		}
		out, _ := fitConfig(b, nil, spec.Hosts)
		out = replacePath(out, oldDir, dir)
		if bytes.Equal(out, b) {
			continue
		}
		files = append(files, saved{abs, b})
		if err := write(ctx, abs, out); err != nil {
			return nil, nil, fmt.Errorf("writing %s failed", rel)
		}
		changed = append(changed, rel)
		fmt.Fprintf(log, "  %s\n", i18n.T(ctx, "%s fitted to the new address", rel))
	}
	if len(changed) > 0 {
		notes = append(notes, CopyNote{Code: "configs", Subject: strings.Join(changed, ", ")})
	}

	// Laravel 将其配置（包括其中的地址）保存在一个缓存文件中；
	// 该文件会根据新的 .env 重新生成。
	for _, app := range apps {
		appDir := dir
		if app != "." {
			appDir = dir + "/" + app
		}
		cached := appDir + "/bootstrap/cache/config.php"
		b, ok := read(cached)
		if !ok {
			continue
		}
		files = append(files, saved{cached, b})
		fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Rebuilding the Laravel configuration cache: %s", app))
		target := laravel.Target{Domain: spec.Site.Domain, User: user, PHPVersion: spec.Site.PHPVersion}
		if m.laravel != nil {
			if _, err := m.laravel.Artisan(ctx, target, appDir, "config:cache"); err == nil {
				notes = append(notes, CopyNote{Code: "config_cache", Subject: app})
				continue
			}
		}
		// 没有缓存时 Laravel 会自行读取 .env。
		if _, err := m.h.Run(ctx, host.AsUser(user, host.Command{Name: "rm", Args: []string{"-f", cached}})); err != nil {
			return nil, nil, fmt.Errorf("removing %s failed", cached)
		}
		notes = append(notes, CopyNote{Code: "config_cache_removed", Subject: app})
	}

	if spec.WordPress != "" && m.laravel != nil && m.exists(dir+"/"+spec.WordPress+"/wp-includes/version.php") {
		wp = laravel.App{Target: laravel.Target{Domain: spec.Site.Domain, User: user, PHPVersion: spec.Site.PHPVersion}, Path: spec.WordPress}
		if b, ok := read(dir + "/" + spec.WordPress + "/wp-config.php"); ok {
			files = append(files, saved{dir + "/" + spec.WordPress + "/wp-config.php", b})
		}
		fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Fitting WordPress to its new address"))
		wpMoved = true
		if err := m.laravel.WPMove(ctx, laravel.WPMoveSpec{App: wp, Replace: spec.Hosts}, log); err != nil {
			return nil, nil, fmt.Errorf("wordpress: %w", err)
		}
		notes = append(notes, CopyNote{Code: "wordpress", Subject: spec.WordPress})
	}
	return undo, notes, nil
}

// replacePath 仅当 from 是完整的文件夹名时，才把文件夹路径 from 替换为 to：
// /home/u/web/old.com/x 会被替换，/home/u/web/old.com 不会。
func replacePath(b []byte, from, to string) []byte {
	if from == to {
		return b
	}
	old := []byte(from)
	var out []byte
	rest := b
	for {
		i := bytes.Index(rest, old)
		if i < 0 {
			return append(out, rest...)
		}
		end := i + len(old)
		if end < len(rest) && isHostByte(rest[end]) {
			out = append(out, rest[:end]...)
		} else {
			out = append(append(out, rest[:i]...), to...)
		}
		rest = rest[end:]
	}
}
