package update

import (
	"archive/tar"
	"bufio"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/panel"
)

// runSpec 描述一次运行要做什么，由 Start 或 Rollback 写入供 Execute 使用。
type runSpec struct {
	Kind    string `json:"kind"` // upgrade 或 rollback
	Run     string `json:"run"`
	From    string `json:"from"`
	To      string `json:"to"`
	Archive string `json:"archive,omitempty"`
	Sums    string `json:"sums,omitempty"`
	Sig     string `json:"sig,omitempty"`
	// Batch 是回退时要撤销的迁移批次。
	Batch int `json:"batch,omitempty"`
	// Locale 是发起者的语言，用于日志。
	Locale string `json:"locale,omitempty"`
}

// Execute 执行一次已启动的运行并记录其结束方式。辅助进程运行它
// （"cpx-agent -update-run RUN"）；它全程持有更新锁。
func (m *Manager) Execute(ctx context.Context, run string) error {
	if !runRe.MatchString(run) {
		return invalid("run %q is not valid", run)
	}
	spec, err := m.loadSpec(run)
	if err != nil {
		return opError(err)
	}
	ctx = i18n.WithLocale(ctx, spec.Locale)
	w, err := os.OpenFile(m.h.Path(runDir+"/"+run+".log"), os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
	if err != nil {
		return opError(err)
	}
	defer w.Close()
	unlock, err := m.lock()
	if err != nil {
		fmt.Fprintln(w, "✗ "+i18n.T(ctx, "Another update is running."))
		return err
	}
	defer unlock()

	x := &execution{ctx: ctx, m: m, spec: spec, w: w}
	if spec.Kind == "rollback" {
		err = x.rollback()
	} else {
		err = x.upgrade()
	}

	m.mu.Lock()
	defer m.mu.Unlock()
	st, lerr := m.loadState()
	if lerr != nil {
		st = &state{}
	}
	out := &Outcome{Run: run, Kind: spec.Kind, From: spec.From, To: spec.To, Status: "succeeded", FinishedAt: m.now().UTC().Format(time.RFC3339)}
	switch {
	case err != nil && x.recovered:
		out.Status, out.Error = "rolled_back", lastLine(err.Error())
	case err != nil:
		out.Status, out.Error = "failed", lastLine(err.Error())
	case spec.Kind == "rollback":
		st.Previous, st.Batch = "", 0
	default:
		st.Previous, st.Batch = spec.From, x.batch
	}
	st.Last, st.Running = out, ""
	if serr := m.saveState(st); serr != nil && err == nil {
		err = serr
	}
	switch {
	case err == nil && spec.Kind == "rollback":
		fmt.Fprintf(w, "✓ %s\n", i18n.T(ctx, "Back on Cpx %s.", spec.To))
	case err == nil:
		fmt.Fprintf(w, "✓ %s\n", i18n.T(ctx, "Cpx %s installed.", spec.To))
	case x.recovered:
		fmt.Fprintf(w, "✗ %s\n", i18n.T(ctx, "%s Cpx %s keeps running.", lastLine(err.Error()), spec.From))
	default:
		fmt.Fprintf(w, "✗ %s\n", lastLine(err.Error()))
	}
	return opError(err)
}

func lastLine(s string) string {
	s = strings.TrimSpace(s)
	if len(s) > 600 {
		s = "..." + s[len(s)-600:]
	}
	return strings.ReplaceAll(s, "\n", " ")
}

// execution 是一次正在进行的更新或回退。
type execution struct {
	ctx  context.Context
	m    *Manager
	spec runSpec
	w    io.Writer
	cfg  panel.Config
	db   dbConn

	// batch 是升级添加的迁移批次（0：无）。
	batch int
	// 已改动的内容，用于回退路径。
	down, stopped, snapshot, migrated, switched, restarted bool
	// recovered 在上一个版本重新运行后为 true。
	recovered bool
}

func (x *execution) step(format string, a ...any) {
	fmt.Fprintf(x.w, "▸ "+i18n.Translate(x.ctx, format)+"\n", a...)
}

func (x *execution) failpoint(step string) error {
	if x.m.Fail != nil {
		return x.m.Fail(step)
	}
	return nil
}

// run 运行一条命令，并将其输出写入日志。
func (x *execution) run(c host.Command) (string, error) {
	fmt.Fprintf(x.w, "$ %s\n", c)
	c.Stream = x.w
	return x.m.h.Run(x.ctx, c)
}

func (x *execution) quiet(c host.Command) (string, error) {
	out, err := x.m.h.Run(x.ctx, c)
	if err != nil {
		fmt.Fprintf(x.w, "$ %s\n%s\n", c, strings.TrimSpace(out))
	}
	return out, err
}

// artisan 以面板账户身份运行某个发行版本的 Artisan 命令。
func (x *execution) artisan(version string, args ...string) error {
	dir := panel.ReleasesDir + "/" + version + "/panel"
	_, err := x.run(host.AsUser(panel.User, host.Command{Name: "env", Args: append([]string{"-C", dir, "php" + x.cfg.PHP, "artisan"}, args...)}))
	return err
}

func (x *execution) systemctl(args ...string) error {
	_, err := x.run(host.Command{Name: "systemctl", Args: args})
	return err
}

func (x *execution) prepare() error {
	cfg, ok := panel.Load(x.m.h)
	if !ok {
		return fmt.Errorf("%s is missing: Cpx was not installed with install.sh", panel.ConfigFile)
	}
	x.cfg = cfg
	env, err := panel.Env(x.m.h)
	if err != nil {
		return fmt.Errorf("reading the panel's settings: %w", err)
	}
	x.db = dbConn{host: env["DB_HOST"], port: env["DB_PORT"], name: env["DB_DATABASE"], user: env["DB_USERNAME"], password: env["DB_PASSWORD"]}
	if x.db.host == "" {
		x.db.host = "127.0.0.1"
	}
	if x.db.port == "" {
		x.db.port = "5432"
	}
	if env["DB_CONNECTION"] != "pgsql" || x.db.name == "" || x.db.user == "" {
		return errors.New("the panel's database settings (DB_* in " + panel.EnvFile + ") are incomplete")
	}
	if !x.m.exists(panel.ReleasesDir + "/" + x.spec.From + "/VERSION") {
		return fmt.Errorf("the running release %s is not in %s", x.spec.From, panel.ReleasesDir)
	}
	return nil
}

// upgrade 安装 spec.To。在面板进入维护模式之前，服务器上运行的东西
// 都没有改变；之后，任何失败都会让上一个版本回来。
func (x *execution) upgrade() (err error) {
	s := x.spec
	fmt.Fprintf(x.w, "Cpx %s → %s\n", s.From, s.To)
	if err := x.prepare(); err != nil {
		return err
	}
	dir := panel.ReleasesDir + "/" + s.To
	if err := x.fetch(dir); err != nil {
		_ = os.RemoveAll(x.m.h.Path(dir + ".tmp"))
		return err
	}
	keep := false
	defer func() {
		if !keep {
			_ = os.RemoveAll(x.m.h.Path(dir))
		}
	}()
	if err := x.link(s.To); err != nil {
		return err
	}
	x.step("Preparing the new version")
	if err := x.failpoint("optimize"); err != nil {
		return err
	}
	if err := x.artisan(s.To, "optimize"); err != nil {
		return fmt.Errorf("the new release could not prepare itself: %w", err)
	}

	defer func() {
		if err != nil {
			x.recover(s.From, s.To)
		}
	}()
	if err := x.maintenance(s.From); err != nil {
		return err
	}
	before, err := x.batchNow()
	if err != nil {
		return err
	}
	x.step("Updating the database")
	x.migrated = true
	if err := x.failpoint("migrate"); err != nil {
		return err
	}
	if err := x.artisan(s.To, "migrate", "--force", "--no-interaction"); err != nil {
		return fmt.Errorf("the database migrations failed: %w", err)
	}
	if after, err := x.batchNow(); err == nil && after > before {
		x.batch = after
	}
	if err := x.switchTo(s.To); err != nil {
		return err
	}
	if err := x.restart(s.To); err != nil {
		return err
	}
	if err := x.check(); err != nil {
		return err
	}
	keep = true
	x.cleanup(s.To, s.From)
	return nil
}

// rollback 返回到 spec.To，即上一个发行版本：正在运行的版本所添加的
// 迁移用它自己的代码撤销，然后上一个版本接管。失败时让正在运行的版本
// 回来。
func (x *execution) rollback() (err error) {
	s := x.spec
	fmt.Fprintf(x.w, "%s\n", i18n.T(x.ctx, "Cpx %s → %s (previous version)", s.From, s.To))
	if err := x.prepare(); err != nil {
		return err
	}
	if !x.m.exists(panel.ReleasesDir + "/" + s.To + "/panel/artisan") {
		return fmt.Errorf("the previous release %s is no longer on this server", s.To)
	}
	defer func() {
		if err != nil {
			x.recover(s.From, s.To)
		}
	}()
	if err := x.maintenance(s.From); err != nil {
		return err
	}
	if s.Batch > 0 {
		x.step("Undoing this version's database changes")
		x.migrated = true
		if err := x.failpoint("migrate"); err != nil {
			return err
		}
		if err := x.artisan(s.From, "migrate:rollback", "--batch="+strconv.Itoa(s.Batch), "--force", "--no-interaction"); err != nil {
			return fmt.Errorf("undoing the database changes failed: %w", err)
		}
	}
	if err := x.artisan(s.To, "optimize"); err != nil {
		return fmt.Errorf("the previous release could not prepare itself: %w", err)
	}
	if err := x.switchTo(s.To); err != nil {
		return err
	}
	if err := x.restart(s.To); err != nil {
		return err
	}
	if err := x.check(); err != nil {
		return err
	}
	// 回退出发的版本会留在磁盘上直到下一次更新：仍在运行其代码的进程
	// （cpx:update、某个打开页面的请求）会在文件消失时失败。
	x.cleanup(s.To, s.From)
	return nil
}

// fetch 下载、校验归档文件并解包到 dir。
func (x *execution) fetch(dir string) error {
	s := x.spec
	name := ArchiveName(s.To, x.m.Arch)
	dl := downloadDir + "/" + s.To
	if err := os.MkdirAll(x.m.h.Path(dl), 0o700); err != nil {
		return err
	}
	defer os.RemoveAll(x.m.h.Path(dl))

	x.step("Downloading: %s", name)
	if err := x.failpoint("download"); err != nil {
		return err
	}
	archive := x.m.h.Path(dl + "/" + name)
	size, sum, err := x.download(s.Archive, archive)
	if err != nil {
		return fmt.Errorf("downloading %s: %w", name, err)
	}
	fmt.Fprintln(x.w, i18n.T(x.ctx, "%s downloaded", humanBytes(size)))

	x.step("Verifying: SHA-256")
	if err := x.failpoint("verify"); err != nil {
		return err
	}
	sums := x.m.h.Path(dl + "/" + SumsAsset)
	if _, _, err := x.download(s.Sums, sums); err != nil {
		return fmt.Errorf("downloading %s: %w", SumsAsset, err)
	}
	if s.Sig != "" {
		sig := x.m.h.Path(dl + "/" + SigAsset)
		if _, _, err := x.download(s.Sig, sig); err != nil {
			return fmt.Errorf("downloading %s: %w", SigAsset, err)
		}
		if err := verifySumsSignature(sums, sig); err != nil {
			return err
		}
		fmt.Fprintln(x.w, "✓ Release signature verified.")
	} else if versionAtLeast(s.To, signatureRequiredFrom) {
		return fmt.Errorf("release %s has no signature; refusing to install", s.To)
	}
	want, err := sumFor(sums, name)
	if err != nil {
		return err
	}
	if want != sum {
		return fmt.Errorf("%s does not match its SHA-256 sum (got %s, the release lists %s)", name, sum, want)
	}
	fmt.Fprintf(x.w, "%s  %s\n", sum, name)

	x.step("Unpacking: %s", dir)
	tmp := dir + ".tmp"
	_ = os.RemoveAll(x.m.h.Path(tmp))
	_ = os.RemoveAll(x.m.h.Path(dir))
	if err := unpack(archive, x.m.h.Path(tmp)); err != nil {
		return fmt.Errorf("unpacking %s: %w", name, err)
	}
	data, err := os.ReadFile(x.m.h.Path(tmp + "/VERSION"))
	if err != nil || strings.TrimSpace(string(data)) != s.To {
		return fmt.Errorf("the archive is not release %s (VERSION says %q)", s.To, strings.TrimSpace(string(data)))
	}
	for _, f := range []string{"/bin/cpx-agent", "/panel/artisan", "/panel/public/index.php", "/panel/vendor/autoload.php"} {
		if !x.m.exists(tmp + f) {
			return fmt.Errorf("the archive has no %s", strings.TrimPrefix(f, "/"))
		}
	}
	if !x.m.sim {
		out, err := x.m.h.Run(x.ctx, host.Command{Name: x.m.h.Path(tmp + "/bin/cpx-agent"), Args: []string{"-version"}})
		if err != nil || strings.TrimSpace(out) != s.To {
			return fmt.Errorf("the new agent does not run or is not %s: %s", s.To, strings.TrimSpace(out))
		}
	}
	return os.Rename(x.m.h.Path(tmp), x.m.h.Path(dir))
}

// download 将 url 保存到 file，并返回其大小和 SHA-256。
func (x *execution) download(url, file string) (int64, string, error) {
	req, err := http.NewRequestWithContext(x.ctx, http.MethodGet, url, nil)
	if err != nil {
		return 0, "", err
	}
	req.Header.Set("User-Agent", "cpx-agent/"+x.m.Agent)
	resp, err := x.m.HTTP.Do(req)
	if err != nil {
		return 0, "", err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return 0, "", fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	f, err := os.OpenFile(file, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return 0, "", err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(f, h), io.LimitReader(resp.Body, 2<<30))
	if err != nil {
		return 0, "", err
	}
	return n, hex.EncodeToString(h.Sum(nil)), f.Close()
}

// sumFor 在一个 sha256sum(1) 文件中查找 name 的校验和。
func sumFor(file, name string) (string, error) {
	f, err := os.Open(file)
	if err != nil {
		return "", err
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		fields := strings.Fields(sc.Text())
		if len(fields) == 2 && strings.TrimPrefix(fields[1], "*") == name && len(fields[0]) == 64 {
			return strings.ToLower(fields[0]), nil
		}
	}
	return "", fmt.Errorf("%s does not list %s", SumsAsset, name)
}

// unpack 将一个发行版归档文件解包到 dir。各条目必须留在 dir 内；
// 文件属于 root，所有人可读，绝不设置 setuid。
func unpack(archive, dir string) error {
	f, err := os.Open(archive)
	if err != nil {
		return err
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return err
	}
	tr := tar.NewReader(gz)
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return err
	}
	for {
		hd, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return err
		}
		name := filepath.Clean(strings.TrimPrefix(hd.Name, "./"))
		if name == "." {
			continue
		}
		if filepath.IsAbs(name) || name == ".." || strings.HasPrefix(name, "../") {
			return fmt.Errorf("entry %q leaves the release directory", hd.Name)
		}
		target := filepath.Join(dir, name)
		switch hd.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(target, 0o755); err != nil {
				return err
			}
		case tar.TypeReg:
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			mode := os.FileMode(0o644)
			if hd.Mode&0o111 != 0 {
				mode = 0o755
			}
			out, err := os.OpenFile(target, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, mode)
			if err != nil {
				return err
			}
			if _, err := io.Copy(out, io.LimitReader(tr, 1<<30)); err != nil {
				out.Close()
				return err
			}
			if err := out.Close(); err != nil {
				return err
			}
		case tar.TypeSymlink:
			if filepath.IsAbs(hd.Linkname) {
				return fmt.Errorf("symlink %q points outside the release", hd.Name)
			}
			dest := filepath.Clean(filepath.Join(filepath.Dir(target), hd.Linkname))
			if rel, err := filepath.Rel(dir, dest); err != nil || rel == ".." || strings.HasPrefix(rel, "../") {
				return fmt.Errorf("symlink %q points outside the release", hd.Name)
			}
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			if err := os.Symlink(hd.Linkname, target); err != nil {
				return err
			}
		default:
			return fmt.Errorf("entry %q has an unsupported type", hd.Name)
		}
	}
}

