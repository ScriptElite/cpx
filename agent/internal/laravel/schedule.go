package laravel

import (
	"bytes"
	"context"
	"os"
	"regexp"
	"strings"
	"text/template"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 调度器：一个 systemd timer 以站点账户身份每分钟运行
// php artisan schedule:run。其输出追加到由 root 拥有的日志，
// 从该日志可读取每个任务最后一次运行的情况。被面板关闭的任务
// 由 scheduleRunner 跳过，后者仅在存在被关闭任务时才代替 artisan。

var scheduleService = template.Must(template.New("service").Parse(`# {{.Marker}}. Manual changes are overwritten.
[Unit]
Description=Laravel scheduler of {{.Domain}}

[Service]
Type=oneshot
User={{.User}}
Group={{.User}}
WorkingDirectory={{.Dir}}
{{if .Skip}}ExecStart={{.PHP}} {{.Runner}}
Environment=CPX_SCHEDULE_SKIP={{.Skip}}
{{else}}ExecStart={{.PHP}} artisan schedule:run
{{end}}Environment=HOME={{.Home}}
StandardOutput=append:{{.Log}}
StandardError=inherit
Nice=5
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=full
`))

var scheduleTimer = template.Must(template.New("timer").Parse(`# {{.Marker}}. Manual changes are overwritten.
[Unit]
Description=Run the Laravel scheduler of {{.Domain}} every minute

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=1s
Unit={{.Unit}}.service

[Install]
WantedBy=timers.target
`))

func scheduleLog(domain string) string { return logDir + "/" + domain + "/schedule.log" }

// scheduleRunner 像 artisan 那样启动应用并运行 schedule:run，
// 其中键位于 CPX_SCHEDULE_SKIP 中的任务会被跳过。跳过逻辑
// 在控制台启动时加入，即应用已定义其调度之后
// （routes/console.php、withSchedule 或较旧的 Console\Kernel）。
const scheduleRunner = `<?php // ` + txn.Marker + `. Manual changes are overwritten.
// Runs "php artisan schedule:run" with the tasks turned off in Cpx skipped.
define('LARAVEL_START', microtime(true));
$dir = getcwd();
require $dir.'/vendor/autoload.php';
$app = require_once $dir.'/bootstrap/app.php';
` + taskKeyPHP + `
$skip = array_filter(explode(',', (string) getenv('CPX_SCHEDULE_SKIP')));
Illuminate\Console\Application::starting(function () use ($app, $skip, $taskKey) {
    foreach ($app->make(Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
        if (in_array($taskKey($event), $skip, true)) {
            $event->skip(fn () => true);
        }
    }
});
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$status = $kernel->handle($input = new Symfony\Component\Console\Input\ArgvInput(['artisan', 'schedule:run']), new Symfony\Component\Console\Output\ConsoleOutput);
$kernel->terminate($input, $status);
exit($status);
`

// taskKeyPHP 为探测脚本和 runner 定义 $taskName（面板显示的命令）
// 和 $taskKey（用任务的执行时机和命令命名的 16 个十六进制字符），
// 使两者以相同方式命名任务。
const taskKeyPHP = `$taskName = function ($event) {
    $command = $event->command ?? '';
    return $command === '' ? $event->getSummaryForDisplay() : trim(preg_replace("/^.*?'artisan'\s*/", '', str_replace(PHP_BINARY, '', $command)));
};
$taskKey = fn ($event) => substr(sha1($event->expression.' '.$taskName($event)), 0, 16);`

func scheduleRunnerPath() string { return toolsDir + "/laravel/schedule-run.php" }

// maxSkipped 是单个应用可关闭的任务数上限。
const maxSkipped = 200

var taskKey = regexp.MustCompile(`^[0-9a-f]{16}$`)

// ScheduleSpec 开启或关闭应用的调度器。
type ScheduleSpec struct {
	App
	Enabled bool `json:"enabled"`
	// Skip 是不运行的任务的键，与调度探测报告的一致。
	Skip []string `json:"skip"`
}

// ScheduleState 是调度器当前的运行状况。
type ScheduleState struct {
	Enabled bool `json:"enabled"`
	// LastRun 是 schedule:run 最后一次写入日志的时间，从未运行则为 nil。
	LastRun *time.Time `json:"last_run"`
	// Tasks 是从日志中读取的每条命令的最后结果。
	Tasks []TaskRun `json:"tasks"`
}

// TaskRun 是一条计划命令的最后一次运行。
type TaskRun struct {
	Command  string `json:"command"`
	At       string `json:"at"`
	Duration string `json:"duration"`
	OK       bool   `json:"ok"`
	// Failures 是截至最后一次运行为止连续失败的次数（最后一次运行时
	// 成功则为 0），范围以日志尾部可回溯的部分为限。
	Failures int `json:"failures"`
}

// ApplySchedule 写入调度器的 unit，并启动或停止其 timer。
func (m *Manager) ApplySchedule(ctx context.Context, spec ScheduleSpec) (st ScheduleState, err error) {
	if err := spec.App.validate(); err != nil {
		return ScheduleState{}, err
	}
	if len(spec.Skip) > maxSkipped {
		return ScheduleState{}, invalid("at most %d tasks can be turned off", maxSkipped)
	}
	for _, k := range spec.Skip {
		if !taskKey.MatchString(k) {
			return ScheduleState{}, invalid("task key %q is not 16 hex characters", k)
		}
	}
	if spec.Enabled {
		if err := m.requireApp(spec.App); err != nil {
			return ScheduleState{}, err
		}
	}
	unlock := m.lock(spec.Domain)
	defer unlock()
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			_ = t.Rollback(context.WithoutCancel(ctx))
			err = &OperationError{err}
		}
	}()
	unit := scheduleUnit(spec.Domain)
	if spec.Enabled {
		if err := m.logDirs(t, spec.Domain); err != nil {
			return ScheduleState{}, err
		}
		if len(spec.Skip) > 0 {
			if err := t.RootDir(toolsDir+"/laravel", 0o755, 0, 0); err != nil {
				return ScheduleState{}, err
			}
			if err := t.WriteFile(scheduleRunnerPath(), []byte(scheduleRunner)); err != nil {
				return ScheduleState{}, err
			}
		}
		data := map[string]string{
			"Marker": txn.Marker, "Domain": spec.Domain, "User": spec.User, "Home": "/home/" + spec.User,
			"Dir": spec.dir(), "PHP": phpBin(spec.PHPVersion), "Log": scheduleLog(spec.Domain), "Unit": unit,
			"Runner": scheduleRunnerPath(), "Skip": strings.Join(spec.Skip, ","),
		}
		for file, tmpl := range map[string]*template.Template{unit + ".service": scheduleService, unit + ".timer": scheduleTimer} {
			var b bytes.Buffer
			if err := tmpl.Execute(&b, data); err != nil {
				return ScheduleState{}, err
			}
			if err := t.WriteFile(unitDir+"/"+file, b.Bytes()); err != nil {
				return ScheduleState{}, err
			}
		}
		if t.Changed {
			if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}}); err != nil {
				return ScheduleState{}, err
			}
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"enable", "--now", unit + ".timer"}}); err != nil {
			return ScheduleState{}, err
		}
	} else if m.exists(unitDir + "/" + unit + ".timer") {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"disable", "--now", unit + ".timer"}}); err != nil {
			return ScheduleState{}, err
		}
	}
	return m.scheduleState(spec.Domain), nil
}

