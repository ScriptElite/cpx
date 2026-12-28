//go:build realhost

// 此测试将真实的 PostgreSQL 集群升级到 Cpx 提供的最新
// 大版本：先故意制造一次失败（所有内容必须保持原状），
// 然后真正升级，最后删除旧集群。Cpx 自有的
// 集群（端口 5433，同为旧版本）必须保持不受影响。该测试
// 需要 root、一个较旧的客户集群（5432 上的 "main"，若缺失
// 则由 Ubuntu 的 PostgreSQL 16 在此创建）并会更改机器：
//
//	sudo CPX_DB_UPGRADE=postgresql go test -tags realhost -run TestRealUpgrade ./internal/database
//
// 新版本来自 PostgreSQL 仓库，除非其二进制文件
// 已经存在（/usr/lib/postgresql/18/bin）。
package database

import (
	"bytes"
	"context"
	"errors"
	"os"
	"strings"
	"testing"
)

func TestRealUpgradePostgreSQL(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	if os.Getenv("CPX_DB_UPGRADE") != PostgreSQL {
		t.Skip("set CPX_DB_UPGRADE=postgresql")
	}
	h := serviceHost{}
	m := NewManager(h)
	ctx := context.Background()
	sh := func(script string) string {
		t.Helper()
		out, err := h.sh(ctx, script)
		if err != nil {
			t.Fatalf("%s: %v\n%s", script, err, out)
		}
		return strings.TrimSpace(out)
	}

	old := m.pgMainVersion()
	if old == "" {
		sh("DEBIAN_FRONTEND=noninteractive apt-get install -y -q postgresql-16 && (pg_lsclusters -h | grep -q '^16 main' || pg_createcluster --port 5432 16 main) && pg_ctlcluster 16 main start || true")
		old = m.pgMainVersion()
	}
	to := UpgradeTarget(PostgreSQL, old)
	if to == "" {
		t.Skipf("the customers' cluster is on %q already", old)
	}
	// Cpx 自有的集群运行在同一版本上；升级不得
	// 触碰它。
	if !m.exists("/etc/postgresql/" + old + "/cpx") {
		sh("pg_createcluster --port 5433 " + old + " cpx")
	}
	sh("pg_ctlcluster " + old + " cpx start || true")
	panelSQL := func(q string) string {
		return sh("runuser -u postgres -- psql -X -At -p 5433 -d postgres -c \"" + q + "\"")
	}
	panelSQL("DROP TABLE IF EXISTS canary; CREATE TABLE canary AS SELECT generate_series(1, 3) AS id")

	if _, err := m.Install(ctx, InstallSpec{Product: PostgreSQL}); err != nil {
		t.Fatal(err)
	}
	const db, user = "acme_upgrade", "acme_upgrade_app"
	_, _ = m.DeleteUser(ctx, UserRef{Server: PostgreSQL, Name: user})
	_, _ = m.DeleteDatabase(ctx, DeleteSpec{Server: PostgreSQL, Name: db})
	if _, err := m.CreateDatabase(ctx, DatabaseSpec{Server: PostgreSQL, Name: db, Site: "acme.test"}); err != nil {
		t.Fatal(err)
	}
	if _, err := m.ApplyUser(ctx, UserSpec{Server: PostgreSQL, Name: user, Password: realPassword, Grants: []Grant{{db, AccessAll}}}); err != nil {
		t.Fatal(err)
	}
	q := func(sql string) (string, error) { return client(PostgreSQL, "127.0.0.1", user, realPassword, db, sql) }
	if _, err := q(`CREATE TABLE orders (id bigserial PRIMARY KEY, note text);
INSERT INTO orders (note) SELECT 'order ' || g FROM generate_series(1, 120000) g;
CREATE TABLE events (at date NOT NULL, kind text) PARTITION BY RANGE (at);
CREATE TABLE events_2025 PARTITION OF events FOR VALUES FROM ('2025-01-01') TO ('2026-01-01');
CREATE TABLE events_2026 PARTITION OF events FOR VALUES FROM ('2026-01-01') TO ('2027-01-01');
INSERT INTO events SELECT DATE '2025-06-01' + (g % 400), 'k' || g FROM generate_series(1, 5000) g;
CREATE SCHEMA reports;
CREATE TABLE reports."Summary Table" (v int);
INSERT INTO reports."Summary Table" VALUES (1), (2);
CREATE UNLOGGED TABLE cache (k text);
INSERT INTO cache VALUES ('a');`); err != nil {
		t.Fatal(err)
	}
	const count = "SELECT (SELECT count(*) FROM orders) || '/' || (SELECT count(*) FROM events) || '/' || (SELECT count(*) FROM reports.\"Summary Table\") || '/' || (SELECT max(id) FROM orders)"
	before, err := q(count)
	if err != nil {
		t.Fatal(err)
	}

	// 最后一步检查失败会将所有内容恢复原状。
	var log bytes.Buffer
	_, err = m.Upgrade(ctx, UpgradeSpec{Product: PostgreSQL, Log: &log, Fail: func(step string) error {
		if step == "verify" {
			return errors.New("broken on purpose")
		}
		return nil
	}})
	t.Logf("failed upgrade:\n%s", log.String())
	if err == nil || !strings.Contains(err.Error(), "broken on purpose") {
		t.Fatalf("error %v", err)
	}
	if got := m.pgMainVersion(); got != old || m.exists("/etc/postgresql/"+to+"/main") {
		t.Fatalf("after the rollback the main cluster is %s", got)
	}
	if got, err := q(count); err != nil || got != before {
		t.Fatalf("after the rollback: %q %v (before %q)", got, err, before)
	}
	if _, err := q("INSERT INTO orders (note) VALUES ('after rollback')"); err != nil {
		t.Fatalf("not writable after the rollback: %v", err)
	}
	before, _ = q(count)

	log.Reset()
	res, err := m.Upgrade(ctx, UpgradeSpec{Product: PostgreSQL, To: to, Log: &log})
	t.Logf("upgrade:\n%s", log.String())
	if err != nil {
		t.Fatal(err)
	}
	if res.From != old || res.To != to || !strings.HasPrefix(res.Version, to+".") {
		t.Errorf("result %+v", res)
	}
	if got, err := q("SELECT current_setting('server_version_num')::int / 10000"); err != nil || got != to {
		t.Fatalf("customers reach version %q %v", got, err)
	}
	if got, err := q(count); err != nil || got != before {
		t.Fatalf("after the upgrade: %q %v (before %q)", got, err, before)
	}
	if _, err := q("INSERT INTO orders (note) VALUES ('after upgrade')"); err != nil {
		t.Fatalf("not writable after the upgrade: %v", err)
	}
	if st := sh("pg_lsclusters -h " + old + " main"); !strings.Contains(st, "down") {
		t.Errorf("old cluster: %s", st)
	}
	if got := panelSQL("SELECT count(*) FROM canary"); got != "3" {
		t.Errorf("Cpx's own cluster: %q", got)
	}
	if !m.exists(res.Kept.Dump+"/"+db+".sql.gz") || !m.exists(res.Kept.Dump+"/globals.sql") {
		t.Errorf("dumps missing in %s", res.Kept.Dump)
	}

	if err := m.RemoveOld(ctx, PostgreSQL, nil); err != nil {
		t.Fatal(err)
	}
	if m.exists("/etc/postgresql/"+old+"/main") || !m.exists("/usr/lib/postgresql/"+old+"/bin/postgres") {
		t.Error("old cluster left, or the packages Cpx's own cluster needs removed")
	}
	if got := panelSQL("SELECT count(*) FROM canary"); got != "3" {
		t.Errorf("Cpx's own cluster after the removal: %q", got)
	}
	_, _ = m.DeleteUser(ctx, UserRef{Server: PostgreSQL, Name: user})
	_, _ = m.DeleteDatabase(ctx, DeleteSpec{Server: PostgreSQL, Name: db})
}
