package laravel

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"os"
	"sort"
	"strings"
	"time"

	"golang.org/x/crypto/ssh"
)

// Status 是面板对应用一览展示的全部信息。
type Status struct {
	Exists      bool             `json:"exists"`
	Current     string           `json:"current"`
	Releases    []Release        `json:"releases"`
	Info        AppInfo          `json:"info"`
	Maintenance *MaintenanceInfo `json:"maintenance"`
	Workers     []WorkerState    `json:"workers"`
	Schedule    ScheduleState    `json:"schedule"`
	Processes   []ProcessState   `json:"processes"`
	DeployKey   string           `json:"deploy_key"`
}

// MaintenanceInfo 是 storage/framework/down 的内容。
type MaintenanceInfo struct {
	Secret string `json:"secret"`
	Retry  int    `json:"retry"`
}

// Status 报告应用的发布版本、版本信息与进程。
func (m *Manager) Status(ctx context.Context, a App) (Status, error) {
	if err := a.validate(); err != nil {
		return Status{}, err
	}
	st := Status{Releases: m.releases(a.Target), Current: m.currentRelease(a.Target), Workers: m.workerStates(ctx, a.Domain), Schedule: m.scheduleState(a.Domain), Processes: m.processStates(ctx, a.Domain)}
	st.Exists = m.exists(a.dir() + "/artisan")
	if st.Exists {
		st.Info = m.appInfo(ctx, a)
		down := a.dir() + "/storage/framework/down"
		if m.exists(down) {
			st.Maintenance = &MaintenanceInfo{}
			if b, err := m.readFile(ctx, a.Target, down, 64<<10); err == nil {
				var d struct {
					Secret *string `json:"secret"`
					Retry  *int    `json:"retry"`
				}
				if json.Unmarshal(b, &d) == nil {
					if d.Secret != nil {
						st.Maintenance.Secret = *d.Secret
					}
					if d.Retry != nil {
						st.Maintenance.Retry = *d.Retry
					}
				}
			}
		}
	}
	if pub := baseDir(a.Target) + "/.ssh/id_ed25519.pub"; m.exists(pub) {
		if b, err := m.readFile(ctx, a.Target, pub, 4096); err == nil {
			st.DeployKey = strings.TrimSpace(string(b))
		}
	}
	return st, nil
}

// MaintenanceSpec 使应用进入或退出维护模式。
type MaintenanceSpec struct {
	App
	Down bool `json:"down"`
	// Secret 是维护期间允许团队进入的路径
	// （https://<domain>/<secret>）。
	Secret string `json:"secret"`
	// Retry 是 Retry-After 响应头，单位为秒；为 0 时省略。
	Retry int `json:"retry"`
}

// Maintenance 运行 php artisan down 或 up。
func (m *Manager) Maintenance(ctx context.Context, spec MaintenanceSpec) (RunResult, error) {
	if err := spec.App.validate(); err != nil {
		return RunResult{}, err
	}
	args := []string{"up"}
	if spec.Down {
		if spec.Secret != "" && !idRe.MatchString(spec.Secret) {
			return RunResult{}, invalid("secret must be letters, digits, - or _")
		}
		if spec.Retry < 0 || spec.Retry > 86400 {
			return RunResult{}, invalid("retry must be between 0 and 86400 seconds")
		}
		args = []string{"down"}
		if spec.Secret != "" {
			args = append(args, "--secret="+spec.Secret)
		}
		if spec.Retry > 0 {
			args = append(args, fmt.Sprintf("--retry=%d", spec.Retry))
		}
	}
	res, err := m.Run(ctx, RunSpec{App: spec.App, Tool: "artisan", Args: args})
	if err != nil {
		return res, err
	}
	if res.ExitCode != 0 {
		return res, failed("php artisan %s failed: %s", args[0], firstLine(res.Output))
	}
	return res, nil
}

// LogsSpec 请求获取应用的日志文件。
type LogsSpec struct {
	App
	// File 是 storage/logs 中的文件名；为空则选取最新的文件。
	File  string `json:"file"`
	Bytes int    `json:"bytes"`
}

// LogFile 是 storage/logs 中的一个文件。
type LogFile struct {
	Name     string    `json:"name"`
	Size     int64     `json:"size"`
	Modified time.Time `json:"modified"`
}

