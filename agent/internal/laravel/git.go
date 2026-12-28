package laravel

import (
	"context"
	"fmt"
	"net/url"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 普通站点的 Git 部署（Git deployment）：非 Laravel 应用的站点代码
// 来自 Git 仓库，并直接检出到站点的某个文件夹，通常是 public_html。
// 它们与 Laravel 部署共用本包的账户辅助函数和按站点加锁机制。
//
// 布局位于站点账户的主目录中（用户 coffee，站点 coffee.com）：
//
//	/home/coffee/.cpx/git/coffee.com/repo.git     裸克隆；其工作树即目标文件夹
//	/home/coffee/.cpx/git/coffee.com/.ssh/        部署密钥与固定的主机密钥
//	/home/coffee/.cpx/git/coffee.com/before.tar   首次部署覆盖掉的原文件
//
// 部署会拉取分支并将其提交检出到该文件夹：改动的文件被写入，
// 仓库中已删除的文件被移除，而仓库未跟踪的文件（上传文件、
// 本地配置文件）会被保留。refs/cpx/live 记录该文件夹当前所处的提交，
// 因此回退到较早的部署就是检出该提交，撤销首次部署则会删除其文件
// 并解包 before.tar。
//
// 运行日志：/var/lib/cpx/git/<domain>/runs/<run>.log，由 root 拥有。

const gitStateDir = "/var/lib/cpx/git"

// placeholderMark 出现在新站点的默认首页中
// （site/placeholder.html）；首次部署连同其覆盖的文件一起
// 把该页面移开。
const placeholderMark = `<a class="btn btn-ghost" href="#cpx">`

var commitRe = regexp.MustCompile(`^[0-9a-f]{40}([0-9a-f]{24})?$`)

func gitDir(t Target) string         { return "/home/" + t.User + "/.cpx/git/" + t.Domain }
func gitRunDir(domain string) string { return gitStateDir + "/" + domain + "/runs" }

// GitSpec 表示从 Git 部署一次站点、回到较早的部署（Commit）
// 或撤销首次部署（Undo）。
type GitSpec struct {
	Target
	// Run 指定部署运行期间写入的日志名称。
	Run        string `json:"run"`
	Repository string `json:"repository"`
	Branch     string `json:"branch"`
	// Path 是代码所去的文件夹，相对于站点目录。
	Path string `json:"path"`
	// Token 用于登录 https:// 仓库：一个令牌，或 user:token。
	// 它只在拉取时写入文件，之后即删除。
	Token string `json:"token"`
	// Commit 检出这个较早的提交，而不是拉取分支。
	Commit string `json:"commit"`
	// Undo 把文件夹恢复为首次部署之前的状态。
	Undo bool `json:"undo"`
	// Commands 是检出后以 bash -e 在文件夹中以站点账户身份
	// 运行的脚本（composer install、构建等）。
	Commands string `json:"commands"`
}

// GitResult 描述一次已完成的部署。
type GitResult struct {
	Commit   string `json:"commit"`
	Message  string `json:"message"`
	Author   string `json:"author"`
	Previous string `json:"previous"`
	// Changed 是本次部署改动的文件数。
	Changed int `json:"changed"`
	// Saved 是首次部署覆盖掉的已有文件数；它们保存在 before.tar 中，
	// 直到部署被撤销或站点断开连接。
	Saved int `json:"saved"`
	// Problem 在命令失败时被设置；文件仍然已经上线。
	Problem string `json:"problem,omitempty"`
	Millis  int64  `json:"ms"`
}

func (s GitSpec) validate(local bool) error {
	if err := s.Target.validate(); err != nil {
		return err
	}
	if err := validateID("run", s.Run); err != nil {
		return err
	}
	if err := site.ValidateRelPath(s.Path); err != nil {
		return invalid("path: %s", err.Error())
	}
	if s.Undo {
		return nil
	}
	if !(repoRe.MatchString(s.Repository) || local && strings.HasPrefix(s.Repository, "/")) || strings.Contains(s.Repository, "..") {
		return invalid("repository %q must be an https:// or SSH address such as git@github.com:owner/site.git", s.Repository)
	}
	if !refRe.MatchString(s.Branch) || strings.Contains(s.Branch, "..") {
		return invalid("branch %q must be a branch name", s.Branch)
	}
	if s.Commit != "" && !commitRe.MatchString(s.Commit) {
		return invalid("commit %q must be a full commit hash", s.Commit)
	}
	if s.Token != "" && (!strings.HasPrefix(s.Repository, "https://") || len(s.Token) > 500 || strings.ContainsAny(s.Token, " \t\r\n")) {
		return invalid("token is only for https:// repositories and must be one line")
	}
	if len(s.Commands) > 16<<10 {
		return invalid("commands must be shorter than 16 KB")
	}
	return nil
}

// siteGit 使用 deploy 的辅助函数运行一次 Git 部署的各个步骤；
// dir 是目标文件夹。
type siteGit struct {
	*deploy
	spec GitSpec
	repo string
}

// git 针对站点仓库运行一个静默的 Git 命令。
func (g *siteGit) git(args ...string) (string, error) {
	c := g.m.cmdEnv(g.spec.Target, g.base, nil, g.env, "git", append([]string{"--git-dir=" + g.repo}, args...)...)
	out, err := g.m.h.Run(g.ctx, c)
	if err != nil {
		return out, fmt.Errorf("git %s failed: %s", args[0], firstLine(out))
	}
	return out, nil
}

// GitDeploy 把站点仓库的某个提交放入其文件夹。
func (m *Manager) GitDeploy(ctx context.Context, spec GitSpec) (res GitResult, err error) {
	if err := spec.validate(m.localRepos); err != nil {
		return GitResult{}, err
	}
	if !m.isDir(siteDir(spec.Target)) {
		return GitResult{}, invalid("site %s does not exist", spec.Domain)
	}
	unlock := m.lock(spec.Domain)
	defer unlock()

	log, err := m.openLog(gitRunDir(spec.Domain), spec.Run)
	if err != nil {
		return GitResult{}, &OperationError{err}
	}
	defer log.Close()
	ctx, cancel := context.WithTimeout(ctx, deployTimeout)
	defer cancel()

	start := time.Now()
	base := gitDir(spec.Target)
	g := &siteGit{
		deploy: &deploy{m: m, spec: DeploySpec{Target: spec.Target}, log: log, ctx: ctx, base: base, dir: siteDir(spec.Target) + "/" + spec.Path},
		spec:   spec,
		repo:   base + "/repo.git",
	}
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", err)
			err = &OperationError{err}
		}
	}()

	if spec.Undo {
		res, err = g.undo()
	} else {
		res, err = g.run()
	}
	if err != nil {
		return GitResult{}, err
	}
	res.Millis = time.Since(start).Milliseconds()
	if res.Problem == "" {
		fmt.Fprintf(log, "✓ %s\n", i18n.T(ctx, "Done. %s in total.", humanDuration(ctx, time.Since(start))))
	}
	return res, nil
}

