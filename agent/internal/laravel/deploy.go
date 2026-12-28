package laravel

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
)

// DeploySpec 表示把应用部署到 laravel/releases 的一次操作。
type DeploySpec struct {
	Target
	// Run 指定部署运行期间写入的日志名称。
	Run string `json:"run"`
	// Release 是新版本所在的目录名。
	Release string `json:"release"`
	Source  Source `json:"source"`
	Build   Build  `json:"build"`
	Hooks   Hooks  `json:"hooks"`
	// Env 在首次部署时写入 shared/.env，并叠加在应用的 .env.example
	// 之上（数据库设置、APP_KEY、APP_URL）。
	Env map[string]string `json:"env"`
	// SeedFrom 是已有的应用目录（相对于站点目录），其 .env 和 storage
	// 会在首次部署时作为 shared/ 的初始内容，用于把站点上发现的应用
	// 迁移到 Cpx 部署。
	SeedFrom string `json:"seed_from"`
	// Health 在切换后请求；为 nil 时跳过检查。
	Health *HealthSpec `json:"health"`
	// Rollback 在健康检查或 after-activate 钩子失败时切回上一个版本。
	Rollback bool `json:"rollback"`
	// Keep 是磁盘上保留的版本数量（默认 5，至少 2）。
	Keep int `json:"keep"`
	// KeyFrom 是同一账户下的另一个站点，本应用在没有部署密钥时
	// 使用它的密钥（预览环境使用其所预览应用的密钥）。
	KeyFrom string `json:"key_from"`
}

// Source 是版本代码的来源。
type Source struct {
	// Type 为 "git"（克隆 Ref 处的 Repository）或 "create"
	// （对新应用执行 composer create-project Package）。
	Type       string `json:"type"`
	Repository string `json:"repository"`
	Ref        string `json:"ref"`
	Package    string `json:"package"`
}

// Build 说明 Cpx 会执行哪些构建步骤。
type Build struct {
	Frontend bool `json:"frontend"`
	// PackageManager 为 npm、pnpm、yarn 或 bun；为空时根据锁文件选择。
	PackageManager string `json:"package_manager"`
	Migrate        bool   `json:"migrate"`
}

// Hooks 是客户自己的 shell 脚本，以 bash -e 在版本目录中
// 以站点账户身份运行。
type Hooks struct {
	// BeforeBuild 在拉取代码并链接 shared/ 之后运行。
	BeforeBuild string `json:"before_build"`
	// BeforeActivate 在构建和迁移之后、切换之前运行。
	BeforeActivate string `json:"before_activate"`
	// AfterActivate 在切换后运行；失败等同于健康检查失败。
	AfterActivate string `json:"after_activate"`
}

// HealthSpec 是切换后请求的 URL 路径。
type HealthSpec struct {
	Path string `json:"path"`
}

// HealthResult 是健康检查的应答。
type HealthResult struct {
	OK     bool   `json:"ok"`
	Status int    `json:"status"`
	Millis int64  `json:"ms"`
	Error  string `json:"error,omitempty"`
	// URL 是做出应答的地址（经过重定向之后）。
	URL string `json:"url,omitempty"`
	// Location 是未被跟随的重定向（指向其他站点）所指向的位置。
	Location string `json:"location,omitempty"`
}

// DeployResult 描述一次已完成的部署。
type DeployResult struct {
	Release        string        `json:"release"`
	Commit         string        `json:"commit"`
	Message        string        `json:"message"`
	Laravel        string        `json:"laravel"`
	PHPRequirement string        `json:"php_requirement"`
	PackageManager string        `json:"package_manager"`
	Health         *HealthResult `json:"health"`
	// Problem 在健康检查或 after-activate 钩子失败时被设置。
	// RolledBack 表示上一个版本是否已重新上线；否则新版本保持在线
	// （不存在上一个版本，或 Rollback 未开启）。
	Problem    string    `json:"problem,omitempty"`
	RolledBack bool      `json:"rolled_back"`
	Previous   string    `json:"previous"`
	Current    string    `json:"current"`
	Releases   []Release `json:"releases"`
	Millis     int64     `json:"ms"`
}

// Release 是磁盘上的一个版本目录。
type Release struct {
	Name     string    `json:"name"`
	Modified time.Time `json:"modified"`
}