// Logs 是日志文件列表以及其中一个文件的末尾内容。
type Logs struct {
	Files   []LogFile `json:"files"`
	File    string    `json:"file"`
	Content string    `json:"content"`
	// 当 Content 从文件中间开始时，Truncated 为 true。
	Truncated bool `json:"truncated"`
}

// Logs 列出 storage/logs/*.log（最新在前），
// 并返回其中一个文件的末尾内容。
func (m *Manager) Logs(ctx context.Context, spec LogsSpec) (Logs, error) {
	if err := spec.App.validate(); err != nil {
		return Logs{}, err
	}
	if spec.Bytes <= 0 || spec.Bytes > 4<<20 {
		spec.Bytes = 256 << 10
	}
	out := Logs{Files: []LogFile{}}
	dir := spec.dir() + "/storage/logs"
	entries, err := os.ReadDir(m.h.Path(dir))
	if err != nil {
		return out, nil
	}
	for _, e := range entries {
		fi, err := e.Info()
		if err != nil || !fi.Mode().IsRegular() || !strings.HasSuffix(e.Name(), ".log") || !idRe.MatchString(strings.TrimSuffix(e.Name(), ".log")) {
			continue
		}
		out.Files = append(out.Files, LogFile{Name: e.Name(), Size: fi.Size(), Modified: fi.ModTime().UTC()})
	}
	sort.Slice(out.Files, func(i, j int) bool { return out.Files[i].Modified.After(out.Files[j].Modified) })
	if len(out.Files) == 0 {
		return out, nil
	}
	file := out.Files[0]
	if spec.File != "" {
		found := false
		for _, f := range out.Files {
			if f.Name == spec.File {
				file, found = f, true
			}
		}
		if !found {
			return Logs{}, invalid("no log file %q", spec.File)
		}
	}
	b, err := m.readFile(ctx, spec.Target, dir+"/"+file.Name, spec.Bytes)
	if err != nil {
		return Logs{}, &OperationError{err}
	}
	out.File, out.Content, out.Truncated = file.Name, string(b), file.Size > int64(spec.Bytes)
	return out, nil
}

// ScanSite 是要查找应用的站点。
type ScanSite struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
}

// Found 是在站点上发现的应用。
type Found struct {
	Domain string `json:"domain"`
	// Path 是应用目录，相对于站点目录。
	Path string `json:"path"`
	AppInfo
}

// Scan 在各站点的常见位置查找 Laravel 应用：
// public_html、其下的某个目录、与其同级的某个目录，
// 以及 Cpx 自己的 laravel/current。
func (m *Manager) Scan(ctx context.Context, sites []ScanSite) ([]Found, error) {
	out := []Found{}
	for _, s := range sites {
		t := Target{Domain: s.Domain, User: s.User}
		if err := t.validate(); err != nil {
			return nil, err
		}
		dir := siteDir(t)
		candidates := []string{CurrentPath, "public_html"}
		for _, parent := range []string{"", "public_html/"} {
			entries, _ := os.ReadDir(m.h.Path(dir + "/" + parent))
			for _, e := range entries {
				if e.IsDir() && e.Name() != Base && e.Name() != "logs" && !strings.HasPrefix(e.Name(), ".") {
					candidates = append(candidates, parent+e.Name())
				}
			}
		}
		seen := map[string]bool{}
		for _, c := range candidates {
			if seen[c] || validRel(c) != nil {
				continue
			}
			seen[c] = true
			if fi, err := os.Lstat(m.h.Path(dir + "/" + c + "/artisan")); err != nil || !fi.Mode().IsRegular() {
				continue
			}
			b, err := m.readFile(ctx, t, dir+"/"+c+"/composer.json", 1<<20)
			if err != nil || !requiresLaravel(b) {
				continue
			}
			out = append(out, Found{Domain: s.Domain, Path: c, AppInfo: m.appInfo(ctx, App{Target: t, Path: c})})
		}
	}
	return out, nil
}

// requiresLaravel 判断某个 composer.json 是否依赖 laravel/framework。
func requiresLaravel(composerJSON []byte) bool {
	var c struct {
		Require map[string]any `json:"require"`
	}
	if json.Unmarshal(composerJSON, &c) != nil {
		return false
	}
	_, ok := c.Require["laravel/framework"]
	return ok
}

