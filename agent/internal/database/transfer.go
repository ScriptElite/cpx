package database

// 导出与导入：将数据库写为面板可下载的 .sql.gz，
// 以及将上传的转储重新加载回来。

import (
	"bufio"
	"compress/gzip"
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"io"
	"os"
	"path/filepath"
	"regexp"
)

// ExportFile 是 BackupDir 中的转储，可按块读取。
type ExportFile struct {
	// File 是转储在 BackupDir 中的名称。
	File string `json:"file"`
	Name string `json:"name"`
	Size int64  `json:"size"`
}

// Export 将数据库写成 BackupDir 中新的 gzip 转储，该目录也是
// 删除前转储所使用的目录；两者都遵循 BackupRetention。
func (m *Manager) Export(ctx context.Context, server, name string) (ExportFile, error) {
	if err := (DatabaseSpec{Server: server, Name: name}).validate(); err != nil {
		return ExportFile{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	e, err := m.engineFor(server)
	if err != nil {
		return ExportFile{}, err
	}
	// 短的随机后缀用于区分同一秒内对同一数据库的两次导出。
	buf := make([]byte, 3)
	if _, err := rand.Read(buf); err != nil {
		return ExportFile{}, opError(err)
	}
	path, size, err := m.backup(ctx, e, server, name, hex.EncodeToString(buf))
	if err != nil {
		return ExportFile{}, opError(err)
	}
	return ExportFile{File: filepath.Base(path), Name: name, Size: size}, nil
}

// ExportChunk 是一次转储中最多 4 MB 的数据；Data 在 JSON 中为 base64。
type ExportChunk struct {
	Data   []byte `json:"data"`
	Offset int64  `json:"offset"`
	Size   int64  `json:"size"`
}

const exportChunkSize = 4 << 20

// exportFileRe 匹配 backup 生成的文件名：server-name-time[-random].sql.gz。
var exportFileRe = regexp.MustCompile(`^(mysql|postgresql)-[a-z][a-z0-9_]{0,53}-[0-9]{8}-[0-9]{6}(-[0-9a-f]{6})?\.sql\.gz$`)

// ReadExport 从 offset 处返回 Export 生成的转储中最多 4 MB 的数据。
func (m *Manager) ReadExport(file string, offset int64) (ExportChunk, error) {
	if !exportFileRe.MatchString(file) {
		return ExportChunk{}, invalid("%q is not a database dump", file)
	}
	f, err := os.Open(m.h.Path(BackupDir + "/" + file))
	if errors.Is(err, os.ErrNotExist) {
		return ExportChunk{}, invalid("the dump is not on the server")
	}
	if err != nil {
		return ExportChunk{}, opError(err)
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return ExportChunk{}, opError(err)
	}
	if offset < 0 || offset > fi.Size() {
		return ExportChunk{}, invalid("offset is outside the file")
	}
	buf := make([]byte, exportChunkSize)
	n, err := f.ReadAt(buf, offset)
	if err != nil && !errors.Is(err, io.EOF) {
		return ExportChunk{}, opError(err)
	}
	return ExportChunk{Data: buf[:n], Offset: offset + int64(n), Size: fi.Size()}, nil
}

// ImportSpec 指定上传的转储要加载到的数据库。
type ImportSpec struct {
	Server string `json:"server"`
	Name   string `json:"name"`
	// Site 是使用该数据库的站点域名。
	Site string `json:"site"`
}

// Import 用从 r 读取的转储替换数据库（纯 SQL 或
// gzip（.sql.gz）），与 Load 相同：删除、创建、加载，
// 并重新应用用户的授权。
func (m *Manager) Import(ctx context.Context, spec ImportSpec, r io.Reader) error {
	if err := (DatabaseSpec{Server: spec.Server, Name: spec.Name, Site: spec.Site}).validate(); err != nil {
		return err
	}
	br := bufio.NewReader(r)
	if magic, _ := br.Peek(2); len(magic) == 2 && magic[0] == 0x1f && magic[1] == 0x8b {
		zr, err := gzip.NewReader(br)
		if err != nil {
			return invalid("the gzip dump cannot be read: %v", err)
		}
		defer zr.Close()
		r = zr
	}
	return m.Load(ctx, spec.Server, spec.Name, spec.Site, r)
}