// link 将发行版本连接到面板共享的设置和 storage，把命令行加入 PATH，
// 并允许面板写入其引导缓存。
func (x *execution) link(version string) error {
	base := panel.ReleasesDir + "/" + version + "/panel"
	for link, target := range map[string]string{base + "/.env": panel.EnvFile, base + "/storage": panel.StorageDir} {
		p := x.m.h.Path(link)
		_ = os.RemoveAll(p)
		rel, err := filepath.Rel(filepath.Dir(link), target)
		if err != nil {
			return err
		}
		if err := os.Symlink(rel, p); err != nil {
			return err
		}
	}
	// cpx 命令行跟随 current；在它发布之前安装的服务器，会在第一个
	// 带有它的发行版本处获得该链接。
	if _, err := os.Stat(x.m.h.Path(panel.ReleasesDir + "/" + version + "/bin/cpx")); err == nil {
		if _, err := os.Lstat(x.m.h.Path(panel.CLILink)); errors.Is(err, os.ErrNotExist) {
			_ = os.MkdirAll(filepath.Dir(x.m.h.Path(panel.CLILink)), 0o755)
			if err := os.Symlink(panel.CurrentLink+"/bin/cpx", x.m.h.Path(panel.CLILink)); err != nil {
				return err
			}
		}
	}
	u, err := x.m.h.LookupUser(panel.User)
	if err != nil {
		return fmt.Errorf("the panel's account %s: %w", panel.User, err)
	}
	cache := base + "/bootstrap/cache"
	if err := os.MkdirAll(x.m.h.Path(cache), 0o755); err != nil {
		return err
	}
	entries, _ := os.ReadDir(x.m.h.Path(cache))
	for _, e := range entries {
		if e.Name() != ".gitignore" {
			_ = os.Remove(x.m.h.Path(cache + "/" + e.Name()))
		}
	}
	return x.m.h.Chown(x.m.h.Path(cache), u.UID, u.GID)
}

