package files

import (
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strings"
	"time"
)

// 回收站保存文件管理器删除或覆盖的内容，保留 TrashDays 天，
// 位于站点文件夹之外（因此 Web 服务器永远不会提供它），
// 但位于账户自己的 home 中，且在同一个磁盘上：
//
//	<Trash>/<id>/meta.json   它来自哪里以及何时
//	<Trash>/<id>/item        文件或文件夹本身
//
// 它与 helper 创建的其他内容一样属于站点用户，
// 并计入账户的磁盘用量。

// TrashItem 是回收站中的一个条目。
type TrashItem struct {
	ID   string `json:"id"`
	Path string `json:"path"`
	// Kind 是 "deleted"、"version"（编辑器覆盖保存）、
	// "replaced"（上传替换）或 "quarantined"（安全扫描
	// 将其移走）。
	Kind      string `json:"kind"`
	Type      string `json:"type"`
	Size      int64  `json:"size"`
	DeletedAt int64  `json:"deleted_at"`
	// Mode 是被隔离文件失去权限之前的权限。
	Mode uint32 `json:"mode,omitempty"`
}

func newID(now int64) string {
	b := make([]byte, 4)
	_, _ = rand.Read(b)
	return time.Unix(now, 0).UTC().Format("20060102t150405") + "-" + hex.EncodeToString(b)
}

func validID(id string) bool {
	if len(id) < 10 || len(id) > 40 {
		return false
	}
	for _, r := range id {
		if !(r >= 'a' && r <= 'z' || r >= '0' && r <= '9' || r == '-') {
			return false
		}
	}
	return true
}

func (s *session) trashDir() (string, error) {
	if s.req.Trash == "" {
		return "", fail(CodeInvalid, "", "no trash folder")
	}
	if err := os.MkdirAll(s.req.Trash, 0o700); err != nil {
		return "", err
	}
	return s.req.Trash, nil
}

// toTrash 将条目移到回收站。
func (s *session) toTrash(rel, abs, kind string) (string, error) {
	dir, err := s.trashDir()
	if err != nil {
		return "", err
	}
	fi, err := os.Lstat(abs)
	if err != nil {
		return "", err
	}
	id := newID(s.req.Now)
	slot := filepath.Join(dir, id)
	if err := os.Mkdir(slot, 0o700); err != nil {
		return "", err
	}
	item := TrashItem{ID: id, Path: rel, Kind: kind, Type: typeOf(fi), Size: treeSize(abs), DeletedAt: s.req.Now}
	quarantined := kind == "quarantined" && fi.Mode().IsRegular()
	if quarantined {
		item.Mode = uint32(fi.Mode().Perm())
	}
	if err := writeMeta(slot, item); err != nil {
		_ = os.RemoveAll(slot)
		return "", err
	}
	if err := os.Rename(abs, filepath.Join(slot, "item")); err != nil {
		_ = os.RemoveAll(slot)
		return "", err
	}
	if quarantined {
		// 其他账户的文件保留其 mode；反正也无法访问。
		_ = os.Chmod(filepath.Join(slot, "item"), 0)
	}
	return id, nil
}

// keepVersion 将文件的硬链接放入回收站：文件保留在
// 原处，直到新版本被重命名覆盖它。
func (s *session) keepVersion(rel, abs string) (string, error) {
	dir, err := s.trashDir()
	if err != nil {
		return "", err
	}
	fi, err := os.Lstat(abs)
	if err != nil {
		return "", err
	}
	id := newID(s.req.Now)
	slot := filepath.Join(dir, id)
	if err := os.Mkdir(slot, 0o700); err != nil {
		return "", err
	}
	if err := writeMeta(slot, TrashItem{ID: id, Path: rel, Kind: "version", Type: "file", Size: fi.Size(), DeletedAt: s.req.Now}); err != nil {
		_ = os.RemoveAll(slot)
		return "", err
	}
	if err := os.Link(abs, filepath.Join(slot, "item")); err != nil {
		// 硬链接可能被拒绝（其他所有者的文件）；改为复制。
		if err := copyTree(abs, filepath.Join(slot, "item")); err != nil {
			_ = os.RemoveAll(slot)
			return "", err
		}
	}
	return id, nil
}

func typeOf(fi fs.FileInfo) string {
	switch {
	case fi.IsDir():
		return "dir"
	case fi.Mode()&fs.ModeSymlink != 0:
		return "link"
	}
	return "file"
}

// treeSize 累加文件夹中文件的大小（最多统计 100 000 个条目）。
func treeSize(abs string) int64 {
	var total int64
	n := 0
	_ = filepath.WalkDir(abs, func(_ string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		if n++; n > 100000 {
			return filepath.SkipAll
		}
		if d.Type().IsRegular() {
			if fi, err := d.Info(); err == nil {
				total += fi.Size()
			}
		}
		return nil
	})
	return total
}

func writeMeta(slot string, item TrashItem) error {
	data, err := json.Marshal(item)
	if err != nil {
		return err
	}
	return os.WriteFile(filepath.Join(slot, "meta.json"), data, 0o600)
}

func readMeta(slot string) (TrashItem, error) {
	var item TrashItem
	data, err := os.ReadFile(filepath.Join(slot, "meta.json"))
	if err != nil {
		return item, err
	}
	err = json.Unmarshal(data, &item)
	return item, err
}

