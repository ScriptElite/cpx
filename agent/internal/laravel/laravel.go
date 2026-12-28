// Package laravel 在 Cpx 站点上运行 Laravel 应用：从 Git 或全新的
// Laravel 项目进行零停机部署、.env 文件、Artisan、Composer 和
// Node.js 命令、队列 worker、调度器、日志以及维护模式。
// 普通站点（git.go）和 WordPress 站点（wordpress.go）的 Git 部署
// 共用这里的辅助函数。
//
// Cpx 部署的应用布局（位于站点目录
// /home/<user>/web/<domain> 内）：
//
//	laravel/releases/<release>/   每次部署一个目录
//	laravel/shared/.env           跨版本保留（release/.env 链接到这里）
//	laravel/shared/storage/       跨版本保留（release/storage 链接到这里）
//	laravel/current -> releases/<release>
//	laravel/.ssh/id_ed25519       私有仓库的部署密钥
//
// 站点的 Web 根目录变为 laravel/current/public。切换 current
// 只是一次重命名，因此访客永远不会看到只构建了一半的版本。
//
// 在客户主目录之外、由 root 拥有的路径：
//
//	/var/lib/cpx/laravel/<domain>/runs/<run>.log   部署与命令输出
//	/var/log/cpx/laravel/<domain>/                 队列与调度器输出
//	/etc/systemd/system/cpx-queue-<domain>_<name>@.service
//	/etc/systemd/system/cpx-schedule-<domain>.{service,timer}
//	/opt/cpx/composer, /opt/cpx/node, /opt/cpx/php/<version>/bin
//
// 客户主目录内的一切都以站点自身账户（runuser）读写和执行，
// 绝不以 root 身份运行。在站点上发现的、并非由 Cpx 部署的应用
// 则在原位置管理（App.Path）。
package laravel