// maintenance 显示更新提示，停止面板的 worker，并取得一份面板数据库的
// 快照以便回退。
func (x *execution) maintenance(running string) error {
	x.step("Putting the panel into maintenance mode")
	if err := x.failpoint("down"); err != nil {
		return err
	}
	x.down = true
	if err := x.artisan(running, "down", "--render=errors::updating", "--retry=10"); err != nil {
		return err
	}
	x.stopped = true
	if err := x.systemctl(append([]string{"stop"}, panel.Units...)...); err != nil {
		return err
	}
	x.step("Taking a snapshot of the panel database")
	if err := x.failpoint("snapshot"); err != nil {
		return err
	}
	if err := os.MkdirAll(x.m.h.Path(snapshotDir), 0o700); err != nil {
		return err
	}
	file := x.snapshotFile()
	out, err := os.OpenFile(x.m.h.Path(file), os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	_, err = x.quietTo(x.db.command("pg_dump", "--format=custom", "--no-owner", "--no-privileges", "--dbname="+x.db.name), out)
	if cerr := out.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return fmt.Errorf("the panel database could not be saved, nothing was changed: %w", err)
	}
	x.snapshot = true
	return nil
}

// dropAll 清空面板的 schema，这样较新发行版的迁移所添加的表也会被移除：
// pg_restore --clean 只删除它要恢复的内容。
const dropAll = `DO $$
DECLARE r record;
BEGIN
	FOR r IN SELECT format('DROP VIEW IF EXISTS public.%I CASCADE', viewname) AS q FROM pg_views WHERE schemaname = 'public'
		UNION ALL SELECT format('DROP MATERIALIZED VIEW IF EXISTS public.%I CASCADE', matviewname) FROM pg_matviews WHERE schemaname = 'public'
		UNION ALL SELECT format('DROP TABLE IF EXISTS public.%I CASCADE', tablename) FROM pg_tables WHERE schemaname = 'public'
		UNION ALL SELECT format('DROP SEQUENCE IF EXISTS public.%I CASCADE', sequencename) FROM pg_sequences WHERE schemaname = 'public'
	LOOP
		EXECUTE r.q;
	END LOOP;
END $$;`

