package update

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/panel"
)

func TestCompare(t *testing.T) {
	for _, c := range []struct {
		a, b string
		want int
	}{
		{"1.0.0", "1.0.0", 0},
		{"1.0.1", "1.0.0", 1},
		{"1.10.0", "1.9.9", 1},
		{"1.0.0-beta.1", "1.0.0", -1},
		{"1.0.0-beta.2", "1.0.0-beta.10", -1},
		{"1.0.0-alpha", "1.0.0-alpha.1", -1},
		{"1.0.0-rc.1", "1.0.0-beta.9", 1},
		{"1.0.0-1", "1.0.0-alpha", -1},
		{"1.0.0+build.5", "1.0.0", 0},
		{"dev", "0.0.1", -1},
		{"0.0.1", "dev", 1},
	} {
		if got := Compare(c.a, c.b); got != c.want {
			t.Errorf("Compare(%s, %s) = %d, want %d", c.a, c.b, got, c.want)
		}
	}
}

// fakeSource 提供一个 GitHub 风格的发行版列表和归档文件。
type fakeSource struct {
	srv      *httptest.Server
	releases []map[string]any
	files    map[string][]byte
}

func newSource(t *testing.T) *fakeSource {
	f := &fakeSource{files: map[string][]byte{}}
	f.srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		path := r.URL.Path
		if path == "/releases" {
			_ = json.NewEncoder(w).Encode(f.releases)
			return
		}
		data, ok := f.files[path]
		if !ok {
			http.NotFound(w, r)
			return
		}
		_, _ = w.Write(data)
	}))
	t.Cleanup(f.srv.Close)
	return f
}

// publish 在 version 的最小发行版本之上添加一个发行版，其归档文件包含
// files（path => content）。
func (f *fakeSource) publish(t *testing.T, version string, prerelease bool, extra map[string]string) {
	t.Helper()
	files := map[string]string{
		"VERSION":                          version + "\n",
		"bin/cpx-agent":                 "#!/bin/sh\necho " + version + "\n",
		"panel/artisan":                    "#!/usr/bin/env php\n<?php\n",
		"panel/public/index.php":           "<?php\n",
		"panel/vendor/autoload.php":        "<?php\n",
		"panel/bootstrap/cache/.gitignore": "*\n",
	}
	for k, v := range extra {
		files[k] = v
	}
	archive := tarGz(t, files)
	name := ArchiveName(version, "amd64")
	sum := sha256.Sum256(archive)
	f.files["/dl/"+version+"/"+name] = archive
	f.files["/dl/"+version+"/SHA256SUMS"] = []byte(hex.EncodeToString(sum[:]) + "  " + name + "\n")
	f.releases = append(f.releases, map[string]any{
		"tag_name": "v" + version, "name": "Cpx " + version, "body": "- Notes of " + version,
		"draft": false, "prerelease": prerelease, "published_at": "2026-10-19T08:00:00Z",
		"html_url": f.srv.URL + "/releases/v" + version,
		"assets": []map[string]any{
			{"name": name, "browser_download_url": f.srv.URL + "/dl/" + version + "/" + name, "size": len(archive)},
			{"name": "SHA256SUMS", "browser_download_url": f.srv.URL + "/dl/" + version + "/SHA256SUMS"},
		},
	})
}