var (
	refRe     = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}$`)
	packageRe = regexp.MustCompile(`^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$`)
	repoRe    = regexp.MustCompile(`^(https://[A-Za-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._~/-]+|ssh://[A-Za-z0-9._-]+@[A-Za-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._~/-]+|[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:[A-Za-z0-9._~/-]+)$`)
)

const deployTimeout = 30 * time.Minute

func (s DeploySpec) validate() error {
	if err := s.Target.validatePHP(); err != nil {
		return err
	}
	if err := validateID("run", s.Run); err != nil {
		return err
	}
	if err := validateID("release", s.Release); err != nil {
		return err
	}
	switch s.Source.Type {
	case "git":
		if !repoRe.MatchString(s.Source.Repository) || strings.Contains(s.Source.Repository, "..") {
			return invalid("repository %q must be an https:// or SSH address such as git@github.com:owner/app.git", s.Source.Repository)
		}
		if !refRe.MatchString(s.Source.Ref) || strings.Contains(s.Source.Ref, "..") {
			return invalid("ref %q must be a branch or tag name", s.Source.Ref)
		}
	case "create":
		if !packageRe.MatchString(s.Source.Package) {
			return invalid("package %q must be a Composer package such as laravel/laravel", s.Source.Package)
		}
	default:
		return invalid(`source.type must be "git" or "create"`)
	}
	switch s.Build.PackageManager {
	case "", "npm", "pnpm", "yarn", "bun":
	default:
		return invalid("package_manager must be npm, pnpm, yarn or bun")
	}
	for k := range s.Env {
		if !envKeyRe.MatchString(k) {
			return invalid("env key %q is not a valid name", k)
		}
	}
	if s.SeedFrom != "" {
		if err := validRel(s.SeedFrom); err != nil {
			return err
		}
		if s.SeedFrom == Base || strings.HasPrefix(s.SeedFrom, Base+"/") {
			return invalid("seed_from must be outside %s/", Base)
		}
	}
	if s.Health != nil && (!strings.HasPrefix(s.Health.Path, "/") || len(s.Health.Path) > 200 || strings.ContainsAny(s.Health.Path, " \r\n#")) {
		return invalid("health.path must start with / (for example /up)")
	}
	for _, h := range []string{s.Hooks.BeforeBuild, s.Hooks.BeforeActivate, s.Hooks.AfterActivate} {
		if len(h) > 16<<10 {
			return invalid("hooks must be shorter than 16 KB")
		}
	}
	if s.KeyFrom != "" {
		if err := (Target{Domain: s.KeyFrom, User: s.User}).validate(); err != nil {
			return err
		}
	}
	if s.Keep < 0 || s.Keep > 50 {
		return invalid("keep must be between 2 and 50")
	}
	return nil
}

func validRel(p string) error {
	if err := (App{Target: Target{Domain: "example.com", User: "x", PHPVersion: "8.4"}, Path: p}).validate(); err != nil {
		return err
	}
	return nil
}

// deploy 保存一次进行中的部署状态。
type deploy struct {
	m    *Manager
	spec DeploySpec
	log  io.Writer
	ctx  context.Context
	base string
	dir  string
	// env 会加到每个步骤的环境中（Git 的 SSH 设置）。
	env []string
}

func (d *deploy) step(format string, a ...any) {
	fmt.Fprintf(d.log, "▸ "+i18n.Translate(d.ctx, format)+"\n", a...)
}

// exec 以站点账户身份在 dir 中运行一个步骤，并流式输出其输出。
func (d *deploy) exec(dir, shown, name string, args ...string) error {
	fmt.Fprintf(d.log, "$ %s\n", shown)
	_, err := d.m.h.Run(d.ctx, d.m.cmdEnv(d.spec.Target, dir, d.log, d.env, name, args...))
	if err != nil {
		if d.ctx.Err() != nil {
			return fmt.Errorf("%s stopped: the deploy took longer than %d minutes", shown, int(deployTimeout.Minutes()))
		}
		return fmt.Errorf("%s failed with exit code %d", shown, host0(err))
	}
	return nil
}