func (g *siteGit) run() (res GitResult, err error) {
	m, s := g.m, g.spec
	if s.Commit != "" {
		g.step("Going back to an earlier version · %s · %s", s.Commit[:7], s.Path)
	} else {
		g.step("Deploy started · %s · %s → %s", s.Branch, s.Repository, s.Path)
	}
	if !m.exists("/usr/bin/git") {
		g.step("Installing Git")
		inst := host.Command{Name: "apt-get", Args: []string{"install", "-y", "-q", "--no-install-recommends", "git"}, Env: []string{"DEBIAN_FRONTEND=noninteractive"}}
		if _, err := m.h.Run(g.ctx, inst); err != nil {
			return res, fmt.Errorf("installing git failed: %w", err)
		}
	}
	if err := g.user("mkdir", "-p", g.base, g.dir); err != nil {
		return res, err
	}
	if !m.exists(g.repo + "/HEAD") {
		if err := g.user("git", "init", "--bare", "--quiet", g.repo); err != nil {
			return res, err
		}
	}
	g.env = gitEnv(g.base)

	commit := s.Commit
	if commit == "" {
		if commit, err = g.fetch(); err != nil {
			return res, err
		}
	} else if _, err := g.git("cat-file", "-e", commit+"^{commit}"); err != nil {
		return res, fmt.Errorf("commit %s is no longer on the server", commit[:7])
	}

	// 与上次部署不同的文件夹会从头开始。
	previous := ""
	if out, err := g.git("config", "--get", "cpx.path"); err == nil && strings.TrimSpace(out) == s.Path {
		if out, err := g.git("rev-parse", "--verify", "-q", "refs/cpx/live"); err == nil {
			previous = firstLine(out)
		}
	}
	if previous == "" {
		_, _ = m.userRun(g.ctx, s.Target, "/", "rm", "-f", g.repo+"/index")
		if res.Saved, err = g.saveExisting(commit); err != nil {
			return res, err
		}
	}

	g.step("Writing the files: %s → %s", commit[:7], s.Path)
	if err := g.exec(g.base, "git checkout -f "+commit[:7], "git", "--git-dir="+g.repo, "--work-tree="+g.dir, "checkout", "-f", "-q", commit); err != nil {
		return res, err
	}
	if _, err := g.git("update-ref", "refs/cpx/live", commit); err != nil {
		return res, err
	}
	if _, err := g.git("config", "cpx.path", s.Path); err != nil {
		return res, err
	}

	res.Commit, res.Previous = commit, previous
	if out, err := g.git("log", "-1", "--format=%s%n%an", commit); err == nil {
		lines := strings.SplitN(strings.TrimSpace(out), "\n", 2)
		res.Message = strings.TrimSpace(lines[0])
		if len(lines) == 2 {
			res.Author = strings.TrimSpace(lines[1])
		}
	}
	res.Changed = g.changed(previous, commit)
	switch {
	case previous == commit:
		g.step("No changes: %s is already live", commit[:7])
	case previous == "":
		g.step("%s %s is live · %d files", commit[:7], res.Message, res.Changed)
	default:
		g.step("%s → %s %s · %d files changed", previous[:7], commit[:7], res.Message, res.Changed)
	}

	if strings.TrimSpace(s.Commands) != "" {
		if err := g.commands(); err != nil {
			res.Problem = err.Error()
			fmt.Fprintf(g.log, "⚠ %s\n", i18n.T(g.ctx, "The files are live, but the post-deploy commands failed."))
		}
	}
	return res, nil
}