// restoreSnapshot 在一个事务中将面板数据库恢复到迁移之前的状态：
// 要么全部恢复，要么一点都不恢复。
func (x *execution) restoreSnapshot() error {
	script := x.m.h.Path(strings.TrimSuffix(x.snapshotFile(), ".dump") + ".sql")
	defer os.Remove(script)
	if _, err := x.quiet(x.db.command("pg_restore", "--clean", "--if-exists", "--no-owner", "--no-privileges", "--file="+script, x.m.h.Path(x.snapshotFile()))); err != nil {
		return err
	}
	_, err := x.quiet(x.db.command("psql", "-X", "-q", "-v", "ON_ERROR_STOP=1", "--single-transaction", "--dbname="+x.db.name, "-c", dropAll, "-f", script))
	return err
}

func (x *execution) snapshotFile() string {
	return snapshotDir + "/" + x.spec.From + "-" + x.spec.Run + ".dump"
}

// batchNow 是面板数据库中最新的迁移批次。
func (x *execution) batchNow() (int, error) {
	out, err := x.quiet(x.db.command("psql", "-X", "-A", "-t", "--dbname="+x.db.name, "-c", "SELECT coalesce(max(batch), 0) FROM migrations"))
	if err != nil {
		return 0, fmt.Errorf("reading the panel's migrations: %w", err)
	}
	n, _ := strconv.Atoi(strings.TrimSpace(out))
	return n, nil
}

