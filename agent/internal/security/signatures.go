package security

import (
	"bytes"
	"regexp"
)

// signature 是用于标记 PHP 文件为 webshell 或可疑内容的模式。
// 强特征对应的是 shell 和后门惯用的做法、真实应用几乎不会做的事；
// 弱特征也会出现在古怪但无害的代码中，因此不在 vendor/ 和
// node_modules/ 中检查。
type signature struct {
	code     string
	severity string
	strong   bool
	re       *regexp.Regexp
	// 对正则表达式无法表达的检查，fn 用来替代 re。
	fn func([]byte) bool
}

var signatures = []signature{
	{"eval-decoded", SeverityCritical, true, regexp.MustCompile(`(?i)\b(?:eval|assert)\s*\(\s*(?:@\s*)?(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|convert_uudecode)\s*\(`), nil},
	{"exec-input", SeverityCritical, true, regexp.MustCompile(`(?i)\b(?:eval|assert|system|exec|shell_exec|passthru|popen|proc_open|pcntl_exec)\s*\(\s*(?:@\s*)?(?:\(\s*string\s*\)\s*)?\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES)\b`), nil},
	{"call-input", SeverityCritical, true, regexp.MustCompile(`\$_(?:GET|POST|REQUEST|COOKIE)\s*\[[^\]]{1,40}\]\s*\(`), nil},
	{"known-shell", SeverityCritical, true, regexp.MustCompile(`(?i)(?:FilesMan|WSOsetcookie|wso_version|c99shell|r57shell|b374k|IndoXploit|Alfa_?Shell|marijuana shell|Uname:.{0,80}Safe mode)`), nil},
	{"preg-eval", SeverityHigh, true, regexp.MustCompile(`preg_replace\s*\(\s*['"][/#@~!|][^'"\n]{0,200}[/#@~!|][imsuxADSUXJ]*e[imsuxADSUXJ]*['"]\s*,`), nil},
	{"backtick-input", SeverityCritical, true, regexp.MustCompile("`[^`\n]{0,40}\\$_(?:GET|POST|REQUEST|COOKIE)\\b"), nil},
	{"encoded-blob", SeverityMedium, false, nil, longEncoded},
	{"uploader", SeverityHigh, false, regexp.MustCompile(`(?i)move_uploaded_file\s*\(\s*\$_FILES`), nil},
}

// longEncoded 查找连续 2000 个 base64 字符的片段：
// 藏在代码中的载荷通常如此，人写的代码则不会。
func longEncoded(content []byte) bool {
	run := 0
	for _, c := range content {
		if c >= 'A' && c <= 'Z' || c >= 'a' && c <= 'z' || c >= '0' && c <= '9' || c == '+' || c == '/' {
			if run++; run >= 2000 {
				return true
			}
		} else {
			run = 0
		}
	}
	return false
}

// phpExtensions 会被 Web 服务器当作 PHP 执行（或本应如此）。
var phpExtensions = map[string]bool{
	".php": true, ".phtml": true, ".php3": true, ".php4": true, ".php5": true, ".php7": true,
	".php8": true, ".phar": true, ".inc": true, ".pht": true, ".phps": true, ".suspected": true,
}

// imageExtensions 正常情况下绝不会包含 PHP 代码。
var imageExtensions = map[string]bool{
	".jpg": true, ".jpeg": true, ".png": true, ".gif": true, ".ico": true, ".webp": true, ".bmp": true,
}

// match 返回在 PHP 文件内容中发现的最强特征。
// thirdParty 表示文件位于 vendor/ 或 node_modules/ 下。
func match(content []byte, thirdParty bool, size int64) (signature, bool) {
	best, found := signature{}, false
	for _, s := range signatures {
		if thirdParty && !s.strong {
			continue
		}
		// 上传处理代码随处可见；只有几乎不做其他事的小文件
		// 才视为上传型 webshell。
		if s.code == "uploader" && size > 2048 {
			continue
		}
		hit := s.fn != nil && s.fn(content) || s.re != nil && s.re.Match(content)
		if hit && (!found || rank(s.severity) > rank(best.severity)) {
			best, found = s, true
		}
	}
	return best, found
}

func rank(severity string) int {
	switch severity {
	case SeverityCritical:
		return 4
	case SeverityHigh:
		return 3
	case SeverityMedium:
		return 2
	}
	return 1
}

// hasPHP 查找 PHP 开始标签（用于本不应包含它的文件）。
func hasPHP(content []byte) bool {
	return bytes.Contains(bytes.ToLower(content), []byte("<?php"))
}