// user 以站点账户身份运行一个静默的辅助命令（mkdir、ln、mv）。
func (d *deploy) user(name string, args ...string) error {
	if _, err := d.m.userRun(d.ctx, d.spec.Target, "/", name, args...); err != nil {
		return fmt.Errorf("%s %s failed", name, strings.Join(args, " "))
	}
	return nil
}

func (d *deploy) hook(name, script string) error {
	if strings.TrimSpace(script) == "" {
		return nil
	}
	d.step("Hook: %s", name)
	fmt.Fprintln(d.log, indent(strings.TrimSpace(script), "  "))
	if _, err := d.m.h.Run(d.ctx, d.m.cmd(d.spec.Target, d.dir, d.log, "bash", "-e", "-o", "pipefail", "-c", script)); err != nil {
		return fmt.Errorf("the %s hook failed with exit code %d", name, host0(err))
	}
	return nil
}

func (d *deploy) artisan(args ...string) error {
	return d.exec(d.dir, "php artisan "+strings.Join(args, " "), phpBin(d.spec.PHPVersion), append([]string{"artisan"}, args...)...)
}

// Deploy 构建一个新版本并把站点切换到它。在切换之前，
// 访客看到的内容不会有任何变化；失败会移除新版本。
// 切换之后，健康检查失败则会切回。
func (m *Manager) Deploy(ctx context.Context, spec DeploySpec) (res DeployResult, err error) {
	if err := spec.validate(); err != nil {
		return DeployResult{}, err
	}
	if spec.Keep == 0 {
		spec.Keep = 5
	}
	if spec.Keep < 2 {
		spec.Keep = 2
	}
	if !m.isDir(siteDir(spec.Target)) {
		return DeployResult{}, invalid("site %s does not exist", spec.Domain)
	}
	if spec.SeedFrom != "" && !m.exists(siteDir(spec.Target)+"/"+spec.SeedFrom+"/artisan") {
		return DeployResult{}, invalid("no Laravel application at %s", spec.SeedFrom)
	}
	unlock := m.lock(spec.Domain)
	defer unlock()

	log, err := m.openRun(spec.Domain, spec.Run)
	if err != nil {
		return DeployResult{}, &OperationError{err}
	}
	defer log.Close()
	ctx, cancel := context.WithTimeout(ctx, deployTimeout)
	defer cancel()

	start := time.Now()
	base := baseDir(spec.Target)
	d := &deploy{m: m, spec: spec, log: log, ctx: ctx, base: base, dir: base + "/releases/" + spec.Release}
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", err)
			err = &OperationError{err}
		}
	}()

	if spec.Source.Type == "git" {
		d.step("Deploy started · %s · %s", spec.Source.Ref, spec.Source.Repository)
	} else {
		d.step("Installation started · %s", spec.Source.Package)
	}
	if err := m.ensureTools(ctx, log, spec.PHPVersion, spec.Build.Frontend); err != nil {
		return DeployResult{}, err
	}
	if err := d.user("mkdir", "-p", base+"/releases", base+"/shared"); err != nil {
		return DeployResult{}, err
	}
	previous := m.currentRelease(spec.Target)
	if spec.Release == previous {
		return DeployResult{}, fmt.Errorf("release %s is the live release", spec.Release)
	}
	if moved, err := m.relinkEnv(ctx, spec.Target); err != nil {
		return DeployResult{}, err
	} else if moved {
		d.step(".env had been edited by hand in releases/%s; it is now shared/.env (the previous one is shared/.env.old)", previous)
	}
	if m.exists(d.dir) {
		if err := d.user("rm", "-rf", "--one-file-system", d.dir); err != nil {
			return DeployResult{}, err
		}
	}

	activated := false
	defer func() {
		if err != nil && !activated {
			// 还没有任何请求由新版本处理，因此直接删除即可。
			_, _ = m.userRun(context.WithoutCancel(ctx), spec.Target, "/", "rm", "-rf", "--one-file-system", d.dir)
		}
	}()

	if err := d.fetch(&res); err != nil {
		return DeployResult{}, err
	}
	if err := d.linkShared(); err != nil {
		return DeployResult{}, err
	}
	if err := d.hook(i18n.T(ctx, "before build"), spec.Hooks.BeforeBuild); err != nil {
		return DeployResult{}, err
	}
	if err := d.build(&res); err != nil {
		return DeployResult{}, err
	}
	if err := d.hook(i18n.T(ctx, "before activate"), spec.Hooks.BeforeActivate); err != nil {
		return DeployResult{}, err
	}

	// 切换：一次符号链接重命名。
	if err := m.activate(ctx, spec.Target, spec.Release); err != nil {
		return DeployResult{}, err
	}
	activated = true
	d.step("current → releases/%s (switched in one step)", spec.Release)
	m.afterSwitch(ctx, log, spec.Target)

	problem := ""
	if err := d.hook(i18n.T(ctx, "after activate"), spec.Hooks.AfterActivate); err != nil {
		problem = err.Error()
	}
	if problem == "" && spec.Health != nil {
		h := m.Health(ctx, spec.Domain, spec.Health.Path)
		res.Health = &h
		if h.OK {
			d.step("Health check: GET %s → %d (%d ms) ✓", spec.Health.Path, h.Status, h.Millis)
		} else {
			what := h.Error
			if what == "" {
				what = fmt.Sprintf("HTTP %d", h.Status)
				if h.Location != "" {
					what += " → " + h.Location
				}
			}
			d.step("Health check: GET %s → %s ✗", spec.Health.Path, what)
			problem = "health check failed: " + what
		}
	}
	res.Previous, res.Problem = previous, problem
	if problem != "" && previous != "" && spec.Rollback {
		if err := m.activate(ctx, spec.Target, previous); err != nil {
			return DeployResult{}, fmt.Errorf("%s, and switching back to %s failed: %w", problem, previous, err)
		}
		m.afterSwitch(ctx, log, spec.Target)
		_, _ = m.userRun(ctx, spec.Target, "/", "rm", "-rf", "--one-file-system", d.dir)
		fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "Release rolled back: current → releases/%s. Visitors kept seeing the previous release.", previous))
		res.RolledBack = true
	} else if problem != "" {
		fmt.Fprintln(log, "⚠ "+i18n.T(ctx, "The new release is live, but the problem should be fixed."))
	}

	m.prune(ctx, spec.Target, spec.Keep, log)
	res.Release = spec.Release
	res.Current = m.currentRelease(spec.Target)
	res.Releases = m.releases(spec.Target)
	res.Millis = time.Since(start).Milliseconds()
	if problem == "" {
		fmt.Fprintf(log, "✓ %s\n", i18n.T(ctx, "releases/%s is live. Took %s.", spec.Release, humanDuration(ctx, time.Since(start))))
	}
	return res, nil
}