// ProbeSpec 通过一个像 Artisan 那样启动应用的 PHP 脚本，
// 直接向应用本身询问信息。
type ProbeSpec struct {
	App
	// Kind 取值为 about、queues、failed 或 schedule。
	Kind string `json:"kind"`
	// Queues 是 [连接, 队列] 对，用于报告各自的长度。
	Queues [][2]string `json:"queues"`
}

// probeScript 从应用目录启动它，并在标记之后打印一个 JSON 答案，
// 这样启动期间打印的警告不会破坏它。
const probeScript = `<?php
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
$dir = getcwd();
require $dir.'/vendor/autoload.php';
$app = require $dir.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kind = getenv('CPX_PROBE');
$out = null;
$line = fn ($s) => trim(strtok((string) $s, "\n"));
if ($kind === 'about') {
    $out = ['laravel' => $app->version(), 'php' => PHP_VERSION, 'environment' => $app->environment(), 'debug' => (bool) config('app.debug'),
        'queue' => config('queue.default'), 'cache' => config('cache.default'), 'database' => config('database.default'), 'session' => config('session.driver'),
        // How it sends mail, for the panel's check of its mail settings.
        'mail' => ['mailer' => (string) config('mail.default'), 'from' => (string) config('mail.from.address'),
            'host' => (string) config('mail.mailers.'.config('mail.default').'.host'), 'port' => (string) config('mail.mailers.'.config('mail.default').'.port'),
            'username' => (string) config('mail.mailers.'.config('mail.default').'.username')]];
} elseif ($kind === 'queues') {
    $sizes = [];
    foreach (json_decode((string) getenv('CPX_PROBE_ARGS'), true) ?: [] as [$conn, $queue]) {
        try {
            $sizes[] = ['connection' => $conn, 'queue' => $queue, 'size' => $app['queue']->connection($conn ?: null)->size($queue)];
        } catch (Throwable $e) {
            $sizes[] = ['connection' => $conn, 'queue' => $queue, 'size' => null, 'error' => $line($e->getMessage())];
        }
    }
    try { $failed = count($app['queue.failer']->all()); } catch (Throwable $e) { $failed = null; }
    // The connections config/queue.php defines, so a worker's connection
    // can be checked before it runs and crashes.
    $out = ['sizes' => $sizes, 'failed' => $failed, 'default' => (string) config('queue.default'),
        'connections' => array_keys((array) config('queue.connections'))];
} elseif ($kind === 'failed') {
    $out = [];
    foreach (array_slice($app['queue.failer']->all(), 0, 200) as $job) {
        $job = (array) $job;
        $payload = json_decode($job['payload'] ?? '', true) ?: [];
        $out[] = ['id' => (string) ($job['uuid'] ?? $job['id']), 'connection' => $job['connection'] ?? '', 'queue' => $job['queue'] ?? '',
            'job' => $payload['displayName'] ?? '', 'error' => $line($job['exception'] ?? ''), 'failed_at' => (string) ($job['failed_at'] ?? '')];
    }
} elseif ($kind === 'schedule') {
    $out = [];
    // Starting the console runs withSchedule() of bootstrap/app.php.
    $app->make(Illuminate\Contracts\Console\Kernel::class)->all();
    $schedule = $app->make(Illuminate\Console\Scheduling\Schedule::class);
    ` + taskKeyPHP + `
    foreach ($schedule->events() as $event) {
        $out[] = ['key' => $taskKey($event), 'command' => $taskName($event), 'description' => (string) $event->description, 'expression' => $event->expression,
            'next' => $event->nextRunDate()->format(DATE_ATOM), 'timezone' => (string) ($event->timezone ?: config('app.timezone'))];
    }
}
echo "\nCPX-PROBE:", json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
`

// Probe 向应用询问其队列长度、失败任务、调度计划
// 或基本配置。
func (m *Manager) Probe(ctx context.Context, spec ProbeSpec) (json.RawMessage, error) {
	if err := spec.App.validate(); err != nil {
		return nil, err
	}
	switch spec.Kind {
	case "about", "queues", "failed", "schedule":
	default:
		return nil, invalid("kind must be about, queues, failed or schedule")
	}
	if len(spec.Queues) > 50 {
		return nil, invalid("at most 50 queues can be probed")
	}
	if err := m.requireApp(spec.App); err != nil {
		return nil, err
	}
	if !m.exists(spec.dir()+"/vendor/autoload.php") && !m.sim {
		return nil, invalid("the application has no vendor/ directory; run composer install")
	}
	queues, _ := json.Marshal(spec.Queues)
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	c := m.cmdEnv(spec.Target, spec.dir(), nil, []string{"CPX_PROBE=" + spec.Kind, "CPX_PROBE_ARGS=" + string(queues)}, phpBin(spec.PHPVersion))
	c.Stdin = []byte(probeScript)
	out, err := m.h.Run(ctx, c)
	_, answer, found := strings.Cut(out, "CPX-PROBE:")
	if !found {
		msg := firstLine(out)
		if err != nil && msg == "" {
			msg = err.Error()
		}
		return nil, failed("the application could not be started: %s", msg)
	}
	answer = firstLine(answer)
	if !json.Valid([]byte(answer)) {
		return nil, failed("the application gave an unreadable answer")
	}
	return json.RawMessage(answer), nil
}