// fetch 把分支更新到最新并返回其最新提交。
func (g *siteGit) fetch() (string, error) {
	s := g.spec
	if _, err := g.git("config", "remote.origin.url", s.Repository); err != nil {
		return "", err
	}
	args := []string{"--git-dir=" + g.repo}
	if s.Token != "" {
		file := g.base + "/.git-credentials"
		if err := g.m.writeFile(g.ctx, s.Target, file, []byte(credentialLine(s.Repository, s.Token)+"\n"), "600"); err != nil {
			return "", err
		}
		defer func() { _, _ = g.m.userRun(context.WithoutCancel(g.ctx), s.Target, "/", "rm", "-f", file) }()
		args = append(args, "-c", "credential.helper=", "-c", "credential.helper=store --file="+file)
	}
	args = append(args, "fetch", "--no-tags", "--prune", "origin", "+refs/heads/"+s.Branch+":refs/remotes/origin/"+s.Branch)
	if err := g.exec(g.base, "git fetch origin "+s.Branch, "git", args...); err != nil {
		return "", err
	}
	out, err := g.git("rev-parse", "--verify", "refs/remotes/origin/"+s.Branch+"^{commit}")
	if err != nil {
		return "", fmt.Errorf("branch %s was not found in the repository", s.Branch)
	}
	commit := firstLine(out)
	if !commitRe.MatchString(commit) {
		return "", fmt.Errorf("branch %s was not found in the repository", s.Branch)
	}
	return commit, nil
}