// fetch 把版本的代码放到指定位置。
func (d *deploy) fetch(res *DeployResult) error {
	s := d.spec.Source
	if s.Type == "create" {
		// --no-install：依赖由构建步骤安装，且是在 shared/.env
		// 就位之后，与之后每个版本的做法一致。
		return d.exec(d.base, "composer create-project "+s.Package, phpBin(d.spec.PHPVersion), composerPhar(),
			"create-project", "--no-install", "--no-scripts", "--no-interaction", "--prefer-dist", s.Package, d.dir)
	}
	d.env = gitEnv(d.base)
	if err := d.copyKey(); err != nil {
		return err
	}
	if err := d.exec(d.base, "git clone --depth 1 --branch "+s.Ref+" "+s.Repository, "git",
		"clone", "--depth", "1", "--branch", s.Ref, "--single-branch", "--recurse-submodules", "--shallow-submodules", "--", s.Repository, d.dir); err != nil {
		return err
	}
	if out, err := d.m.userRun(d.ctx, d.spec.Target, d.dir, "git", "rev-parse", "HEAD"); err == nil {
		res.Commit = firstLine(out)
	}
	if out, err := d.m.userRun(d.ctx, d.spec.Target, d.dir, "git", "log", "-1", "--format=%s"); err == nil {
		res.Message = firstLine(out)
	}
	if len(res.Commit) >= 7 {
		d.step("Code fetched: %s %s", res.Commit[:7], res.Message)
	}
	return nil
}

