// Package txn 以事务方式应用 root 拥有的文件变更：每项变更都会
// 记住如何撤销自身，因此失败的操作会让服务器保持原样。
package txn

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// Marker 是 Cpx 管理的每个文件的第一行。没有它的文件
// 绝不会被覆盖或删除。
const Marker = "Managed by Cpx"

// HasMarker 报告 content 是否以带 Marker 的一行开头。
func HasMarker(content []byte) bool {
	first, _, _ := strings.Cut(string(content), "\n")
	return strings.Contains(first, Marker)
}

// Tx 记录在 Host 上所做的变更及其撤销方式。
type Tx struct {
	H host.Host
	// 每个改动过内容的方法都会置位 Changed。
	Changed bool

	undo []func(context.Context) error
}

// New 返回一个在 h 上的事务。
func New(h host.Host) *Tx { return &Tx{H: h} }

// OnUndo 注册在 Rollback 时运行的 f。
func (t *Tx) OnUndo(f func(context.Context) error) { t.undo = append(t.undo, f) }

// Rollback 按相反顺序撤销所有记录的变更。
func (t *Tx) Rollback(ctx context.Context) error {
	var errs []error
	for i := len(t.undo) - 1; i >= 0; i-- {
		if err := t.undo[i](ctx); err != nil {
			errs = append(errs, err)
		}
	}
	t.undo = nil
	return errors.Join(errs...)
}

// ReadManaged 返回文件内容，不存在时返回 nil。
// 它会拒绝触碰并非由 Cpx 写入的文件。
func (t *Tx) ReadManaged(abs string) ([]byte, error) {
	old, err := os.ReadFile(t.H.Path(abs))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	if !HasMarker(old) {
		return nil, fmt.Errorf("%s exists and is not managed by Cpx; move it away first", abs)
	}
	return old, nil
}

// 当内容不同时，WriteFile 原子地替换受管文件。
// 该文件对所有用户可读，且属于 root。
func (t *Tx) WriteFile(abs string, data []byte) error {
	return t.WriteFileMode(abs, data, 0o644, 0, 0)
}

// WriteFileMode 是带显式权限模式和所有者的 WriteFile，
// 用于保存密钥的文件。即使内容已经正确，
// 权限模式和所有者也会被修正。
func (t *Tx) WriteFileMode(abs string, data []byte, mode os.FileMode, uid, gid int) error {
	old, err := t.ReadManaged(abs)
	if err != nil {
		return err
	}
	p := t.H.Path(abs)
	if old != nil && string(old) == string(data) {
		if err := t.H.Chown(p, uid, gid); err != nil {
			return err
		}
		return os.Chmod(p, mode)
	}
	if err := t.atomicWrite(p, data, mode, uid, gid); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error {
		if old == nil {
			return removeIfExists(p)
		}
		return t.atomicWrite(p, old, mode, uid, gid)
	})
	return nil
}

// WriteOwned 原子地替换仅由 Cpx 写入的目录中的文件
// （证书、密钥），在那里无法使用标记行。即使内容已经正确，
// 权限模式和所有者也会被修正。
func (t *Tx) WriteOwned(abs string, data []byte, mode os.FileMode, uid, gid int) error {
	p := t.H.Path(abs)
	old, err := os.ReadFile(p)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	existed := err == nil
	if existed && string(old) == string(data) {
		if err := t.H.Chown(p, uid, gid); err != nil {
			return err
		}
		return os.Chmod(p, mode)
	}
	if err := t.atomicWrite(p, data, mode, uid, gid); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error {
		if !existed {
			return removeIfExists(p)
		}
		return t.atomicWrite(p, old, mode, uid, gid)
	})
	return nil
}

// TakeOver 为受管文件腾出位置，而发行版曾在此放置
// 自己的文件（Postfix 的 main.cf、Dovecot 的 dovecot.conf）：
// 没有标记的文件会被重命名为 abs.before-cpx，绝不会被删除。
// 已受管和不存在的文件保持不动。
func (t *Tx) TakeOver(abs string) error {
	p := t.H.Path(abs)
	old, err := os.ReadFile(p)
	if errors.Is(err, os.ErrNotExist) || (err == nil && HasMarker(old)) {
		return nil
	}
	if err != nil {
		return err
	}
	saved := p + ".before-cpx"
	if _, err := os.Lstat(saved); err == nil {
		return fmt.Errorf("%s exists and is not managed by Cpx, and %s.before-cpx is taken; move one of them away first", abs, abs)
	}
	if err := os.Rename(p, saved); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error { return os.Rename(saved, p) })
	return nil
}