func tarGz(t *testing.T, files map[string]string) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	for name, content := range files {
		mode := int64(0o644)
		if strings.HasPrefix(name, "bin/") || strings.HasSuffix(name, "artisan") {
			mode = 0o755
		}
		if err := tw.WriteHeader(&tar.Header{Name: "./" + name, Mode: mode, Size: int64(len(content)), Typeflag: tar.TypeReg}); err != nil {
			t.Fatal(err)
		}
		if _, err := tw.Write([]byte(content)); err != nil {
			t.Fatal(err)
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	if err := gz.Close(); err != nil {
		t.Fatal(err)
	}
	return buf.Bytes()
}

// installed 返回一个按 install.sh 的方式装好 0.1.0 发行版的模拟器，
// 以及它的 Manager。
func installed(t *testing.T, src *fakeSource) (*host.Simulator, *Manager) {
	t.Helper()
	sim, err := host.NewSimulator(t.TempDir(), "8.5")
	if err != nil {
		t.Fatal(err)
	}
	write := func(abs, content string) {
		t.Helper()
		if err := os.MkdirAll(filepath.Dir(sim.Path(abs)), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(sim.Path(abs), []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	rel := panel.ReleasesDir + "/0.1.0"
	write(rel+"/VERSION", "0.1.0\n")
	write(rel+"/bin/cpx-agent", "")
	write(rel+"/panel/artisan", "")
	write(rel+"/panel/public/index.php", "<?php\n")
	if err := os.Symlink("releases/0.1.0", sim.Path(panel.CurrentLink)); err != nil {
		t.Fatal(err)
	}
	cfg, _ := json.Marshal(panel.Config{PHP: "8.5", Source: src.srv.URL + "/releases"})
	write(panel.ConfigFile, string(cfg))
	write(panel.EnvFile, "APP_NAME=Cpx\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_PORT=5433\nDB_DATABASE=cpx\nDB_USERNAME=cpx\nDB_PASSWORD=\"s3cret\"\n")
	if err := os.MkdirAll(sim.Path(panel.StorageDir), 0o755); err != nil {
		t.Fatal(err)
	}
	f, err := os.OpenFile(sim.Path("/etc/passwd"), os.O_APPEND|os.O_WRONLY, 0)
	if err != nil {
		t.Fatal(err)
	}
	fmt.Fprintln(f, "cpx:x:998:998:Cpx panel:/var/lib/cpx/panel:/usr/sbin/nologin")
	f.Close()

	m := NewManager(sim, "0.1.0", "amd64")
	m.wait = time.Millisecond
	return sim, m
}

// finish 等待一个在进程内启动的运行结束。
func finish(t *testing.T, m *Manager, run string) string {
	t.Helper()
	deadline := time.Now().Add(10 * time.Second)
	for time.Now().Before(deadline) {
		chunk, err := m.ReadRun(run, 0)
		if err != nil {
			t.Fatal(err)
		}
		if chunk.Done {
			// 最终结果在最后一行之前保存。
			st, _ := m.Status()
			if st.Running == "" {
				return chunk.Data
			}
		}
		time.Sleep(10 * time.Millisecond)
	}
	chunk, _ := m.ReadRun(run, 0)
	t.Fatalf("run %s did not finish:\n%s", run, chunk.Data)
	return ""
}

func current(t *testing.T, sim *host.Simulator) string {
	t.Helper()
	v, err := panel.CurrentVersion(sim)
	if err != nil {
		t.Fatal(err)
	}
	return v
}

func TestCheckFollowsTheChannel(t *testing.T) {
	src := newSource(t)
	src.publish(t, "0.1.0", false, nil)
	src.publish(t, "0.2.0", false, nil)
	src.publish(t, "0.3.0-beta.1", true, nil)
	// 没有本服务器归档文件的发行版不提供。
	src.releases = append(src.releases, map[string]any{"tag_name": "v0.2.5", "draft": false, "assets": []any{}})
	_, m := installed(t, src)
	ctx := context.Background()

	st, err := m.Check(ctx, CheckSpec{Channel: Stable})
	if err != nil {
		t.Fatal(err)
	}
	if !st.Installed || st.Version != "0.1.0" || len(st.Releases) != 1 || st.Releases[0].Version != "0.2.0" {
		t.Fatalf("stable: %+v", st)
	}
	if st.Releases[0].Notes != "- Notes of 0.2.0" || st.CheckedAt == "" {
		t.Errorf("release: %+v", st.Releases[0])
	}
	st, err = m.Check(ctx, CheckSpec{Channel: Beta})
	if err != nil {
		t.Fatal(err)
	}
	if len(st.Releases) != 2 || st.Releases[0].Version != "0.3.0-beta.1" || st.Channel != Beta {
		t.Fatalf("beta: %+v", st.Releases)
	}
	if _, err := m.Check(ctx, CheckSpec{Channel: "nightly"}); err == nil {
		t.Error("an unknown channel was accepted")
	}

	// 当来源无法访问时，之前找到的仍继续提供。
	src.srv.Close()
	st, err = m.Check(ctx, CheckSpec{Channel: Beta})
	var op *OperationError
	if !errors.As(err, &op) || len(st.Releases) != 2 || st.CheckError == "" {
		t.Fatalf("unreachable source: err %v, status %+v", err, st)
	}
}

func TestUpgradeSwitchesAndKeepsThePreviousRelease(t *testing.T) {
	src := newSource(t)
	src.publish(t, "0.2.0", false, map[string]string{"bin/cpx": "#!/bin/sh\n"})
	sim, m := installed(t, src)
	ctx := context.Background()
	var applied int
	m.ApplyPanel = func(context.Context) error { applied++; return nil }
	if _, err := m.Check(ctx, CheckSpec{}); err != nil {
		t.Fatal(err)
	}
	started, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "u1"})
	if err != nil {
		t.Fatal(err)
	}
	if started.From != "0.1.0" || started.To != "0.2.0" {
		t.Fatalf("started %+v", started)
	}
	log := finish(t, m, "u1")
	for _, want := range []string{"▸ Downloading", "▸ Verifying", "▸ Putting the panel into maintenance mode", "▸ Updating the database", "▸ Activating Cpx 0.2.0", "▸ Checking", "✓ Cpx 0.2.0 installed."} {
		if !strings.Contains(log, want) {
			t.Errorf("log lacks %q:\n%s", want, log)
		}
	}
	if v := current(t, sim); v != "0.2.0" {
		t.Fatalf("current is %s", v)
	}
	st, err := m.Status()
	if err != nil {
		t.Fatal(err)
	}
	if st.Previous != "0.1.0" || st.Last == nil || st.Last.Status != "succeeded" || len(st.Releases) != 0 {
		t.Fatalf("status %+v / last %+v", st, st.Last)
	}
	if applied != 1 {
		t.Errorf("panel setup applied %d times", applied)
	}
	// 共享的设置和 storage 被链接到新发行版本中。
	if target, err := os.Readlink(sim.Path(panel.ReleasesDir + "/0.2.0/panel/.env")); err != nil || !strings.HasSuffix(target, "etc/cpx/panel.env") {
		t.Errorf(".env link %q, %v", target, err)
	}
	if _, err := os.Stat(sim.Path(panel.ReleasesDir + "/0.2.0/panel/storage")); err != nil {
		t.Errorf("storage link: %v", err)
	}
	// 命令行在 PATH 上并跟随 current。
	if target, err := os.Readlink(sim.Path(panel.CLILink)); err != nil || target != "/opt/cpx/current/bin/cpx" {
		t.Errorf("cpx link %q, %v", target, err)
	}
	// 维护模式、用新代码执行迁移、worker 重启。
	for _, want := range []string{
		"runuser -u cpx -- env -C /opt/cpx/releases/0.1.0/panel php8.5 artisan down",
		"systemctl stop cpx-panel-queue cpx-panel-backups cpx-panel-scheduler",
		"pg_dump --host=127.0.0.1 --port=5433 --username=cpx",
		"runuser -u cpx -- env -C /opt/cpx/releases/0.2.0/panel php8.5 artisan migrate --force",
		"systemctl start cpx-panel-queue cpx-panel-backups cpx-panel-scheduler",
		"runuser -u cpx -- env -C /opt/cpx/releases/0.2.0/panel php8.5 artisan up",
	} {
		if !sim.Ran(want) {
			t.Errorf("did not run %q", want)
		}
	}
	for _, c := range sim.Commands() {
		if c.Name == "pg_dump" && !contains(c.Env, "PGPASSWORD=s3cret") {
			t.Errorf("pg_dump without the panel's password: %v", c.Env)
		}
	}
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "u2"}); err == nil {
		t.Error("the running release was installed again")
	}
}