// credentialLine 是 Git 为 repository 存储的凭据形式：
// https://user:token@host。仅有令牌时，会使用主机对访问令牌
// 所期望的用户名。
func credentialLine(repository, token string) string {
	u, err := url.Parse(repository)
	if err != nil {
		return ""
	}
	name, secret, ok := strings.Cut(token, ":")
	if !ok {
		secret = token
		switch {
		case strings.Contains(u.Host, "gitlab"):
			name = "oauth2"
		case strings.Contains(u.Host, "bitbucket"):
			name = "x-token-auth"
		default:
			name = "x-access-token"
		}
	}
	return "https://" + url.UserPassword(name, secret).String() + "@" + u.Host
}

// treeFiles 列出 commit 中的文件。
func (g *siteGit) treeFiles(commit string) ([]string, error) {
	out, err := g.git("ls-tree", "-r", "-z", "--name-only", commit)
	if err != nil {
		return nil, err
	}
	var files []string
	for _, f := range strings.Split(out, "\x00") {
		if f != "" {
			files = append(files, f)
		}
	}
	return files, nil
}

// saveExisting 把 commit 的首次检出会覆盖掉的文件夹内文件
// 打包进 before.tar，并把 Cpx 的默认页面一并移开。
// 它返回保存的文件数。
func (g *siteGit) saveExisting(commit string) (int, error) {
	files, err := g.treeFiles(commit)
	if err != nil {
		return 0, err
	}
	var existing []string
	inTree := map[string]bool{}
	for _, f := range files {
		inTree[f] = true
		if g.m.exists(g.dir + "/" + f) {
			existing = append(existing, f)
		}
	}
	placeholder := false
	if !inTree["index.html"] && g.m.exists(g.dir+"/index.html") {
		head, _ := g.m.userRun(g.ctx, g.spec.Target, "/", "head", "-c", "65536", g.dir+"/index.html")
		if strings.Contains(head, placeholderMark) {
			existing, placeholder = append(existing, "index.html"), true
		}
	}
	backup := g.base + "/before.tar"
	_, _ = g.m.userRun(g.ctx, g.spec.Target, "/", "rm", "-f", backup)
	if len(existing) == 0 {
		return 0, nil
	}
	c := g.m.cmd(g.spec.Target, "/", nil, "tar", "-C", g.dir, "-cf", backup, "--null", "-T", "-")
	c.Stdin = []byte(strings.Join(existing, "\x00") + "\x00")
	if _, err := g.m.h.Run(g.ctx, c); err != nil {
		return 0, fmt.Errorf("saving the files the deploy overwrites failed")
	}
	if placeholder {
		if err := g.user("rm", "-f", g.dir+"/index.html"); err != nil {
			return 0, err
		}
	}
	g.step("Saved %d files the deploy overwrites; they come back if the first deploy is undone", len(existing))
	return len(existing), nil
}

// changed 统计两个提交之间有差异的文件数。
func (g *siteGit) changed(from, to string) int {
	if from == "" {
		files, _ := g.treeFiles(to)
		return len(files)
	}
	if from == to {
		return 0
	}
	out, err := g.git("diff", "--shortstat", from, to)
	if err != nil {
		return 0
	}
	n, _ := strconv.Atoi(strings.Fields(strings.TrimSpace(out) + " 0")[0])
	return n
}

// commands 在文件夹中运行站点的部署后脚本。若已安装 Composer，
// Composer 和站点的 PHP 会出现在其 PATH 中。
func (g *siteGit) commands() error {
	if v := g.spec.PHPVersion; v != "" && g.m.exists(composerPhar()) {
		_ = g.m.writeShims(v)
	}
	g.step("Post-deploy commands")
	fmt.Fprintln(g.log, indent(strings.TrimSpace(g.spec.Commands), "  "))
	if _, err := g.m.h.Run(g.ctx, g.m.cmd(g.spec.Target, g.dir, g.log, "bash", "-e", "-o", "pipefail", "-c", g.spec.Commands)); err != nil {
		if g.ctx.Err() != nil {
			return fmt.Errorf("the commands stopped: the deploy took longer than %d minutes", int(deployTimeout.Minutes()))
		}
		return fmt.Errorf("the commands failed with exit code %d", host0(err))
	}
	return nil
}

