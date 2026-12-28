package site

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 重命名站点（Rename domain）：站点保留其账户、文件、数据库和设置，
// 所有以其域名命名的内容都会跟随新名称：
//
//   - 其文件夹 /home/<user>/web/<old> 变为 /home/<user>/web/<new>，
//     旧路径保留为指向它的链接，因此写入设置文件、crontab 或脚本中的
//     路径仍可正常工作；
//   - 账户主目录中指向旧文件夹的链接（Laravel 的 storage 链接、
//     cPanel 的 public_html）改为指向新文件夹；
//   - 其 Nginx 日志、WAF 和受保护文件夹片段以及错误页随之移动，
//     片段会按新位置改写；
//   - agent 其他部分的文件（Laravel 运行日志与备份、Redis 数据、
//     任务历史）按调用方的说明移动；
//   - 旧名称的 Nginx、Apache 和 PHP-FPM 文件被移除，新名称的文件被
//     写入，Web 服务器通过一次重载完成切换。
//
// 文件夹在同一文件系统上重命名，因此不会复制任何内容，也不会有文件
// 改变所有者或权限。任何步骤失败都会还原所有内容，站点继续以旧名称
// 正常应答。

// RenameSpec 把账户下的站点从一个域名迁移到另一个。
type RenameSpec struct {
	// From 是站点当前的域名。
	From string
	// Site 是新名称下的站点；Site.Domain 是新域名。
	Site Spec
	// Before 在请求通过检查之后、任何内容移动之前运行。它会停止以旧名称
	// 运行的东西（队列工作进程、Redis），并返回更多要随站点移动的
	// [旧, 新] 路径。
	Before func(ctx context.Context) ([][2]string, error)
	// Remove 是旧名称下要被移除的受管文件（其 crontab）；
	// 重命名失败时它们会被恢复。
	Remove []string
	// Fit 在文件已位于新名称下、Web 服务器切换之前运行
	//（设置文件中的地址）。它返回撤销方式，供后续步骤失败时使用。
	Fit func(ctx context.Context) (func(context.Context), error)
}

// RenameResult 描述重命名后的站点。
type RenameResult struct {
	Result
	// Links 是账户主目录中现在指向新文件夹的链接数量。
	Links int `json:"links"`
}

