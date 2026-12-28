package site

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"
)

// DiskSpec 查询各账户主目录的磁盘占用量。
type DiskSpec struct {
	Users []string `json:"users"`
}

// DiskUsage 是一个主目录的占用情况：其文件在磁盘上占用的空间
//（按块计，因此稀疏文件只计实际用量）以及文件数量。
// 有多个硬链接的文件只计一次。
type DiskUsage struct {
	Bytes uint64 `json:"bytes"`
	Files uint64 `json:"files"`
	// Sites 是 Bytes 中位于各站点文件夹
	//（/home/<user>/web/<domain>）的部分，按域名划分。
	Sites map[string]uint64 `json:"sites"`
}

const maxDiskUsers = 1000

// DiskUsage 统计每个账户的 /home/<user>。没有主目录的账户
//（尚未创建站点）不占空间。符号链接只计其本身，绝不跟随。
func (m *Manager) DiskUsage(ctx context.Context, spec DiskSpec) (map[string]DiskUsage, error) {
	if len(spec.Users) > maxDiskUsers {
		return nil, invalid("at most %d accounts can be measured at once", maxDiskUsers)
	}
	for _, u := range spec.Users {
		if err := ValidateUser(u); err != nil {
			return nil, err
		}
	}
	out := make(map[string]DiskUsage, len(spec.Users))
	for _, u := range spec.Users {
		usage, err := measure(ctx, m.h.Path("/home/"+u))
		if err != nil {
			return nil, &OperationError{err}
		}
		out[u] = usage
	}
	return out, nil
}

func measure(ctx context.Context, root string) (DiskUsage, error) {
	u := DiskUsage{Sites: map[string]uint64{}}
	web := root + "/web/"
	type inode struct{ dev, ino uint64 }
	seen := map[inode]bool{}
	err := filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			if errors.Is(err, os.ErrNotExist) {
				return nil // 遍历期间被删除，或尚无主目录
			}
			return err
		}
		if err := ctx.Err(); err != nil {
			return err
		}
		info, err := d.Info()
		if err != nil {
			if errors.Is(err, os.ErrNotExist) {
				return nil
			}
			return err
		}
		st, ok := info.Sys().(*syscall.Stat_t)
		if !ok {
			u.Bytes += uint64(info.Size())
			u.Files++
			return nil
		}
		if st.Nlink > 1 && !d.IsDir() {
			key := inode{uint64(st.Dev), st.Ino}
			if seen[key] {
				return nil
			}
			seen[key] = true
		}
		u.Bytes += uint64(st.Blocks) * 512
		if rest, ok := strings.CutPrefix(path, web); ok {
			domain, _, _ := strings.Cut(rest, "/")
			u.Sites[domain] += uint64(st.Blocks) * 512
		}
		if !d.IsDir() {
			u.Files++
		}
		return nil
	})
	return u, err
}
