package i18n

import (
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
)

// 该正则匹配旧语言（历史遗留文本）字母，表示该消息尚未改为英文。
var leftovers = regexp.MustCompile(`[\x{00e7}\x{011f}\x{0131}\x{00f6}\x{015f}\x{00fc}\x{00c7}\x{011e}\x{0130}\x{00d6}\x{015e}\x{00dc}]`)

// 本测试在命令行 Go 代码的任意位置（消息与测试数据一视同仁）
// 出现旧语言（历史遗留文本）字母时失败。
func TestNoLeftover(t *testing.T) {
	root := filepath.Join("..", "..")
	err := filepath.WalkDir(root, func(path string, d os.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(path, ".go") {
			return err
		}
		b, err := os.ReadFile(path)
		if err != nil {
			return err
		}
		for i, line := range strings.Split(string(b), "\n") {
			if leftovers.MatchString(line) {
				t.Errorf("%s:%d: leftover text: %s", path, i+1, strings.TrimSpace(line))
			}
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}

// TestLanguageDetection 检查语言选择：默认中文，--lang/-en/-zh 与环境变量生效。
func TestLanguageDetection(t *testing.T) {
	empty := func(string) string { return "" }
	// 无任何指定时默认中文。
	if got := Detect("", empty); got != "zh" {
		t.Errorf("default Detect = %s, want zh", got)
	}
	// 显式选择及其别名。
	cases := map[string]string{"en": "en", "EN": "en", "e": "en", "zh": "zh", "zh-CN": "zh", "z": "zh"}
	for choice, want := range cases {
		if got := Detect(choice, empty); got != want {
			t.Errorf("Detect(%q) = %s, want %s", choice, got, want)
		}
	}
	// 无效选择回退默认中文。
	if got := Detect("xx", empty); got != "zh" {
		t.Errorf("Detect(xx) = %s, want zh", got)
	}
	// 环境变量：英文 locale 为英文，其余为中文。
	if got := Detect("", func(k string) string {
		if k == "LANG" {
			return "en_US.UTF-8"
		}
		return ""
	}); got != "en" {
		t.Errorf("LANG=en -> Detect = %s, want en", got)
	}
	// 显式选择优先于环境变量。
	if got := Detect("zh", func(k string) string {
		if k == "LANG" {
			return "en_US.UTF-8"
		}
		return ""
	}); got != "zh" {
		t.Errorf("choice zh should override LANG=en, got %s", got)
	}
	if got := Detect("", func(k string) string {
		if k == "LANG" {
			return "zh_CN.UTF-8"
		}
		return ""
	}); got != "zh" {
		t.Errorf("LANG=zh -> Detect = %s, want zh", got)
	}
	// CPX_LANG 优先于 LANG。
	if got := Detect("", func(k string) string {
		switch k {
		case "CPX_LANG":
			return "zh"
		case "LANG":
			return "en_US.UTF-8"
		}
		return ""
	}); got != "zh" {
		t.Errorf("CPX_LANG=zh should win over LANG=en, got %s", got)
	}
	// 本机面板语言优先于 SSH 会话常见的 LANG=en_*；显式参数仍然最高。
	panel := func(string) ([]byte, error) { return []byte("CPX_LOCALE=zh\n"), nil }
	if got := Detect("", func(k string) string {
		if k == "LANG" {
			return "en_US.UTF-8"
		}
		return ""
	}, panel); got != "zh" {
		t.Errorf("panel locale should override LANG=en, got %s", got)
	}
	if got := Detect("en", empty, panel); got != "en" {
		t.Errorf("explicit language should override the panel, got %s", got)
	}
}

// TestTranslatesToChinese 确认 locale=zh 时 T() 返回中文，locale=en 时返回原文。
func TestTranslatesToChinese(t *testing.T) {
	prev := Locale()
	defer SetLocale(prev)
	SetLocale("zh")
	if got := T("Stopped."); got != "已停止。" {
		t.Errorf("zh T(Stopped.) = %q, want 已停止。", got)
	}
	if got := T("Usage: %s %s", "cpx", "sites"); got != "用法：cpx sites" {
		t.Errorf("zh T(Usage:…) = %q", got)
	}
	// 未收录的消息回退原文。
	if got := T("not in catalog"); got != "not in catalog" {
		t.Errorf("zh fallback = %q", got)
	}
	SetLocale("en")
	if got := T("Stopped."); got != "Stopped." {
		t.Errorf("en T(Stopped.) = %q, want original", got)
	}
}
