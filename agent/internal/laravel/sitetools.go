package laravel

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 任意站点上的 Composer 和 Node.js（站点 → Composer 与 Node.js），
// 不仅限于 Laravel 应用：使用与 Laravel 命令相同的工具、账户、
// PATH 和运行日志，工作目录是客户选择的站点文件夹。
// Composer 和某个 Node.js 版本线会在首次使用时下载，与 Laravel
// 部署时一样。

// SiteRunSpec 是站点某个文件夹中的 Composer 或包管理器命令。
type SiteRunSpec struct {
	Target
	// Path 是相对于站点目录的文件夹；为空表示站点目录本身。
	Path string `json:"path"`
	Run  string `json:"run"`
	// Tool 取值为 composer、npm、pnpm、yarn 或 bun。
	Tool string   `json:"tool"`
	Args []string `json:"args"`
}

func (s SiteRunSpec) dir() string {
	if s.Path == "" {
		return siteDir(s.Target)
	}
	return siteDir(s.Target) + "/" + s.Path
}

func (s SiteRunSpec) validate() error {
	if err := s.Target.validatePHP(); err != nil {
		return err
	}
	if s.Path != "" {
		if err := site.ValidateRelPath(s.Path); err != nil {
			return invalid("path: %s", err.Error())
		}
	}
	if err := validateID("run", s.Run); err != nil {
		return err
	}
	switch s.Tool {
	case "composer", "npm", "pnpm", "yarn", "bun":
	default:
		return invalid("tool must be composer, npm, pnpm, yarn or bun")
	}
	if len(s.Args) > 64 {
		return invalid("at most 64 arguments are allowed")
	}
	for _, a := range s.Args {
		if len(a) > 4096 || strings.ContainsRune(a, 0) {
			return invalid("arguments must be shorter than 4096 bytes")
		}
	}
	return nil
}

// SiteRun 以站点账户身份在站点的某个文件夹中运行 Composer 或
// Node.js 命令，其输出流式写入运行日志（通过 laravel.run.read 读取）。
// 非零退出码是一种结果，而不是错误。
func (m *Manager) SiteRun(ctx context.Context, spec SiteRunSpec) (RunResult, error) {
	if err := spec.validate(); err != nil {
		return RunResult{}, err
	}
	if err := m.requirePHP(spec.PHPVersion); err != nil {
		return RunResult{}, err
	}
	if !m.isDir(spec.dir()) {
		return RunResult{}, invalid("folder %s does not exist", spec.dir())
	}
	name, args, err := argv(spec.Target, spec.Tool, spec.Args)
	if err != nil {
		return RunResult{}, err
	}
	log, err := m.openRun(spec.Domain, spec.Run)
	if err != nil {
		return RunResult{}, &OperationError{err}
	}
	defer log.Close()
	ctx, cancel := context.WithTimeout(ctx, runTimeout)
	defer cancel()

	start := time.Now()
	if spec.Tool == "composer" && !m.exists(composerPhar()) {
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Downloading Composer (getcomposer.org)"))
		if err := m.InstallComposer(ctx); err != nil {
			fmt.Fprintf(log, "\n✗ %s\n", err)
			return RunResult{}, &OperationError{err}
		}
	}
	if spec.Tool != "composer" {
		if len(m.NodeVersions()) == 0 {
			fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Downloading Node.js (nodejs.org, v%s.x)", nodeLine))
			version, err := m.InstallNode(ctx, nodeLine)
			if err != nil {
				fmt.Fprintf(log, "\n✗ %s\n", err)
				return RunResult{}, &OperationError{err}
			}
			fmt.Fprintln(log, "  "+i18n.T(ctx, "Node.js %s installed", version))
		} else if _, ok := m.NodeVersions()[spec.Node]; spec.Node != "" && !ok {
			fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Node.js %s is not installed; using the server's default version", spec.Node))
		}
	}
	if err := m.writeShims(spec.PHPVersion); err != nil {
		return RunResult{}, &OperationError{err}
	}
	fmt.Fprintf(log, "$ %s %s\n", display(spec.Tool), strings.Join(quoteArgs(spec.Args), " "))
	_, err = m.h.Run(ctx, m.cmd(spec.Target, spec.dir(), log, name, args...))
	code := host0(err)
	if errors.Is(ctx.Err(), context.DeadlineExceeded) {
		fmt.Fprintf(log, "\n✗ %s\n", i18n.T(ctx, "The %d minute limit was reached; the command was stopped.", int(runTimeout.Minutes())))
	} else if code != 0 {
		fmt.Fprintf(log, "\n✗ %s\n", i18n.T(ctx, "Exit code %d", code))
	}
	return RunResult{ExitCode: code, Millis: time.Since(start).Milliseconds()}, nil
}

