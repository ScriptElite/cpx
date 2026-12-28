package i18n

import (
	"go/ast"
	"go/parser"
	"go/token"
	"io/fs"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"testing"
)

// leftover 查找旧语言遗留的字符：以英语作为源语言后，
// 任何面向人员的消息都不应包含这些字符。
var leftover = regexp.MustCompile(`[\x{00e7}\x{011f}\x{0131}\x{00f6}\x{015f}\x{00fc}\x{00c7}\x{011e}\x{0130}\x{00d6}\x{015e}\x{00dc}]`)

// notForPeople 列出并非面板消息的历史遗留字面量：
// 示例数据以及写入服务器文件的内容。
var notForPeople = map[string]bool{
	// 写入服务器上的文件。
	"; %s. Change these on the panel's Services → PHP versions page.\n":                    true,
	"SSH hardening and port (Security > Login security). Read first, so these values win.": true,
	"ModSecurity is not installed; install it from Software Management first":              true,
	"Off": true, "Monitor only": true, "server setting": true, "WAF of ": true, ": Off": true,
	"Sandbox": true, " nobody may fetch (Security scan).": true, "Auto-reply": true, " (restored)": true,
	"Postfix (sending and receiving mail)": true, "ClamAV (virus scanner)": true,
	"ClamAV signature updater": true, "Cron (scheduled tasks)": true,
	"Panel job queue": true, "Panel scheduler": true, "Panel backup queue": true,
	"PostgreSQL (panel database)": true, "Other processes": true,
}

type found struct {
	literals map[string]string // 遗留字面量 => 位置
}

func scan(t *testing.T) found {
	t.Helper()
	f := found{literals: map[string]string{}}
	root := filepath.Join("..", "..")
	fset := token.NewFileSet()
	err := filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(path, ".go") || strings.HasSuffix(path, "_test.go") || strings.Contains(path, "internal/i18n/") {
			return err
		}
		file, err := parser.ParseFile(fset, path, nil, 0)
		if err != nil {
			return err
		}
		ast.Inspect(file, func(n ast.Node) bool {
			if lit, ok := n.(*ast.BasicLit); ok && lit.Kind == token.STRING {
				s, _ := strconv.Unquote(lit.Value)
				if leftover.MatchString(s) {
					f.literals[s] = fset.Position(lit.Pos()).String()
				}
			}
			return true
		})
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	return f
}

// TestNoLeftover 会在代理代码中发现旧语言文本时失败：
// 现在英语是源语言，因此旧语言字面量属于遗留文本。
func TestNoLeftover(t *testing.T) {
	f := scan(t)
	var problems []string
	for s, where := range f.literals {
		template := strings.Contains(s, "\n") && (strings.Contains(s, "{{") || strings.HasPrefix(s, "<?php") || strings.HasPrefix(s, "#"))
		if !notForPeople[s] && !template {
			problems = append(problems, where+": leftover text: "+strconv.Quote(s))
		}
	}
	sort.Strings(problems)
	for _, p := range problems {
		t.Error(p)
	}
}

func TestLocaleFallsBackToEnglishForUnknown(t *testing.T) {
	// 未知语言（例如 "de"）会回退到英语。
	ctx := WithLocale(t.Context(), "de")
	if Locale(ctx) != "en" {
		t.Fatalf("locale %q, want en", Locale(ctx))
	}
	if got := T(t.Context(), "Backup taken: %s", "2 MB"); got != "Backup taken: 2 MB" {
		t.Fatalf("got %q", got)
	}
}