func contains(list []string, s string) bool {
	for _, x := range list {
		if x == s {
			return true
		}
	}
	return false
}

func TestFailedHealthCheckRollsBack(t *testing.T) {
	src := newSource(t)
	src.publish(t, "0.2.0", false, nil)
	sim, m := installed(t, src)
	ctx := context.Background()
	healthy := map[string]bool{"0.1.0": true}
	m.Health = func(context.Context) error {
		if v := current(t, sim); !healthy[v] {
			return fmt.Errorf("https://127.0.0.1:8443/up answered HTTP 500")
		}
		return nil
	}
	if _, err := m.Check(ctx, CheckSpec{}); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "bad"}); err != nil {
		t.Fatal(err)
	}
	log := finish(t, m, "bad")
	for _, want := range []string{"↺ Going back to Cpx 0.1.0", "↺ Returning the panel database to before the update", "↺ Cpx 0.1.0 is running again", "✗ health check failed"} {
		if !strings.Contains(log, want) {
			t.Errorf("log lacks %q:\n%s", want, log)
		}
	}
	if !strings.Contains(log, "Cpx 0.1.0 keeps running.") {
		t.Errorf("the result does not say what runs:\n%s", log)
	}
	if v := current(t, sim); v != "0.1.0" {
		t.Fatalf("current is %s after the rollback", v)
	}
	if _, err := os.Stat(sim.Path(panel.ReleasesDir + "/0.2.0")); !os.IsNotExist(err) {
		t.Errorf("the failed release was kept: %v", err)
	}
	if !sim.Ran("pg_restore --host=127.0.0.1 --port=5433 --username=cpx --no-password --clean") || !sim.Ran("psql --host=127.0.0.1 --port=5433 --username=cpx --no-password -X -q -v ON_ERROR_STOP=1 --single-transaction") {
		t.Error("the database snapshot was not restored")
	}
	st, _ := m.Status()
	if st.Last == nil || st.Last.Status != "rolled_back" || st.Previous != "" || len(st.Releases) != 1 {
		t.Fatalf("status %+v / last %+v", st, st.Last)
	}
}

