package app

import (
	goflag "flag"
	"os"
	"path/filepath"
	"testing"
)

var update = goflag.Bool("update", false, "rewrite docs/cli.md")

// TestReferenceIsCurrent 在命令、选项或帮助文本发生变化但 docs/ 中的参考文档
// 未同步时失败；-update 会重写该文档。
func TestReferenceIsCurrent(t *testing.T) {
	want := Reference()
	path := filepath.Join("..", "..", "..", "docs", "cli.md")
	if *update {
		if err := os.WriteFile(path, []byte(want), 0o644); err != nil {
			t.Fatal(err)
		}
		return
	}
	got, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("%v (run: go test ./internal/app -run TestReferenceIsCurrent -update)", err)
	}
	if string(got) != want {
		t.Errorf("docs/cli.md is out of date: run go test ./internal/app -run TestReferenceIsCurrent -update")
	}
}