// switchTo 原子地将 current 指向 version。
func (x *execution) switchTo(version string) error {
	x.step("Activating Cpx %s", version)
	if err := x.failpoint("switch"); err != nil {
		return err
	}
	if err := setCurrent(x.m.h, version); err != nil {
		return err
	}
	x.switched = true
	return nil
}

// setCurrent 将 panel.CurrentLink 指向某个发行版本。
func setCurrent(h host.Host, version string) error {
	link := h.Path(panel.CurrentLink)
	tmp := link + ".new"
	_ = os.Remove(tmp)
	if err := os.Symlink("releases/"+version, tmp); err != nil {
		return err
	}
	return os.Rename(tmp, link)
}

// restart 让各项服务在当前所指向的发行版本上启动：agent（随后应用它自己的
// 面板设置）、cpx-php、各 worker 以及面板自身。
func (x *execution) restart(version string) error {
	x.step("Restarting services")
	if err := x.failpoint("restart"); err != nil {
		return err
	}
	x.restarted = true
	if x.m.RestartAgent != nil {
		fmt.Fprintf(x.w, "$ systemctl restart %s\n", AgentUnit)
		if err := x.m.RestartAgent(x.ctx, version); err != nil {
			return fmt.Errorf("the agent of %s did not start: %w", version, err)
		}
	}
	if x.m.ApplyPanel != nil {
		if err := x.m.ApplyPanel(x.ctx); err != nil {
			return fmt.Errorf("setting the panel up failed: %w", err)
		}
	}
	if err := x.systemctl("reload-or-restart", "cpx-php"); err != nil {
		return err
	}
	x.stopped = false
	if err := x.systemctl(append([]string{"start"}, panel.Units...)...); err != nil {
		return err
	}
	if err := x.artisan(version, "up"); err != nil {
		return err
	}
	x.down = false
	return nil
}