func (s *session) items() ([]TrashItem, error) {
	if s.req.Trash == "" {
		return nil, fail(CodeInvalid, "", "no trash folder")
	}
	entries, err := os.ReadDir(s.req.Trash)
	if errors.Is(err, fs.ErrNotExist) {
		return []TrashItem{}, nil
	}
	if err != nil {
		return nil, err
	}
	out := []TrashItem{}
	for _, e := range entries {
		if !e.IsDir() || !validID(e.Name()) {
			continue
		}
		item, err := readMeta(filepath.Join(s.req.Trash, e.Name()))
		if err != nil {
			continue
		}
		item.ID = e.Name()
		out = append(out, item)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].ID > out[j].ID })
	return out, nil
}

func (s *session) trashList() (any, error) {
	s.purge(TrashDays)
	items, err := s.items()
	if err != nil {
		return nil, err
	}
	return map[string]any{"items": items, "days": TrashDays}, nil
}

// trashRestore 将条目放回原处。version 会替换其被覆盖的
// 文件（该文件随即进入回收站）；位置已被占用的已删除
// 条目会以新名称恢复。沿途缺失的
// 文件夹会重新创建。
func (s *session) trashRestore() (any, error) {
	type restored struct {
		ID   string `json:"id"`
		Path string `json:"path"`
	}
	done := []restored{}
	for _, id := range s.req.IDs {
		if !validID(id) || s.req.Trash == "" {
			return map[string]any{"restored": done}, fail(CodeNotFound, id, "not in the trash")
		}
		slot := filepath.Join(s.req.Trash, id)
		item, err := readMeta(slot)
		if err != nil {
			return map[string]any{"restored": done}, fail(CodeNotFound, id, "not in the trash")
		}
		rel, err := clean(item.Path)
		if err != nil || rel == "" {
			return map[string]any{"restored": done}, fail(CodeInvalid, id, "bad trash entry")
		}
		dirRel := path.Dir(rel)
		if dirRel == "." {
			dirRel = ""
		}
		dirAbs, err := s.ensureFolder(dirRel)
		if err != nil {
			return map[string]any{"restored": done}, err
		}
		name := path.Base(rel)
		target := filepath.Join(dirAbs, name)
		if _, err := os.Lstat(target); err == nil {
			if item.Kind == "deleted" || item.Kind == "quarantined" {
				name = freeName(dirAbs, name, " (restored)")
				target = filepath.Join(dirAbs, name)
			} else if _, err := s.toTrash(rel, target, "version"); err != nil {
				return map[string]any{"restored": done}, err
			}
		}
		if err := os.Rename(filepath.Join(slot, "item"), target); err != nil {
			return map[string]any{"restored": done}, err
		}
		if item.Kind == "quarantined" && item.Mode != 0 {
			_ = os.Chmod(target, fs.FileMode(item.Mode))
		}
		_ = os.RemoveAll(slot)
		done = append(done, restored{ID: id, Path: path.Join(dirRel, name)})
	}
	return map[string]any{"restored": done}, nil
}

// ensureFolder 解析根内的文件夹，缺失时创建它
// （及其父级）。
func (s *session) ensureFolder(rel string) (string, error) {
	if _, abs, err := s.folder(rel); err == nil {
		return abs, nil
	}
	parts := strings.Split(rel, "/")
	cur := ""
	for _, p := range parts {
		next := path.Join(cur, p)
		if _, _, err := s.folder(next); err != nil {
			_, abs, err := s.folder(cur)
			if err != nil {
				return "", err
			}
			if err := os.Mkdir(filepath.Join(abs, p), 0o755); err != nil {
				return "", err
			}
		}
		cur = next
	}
	_, abs, err := s.folder(rel)
	return abs, err
}

// trashDelete 永久删除条目；无 ID 时清空回收站。
func (s *session) trashDelete() (any, error) {
	ids := s.req.IDs
	if len(ids) == 0 {
		items, err := s.items()
		if err != nil {
			return nil, err
		}
		for _, it := range items {
			ids = append(ids, it.ID)
		}
	}
	n := 0
	for _, id := range ids {
		if !validID(id) || s.req.Trash == "" {
			continue
		}
		if err := removeAll(filepath.Join(s.req.Trash, id)); err == nil {
			n++
		}
	}
	return map[string]any{"deleted": n}, nil
}

func (s *session) trashPurge() (any, error) {
	days := s.req.Days
	if days <= 0 {
		days = TrashDays
	}
	return map[string]any{"deleted": s.purge(days)}, nil
}

// purge 删除早于 days 天的条目。
func (s *session) purge(days int) int {
	items, err := s.items()
	if err != nil {
		return 0
	}
	n := 0
	cutoff := s.req.Now - int64(days)*86400
	for _, it := range items {
		limit := cutoff
		if it.Kind == "quarantined" && days < QuarantineDays {
			limit = s.req.Now - int64(QuarantineDays)*86400
		}
		if it.DeletedAt < limit {
			if removeAll(filepath.Join(s.req.Trash, it.ID)) == nil {
				n++
			}
		}
	}
	return n
}

// removeAll 删除一棵树，先将只读文件夹设为可写，以便
// 客户锁定的文件夹（chmod 555）也能删除。
func removeAll(p string) error {
	if err := os.RemoveAll(p); err == nil {
		return nil
	}
	_ = filepath.WalkDir(p, func(q string, d fs.DirEntry, err error) error {
		if err == nil && d.IsDir() {
			_ = os.Chmod(q, 0o700)
		}
		return nil
	})
	return os.RemoveAll(p)
}
