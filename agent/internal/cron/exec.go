package cron

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"syscall"
	"time"
	"unicode/utf8"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 一次运行的触发方式。
const (
	TriggerSchedule = "schedule"
	TriggerManual   = "manual"
)

// Record 是任务的一次运行。
type Record struct {
	// ID 指定该记录（其开始时间，Unix 纳秒）；Runs 会填充它。
	ID         string    `json:"id,omitempty"`
	StartedAt  time.Time `json:"started_at"`
	FinishedAt time.Time `json:"finished_at"`
	DurationMS int64     `json:"duration_ms"`
	// ExitCode 是命令的退出状态；信号 N 结束时为 128+N，
	// 无法启动时为 -1。
	ExitCode int    `json:"exit_code"`
	Output   string `json:"output"`
	// Truncated 为真表示只保留了末尾 MaxOutput 字节。
	Truncated bool `json:"truncated"`
	TimedOut  bool `json:"timed_out"`
	// Skipped 为真表示因为上一次仍在进行而
	// 没有启动本次运行。
	Skipped bool   `json:"skipped"`
	Trigger string `json:"trigger"`
}

// marker 是 running.json，运行进行时存在。
type marker struct {
	PID       int       `json:"pid"`
	StartedAt time.Time `json:"started_at"`
	Trigger   string    `json:"trigger"`
}

// killGrace 是超时命令在 SIGTERM 与 SIGKILL 之间的
// 时长。
var killGrace = 10 * time.Second

// Exec 是命令 "cpx-agent cron-exec [--manual] <domain> <id>"。
// 对于计划运行，cron 守护进程以站点用户身份启动它；
// 对于手动运行，则由 agent 启动（使用 runuser）。它返回退出状态。
func Exec(args []string) int {
	return execute(host.System{}, os.Getuid(), args, os.Stderr)
}

// execute 以站点用户 uid 的身份运行任务，文件位于 h 下。
func execute(h host.Host, uid int, args []string, stderr io.Writer) int {
	manual := false
	if len(args) > 0 && args[0] == "--manual" {
		manual, args = true, args[1:]
	}
	if len(args) != 2 {
		fmt.Fprintln(stderr, "usage: cpx-agent cron-exec [--manual] DOMAIN ID")
		return 2
	}
	domain := args[0]
	id, err := strconv.Atoi(args[1])
	if err != nil || id < 1 || site.ValidateDomain(domain) != nil {
		fmt.Fprintln(stderr, "cron-exec: invalid domain or task id")
		return 2
	}
	data, err := os.ReadFile(h.Path(StateFile(domain)))
	if errors.Is(err, os.ErrNotExist) && !manual {
		// cron 读取其 crontab 后，站点的任务被删除了。
		return 0
	}
	if err != nil {
		fmt.Fprintln(stderr, "cron-exec:", err)
		return 1
	}
	var st Spec
	if err := json.Unmarshal(data, &st); err != nil {
		fmt.Fprintln(stderr, "cron-exec:", err)
		return 1
	}
	u, err := h.LookupUser(st.User)
	if err != nil || u.UID != uid || u.UID == 0 || st.Domain != domain || site.ValidateUser(st.User) != nil {
		fmt.Fprintf(stderr, "cron-exec: runs only as the site's user %s\n", st.User)
		return 1
	}
	task := find(st.Tasks, id)
	if task == nil || !task.Enabled && !manual {
		if manual {
			fmt.Fprintf(stderr, "cron-exec: %s has no task %d\n", domain, id)
			return 1
		}
		return 0
	}
	home := "/home/" + st.User
	path := basePath
	if st.PHP != "" {
		if _, err := os.Lstat(h.Path(ShimDir(st.PHP) + "/php")); err == nil {
			path = h.Path(ShimDir(st.PHP)) + ":" + path
		}
	}
	timeout := task.Timeout
	if timeout <= 0 {
		timeout = DefaultTimeout
	}
	j := job{
		dir:     h.Path(TaskDir(st.User, domain, id)),
		cwd:     h.Path(siteDir(st.User, domain)),
		command: task.Command,
		timeout: time.Duration(timeout) * time.Second,
		trigger: TriggerSchedule,
		env: []string{
			"HOME=" + h.Path(home), "USER=" + st.User, "LOGNAME=" + st.User, "SHELL=/bin/sh",
			"LANG=C.UTF-8", "PATH=" + path, "CPX_SITE=" + domain,
		},
		now: time.Now,
	}
	if manual {
		j.trigger = TriggerManual
	}
	if err := j.run(); err != nil {
		fmt.Fprintln(stderr, "cron-exec:", err)
		return 1
	}
	return 0
}

// job 是任务的一次运行，所有内容都是磁盘路径。
type job struct {
	dir, cwd, command, trigger string
	env                        []string
	timeout                    time.Duration
	now                        func() time.Time
}