// check 是健康检查：面板在 cpx-web 上有响应，且其服务在运行。
func (x *execution) check() error {
	x.step("Checking: is the panel answering")
	if err := x.failpoint("health"); err != nil {
		return err
	}
	if err := x.m.health(x.ctx); err != nil {
		return fmt.Errorf("health check failed: %w", err)
	}
	fmt.Fprintln(x.w, i18n.T(x.ctx, "The panel answers and the services are running."))
	return nil
}

// recover 在切换到另一个版本途中失败后，把之前运行的发行版本（from）恢复回来。
func (x *execution) recover(from, to string) {
	ctx := context.WithoutCancel(x.ctx)
	x.ctx = ctx
	fmt.Fprintf(x.w, "↺ %s\n", i18n.T(x.ctx, "Going back to Cpx %s", from))
	if !x.down {
		_ = x.artisan(currentOr(x.m.h, from), "down", "--render=errors::updating", "--retry=10")
	}
	_ = x.systemctl(append([]string{"stop"}, panel.Units...)...)
	if x.switched {
		fmt.Fprintf(x.w, "↺ %s\n", i18n.T(x.ctx, "Activating Cpx %s again", from))
		if err := setCurrent(x.m.h, from); err != nil {
			fmt.Fprintf(x.w, "↺ %s\n", err)
			return
		}
		x.switched = false
	}
	if x.migrated && x.snapshot {
		fmt.Fprintln(x.w, "↺ "+i18n.T(x.ctx, "Returning the panel database to before the update"))
		if err := x.restoreSnapshot(); err != nil {
			fmt.Fprintf(x.w, "↺ %s\n", i18n.T(x.ctx, "The database could not be restored: %s", lastLine(err.Error())))
			return
		}
	}
	if x.restarted {
		if x.m.RestartAgent != nil {
			fmt.Fprintf(x.w, "$ systemctl restart %s\n", AgentUnit)
			if err := x.m.RestartAgent(ctx, from); err != nil {
				fmt.Fprintf(x.w, "↺ %s\n", i18n.T(x.ctx, "The agent could not be started: %s", lastLine(err.Error())))
			}
		}
		if x.m.ApplyPanel != nil {
			if err := x.m.ApplyPanel(ctx); err != nil {
				fmt.Fprintf(x.w, "↺ %s\n", i18n.T(x.ctx, "The panel settings could not be applied: %s", lastLine(err.Error())))
			}
		}
	}
	_ = x.systemctl("reload-or-restart", "cpx-php")
	if err := x.systemctl(append([]string{"start"}, panel.Units...)...); err != nil {
		return
	}
	if err := x.artisan(from, "up"); err != nil {
		return
	}
	if err := x.m.health(ctx); err != nil {
		fmt.Fprintf(x.w, "↺ %s\n", i18n.T(x.ctx, "Cpx %s does not answer either: %s", from, lastLine(err.Error())))
		return
	}
	x.recovered = true
	fmt.Fprintf(x.w, "↺ %s\n", i18n.T(x.ctx, "Cpx %s is running again", from))
}

