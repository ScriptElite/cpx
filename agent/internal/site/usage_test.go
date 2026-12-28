package site

import (
	"context"
	"errors"
	"os"
	"strings"
	"testing"
)

func TestDiskUsage(t *testing.T) {
	m, sim := newTest(t)
	home := sim.Path("/home/coffee")
	if err := os.MkdirAll(home+"/web/coffeeworkshop.example/public_html", 0o755); err != nil {
		t.Fatal(err)
	}
	big := home + "/web/coffeeworkshop.example/public_html/big.bin"
	if err := os.WriteFile(big, []byte(strings.Repeat("x", 200_000)), 0o644); err != nil {
		t.Fatal(err)
	}
	// 同一文件的第二个名字只计一次；链接不被跟随。
	if err := os.Link(big, home+"/copy.bin"); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("/etc", home+"/etc"); err != nil {
		t.Fatal(err)
	}
	// 站点文件夹内的占用也会单独展示。
	if err := os.WriteFile(home+"/web/coffeeworkshop.example/public_html/index.html", []byte(strings.Repeat("y", 50_000)), 0o644); err != nil {
		t.Fatal(err)
	}

	got, err := m.DiskUsage(context.Background(), DiskSpec{Users: []string{"coffee", "bos"}})
	if err != nil {
		t.Fatal(err)
	}
	if b := got["coffee"].Bytes; b < 200_000 || b > 400_000 {
		t.Errorf("coffee uses %d bytes", b)
	}
	if f := got["coffee"].Files; f != 3 { // big.bin、index.html 和符号链接
		t.Errorf("coffee has %d files", f)
	}
	if s := got["coffee"].Sites["coffeeworkshop.example"]; s < 50_000 || s > got["coffee"].Bytes {
		t.Errorf("the site's folder uses %d bytes", s)
	}
	if got["bos"].Bytes != 0 || len(got["bos"].Sites) != 0 {
		t.Errorf("an account without a home uses %+v", got["bos"])
	}

	var v *ValidationError
	if _, err := m.DiskUsage(context.Background(), DiskSpec{Users: []string{"../etc"}}); !errors.As(err, &v) {
		t.Errorf("bad name: %v", err)
	}
}