// Rename 把站点迁移到新域名（见上方的包注释）。
func (m *Manager) Rename(ctx context.Context, r RenameSpec) (res RenameResult, err error) {
	if err := ValidateDomain(r.From); err != nil {
		return res, err
	}
	if err := r.Site.validate(); err != nil {
		return res, err
	}
	if r.From == r.Site.Domain {
		return res, invalid("the site is already called %s", r.From)
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	u, err := m.h.LookupUser(r.Site.User)
	if err != nil {
		return res, invalid("site user %s: %v", r.Site.User, err)
	}
	if u.UID == 0 || filepath.Clean(u.Home) != "/home/"+r.Site.User {
		return res, invalid("%s is not a site user", r.Site.User)
	}
	old := layout(r.From, r.Site.User, r.Site.PHPVersion, "")
	next := layout(r.Site.Domain, r.Site.User, r.Site.PHPVersion, "")
	if fi, err := os.Lstat(m.h.Path(old.siteDir)); err != nil || !fi.IsDir() {
		return res, invalid("the site folder %s is missing", old.siteDir)
	}
	if _, err := os.Lstat(m.h.Path(next.siteDir)); err == nil && !m.isRenameLink(next.siteDir) {
		return res, invalid("%s already exists; move it away first", next.siteDir)
	}
	for _, p := range []string{next.nginxAvail, apacheAvail(r.Site.Domain), next.logDir, ExtraDir(r.Site.Domain)} {
		if m.exists(p) {
			return res, invalid("%s is already set up on this server (%s exists)", r.Site.Domain, p)
		}
	}
	versions, err := m.PHPVersions()
	if err != nil {
		return res, &OperationError{err}
	}
	if !contains(versions, r.Site.PHPVersion) {
		return res, invalid("PHP %s is not installed", r.Site.PHPVersion)
	}
	apache := r.Site.WebServer == WebApache || m.exists(apacheAvail(r.From))

	t := txn.New(m.h)
	switched := false
	defer func() {
		if err == nil {
			return
		}
		if rbErr := t.Rollback(context.WithoutCancel(ctx)); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		// Web 服务器可能已在不含旧名称的情况下重载；
		// 文件恢复后它就能再次提供该站点。
		if switched {
			m.reload(context.WithoutCancel(ctx), r.Site.PHPVersion, apache)
		}
		var v *ValidationError
		if !errors.As(err, &v) {
			err = &OperationError{err}
		}
	}()

	var extra [][2]string
	if r.Before != nil {
		if extra, err = r.Before(ctx); err != nil {
			return res, err
		}
	}
	if err := m.dropRenameLink(t, next.siteDir); err != nil {
		return res, err
	}
	moves := append([][2]string{
		{old.siteDir, next.siteDir},
		{old.logDir, next.logDir},
		{ExtraDir(r.From), ExtraDir(r.Site.Domain)},
		{ErrorPagesRoot + "/" + r.From, ErrorPagesRoot + "/" + r.Site.Domain},
	}, extra...)
	for _, mv := range moves {
		if err := m.move(t, mv[0], mv[1]); err != nil {
			return res, err
		}
	}
	// 旧路径指向新文件夹。该链接是相对链接，因此在 SFTP 和 SSH
	// 受限环境中也能正常工作。
	link := m.h.Path(old.siteDir)
	if err := os.Symlink(r.Site.Domain, link); err != nil {
		return res, err
	}
	t.OnUndo(func(context.Context) error { return os.Remove(link) })
	if err := m.h.Chown(link, u.UID, u.GID); err != nil {
		return res, err
	}
	// 片段中写有各自的文件夹（WAF 规则、密码文件）。
	if err := m.rewriteTree(t, ExtraDir(r.Site.Domain), ExtraDir(r.From)+"/", ExtraDir(r.Site.Domain)+"/"); err != nil {
		return res, err
	}
	if res.Links, err = m.retargetLinks(t, old.home, old.siteDir, next.siteDir); err != nil {
		return res, err
	}
	// 页面缓存会在新名称下重建。
	if err := os.RemoveAll(m.h.Path(CacheDir(r.From))); err != nil {
		return res, err
	}
	if r.Fit != nil {
		undo, err := r.Fit(ctx)
		if err != nil {
			return res, err
		}
		if undo != nil {
			t.OnUndo(func(ctx context.Context) error { undo(ctx); return nil })
		}
	}

	// 旧名称的 Web 服务器文件被移除；新名称的文件在同一次
	// 重载中写入。
	if err := t.Unlink(old.nginxEnabled); err != nil {
		return res, err
	}
	if err := t.RemoveFile(old.nginxAvail); err != nil {
		return res, err
	}
	if err := m.removeApacheSite(t, r.From); err != nil {
		return res, err
	}
	for _, v := range versions {
		if err := t.RemoveFile(fpmPool(v, r.From)); err != nil {
			return res, err
		}
	}
	for _, p := range append([]string{maintenancePage(r.From), suspendedPage(r.From)}, r.Remove...) {
		if err := t.RemoveFile(p); err != nil {
			return res, err
		}
	}
	switched = true
	applied, err := m.apply(ctx, r.Site)
	if err != nil {
		return res, err
	}
	res.Result = applied
	return res, nil
}

// reload 重载 PHP-FPM、Apache 和 Nginx，用于还原一次重命名。
func (m *Manager) reload(ctx context.Context, php string, apache bool) {
	units := []string{"php" + php + "-fpm"}
	if apache && m.exists("/usr/sbin/apache2") {
		units = append(units, "apache2")
	}
	for _, u := range append(units, "nginx") {
		_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", u}})
	}
}

// move 作为 t 的一部分把 from 重命名为 to；from 不存在时跳过。
func (m *Manager) move(t *txn.Tx, from, to string) error {
	src, dst := m.h.Path(from), m.h.Path(to)
	if _, err := os.Lstat(src); errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if _, err := os.Lstat(dst); err == nil {
		return fmt.Errorf("%s already exists", to)
	}
	if err := os.MkdirAll(filepath.Dir(dst), 0o755); err != nil {
		return err
	}
	if err := os.Rename(src, dst); err != nil {
		return fmt.Errorf("moving %s to %s failed: %w", from, to, err)
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error { return os.Rename(dst, src) })
	return nil
}

// rewriteTree 把 dir 下普通文件（小型的 root 所有片段）中的 from 替换为 to，
// 并保留其权限和所有者。
func (m *Manager) rewriteTree(t *txn.Tx, dir, from, to string) error {
	root := m.h.Path(dir)
	return filepath.WalkDir(root, func(p string, e fs.DirEntry, err error) error {
		if err != nil {
			if errors.Is(err, os.ErrNotExist) {
				return nil
			}
			return err
		}
		if !e.Type().IsRegular() {
			return nil
		}
		fi, err := e.Info()
		if err != nil || fi.Size() > 4<<20 {
			return err
		}
		b, err := os.ReadFile(p)
		if err != nil {
			return err
		}
		out := bytes.ReplaceAll(b, []byte(from), []byte(to))
		if bytes.Equal(out, b) {
			return nil
		}
		if err := os.WriteFile(p, out, fi.Mode().Perm()); err != nil {
			return err
		}
		t.OnUndo(func(context.Context) error { return os.WriteFile(p, b, fi.Mode().Perm()) })
		return nil
	})
}

// retargetLinks 把 home 下指向 from（或等于 from）的绝对链接改为
// 指向 to 下的同一位置。它返回改动的数量。
func (m *Manager) retargetLinks(t *txn.Tx, home, from, to string) (int, error) {
	root := m.h.Path(home)
	n, seen := 0, 0
	err := filepath.WalkDir(root, func(p string, e fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		if seen++; seen > linkWalkLimit {
			return filepath.SkipAll
		}
		if e.Type()&fs.ModeSymlink == 0 {
			return nil
		}
		target, err := os.Readlink(p)
		if err != nil || (target != from && !strings.HasPrefix(target, from+"/")) {
			return nil
		}
		fi, err := os.Lstat(p)
		if err != nil {
			return nil
		}
		uid, gid := owner(fi)
		next := to + strings.TrimPrefix(target, from)
		if err := os.Remove(p); err != nil {
			return err
		}
		if err := os.Symlink(next, p); err != nil {
			_ = os.Symlink(target, p)
			return err
		}
		_ = m.h.Chown(p, uid, gid)
		t.OnUndo(func(context.Context) error {
			_ = os.Remove(p)
			if err := os.Symlink(target, p); err != nil {
				return err
			}
			return m.h.Chown(p, uid, gid)
		})
		n++
		return nil
	})
	return n, err
}

// owner 返回文件的所有者。
func owner(fi fs.FileInfo) (int, int) {
	if st, ok := fi.Sys().(*syscall.Stat_t); ok {
		return int(st.Uid), int(st.Gid)
	}
	return 0, 0
}

// linkWalkLimit 限制查找链接时检查的文件夹和文件数量。
const linkWalkLimit = 500000

// isRenameLink 报告 abs 是否为重命名后留在站点文件夹位置上的链接：
// 指向同级文件夹的链接。
func (m *Manager) isRenameLink(abs string) bool {
	target, err := os.Readlink(m.h.Path(abs))
	return err == nil && target != "" && !strings.Contains(target, "/")
}

// dropRenameLink 从站点文件夹应在的位置移除这类链接。
func (m *Manager) dropRenameLink(t *txn.Tx, abs string) error {
	if !m.isRenameLink(abs) {
		return nil
	}
	p := m.h.Path(abs)
	target, _ := os.Readlink(p)
	fi, err := os.Lstat(p)
	if err != nil {
		return err
	}
	uid, gid := owner(fi)
	if err := os.Remove(p); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error {
		if err := os.Symlink(target, p); err != nil {
			return err
		}
		return m.h.Chown(p, uid, gid)
	})
	return nil
}

// removeRenameLinks 移除 web 下由重命名留下的、指向 domain 文件夹的链接。
func (m *Manager) removeRenameLinks(web, domain string) {
	entries, err := os.ReadDir(m.h.Path(web))
	if err != nil {
		return
	}
	for _, e := range entries {
		if e.Type()&fs.ModeSymlink == 0 {
			continue
		}
		p := m.h.Path(web + "/" + e.Name())
		if target, err := os.Readlink(p); err == nil && target == domain {
			_ = os.Remove(p)
		}
	}
}