// undo 从文件夹中移除当前提交的文件，并解包首次部署覆盖掉的文件。
func (g *siteGit) undo() (res GitResult, err error) {
	out, err := g.git("rev-parse", "--verify", "-q", "refs/cpx/live")
	live := firstLine(out)
	if err != nil || live == "" {
		return res, invalid("nothing is deployed to %s", g.spec.Path)
	}
	g.step("Undoing the first deploy · %s", g.spec.Path)
	files, err := g.treeFiles(live)
	if err != nil {
		return res, err
	}
	if len(files) > 0 {
		c := g.m.cmd(g.spec.Target, g.dir, nil, "xargs", "-0", "rm", "-f", "--")
		c.Stdin = []byte(strings.Join(files, "\x00") + "\x00")
		if _, err := g.m.h.Run(g.ctx, c); err != nil {
			return res, fmt.Errorf("removing the deployed files failed")
		}
		// 部署创建的文件夹若已空，也一并删除。
		dirs := map[string]bool{}
		for _, f := range files {
			for d := dirOf("/" + f); d != "/"; d = dirOf(d) {
				dirs[d[1:]] = true
			}
		}
		if len(dirs) > 0 {
			list := make([]string, 0, len(dirs))
			for d := range dirs {
				list = append(list, d)
			}
			sort.Slice(list, func(i, j int) bool { return strings.Count(list[i], "/") > strings.Count(list[j], "/") })
			c := g.m.cmd(g.spec.Target, g.dir, nil, "xargs", "-0", "rmdir", "--ignore-fail-on-non-empty", "--")
			c.Stdin = []byte(strings.Join(list, "\x00") + "\x00")
			_, _ = g.m.h.Run(g.ctx, c)
		}
		g.step("Removed %d deployed files", len(files))
	}
	backup := g.base + "/before.tar"
	if g.m.exists(backup) {
		if _, err := g.m.h.Run(g.ctx, g.m.cmd(g.spec.Target, "/", nil, "tar", "-C", g.dir, "-xf", backup)); err != nil {
			return res, fmt.Errorf("restoring the saved files failed")
		}
		_ = g.user("rm", "-f", backup)
		g.step("Restored the files from before the deploy")
	}
	if _, err := g.git("update-ref", "-d", "refs/cpx/live"); err != nil {
		return res, err
	}
	_ = g.user("rm", "-f", g.repo+"/index")
	res.Previous, res.Changed = live, len(files)
	return res, nil
}

// GitKey 返回站点用于 Git 部署的 SSH 部署密钥，若不存在则先创建。
func (m *Manager) GitKey(ctx context.Context, t Target) (string, error) {
	if err := t.validate(); err != nil {
		return "", err
	}
	if !m.isDir(siteDir(t)) {
		return "", invalid("site %s does not exist", t.Domain)
	}
	return m.deployKey(ctx, t, gitDir(t)+"/.ssh")
}

// GitRemove 清除站点的仓库、部署密钥和部署日志。
// 已部署的文件仍保留在文件夹中。
func (m *Manager) GitRemove(ctx context.Context, t Target) (map[string]bool, error) {
	if err := t.validate(); err != nil {
		return nil, err
	}
	unlock := m.lock(t.Domain)
	defer unlock()
	if m.exists(gitDir(t)) {
		if _, err := m.userRun(ctx, t, "/", "rm", "-rf", "--one-file-system", gitDir(t)); err != nil {
			return nil, failed("removing %s failed", gitDir(t))
		}
	}
	_ = os.RemoveAll(m.h.Path(gitStateDir + "/" + t.Domain))
	return map[string]bool{"removed": true}, nil
}

// ReadGitRun 从 offset 开始返回某次 Git 部署的日志。
func (m *Manager) ReadGitRun(domain, run string, offset int64) (RunChunk, error) {
	if err := (Target{Domain: domain, User: "x"}).validate(); err != nil {
		return RunChunk{}, err
	}
	if err := validateID("run", run); err != nil {
		return RunChunk{}, err
	}
	return m.readChunk(gitRunDir(domain)+"/"+run+".log", offset, false)
}