// SiteProject 是站点中带有 composer.json 或 package.json 的文件夹。
type SiteProject struct {
	Path     string `json:"path"`
	Composer bool   `json:"composer"`
	// ComposerLock 和 Vendor 表示 composer.lock 与 vendor/ 是否存在。
	ComposerLock bool `json:"composer_lock"`
	Vendor       bool `json:"vendor"`
	Node         bool `json:"node"`
	// Manager 是锁文件所属的包管理器：npm、pnpm、yarn 或 bun。
	Manager string `json:"manager,omitempty"`
	// Lock 表示是否存在锁文件，Modules 表示 node_modules/ 是否存在。
	Lock    bool     `json:"lock"`
	Modules bool     `json:"modules"`
	Scripts []string `json:"scripts"`
}

// SiteTools 是 Composer 与 Node.js 页面展示的内容。
type SiteTools struct {
	Composer string `json:"composer"`
	// Node 将每个已安装的 Node.js 版本线映射到其版本，
	// DefaultNode 是站点未指定时服务器使用的版本线。
	Node        map[string]string `json:"node"`
	DefaultNode string            `json:"default_node"`
	Projects    []SiteProject     `json:"projects"`
}

const (
	maxProjects  = 20
	projectDepth = 4
)

// skipDirs 是查找项目时从不进入的目录。
var skipDirs = map[string]bool{
	"node_modules": true, "vendor": true, ".git": true, "logs": true, "storage": true, "cache": true,
	"releases": true, "shared": true, "uploads": true, "tmp": true, ".ssh": true,
	"wp-admin": true, "wp-includes": true,
}

// SiteScan 列出站点中（最多四层，因此能发现 WordPress 主题的
// public_html/wp-content/themes/<theme>）包含 composer.json 或
// package.json 的文件夹、package.json 提供的脚本，以及已安装的
// Composer 和 Node.js 版本。Cpx 部署的 Laravel 应用以
// laravel/current 列出。
func (m *Manager) SiteScan(ctx context.Context, t Target) (SiteTools, error) {
	if err := t.validatePHP(); err != nil {
		return SiteTools{}, err
	}
	out := SiteTools{Node: m.NodeVersions(), DefaultNode: m.DefaultNode(), Projects: []SiteProject{}}
	if m.exists(composerPhar()) {
		out.Composer = m.ComposerVersion(ctx)
	}
	root := siteDir(t)
	if !m.isDir(root) {
		return out, invalid("site %s does not exist", t.Domain)
	}
	var dirs []string
	if m.isDir(root + "/" + CurrentPath) {
		dirs = append(dirs, CurrentPath)
	}
	// 仅读取元数据；下面的内容以账户身份读取。
	_ = filepath.WalkDir(m.h.Path(root), func(p string, e fs.DirEntry, err error) error {
		if err != nil || !e.IsDir() {
			return nil
		}
		rel, _ := filepath.Rel(m.h.Path(root), p)
		if rel == "." {
			rel = ""
		}
		if rel != "" && (skipDirs[e.Name()] || strings.HasPrefix(e.Name(), ".")) {
			return filepath.SkipDir
		}
		if strings.Count(rel, "/") >= projectDepth-1 && rel != "" {
			dirs = append(dirs, rel)
			return filepath.SkipDir
		}
		dirs = append(dirs, rel)
		return nil
	})
	for _, rel := range dirs {
		if len(out.Projects) >= maxProjects {
			break
		}
		dir := root
		if rel != "" {
			dir += "/" + rel
		}
		p := SiteProject{Path: rel, Scripts: []string{}}
		p.Composer = m.exists(dir + "/composer.json")
		p.Node = m.exists(dir + "/package.json")
		if !p.Composer && !p.Node {
			continue
		}
		p.ComposerLock, p.Vendor = m.exists(dir+"/composer.lock"), m.isDir(dir+"/vendor")
		if p.Node {
			p.Manager = "npm"
			for _, l := range []struct{ file, manager string }{{"pnpm-lock.yaml", "pnpm"}, {"yarn.lock", "yarn"}, {"bun.lockb", "bun"}, {"bun.lock", "bun"}, {"package-lock.json", "npm"}} {
				if m.exists(dir + "/" + l.file) {
					p.Manager, p.Lock = l.manager, true
					break
				}
			}
			p.Modules = m.isDir(dir + "/node_modules")
			p.Scripts = m.packageScripts(ctx, t, dir+"/package.json")
		}
		out.Projects = append(out.Projects, p)
	}
	return out, nil
}

// packageScripts 以账户身份读取 package.json 中的脚本名称。
func (m *Manager) packageScripts(ctx context.Context, t Target, file string) []string {
	if fi, err := os.Lstat(m.h.Path(file)); err != nil || !fi.Mode().IsRegular() || fi.Size() > 512<<10 {
		return []string{}
	}
	data, err := m.readFile(ctx, t, file, 512<<10)
	if err != nil {
		return []string{}
	}
	var pkg struct {
		Scripts map[string]json.RawMessage `json:"scripts"`
	}
	if json.Unmarshal(data, &pkg) != nil {
		return []string{}
	}
	names := make([]string, 0, len(pkg.Scripts))
	for k := range pkg.Scripts {
		if len(k) <= 100 && !strings.ContainsAny(k, " \t\r\n\"'") {
			names = append(names, k)
		}
	}
	sort.Strings(names)
	if len(names) > 30 {
		names = names[:30]
	}
	return names
}
