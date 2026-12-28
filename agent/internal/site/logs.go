package site

import (
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"syscall"
)

// LogsSpec 请求查看站点某个日志的末尾。
type LogsSpec struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
	// Kind 为 "access" 或 "error"（Nginx）、"apache"（Apache 的错误日志）
	// 或 "php"（PHP-FPM 的错误日志）。
	Kind  string `json:"kind"`
	Bytes int    `json:"bytes"`
	// Offset 设置后，从该位置读取 Bytes 字节，而不是从末尾读取
	//（用于分段下载整个日志）。
	Offset *int64 `json:"offset"`
}

// Log 是某个日志文件的末尾部分。
type Log struct {
	Kind    string `json:"kind"`
	Exists  bool   `json:"exists"`
	Size    int64  `json:"size"`
	Content string `json:"content"`
	// Truncated 为真表示 Content 从文件中间开始。
	Truncated bool `json:"truncated"`
	// Next 是本次读取结束的位置，便于从偏移量继续读取。
	Next int64 `json:"next"`
}

// MaxLogBytes 是单次调用返回的日志最大字节数。
const MaxLogBytes = 1 << 20

// Logs 返回站点 Nginx 访问日志、错误日志或 PHP 错误日志的最后若干字节。
// PHP 日志位于客户自己的目录中，因此其路径的任何一部分都不能是符号链接：
// 客户不得将其指向只有 root 才能读取的文件。
func (m *Manager) Logs(spec LogsSpec) (Log, error) {
	if err := ValidateDomain(spec.Domain); err != nil {
		return Log{}, err
	}
	if err := ValidateUser(spec.User); err != nil {
		return Log{}, err
	}
	if spec.Bytes <= 0 || spec.Bytes > MaxLogBytes {
		spec.Bytes = 64 << 10
	}
	p := layout(spec.Domain, spec.User, "", "")
	var file string
	var checked []string
	switch spec.Kind {
	case "access":
		file = p.logDir + "/access.log"
	case "error":
		file = p.logDir + "/error.log"
	case "apache":
		file = p.logDir + "/apache-error.log"
	case "php":
		file = p.siteDir + "/logs/php-error.log"
		checked = []string{p.home + "/web", p.siteDir, p.siteDir + "/logs", file}
	default:
		return Log{}, invalid("kind %q must be access, error, apache or php", spec.Kind)
	}
	out := Log{Kind: spec.Kind}
	for _, c := range checked {
		fi, err := os.Lstat(m.h.Path(c))
		if errors.Is(err, fs.ErrNotExist) {
			return out, nil
		}
		if err != nil {
			return Log{}, &OperationError{fmt.Errorf("reading %s failed", file)}
		}
		if fi.Mode()&fs.ModeSymlink != 0 {
			return Log{}, invalid("%s is a symbolic link; Cpx does not follow it", c)
		}
	}
	f, err := os.OpenFile(m.h.Path(file), os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if errors.Is(err, fs.ErrNotExist) {
		return out, nil
	}
	if err != nil {
		return Log{}, &OperationError{fmt.Errorf("reading %s failed", file)}
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() {
		return Log{}, invalid("%s is not a regular file", file)
	}
	out.Exists, out.Size = true, fi.Size()
	start, end := max(fi.Size()-int64(spec.Bytes), 0), fi.Size()
	if spec.Offset != nil {
		if *spec.Offset < 0 {
			return Log{}, invalid("offset must not be negative")
		}
		start = min(*spec.Offset, fi.Size())
		end = min(start+int64(spec.Bytes), fi.Size())
	}
	b, err := io.ReadAll(io.NewSectionReader(f, start, end-start))
	if err != nil {
		return Log{}, &OperationError{fmt.Errorf("reading %s failed", file)}
	}
	out.Content, out.Truncated, out.Next = string(b), start > 0, start+int64(len(b))
	return out, nil
}
