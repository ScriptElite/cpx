// Package aptcache 读取 apt-cache 的输出。
package aptcache

import "strings"

// Candidate 表示 apt 将为一个软件包安装的版本及其来源。
type Candidate struct {
	Version string `json:"version"`
	// From 是软件源的主机与路径（"archive.ubuntu.com/ubuntu"）；
	// 当 apt 仅从 dpkg 的状态中获知该版本时为空。
	From string `json:"from,omitempty"`
	// Installed 是当前已安装的版本（未安装时为 ""），
	// Security 表示候选版本是否来自安全更新 pocket。
	Installed string `json:"-"`
	Security  bool   `json:"-"`
}

// Policy 解析 "LC_ALL=C apt-cache policy PKG..." 的输出。
// 没有候选版本的软件包会被略去。
func Policy(out string) map[string]Candidate {
	res := map[string]Candidate{}
	var (
		cur  string
		c    Candidate
		mine bool // 处于版本表中候选版本对应的行
	)
	done := func() {
		if cur != "" && c.Version != "" {
			res[cur] = c
		}
	}
	for _, line := range strings.Split(out, "\n") {
		if line == "" {
			continue
		}
		if !strings.HasPrefix(line, " ") && strings.HasSuffix(line, ":") {
			done()
			cur, c, mine = strings.TrimSuffix(line, ":"), Candidate{}, false
			continue
		}
		trimmed := strings.TrimSpace(line)
		if v, ok := strings.CutPrefix(trimmed, "Installed:"); ok {
			if v = strings.TrimSpace(v); v != "(none)" {
				c.Installed = v
			}
			continue
		}
		if v, ok := strings.CutPrefix(trimmed, "Candidate:"); ok {
			if v = strings.TrimSpace(v); v != "(none)" {
				c.Version = v
			}
			continue
		}
		// 版本表："     VERSION PRIO"（" *** " 标记已安装的版本），
		// 随后是缩进更深的软件源行：
		// "        500 http://archive.ubuntu.com/ubuntu noble/main amd64 Packages"。
		f := strings.Fields(trimmed)
		if len(f) > 0 && f[0] == "***" {
			f = f[1:]
		}
		if len(f) == 0 || c.Version == "" {
			continue
		}
		if len(line)-len(strings.TrimLeft(line, " ")) < 8 {
			mine = len(f) == 2 && f[0] == c.Version
			continue
		}
		if mine && c.From == "" && len(f) >= 2 {
			if _, rest, ok := strings.Cut(f[1], "://"); ok {
				c.From = strings.TrimSuffix(rest, "/")
			}
		}
		if mine && len(f) >= 3 && SecuritySuite(f[2]) {
			c.Security = true
		}
	}
	done()
	return res
}

// Upstream 返回去掉 epoch 与 Debian 修订号的软件包版本：
// "18.1-1.pgdg24.04+2" 即 "18.1"。
func Upstream(v string) string {
	if i := strings.IndexByte(v, ':'); i >= 0 {
		v = v[i+1:]
	}
	v, _, _ = strings.Cut(v, "-")
	return v
}
