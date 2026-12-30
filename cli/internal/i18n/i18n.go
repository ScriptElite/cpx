// 包 i18n 保存命令行的消息。
//
// 与面板和代理一样，源语言为英文：代码中的消息以英文书写；
// 当 locale 为 zh 时，T() 会用 zhCatalog 把英文替换成中文。
package i18n

import (
	"fmt"
	"strings"
)

// locale 是本次运行的消息语言："zh" 或 "en"。
// 包级默认值保持 "en"，以便不经过 Main 的代码（例如生成参考文档的
// Reference）与既有测试一致；Main 会用 Detect 的结果覆盖它。
var locale = "en"

// normalize 把用户给的语言代码规整为 "zh" 或 "en"；无法识别时返回 ""。
func normalize(l string) string {
	switch strings.ToLower(strings.TrimSpace(l)) {
	case "zh", "zh-cn", "zh_cn", "zh-hans", "cn", "z":
		return "zh"
	case "en", "en-us", "en_us", "e":
		return "en"
	}
	return ""
}

// Detect 决定本次运行的消息语言：
//   - 命令行显式指定（--lang，或 -en / -zh 短选项）优先；
//   - 其次 CPX_LANG 环境变量；
//   - 本机安装时读取 /etc/cpx/panel.env 中面板保存的 CPX_LOCALE；
//   - 再看 LC_ALL / LANG：以 "en" 开头时为英文，其余默认中文；
//   - 都没有时默认中文。
// readFile 只在本机命令行需要面板语言时传入；文档生成等场景可传 nil。
func Detect(choice string, getenv func(string) string, readFile ...func(string) ([]byte, error)) string {
	if l := normalize(choice); l != "" {
		return l
	}
	if l := normalize(getenv("CPX_LANG")); l != "" {
		return l
	}
	if len(readFile) > 0 && readFile[0] != nil {
		if data, err := readFile[0]("/etc/cpx/panel.env"); err == nil {
			for _, line := range strings.Split(string(data), "\n") {
				if v, ok := strings.CutPrefix(strings.TrimSpace(line), "CPX_LOCALE="); ok {
					if l := normalize(strings.Trim(strings.TrimSpace(v), "\"'")); l != "" {
						return l
					}
				}
			}
		}
	}
	for _, k := range []string{"LC_ALL", "LANG"} {
		if v := strings.ToLower(getenv(k)); v != "" {
			if strings.HasPrefix(v, "en") || v == "c" || strings.HasPrefix(v, "c.") || strings.HasPrefix(v, "posix") {
				return "en"
			}
			return "zh"
		}
	}
	return "zh"
}

// SetLocale 设置本次运行的消息语言。
func SetLocale(l string) {
	locale = l
}

// Locale 是消息所用语言。
func Locale() string { return locale }

// T 按当前 locale 翻译并按 fmt 格式化；中文缺失时回退英文原文。
func T(format string, a ...any) string {
	if locale == "zh" {
		if z, ok := zhCatalog()[format]; ok {
			format = z
		}
	}
	if len(a) == 0 {
		return format
	}
	return fmt.Sprintf(format, a...)
}