// run 获取任务的锁（或记录一次被跳过的运行），运行
// 命令并记录本次运行。
func (j job) run() error {
	runs := filepath.Join(j.dir, "runs")
	if err := os.MkdirAll(runs, 0o700); err != nil {
		return err
	}
	lock, err := os.OpenFile(filepath.Join(j.dir, "lock"), os.O_RDWR|os.O_CREATE|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return err
	}
	defer lock.Close()
	start := j.now().UTC()
	if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		if !errors.Is(err, syscall.EWOULDBLOCK) {
			return err
		}
		return saveRecord(runs, Record{
			StartedAt: start, FinishedAt: start, Skipped: true, Trigger: j.trigger,
			Output: "Skipped: the previous run is still going.\n",
		})
	}
	running := filepath.Join(j.dir, "running.json")
	if err := writeJSON(running, marker{PID: os.Getpid(), StartedAt: start, Trigger: j.trigger}); err != nil {
		return err
	}
	defer os.Remove(running)
	rec := j.exec(start)
	return saveRecord(runs, rec)
}

// exec 在自己的进程组中运行命令，在超时时停止整个
// 组（SIGTERM，killGrace 之后 SIGKILL）。
func (j job) exec(start time.Time) Record {
	rec := Record{StartedAt: start, Trigger: j.trigger}
	out := &tail{max: MaxOutput}
	cmd := exec.Command("/bin/sh", "-c", j.command)
	cmd.Dir, cmd.Env = j.cwd, j.env
	cmd.Stdout, cmd.Stderr = out, out
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	// 命令留下的后台进程可能会保持输出打开；
	// 运行仍会随命令一起结束。
	cmd.WaitDelay = time.Second
	finish := func() Record {
		rec.FinishedAt = j.now().UTC()
		rec.DurationMS = rec.FinishedAt.Sub(start).Milliseconds()
		rec.Output, rec.Truncated = out.String(), out.truncated
		return rec
	}
	if err := cmd.Start(); err != nil {
		rec.ExitCode = -1
		fmt.Fprintf(out, "The command could not start: %v\n", err)
		return finish()
	}
	pgid := cmd.Process.Pid
	done := make(chan error, 1)
	go func() { done <- cmd.Wait() }()
	timer := time.NewTimer(j.timeout)
	defer timer.Stop()
	select {
	case <-done:
	case <-timer.C:
		rec.TimedOut = true
		_ = syscall.Kill(-pgid, syscall.SIGTERM)
		deadline := time.Now().Add(killGrace)
		for time.Now().Before(deadline) && syscall.Kill(-pgid, 0) == nil {
			time.Sleep(100 * time.Millisecond)
		}
		_ = syscall.Kill(-pgid, syscall.SIGKILL)
		<-done
	}
	rec.ExitCode = exitCode(cmd.ProcessState)
	if rec.TimedOut {
		fmt.Fprintf(out, "\nStopped after the timeout of %s.\n", j.timeout)
	}
	return finish()
}

func exitCode(ps *os.ProcessState) int {
	if ps == nil {
		return -1
	}
	if ws, ok := ps.Sys().(syscall.WaitStatus); ok && ws.Signaled() {
		return 128 + int(ws.Signal())
	}
	return ps.ExitCode()
}

// tail 保留写入它的最后 max 个字节。
type tail struct {
	max       int
	buf       []byte
	truncated bool
}

func (t *tail) Write(p []byte) (int, error) {
	t.buf = append(t.buf, p...)
	if len(t.buf) > t.max {
		t.buf = append(t.buf[:0], t.buf[len(t.buf)-t.max:]...)
		t.truncated = true
	}
	return len(p), nil
}

// String 是保留的输出，从一个完整字符开始。
func (t *tail) String() string {
	b := t.buf
	if t.truncated {
		for i := 0; i < utf8.UTFMax && len(b) > 0 && !utf8.RuneStart(b[0]); i++ {
			b = b[1:]
		}
	}
	return string(b)
}

// saveRecord 将一条运行记录写入 runs，并保留最新的
// RunsKept 条。
func saveRecord(runs string, rec Record) error {
	name := strconv.FormatInt(rec.StartedAt.UnixNano(), 10) + ".json"
	if err := writeJSON(filepath.Join(runs, name), rec); err != nil {
		return err
	}
	entries, err := os.ReadDir(runs)
	if err != nil {
		return err
	}
	var names []string
	for _, e := range entries {
		names = append(names, e.Name())
	}
	sorted := sortRecords(names)
	for i := RunsKept; i < len(sorted); i++ {
		_ = os.Remove(filepath.Join(runs, sorted[i]))
	}
	return nil
}

// writeJSON 将 v 原子地写入 p，仅其所有者可读。
func writeJSON(p string, v any) error {
	data, err := json.Marshal(v)
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(p), ".tmp-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(append(data, '\n')); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(0o600); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), p)
}