// DeployKey 返回应用的 SSH 部署密钥，若不存在则先创建。
// 该密钥属于站点账户，与它拉取的代码一样。
func (m *Manager) DeployKey(ctx context.Context, t Target) (string, error) {
	if err := t.validate(); err != nil {
		return "", err
	}
	if !m.isDir(siteDir(t)) {
		return "", invalid("site %s does not exist", t.Domain)
	}
	return m.deployKey(ctx, t, baseDir(t)+"/.ssh")
}

// deployKey 返回 dir 中密钥的公钥部分，若不存在则先创建。
func (m *Manager) deployKey(ctx context.Context, t Target, dir string) (string, error) {
	if m.exists(dir+"/id_ed25519") && m.exists(dir+"/id_ed25519.pub") {
		b, err := m.readFile(ctx, t, dir+"/id_ed25519.pub", 4096)
		if err != nil {
			return "", &OperationError{err}
		}
		return strings.TrimSpace(string(b)), nil
	}
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return "", err
	}
	block, err := ssh.MarshalPrivateKey(priv, "cpx@"+t.Domain)
	if err != nil {
		return "", err
	}
	sshPub, err := ssh.NewPublicKey(pub)
	if err != nil {
		return "", err
	}
	line := strings.TrimSpace(string(ssh.MarshalAuthorizedKey(sshPub))) + " cpx@" + t.Domain
	if _, err := m.userRun(ctx, t, "/", "mkdir", "-p", dir); err != nil {
		return "", failed("creating %s failed", dir)
	}
	if _, err := m.userRun(ctx, t, "/", "chmod", "700", dir); err != nil {
		return "", failed("chmod %s failed", dir)
	}
	if err := m.writeFile(ctx, t, dir+"/id_ed25519", pem.EncodeToMemory(block), "600"); err != nil {
		return "", &OperationError{err}
	}
	if err := m.writeFile(ctx, t, dir+"/id_ed25519.pub", []byte(line+"\n"), "644"); err != nil {
		return "", &OperationError{err}
	}
	return line, nil
}

// RemoveSpec 从站点移除一个应用。
type RemoveSpec struct {
	Target
	// RemoveFiles 会删除 laravel/（releases、shared 中的 .env 与 storage）
	// 以及该应用的备份。
	RemoveFiles bool `json:"remove_files"`
}

// Remove 停止应用的队列 worker 和调度器，并清除其日志；
// 若 RemoveFiles 为真，还会删除其 laravel/ 目录。
func (m *Manager) Remove(ctx context.Context, spec RemoveSpec) (map[string]bool, error) {
	if err := spec.Target.validate(); err != nil {
		return nil, err
	}
	unlock := m.lock(spec.Domain)
	defer unlock()
	if err := m.removeUnits(ctx, spec.Domain); err != nil {
		return nil, &OperationError{err}
	}
	_ = os.RemoveAll(m.h.Path(stateDir + "/" + spec.Domain))
	_ = os.RemoveAll(m.h.Path(logDir + "/" + spec.Domain))
	removed := false
	if spec.RemoveFiles {
		// 应用的备份会随其文件一起删除。
		_ = os.RemoveAll(m.h.Path(backupDir + "/" + spec.Domain))
	}
	if spec.RemoveFiles && m.exists(baseDir(spec.Target)) {
		if _, err := m.userRun(ctx, spec.Target, "/", "rm", "-rf", "--one-file-system", baseDir(spec.Target)); err != nil {
			return nil, failed("removing %s failed", baseDir(spec.Target))
		}
		removed = true
	}
	return map[string]bool{"removed": true, "files_removed": removed}, nil
}
