package database

import (
	"bytes"
	"compress/gzip"
	"context"
	"io"
	"strings"
	"testing"
)

func TestExportAndImport(t *testing.T) {
	m, _ := newSim(t)
	ctx := context.Background()
	if _, err := m.Install(ctx, InstallSpec{Product: MariaDB}); err != nil {
		t.Fatal(err)
	}
	if _, err := m.CreateDatabase(ctx, DatabaseSpec{Server: MySQL, Name: "acme_shop"}); err != nil {
		t.Fatal(err)
	}

	ex, err := m.Export(ctx, MySQL, "acme_shop")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasSuffix(ex.File, ".sql.gz") || ex.Size == 0 || ex.Name != "acme_shop" {
		t.Fatalf("export %+v", ex)
	}

	var gz []byte
	offset := int64(0)
	for {
		c, err := m.ReadExport(ex.File, offset)
		if err != nil {
			t.Fatal(err)
		}
		gz = append(gz, c.Data...)
		offset = c.Offset
		if offset >= c.Size {
			break
		}
	}
	zr, err := gzip.NewReader(bytes.NewReader(gz))
	if err != nil {
		t.Fatal(err)
	}
	body, err := io.ReadAll(zr)
	if err != nil {
		t.Fatal(err)
	}
	zr.Close()
	if !strings.Contains(string(body), "dump of acme_shop") {
		t.Fatalf("dump: %q", body)
	}

	// .sql.gz 可以重新加载（会检测 gzip），纯 SQL 也可以。
	if err := m.Import(ctx, ImportSpec{Server: MySQL, Name: "acme_shop"}, bytes.NewReader(gz)); err != nil {
		t.Fatal(err)
	}
	if err := m.Import(ctx, ImportSpec{Server: MySQL, Name: "acme_shop"}, strings.NewReader(string(body))); err != nil {
		t.Fatal(err)
	}

	if _, err := m.ReadExport("../../etc/passwd", 0); err == nil {
		t.Fatal("a path outside BackupDir was read")
	}
}