// copyKey 在应用没有部署密钥时，复制 KeyFrom 的部署密钥。
// 两个站点属于同一账户，由该账户执行复制。
func (d *deploy) copyKey() error {
	if d.spec.KeyFrom == "" || d.m.exists(d.base+"/.ssh/id_ed25519") {
		return nil
	}
	from := baseDir(Target{Domain: d.spec.KeyFrom, User: d.spec.User}) + "/.ssh"
	if !d.m.exists(from + "/id_ed25519") {
		return nil
	}
	if err := d.user("mkdir", "-p", d.base+"/.ssh"); err != nil {
		return err
	}
	if err := d.user("chmod", "700", d.base+"/.ssh"); err != nil {
		return err
	}
	for _, f := range []string{"id_ed25519", "id_ed25519.pub", "known_hosts"} {
		if d.m.exists(from + "/" + f) {
			if err := d.user("cp", "-a", from+"/"+f, d.base+"/.ssh/"+f); err != nil {
				return err
			}
		}
	}
	d.step("Deploy key taken from the %s application", d.spec.KeyFrom)
	return nil
}

// linkShared 把版本的 .env 和 storage/ 链接到 shared/，
// 并在首次部署时创建它们。
func (d *deploy) linkShared() error {
	m, t := d.m, d.spec.Target
	shared := d.base + "/shared"
	site := siteDir(t)
	if !m.exists(shared + "/.env") {
		content := ""
		switch {
		case d.spec.SeedFrom != "" && m.exists(site+"/"+d.spec.SeedFrom+"/.env"):
			b, err := m.readFile(d.ctx, t, site+"/"+d.spec.SeedFrom+"/.env", maxEnv)
			if err != nil {
				return err
			}
			content = string(b)
			d.step(".env copied from %s", d.spec.SeedFrom)
		case m.exists(d.dir + "/.env.example"):
			b, err := m.readFile(d.ctx, t, d.dir+"/.env.example", maxEnv)
			if err != nil {
				return err
			}
			content = string(b)
			d.step(".env created from .env.example")
		}
		if len(d.spec.Env) > 0 {
			content = setEnv(content, d.spec.Env)
		}
		if err := m.writeFile(d.ctx, t, shared+"/.env", []byte(content), "600"); err != nil {
			return err
		}
	}
	if !m.exists(shared + "/storage") {
		switch {
		case d.spec.SeedFrom != "" && m.isDir(site+"/"+d.spec.SeedFrom+"/storage"):
			if err := d.user("cp", "-a", site+"/"+d.spec.SeedFrom+"/storage", shared+"/storage"); err != nil {
				return err
			}
		case m.isDir(d.dir + "/storage"):
			if err := d.user("mv", "-T", d.dir+"/storage", shared+"/storage"); err != nil {
				return err
			}
		}
	}
	if err := d.user("mkdir", "-p", shared+"/storage/app/public", shared+"/storage/framework/cache/data",
		shared+"/storage/framework/sessions", shared+"/storage/framework/views", shared+"/storage/logs"); err != nil {
		return err
	}
	// shared/ 中的 SQLite 数据库可跨版本保留。
	env := parseEnv(m.envContent(d.ctx, t, shared+"/.env"))
	if db := env["DB_DATABASE"]; env["DB_CONNECTION"] == "sqlite" && strings.HasPrefix(db, shared+"/") && !m.exists(db) {
		if err := d.user("mkdir", "-p", dirOf(db)); err != nil {
			return err
		}
		if err := m.writeFile(d.ctx, t, db, nil, "600"); err != nil {
			return err
		}
		d.step("SQLite database created: %s", strings.TrimPrefix(db, site+"/"))
	}
	for _, name := range []string{"storage", ".env"} {
		if m.exists(d.dir + "/" + name) {
			if err := d.user("rm", "-rf", "--one-file-system", d.dir+"/"+name); err != nil {
				return err
			}
		}
	}
	if err := d.user("ln", "-s", "../../shared/storage", d.dir+"/storage"); err != nil {
		return err
	}
	if err := d.user("ln", "-s", "../../shared/.env", d.dir+"/.env"); err != nil {
		return err
	}
	d.step("storage/ and .env linked to the shared folder")
	return nil
}