func TestBadChecksumChangesNothing(t *testing.T) {
	src := newSource(t)
	src.publish(t, "0.2.0", false, nil)
	src.files["/dl/0.2.0/SHA256SUMS"] = []byte(strings.Repeat("0", 64) + "  " + ArchiveName("0.2.0", "amd64") + "\n")
	sim, m := installed(t, src)
	ctx := context.Background()
	if _, err := m.Check(ctx, CheckSpec{}); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "sum"}); err != nil {
		t.Fatal(err)
	}
	log := finish(t, m, "sum")
	if !strings.Contains(log, "does not match its SHA-256 sum") || strings.Contains(log, "↺") {
		t.Errorf("log:\n%s", log)
	}
	if sim.Ran("runuser") || sim.Ran("systemctl") {
		t.Error("something was changed before the archive was verified")
	}
	if v := current(t, sim); v != "0.1.0" {
		t.Fatalf("current is %s", v)
	}
	st, _ := m.Status()
	if st.Last == nil || st.Last.Status != "failed" {
		t.Fatalf("last %+v", st.Last)
	}
}

func TestFailedMigrationRestoresTheDatabase(t *testing.T) {
	src := newSource(t)
	src.publish(t, "0.2.0", false, nil)
	sim, m := installed(t, src)
	ctx := context.Background()
	m.Fail = func(step string) error {
		if step == "migrate" {
			return errors.New("SQLSTATE[42P07]: relation already exists")
		}
		return nil
	}
	if _, err := m.Check(ctx, CheckSpec{}); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "mig"}); err != nil {
		t.Fatal(err)
	}
	log := finish(t, m, "mig")
	if !strings.Contains(log, "↺ Returning the panel database to before the update") || sim.Ran("systemctl restart") {
		t.Errorf("log:\n%s", log)
	}
	if v := current(t, sim); v != "0.1.0" {
		t.Fatalf("current is %s", v)
	}
}

func TestRollbackUndoesTheReleasesMigrations(t *testing.T) {
	src := newSource(t)
	src.publish(t, "0.2.0", false, nil)
	sim, m := installed(t, src)
	ctx := context.Background()
	if _, err := m.Rollback(ctx, RollbackSpec{Run: "r0"}); err == nil {
		t.Error("rolled back without a previous release")
	}
	if _, err := m.Check(ctx, CheckSpec{}); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "u1"}); err != nil {
		t.Fatal(err)
	}
	finish(t, m, "u1")
	// 升级添加了迁移批次 7。
	st, _ := m.loadState()
	st.Batch = 7
	if err := m.saveState(st); err != nil {
		t.Fatal(err)
	}

	if _, err := m.Rollback(ctx, RollbackSpec{Run: "r1"}); err != nil {
		t.Fatal(err)
	}
	log := finish(t, m, "r1")
	if !strings.Contains(log, "✓ Back on Cpx 0.1.0.") {
		t.Errorf("log:\n%s", log)
	}
	if !sim.Ran("runuser -u cpx -- env -C /opt/cpx/releases/0.2.0/panel php8.5 artisan migrate:rollback --batch=7 --force") {
		t.Error("the release's migrations were not rolled back with its own code")
	}
	if v := current(t, sim); v != "0.1.0" {
		t.Fatalf("current is %s", v)
	}
	status, _ := m.Status()
	if status.Previous != "" || len(status.Releases) != 1 || status.Last.Kind != "rollback" {
		t.Fatalf("status %+v", status)
	}
	if _, err := os.Stat(sim.Path(panel.ReleasesDir + "/0.2.0/VERSION")); err != nil {
		t.Errorf("the release rolled back from was removed while its code may still run: %v", err)
	}
}