// RemoveFile 删除受管文件；文件不存在也可以。
func (t *Tx) RemoveFile(abs string) error {
	old, err := t.ReadManaged(abs)
	if err != nil || old == nil {
		return err
	}
	if err := os.Remove(t.H.Path(abs)); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error { return t.atomicWrite(t.H.Path(abs), old, 0o644, 0, 0) })
	return nil
}

// Symlink 让 link 指向 target。
func (t *Tx) Symlink(target, link string) error {
	p := t.H.Path(link)
	if cur, err := os.Readlink(p); err == nil {
		if cur == target {
			return nil
		}
		return fmt.Errorf("%s already points to %s", link, cur)
	} else if !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("%s exists and is not a symlink", link)
	}
	if err := os.Symlink(target, p); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error { return removeIfExists(p) })
	return nil
}

// Unlink 删除符号链接；链接不存在也可以。
func (t *Tx) Unlink(link string) error {
	p := t.H.Path(link)
	target, err := os.Readlink(p)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return fmt.Errorf("%s is not a symlink", link)
	}
	if err := os.Remove(p); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error { return os.Symlink(target, p) })
	return nil
}

// ReplaceSymlink 让 link 指向 target，无论它之前指向何处。
// link 必须已是符号链接，或者不存在。
func (t *Tx) ReplaceSymlink(target, link string) error {
	p := t.H.Path(link)
	old, err := os.Readlink(p)
	switch {
	case err == nil && old == target:
		return nil
	case err != nil && !errors.Is(err, os.ErrNotExist):
		return fmt.Errorf("%s exists and is not a symlink", link)
	}
	tmp := p + ".cpx-new"
	_ = os.Remove(tmp)
	if err := os.Symlink(target, tmp); err != nil {
		return err
	}
	if err := os.Rename(tmp, p); err != nil {
		os.Remove(tmp)
		return err
	}
	t.Changed = true
	t.OnUndo(func(context.Context) error {
		if old == "" {
			return removeIfExists(p)
		}
		if err := os.Symlink(old, tmp); err != nil {
			return err
		}
		return os.Rename(tmp, p)
	})
	return nil
}

// RootDir 创建一个由 root 控制的目录（其父目录只有 root
// 能修改），并设置其所有者和权限模式。
func (t *Tx) RootDir(abs string, mode os.FileMode, uid, gid int) error {
	p := t.H.Path(abs)
	fi, err := os.Lstat(p)
	switch {
	case errors.Is(err, os.ErrNotExist):
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			return err
		}
		if err := os.Mkdir(p, mode); err != nil {
			return err
		}
		t.Changed = true
		t.OnUndo(func(context.Context) error { return os.RemoveAll(p) })
	case err != nil:
		return err
	case !fi.IsDir():
		return fmt.Errorf("%s exists and is not a directory", abs)
	}
	if err := t.H.Chown(p, uid, gid); err != nil {
		return err
	}
	return os.Chmod(p, mode)
}

// UserDirs 以客户身份在客户主目录内创建目录，
// 跳过已存在的目录。
func (t *Tx) UserDirs(ctx context.Context, user string, mode string, dirs ...string) error {
	var missing []string
	for _, d := range dirs {
		if _, err := os.Lstat(t.H.Path(d)); errors.Is(err, os.ErrNotExist) {
			missing = append(missing, d)
		}
	}
	if len(missing) == 0 {
		return nil
	}
	args := append([]string{"-d", "-m", mode}, missing...)
	if _, err := t.H.Run(ctx, host.AsUser(user, host.Command{Name: "install", Args: args})); err != nil {
		return err
	}
	t.Changed = true
	t.OnUndo(func(ctx context.Context) error {
		_, err := t.H.Run(ctx, host.AsUser(user, host.Command{Name: "rm", Args: append([]string{"-rf", "--one-file-system"}, missing...)}))
		return err
	})
	return nil
}

func (t *Tx) atomicWrite(path string, data []byte, mode os.FileMode, uid, gid int) error {
	tmp, err := os.CreateTemp(filepath.Dir(path), ".cpx-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(mode); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := t.H.Chown(tmp.Name(), uid, gid); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), path)
}

func removeIfExists(path string) error {
	if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}