// relinkEnv 在当前版本的 .env 是 shared/ 中的普通文件时，
// 把它放回 shared/：编辑器或对 current/.env 执行 "sed -i"
// 会把链接替换成副本，而下一个版本又会链接到过期的
// shared/.env。当前运行的副本才是应用读取的内容，因此让它成为
// shared/.env；被替换的原文件保留为 shared/.env.old。
func (m *Manager) relinkEnv(ctx context.Context, t Target) (bool, error) {
	release := m.currentRelease(t)
	if release == "" {
		return false, nil
	}
	base := baseDir(t)
	env := base + "/releases/" + release + "/.env"
	fi, err := os.Lstat(m.h.Path(env))
	if err != nil || !fi.Mode().IsRegular() {
		return false, nil
	}
	shared := base + "/shared/.env"
	if m.exists(shared) {
		if _, err := m.userRun(ctx, t, "/", "mv", "-T", shared, shared+".old"); err != nil {
			return false, failed("moving %s aside failed", shared)
		}
	}
	if _, err := m.userRun(ctx, t, "/", "mv", "-T", env, shared); err != nil {
		return false, failed("moving %s to shared/ failed", env)
	}
	if _, err := m.userRun(ctx, t, "/", "ln", "-s", "../../shared/.env", env); err != nil {
		return false, failed("linking %s failed", env)
	}
	return true, nil
}

func (m *Manager) envContent(ctx context.Context, t Target, abs string) string {
	b, err := m.readFile(ctx, t, abs, maxEnv)
	if err != nil {
		return ""
	}
	return string(b)
}

// build 安装依赖、构建前端并准备 Laravel。
func (d *deploy) build(res *DeployResult) error {
	m := d.m
	if m.exists(d.dir + "/composer.json") {
		if err := d.exec(d.dir, "composer install --no-dev --optimize-autoloader", phpBin(d.spec.PHPVersion), composerPhar(),
			"install", "--no-dev", "--no-interaction", "--prefer-dist", "--optimize-autoloader", "--no-progress"); err != nil {
			return err
		}
	}
	if !m.exists(d.dir + "/artisan") {
		return errors.New("the code has no artisan file; is this a Laravel application?")
	}
	info := m.appInfo(d.ctx, App{Target: d.spec.Target, Path: Base + "/releases/" + d.spec.Release})
	res.Laravel, res.PHPRequirement = info.Laravel, info.PHPRequirement
	if env := parseEnv(m.envContent(d.ctx, d.spec.Target, d.base+"/shared/.env")); env["APP_KEY"] == "" {
		if err := d.artisan("key:generate", "--force"); err != nil {
			return err
		}
	}
	pm := d.spec.Build.PackageManager
	if pm == "" {
		pm = info.PackageManager
	}
	res.PackageManager = pm
	if d.spec.Build.Frontend && m.exists(d.dir+"/package.json") {
		install := map[string][]string{
			"npm":  {"npm", "install", "--no-audit"},
			"pnpm": {"corepack", "pnpm", "install", "--frozen-lockfile"},
			"yarn": {"corepack", "yarn", "install", "--frozen-lockfile"},
			"bun":  {"npx", "--yes", "bun", "install", "--frozen-lockfile"},
		}[pm]
		if pm == "npm" && m.exists(d.dir+"/package-lock.json") {
			install = []string{"npm", "ci", "--no-audit"}
		}
		run := map[string][]string{
			"npm":  {"npm", "run", "build"},
			"pnpm": {"corepack", "pnpm", "run", "build"},
			"yarn": {"corepack", "yarn", "run", "build"},
			"bun":  {"npx", "--yes", "bun", "run", "build"},
		}[pm]
		if err := d.exec(d.dir, strings.Join(trimCorepack(install), " "), install[0], install[1:]...); err != nil {
			return err
		}
		if err := d.exec(d.dir, strings.Join(trimCorepack(run), " "), run[0], run[1:]...); err != nil {
			return err
		}
	}
	// storage:link 在链接已存在时会失败；这没关系。
	_, _ = m.h.Run(d.ctx, m.cmd(d.spec.Target, d.dir, nil, phpBin(d.spec.PHPVersion), "artisan", "storage:link"))
	if d.spec.Build.Migrate {
		if err := d.artisan("migrate", "--force"); err != nil {
			return err
		}
	}
	return d.artisan("optimize")
}

func trimCorepack(args []string) []string {
	if args[0] == "corepack" || (args[0] == "npx" && len(args) > 2 && args[2] == "bun") {
		if args[0] == "npx" {
			return args[2:]
		}
		return args[1:]
	}
	return args
}