// taskLine 匹配 schedule:run 的任务行，例如
// "  2026-10-18 21:00:00 Running ['artisan' inspire] ....... 4.21ms DONE"。
var taskLine = regexp.MustCompile(`^\s*(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) Running \[(.+?)\](?: in background)?[\s.]*?([0-9][0-9.,]*\s*(?:ms|s|m))?\s*(DONE|FAIL)\s*$`)

func (m *Manager) scheduleState(domain string) ScheduleState {
	st := ScheduleState{Tasks: []TaskRun{}}
	st.Enabled = m.exists(unitDir + "/timers.target.wants/" + scheduleUnit(domain) + ".timer")
	f, err := os.Open(m.h.Path(scheduleLog(domain)))
	if err != nil {
		return st
	}
	defer f.Close()
	if fi, err := f.Stat(); err == nil {
		t := fi.ModTime().UTC()
		st.LastRun = &t
		const tail = 256 << 10
		off := fi.Size() - tail
		if off < 0 {
			off = 0
		}
		buf := make([]byte, fi.Size()-off)
		n, _ := f.ReadAt(buf, off)
		st.Tasks = parseTaskRuns(string(buf[:n]))
	}
	return st
}

func parseTaskRuns(log string) []TaskRun {
	last := map[string]TaskRun{}
	var order []string
	for _, line := range strings.Split(log, "\n") {
		g := taskLine.FindStringSubmatch(line)
		if g == nil {
			continue
		}
		cmd := strings.TrimSpace(strings.ReplaceAll(strings.Replace(g[2], "'artisan'", "", 1), "'", ""))
		if _, ok := last[cmd]; !ok {
			order = append(order, cmd)
		}
		run := TaskRun{Command: cmd, At: g[1], Duration: strings.TrimSpace(g[3]), OK: g[4] == "DONE"}
		if !run.OK {
			run.Failures = last[cmd].Failures + 1
		}
		last[cmd] = run
	}
	out := make([]TaskRun, 0, len(order))
	for _, c := range order {
		out = append(out, last[c])
	}
	return out
}
