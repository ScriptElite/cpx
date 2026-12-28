package aptcache

import (
	"regexp"
	"strings"
)

// Change 表示一次 apt 运行会安装的软件包：已安装软件包的升级，
// 或随之新增的软件包（例如新内核）。
type Change struct {
	Name string `json:"name"`
	// Installed 是当前已安装的版本，新软件包则为空。
	Installed string `json:"installed,omitempty"`
	Version   string `json:"version"`
	// Origin 是软件源的标签："Ubuntu"、"LP-PPA-ondrej-php"、
	// "apt.postgresql.org"。
	Origin string `json:"origin,omitempty"`
	// 当版本来自安全更新 pocket（"noble-security"）时，Security 为 true。
	Security bool `json:"security"`
}

// Plan 表示 "apt-get -s upgrade --with-new-pkgs"（或 install）将执行的操作。
type Plan struct {
	Changes []Change
	// Removed 是本次运行会移除的软件包；Cpx 从不执行这类操作。
	Removed []string
	// KeptBack 是 apt 暂不执行的升级（它们需要移除软件包或存在冲突的变更），
	// Phased 是 Ubuntu 仍在分阶段推送、目前在本服务器上暂缓的升级。
	KeptBack []string
	Phased   []string
}

// "Inst NAME [OLD] (NEW ORIGIN, ORIGIN [ARCH])"：新软件包没有 OLD，
// 末尾的 "[]" 列出损坏的依赖关系。
var instRe = regexp.MustCompile(`^Inst (\S+) (?:\[([^\]]*)\] )?\((\S+)(?: ([^\[)]*?))?\s*(?:\[[^\]]*\])?\)`)

// Simulation 解析 "LC_ALL=C apt-get -s ..." 的输出。
func Simulation(out string) Plan {
	var p Plan
	var section *[]string
	for _, line := range strings.Split(out, "\n") {
		if strings.HasPrefix(line, "  ") && section != nil {
			*section = append(*section, strings.Fields(line)...)
			continue
		}
		section = nil
		switch {
		case strings.HasPrefix(line, "Inst "):
			m := instRe.FindStringSubmatch(line)
			if m == nil {
				continue
			}
			c := Change{Name: m[1], Installed: m[2], Version: m[3]}
			for i, o := range strings.Split(m[4], ",") {
				label, suite, _ := strings.Cut(strings.TrimSpace(o), "/")
				label, _, _ = strings.Cut(label, ":")
				if i == 0 {
					c.Origin = label
				}
				if strings.HasSuffix(suite, "-security") {
					c.Security = true
				}
			}
			p.Changes = append(p.Changes, c)
		case strings.HasPrefix(line, "Remv "):
			if f := strings.Fields(line); len(f) > 1 {
				p.Removed = append(p.Removed, f[1])
			}
		case strings.HasSuffix(line, "kept back:"):
			section = &p.KeptBack
		case strings.Contains(line, "deferred due to phasing:"):
			section = &p.Phased
		}
	}
	return p
}

// SecuritySuite 报告 apt-cache policy 中软件源行的 suite
// （"noble-security/main"）是否属于安全更新 pocket。
func SecuritySuite(suite string) bool {
	s, _, _ := strings.Cut(suite, "/")
	return strings.HasSuffix(s, "-security")
}