// gitEnv 让 Git 在应用有部署密钥时使用它。
// 主机密钥在首次使用时学习，并固定写入 known_hosts。
func gitEnv(base string) []string {
	key := base + "/.ssh/id_ed25519"
	return []string{"GIT_SSH_COMMAND=ssh -i " + key + " -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=" + base + "/.ssh/known_hosts -o BatchMode=yes", "GIT_TERMINAL_PROMPT=0"}
}

// activate 通过原子重命名让 current 指向某个版本。
func (m *Manager) activate(ctx context.Context, t Target, release string) error {
	base := baseDir(t)
	tmp := base + "/.current-new"
	if m.exists(tmp) {
		if _, err := m.userRun(ctx, t, "/", "rm", "-f", tmp); err != nil {
			return errors.New("removing a stale .current-new failed")
		}
	}
	if _, err := m.userRun(ctx, t, "/", "ln", "-s", "releases/"+release, tmp); err != nil {
		return errors.New("creating the current link failed")
	}
	if _, err := m.userRun(ctx, t, "/", "mv", "-T", tmp, base+"/current"); err != nil {
		return errors.New("switching the current link failed")
	}
	return nil
}

// afterSwitch 让正在运行的进程切换到当前版本：
// PHP-FPM 清空其 opcode 缓存，队列 worker 完成当前任务后
// 在新版本中重启。
func (m *Manager) afterSwitch(ctx context.Context, w io.Writer, t Target) {
	ctx = context.WithoutCancel(ctx)
	msg := i18n.T(ctx, "PHP-FPM reloaded")
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "php" + t.PHPVersion + "-fpm"}}); err != nil {
		msg = i18n.T(ctx, "PHP-FPM could not be reloaded")
	}
	if m.hasWorkers(t.Domain) {
		if m.restartWorkers(ctx, t.Domain) == nil {
			msg += " · " + i18n.T(ctx, "queue workers restarted")
		} else {
			msg += " · " + i18n.T(ctx, "queue workers could not be restarted")
		}
	}
	if len(m.enabledProcesses(t.Domain)) > 0 {
		if m.restartProcesses(ctx, t.Domain) == nil {
			msg += " · " + i18n.T(ctx, "processes restarted")
		} else {
			msg += " · " + i18n.T(ctx, "processes could not be restarted")
		}
	}
	fmt.Fprintf(w, "▸ %s\n", msg)
}

// currentRelease 返回 current 指向的版本，若不存在则返回 ""。
func (m *Manager) currentRelease(t Target) string {
	target, err := os.Readlink(m.h.Path(baseDir(t) + "/current"))
	if err != nil {
		return ""
	}
	name, ok := strings.CutPrefix(target, "releases/")
	if !ok || strings.Contains(name, "/") {
		return ""
	}
	return name
}

// releases 列出各版本目录，最新的在前。
func (m *Manager) releases(t Target) []Release {
	entries, err := os.ReadDir(m.h.Path(baseDir(t) + "/releases"))
	if err != nil {
		return []Release{}
	}
	out := []Release{}
	for _, e := range entries {
		fi, err := e.Info()
		if err != nil || !fi.IsDir() || !idRe.MatchString(e.Name()) {
			continue
		}
		out = append(out, Release{Name: e.Name(), Modified: fi.ModTime().UTC()})
	}
	sort.Slice(out, func(i, j int) bool {
		if !out[i].Modified.Equal(out[j].Modified) {
			return out[i].Modified.After(out[j].Modified)
		}
		return out[i].Name > out[j].Name
	})
	return out
}

// prune 保留最新的 keep 个版本，并且始终保留当前版本。
func (m *Manager) prune(ctx context.Context, t Target, keep int, w io.Writer) {
	current := m.currentRelease(t)
	var removed []string
	for i, r := range m.releases(t) {
		if i < keep || r.Name == current {
			continue
		}
		if _, err := m.userRun(ctx, t, "/", "rm", "-rf", "--one-file-system", baseDir(t)+"/releases/"+r.Name); err == nil {
			removed = append(removed, r.Name)
		}
	}
	if len(removed) > 0 {
		fmt.Fprintf(w, "▸ %s\n", i18n.T(ctx, "Old releases deleted: %s (the last %d are kept)", strings.Join(removed, ", "), keep))
	}
}