import (
	"context"
	"fmt"
	"io"
	"os"
	"regexp"
	"strings"
	"sync"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

const (
	// Base 是已部署应用的目录，相对于站点目录。
	Base = "laravel"
	// CurrentPath 是已部署应用当前运行版本所在的位置。
	CurrentPath = Base + "/current"

	stateDir = "/var/lib/cpx/laravel"
	logDir   = "/var/log/cpx/laravel"
	toolsDir = "/opt/cpx"
	unitDir  = "/etc/systemd/system"
)

// ValidationError 表示一个按原样永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个在服务器上执行失败的合法请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

func failed(format string, a ...any) error { return &OperationError{fmt.Errorf(format, a...)} }

// Target 是应用所属的站点。
type Target struct {
	Domain     string `json:"domain"`
	User       string `json:"user"`
	PHPVersion string `json:"php_version"`
	// Node 是站点命令和构建所使用的 Node.js 版本线（"22"）；
	// 为空表示使用服务器的默认版本线。
	Node string `json:"node,omitempty"`
}

// App 是站点上的一个应用。Path 是其目录相对于站点目录的路径：
// 对于 Cpx 部署的应用是 CurrentPath，否则是发现既有应用的位置
// （例如 "public_html"）。
type App struct {
	Target
	Path string `json:"path"`
}

func (t Target) validate() error {
	if err := site.ValidateDomain(t.Domain); err != nil {
		return err
	}
	if err := site.ValidateUser(t.User); err != nil {
		return err
	}
	if t.Node != "" && !nodeMajorRe.MatchString(t.Node) {
		return invalid("node line %q must be a major version such as 24", t.Node)
	}
	if t.PHPVersion != "" {
		return site.ValidatePHPVersion(t.PHPVersion)
	}
	return nil
}

func (t Target) validatePHP() error {
	if err := t.validate(); err != nil {
		return err
	}
	if t.PHPVersion == "" {
		return invalid("php_version is required")
	}
	return nil
}

func (a App) validate() error {
	if err := a.Target.validatePHP(); err != nil {
		return err
	}
	if err := site.ValidateRelPath(a.Path); err != nil {
		return invalid("path: %s", err.Error())
	}
	return nil
}

var (
	idRe     = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)
	workerRe = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,31}$`)
)

func validateID(kind, id string) error {
	if !idRe.MatchString(id) {
		return invalid("%s %q must be 1-64 letters, digits, - or _", kind, id)
	}
	return nil
}

// Manager 在 Host 上执行 Laravel 操作。
type Manager struct {
	h   host.Host
	sim bool

	// Health 从本服务器请求站点的某个 URL；测试会替换它。
	Health func(ctx context.Context, domain, path string) HealthResult
	// Download 获取某个 URL；测试会替换它。
	Download func(ctx context.Context, url string) ([]byte, error)
	// Fetch 带请求头下载发布包，最多 max 字节；测试会替换它。
	Fetch func(ctx context.Context, url string, headers map[string]string, max int64) ([]byte, error)
	// Snippet 写入站点的某个 Nginx snippet（data 为 nil 时删除），
	// 校验 Nginx 并重载：即 WordPress 加固规则。
	Snippet func(ctx context.Context, domain, name string, data []byte) error

	mu    sync.Mutex
	locks map[string]*sync.Mutex

	tmu     sync.Mutex
	tinkers map[string]*tinkerSession

	// localRepos 允许测试从磁盘上的仓库进行部署。
	localRepos bool
}

// NewManager 返回一个 Manager。在模拟器中，健康检查总是通过，
// 且不会下载工具。
func NewManager(h host.Host) *Manager {
	_, sim := h.(*host.Simulator)
	m := &Manager{h: h, sim: sim, locks: map[string]*sync.Mutex{}, tinkers: map[string]*tinkerSession{}}
	m.Health = checkHealth
	m.Download = download
	m.Fetch = fetch
	if sim {
		m.Fetch = func(context.Context, string, map[string]string, int64) ([]byte, error) {
			return demoPackage(), nil
		}
		m.Health = func(_ context.Context, domain, path string) HealthResult {
			return HealthResult{OK: true, Status: 200, Millis: 38, URL: "https://" + domain + path}
		}
	}
	return m
}

// lock 串行化单个站点的部署和 unit 变更。
func (m *Manager) lock(domain string) func() {
	m.mu.Lock()
	l, ok := m.locks[domain]
	if !ok {
		l = &sync.Mutex{}
		m.locks[domain] = l
	}
	m.mu.Unlock()
	l.Lock()
	return l.Unlock
}

func siteDir(t Target) string { return "/home/" + t.User + "/web/" + t.Domain }
func baseDir(t Target) string { return siteDir(t) + "/" + Base }
func (a App) dir() string     { return siteDir(a.Target) + "/" + a.Path }

func phpBin(v string) string      { return "/usr/bin/php" + v }
func shimDir(v string) string     { return toolsDir + "/php/" + v + "/bin" }
func composerPhar() string        { return toolsDir + "/composer/composer.phar" }
func nodeBin() string             { return toolsDir + "/node/current/bin" }
func runDir(domain string) string { return stateDir + "/" + domain + "/runs" }

// nodeBinFor 是站点请求的 Node.js 版本线的 bin 目录；
// 若未请求，或该版本线已不再安装，则为服务器的默认版本线。
// 长时间运行的进程保持默认版本线，其路径在版本线更新后仍然有效。
func (m *Manager) nodeBinFor(t Target) string {
	if t.Node != "" {
		if v, ok := m.NodeVersions()[t.Node]; ok {
			return toolsDir + "/node/" + v + "/bin"
		}
	}
	return nodeBin()
}

// proxyEnv 会传递给客户命令：通过代理访问外网的服务器
// （包括会检查 TLS 的代理）需要这些变量来获取软件包。
var proxyEnv = []string{"http_proxy", "https_proxy", "no_proxy", "HTTP_PROXY", "HTTPS_PROXY", "NO_PROXY", "NODE_EXTRA_CA_CERTS", "NODE_USE_ENV_PROXY"}

// cmd 以站点账户身份在 dir 中运行 name，并使用干净的环境，
// 其中 php 和 composer 指向站点的 PHP 版本。
func (m *Manager) cmd(t Target, dir string, stream io.Writer, name string, args ...string) host.Command {
	return m.cmdEnv(t, dir, stream, nil, name, args...)
}

// cmdEnv 是带额外 NAME=value 环境变量的 cmd。
func (m *Manager) cmdEnv(t Target, dir string, stream io.Writer, extra []string, name string, args ...string) host.Command {
	home := "/home/" + t.User
	path := "/usr/local/bin:/usr/bin:/bin"
	if t.PHPVersion != "" {
		path = shimDir(t.PHPVersion) + ":" + m.nodeBinFor(t) + ":" + path
	}
	env := []string{"-C", dir,
		"HOME=" + home, "USER=" + t.User, "LOGNAME=" + t.User, "PATH=" + path,
		"LANG=C.UTF-8", "LC_ALL=C.UTF-8", "TERM=dumb",
		"COMPOSER_HOME=" + home + "/.config/composer", "COMPOSER_NO_INTERACTION=1",
		"COREPACK_ENABLE_DOWNLOAD_PROMPT=0", "NO_UPDATE_NOTIFIER=1", "npm_config_update_notifier=false", "npm_config_fund=false",
	}
	for _, k := range proxyEnv {
		if v := os.Getenv(k); v != "" {
			env = append(env, k+"="+v)
		}
	}
	env = append(env, extra...)
	args = append(append(env, name), args...)
	return host.Command{Name: "runuser", Args: append([]string{"-u", t.User, "--", "env"}, args...), Stream: stream}
}

// exists 报告 abs 是否存在，且不跟随末端符号链接。
// 仅以 root 身份读取元数据；内容始终以用户身份读取。
func (m *Manager) exists(abs string) bool {
	_, err := os.Lstat(m.h.Path(abs))
	return err == nil
}

// isDir 报告 abs 是否为目录，会跟随符号链接。
func (m *Manager) isDir(abs string) bool {
	fi, err := os.Stat(m.h.Path(abs))
	return err == nil && fi.IsDir()
}

// readFile 以站点账户身份读取文件，最多读取末尾 max 字节。
func (m *Manager) readFile(ctx context.Context, t Target, abs string, max int) ([]byte, error) {
	out, err := m.h.Run(ctx, m.cmd(t, "/", nil, "tail", "-c", fmt.Sprint(max), abs))
	if err != nil {
		return nil, fmt.Errorf("reading %s failed", abs)
	}
	return []byte(out), nil
}

// writeFile 以站点账户身份写入文件。dd 让内容不进入命令输出，
// 这样失败时也不会回显密钥。
func (m *Manager) writeFile(ctx context.Context, t Target, abs string, data []byte, mode string) error {
	c := m.cmd(t, "/", nil, "dd", "of="+abs, "status=none")
	c.Stdin = data
	if _, err := m.h.Run(ctx, c); err != nil {
		return fmt.Errorf("writing %s failed", abs)
	}
	if _, err := m.h.Run(ctx, m.cmd(t, "/", nil, "chmod", mode, abs)); err != nil {
		return fmt.Errorf("chmod %s failed", abs)
	}
	return nil
}

// userRun 以站点账户身份运行命令并返回其输出。
func (m *Manager) userRun(ctx context.Context, t Target, dir string, name string, args ...string) (string, error) {
	return m.h.Run(ctx, m.cmd(t, dir, nil, name, args...))
}

// phpInstalled 报告版本 v 的 PHP CLI 是否已安装。
func (m *Manager) phpInstalled(v string) bool { return m.exists(phpBin(v)) }

func (m *Manager) requirePHP(v string) error {
	if !m.phpInstalled(v) {
		return invalid("the PHP %s command line (php%s-cli) is not installed", v, v)
	}
	return nil
}

func (m *Manager) requireApp(a App) error {
	if err := m.requirePHP(a.PHPVersion); err != nil {
		return err
	}
	if !m.exists(a.dir() + "/artisan") {
		return invalid("no Laravel application at %s", a.dir())
	}
	return nil
}

// unitPrefix 是站点每个队列 worker unit 的起始部分。域名不能包含
// "_"，因此一个站点的前缀绝不会与另一个站点匹配。
func unitPrefix(domain string) string { return "cpx-queue-" + domain + "_" }

func scheduleUnit(domain string) string { return "cpx-schedule-" + domain }

func firstLine(s string) string {
	s = strings.TrimSpace(s)
	line, _, _ := strings.Cut(s, "\n")
	return strings.TrimSpace(line)
}

// host0 是命令的退出码；无法启动的命令按 127 计，
// 类似于 shell 的 "command not found"。
func host0(err error) int {
	if c := host.ExitCode(err); c >= 0 {
		return c
	}
	return 127
}