func TestOneRunAtATime(t *testing.T) {
	src := newSource(t)
	src.publish(t, "0.2.0", false, nil)
	_, m := installed(t, src)
	ctx := context.Background()
	if _, err := m.Check(ctx, CheckSpec{}); err != nil {
		t.Fatal(err)
	}
	unlock, err := m.lock()
	if err != nil {
		t.Fatal(err)
	}
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "u1"}); !errors.Is(err, ErrBusy) {
		t.Errorf("started while another run held the lock: %v", err)
	}
	unlock()
	m.Spawn = func(context.Context, string) error { return nil } // 已启动，从不运行
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "u2"}); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Start(ctx, StartSpec{Version: "0.2.0", Run: "u3"}); !errors.Is(err, ErrBusy) {
		t.Errorf("started while another run was starting: %v", err)
	}
	// 一个进程从未获取锁的运行，最终以被中断结束。
	m.now = func() time.Time { return time.Now().Add(time.Hour) }
	st, err := m.Status()
	if err != nil {
		t.Fatal(err)
	}
	if st.Running != "" || st.Last == nil || st.Last.Status != "failed" || st.Last.Run != "u2" {
		t.Fatalf("status %+v / last %+v", st, st.Last)
	}
}

func TestUnpackStaysInside(t *testing.T) {
	dir := t.TempDir()
	for _, hd := range []*tar.Header{
		{Name: "../evil", Typeflag: tar.TypeReg, Mode: 0o644},
		{Name: "panel/link", Typeflag: tar.TypeSymlink, Linkname: "../../../etc/passwd"},
		{Name: "panel/abs", Typeflag: tar.TypeSymlink, Linkname: "/etc/passwd"},
		{Name: "dev", Typeflag: tar.TypeChar},
	} {
		var buf bytes.Buffer
		gz := gzip.NewWriter(&buf)
		tw := tar.NewWriter(gz)
		_ = tw.WriteHeader(hd)
		_ = tw.Close()
		_ = gz.Close()
		archive := filepath.Join(dir, "a.tar.gz")
		if err := os.WriteFile(archive, buf.Bytes(), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := unpack(archive, filepath.Join(dir, "out")); err == nil {
			t.Errorf("%s (%c) was unpacked", hd.Name, hd.Typeflag)
		}
	}
}

func TestSetupWritesThePanelUnits(t *testing.T) {
	src := newSource(t)
	sim, m := installed(t, src)
	ctx := context.Background()
	webs := 0
	m.Web = func(context.Context) (any, error) { webs++; return map[string]int{"port": 8443}, nil }
	if err := os.MkdirAll(sim.Path("/etc/needrestart"), 0o755); err != nil {
		t.Fatal(err)
	}
	res, err := m.Setup(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Changed) != 3 || webs != 1 {
		t.Fatalf("setup %+v, web %d", res, webs)
	}
	unit, err := os.ReadFile(sim.Path("/etc/systemd/system/cpx-panel-backups.service"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(unit), "ExecStart=/usr/bin/php8.5 /opt/cpx/current/panel/artisan queue:work backups --queue=backups") || !strings.Contains(string(unit), "User=cpx") {
		t.Errorf("unit:\n%s", unit)
	}
	// needrestart 不碰这些 worker：重启会杀死一个正在等待 agent 的任务。
	conf, err := os.ReadFile(sim.Path("/etc/needrestart/conf.d/cpx.conf"))
	if err != nil || !strings.Contains(string(conf), "$nrconf{override_rc}->{qr(^cpx-panel-)} = 0;") {
		t.Errorf("needrestart: %v\n%s", err, conf)
	}
	res, err = m.Setup(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Changed) != 0 {
		t.Errorf("a second setup changed %v", res.Changed)
	}
}