// RollbackSpec 把应用切换到较早的版本。
type RollbackSpec struct {
	Target
	Release string `json:"release"`
}

// RollbackResult 说明当前在线的版本。
type RollbackResult struct {
	Previous string `json:"previous"`
	Current  string `json:"current"`
}

// Rollback 让某个已有版本重新上线。数据库迁移不会回退。
func (m *Manager) Rollback(ctx context.Context, spec RollbackSpec) (RollbackResult, error) {
	if err := spec.Target.validatePHP(); err != nil {
		return RollbackResult{}, err
	}
	if err := validateID("release", spec.Release); err != nil {
		return RollbackResult{}, err
	}
	unlock := m.lock(spec.Domain)
	defer unlock()
	if !m.isDir(baseDir(spec.Target) + "/releases/" + spec.Release) {
		return RollbackResult{}, invalid("release %s is no longer on the server", spec.Release)
	}
	previous := m.currentRelease(spec.Target)
	if previous == spec.Release {
		return RollbackResult{Previous: previous, Current: previous}, nil
	}
	if err := m.activate(ctx, spec.Target, spec.Release); err != nil {
		return RollbackResult{}, &OperationError{err}
	}
	m.afterSwitch(ctx, io.Discard, spec.Target)
	return RollbackResult{Previous: previous, Current: spec.Release}, nil
}

// AppInfo 是代码对其自身的描述。
type AppInfo struct {
	Laravel        string `json:"laravel"`
	PHPRequirement string `json:"php_requirement"`
	PackageManager string `json:"package_manager"`
	// Packages 是 Cpx 能为其运行进程的 Laravel 包（Horizon、Octane、
	// Reverb）的版本，前提是已安装。
	Packages map[string]string `json:"packages"`
}

// processPackages 是 AppInfo 会报告的软件包。
var processPackages = map[string]bool{"laravel/horizon": true, "laravel/octane": true, "laravel/reverb": true, "laravel/pulse": true}

// appInfo 从 composer.lock 读取 Laravel 版本，从 composer.json 读取
// PHP 版本要求，并从应用自带的锁文件中读取包管理器。
func (m *Manager) appInfo(ctx context.Context, a App) AppInfo {
	dir := a.dir()
	info := AppInfo{PackageManager: "npm", Packages: map[string]string{}}
	for _, l := range []struct{ file, pm string }{{"pnpm-lock.yaml", "pnpm"}, {"yarn.lock", "yarn"}, {"bun.lock", "bun"}, {"bun.lockb", "bun"}} {
		if m.exists(dir + "/" + l.file) {
			info.PackageManager = l.pm
			break
		}
	}
	if b, err := m.readFile(ctx, a.Target, dir+"/composer.json", 1<<20); err == nil {
		var c struct {
			Require map[string]string `json:"require"`
		}
		if json.Unmarshal(b, &c) == nil {
			info.PHPRequirement = c.Require["php"]
		}
	}
	if b, err := m.readFile(ctx, a.Target, dir+"/composer.lock", 16<<20); err == nil {
		var lock struct {
			Packages []struct {
				Name    string `json:"name"`
				Version string `json:"version"`
			} `json:"packages"`
			Platform map[string]string `json:"platform"`
		}
		if json.Unmarshal(b, &lock) == nil {
			for _, p := range lock.Packages {
				if p.Name == "laravel/framework" {
					info.Laravel = strings.TrimPrefix(p.Version, "v")
				}
				if processPackages[p.Name] {
					info.Packages[p.Name] = strings.TrimPrefix(p.Version, "v")
				}
			}
			if info.PHPRequirement == "" {
				info.PHPRequirement = lock.Platform["php"]
			}
		}
	}
	return info
}

func dirOf(p string) string {
	i := strings.LastIndexByte(p, '/')
	if i <= 0 {
		return "/"
	}
	return p[:i]
}

func indent(s, prefix string) string {
	return prefix + strings.ReplaceAll(s, "\n", "\n"+prefix)
}

func humanDuration(ctx context.Context, d time.Duration) string {
	d = d.Round(time.Second)
	if d < time.Minute {
		return i18n.T(ctx, "%d s", int(d.Seconds()))
	}
	return i18n.T(ctx, "%d min %02d s", int(d.Minutes()), int(d.Seconds())%60)
}