// currentOr 是 current 所指向的发行版本，否则为 fallback。
func currentOr(h host.Host, fallback string) string {
	if v, err := panel.CurrentVersion(h); err == nil && v != "" {
		return v
	}
	return fallback
}

// cleanup 保留正在运行的发行版本、回退时返回的版本，以及最新的快照。
func (x *execution) cleanup(keep, previous string) {
	entries, _ := os.ReadDir(x.m.h.Path(panel.ReleasesDir))
	for _, e := range entries {
		if n := e.Name(); n != keep && n != previous {
			_ = os.RemoveAll(x.m.h.Path(panel.ReleasesDir + "/" + n))
		}
	}
	snaps, _ := os.ReadDir(x.m.h.Path(snapshotDir))
	for _, e := range snaps {
		if snapshotDir+"/"+e.Name() != x.snapshotFile() {
			_ = os.Remove(x.m.h.Path(snapshotDir + "/" + e.Name()))
		}
	}
}

// health 运行已配置的检查。
func (m *Manager) health(ctx context.Context) error {
	if m.Health != nil {
		return m.Health(ctx)
	}
	if m.sim {
		return nil
	}
	port := 8443
	if m.WebPort != nil {
		port = m.WebPort()
	}
	cfg, _ := panel.Load(m.h)
	client := &http.Client{
		Timeout: 10 * time.Second,
		// 面板自身的地址，经由回环：证书名称对应公开主机名。
		Transport: &http.Transport{TLSClientConfig: &tls.Config{InsecureSkipVerify: true}},
	}
	url := fmt.Sprintf("https://127.0.0.1:%d/up", port)
	deadline := m.now().Add(90 * time.Second)
	var last error
	for {
		req, _ := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		if cfg.Hostname != "" {
			req.Host = cfg.Hostname
		}
		resp, err := client.Do(req)
		if err == nil {
			resp.Body.Close()
			if resp.StatusCode == http.StatusOK {
				break
			}
			err = fmt.Errorf("%s answered HTTP %d", url, resp.StatusCode)
		}
		last = err
		if m.now().After(deadline) {
			return last
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(m.wait):
		}
	}
	units := append([]string{"cpx-web", "cpx-php"}, panel.Units...)
	out, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"is-active"}, units...)})
	if err != nil {
		var down []string
		for i, line := range strings.Split(strings.TrimSpace(out), "\n") {
			if i < len(units) && strings.TrimSpace(line) != "active" {
				down = append(down, units[i])
			}
		}
		return fmt.Errorf("not running: %s", strings.Join(down, ", "))
	}
	return nil
}

// dbConn 使用面板自身的凭据连接其数据库。
type dbConn struct{ host, port, name, user, password string }

func (d dbConn) command(name string, args ...string) host.Command {
	return host.Command{
		Name: name,
		Args: append([]string{"--host=" + d.host, "--port=" + d.port, "--username=" + d.user, "--no-password"}, args...),
		Env:  []string{"PGPASSWORD=" + d.password, "PGCONNECT_TIMEOUT=10"},
	}
}

func (x *execution) quietTo(c host.Command, out io.Writer) (string, error) {
	c.Stdout = out
	return x.quiet(c)
}

func humanBytes(n int64) string {
	switch {
	case n >= 1<<30:
		return fmt.Sprintf("%.1f GB", float64(n)/(1<<30))
	case n >= 1<<20:
		return fmt.Sprintf("%.1f MB", float64(n)/(1<<20))
	case n >= 1<<10:
		return fmt.Sprintf("%.0f KB", float64(n)/(1<<10))
	}
	return fmt.Sprintf("%d B", n)
}
