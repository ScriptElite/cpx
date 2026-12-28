package cron

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// 运行记录位于站点用户的 home 中，该用户可以随意
// 更改（用指向 /etc/shadow 的符号链接替换记录，或在 agent 读取时
// 将文件夹换成链接）。agent 以 root 身份
// 读取它们，因此它相对于父目录、以 O_NOFOLLOW 打开 home 下的每个
// 文件夹（链接会失败而不会被跟随，
// 即使是中途出现的链接），检查每个文件是用户拥有的
// 普通文件，并且最多读取 maxRecord 字节。

const openDirFlags = syscall.O_RDONLY | syscall.O_DIRECTORY | syscall.O_NOFOLLOW | syscall.O_CLOEXEC

// openBelow 在不跟随链接的情况下打开文件夹 home/parts...。
// 除非 owner 为负，否则 home 下的每个文件夹都必须属于它。
func openBelow(home string, parts []string, owner int) (*os.File, error) {
	fd, err := syscall.Open(home, openDirFlags, 0)
	if err != nil {
		return nil, &os.PathError{Op: "open", Path: home, Err: err}
	}
	p := home
	for _, part := range parts {
		p += "/" + part
		next, err := syscall.Openat(fd, part, openDirFlags, 0)
		syscall.Close(fd)
		if err != nil {
			return nil, &os.PathError{Op: "open", Path: p, Err: err}
		}
		fd = next
		if err := checkOwner(fd, p, owner, true); err != nil {
			syscall.Close(fd)
			return nil, err
		}
	}
	return os.NewFile(uintptr(fd), p), nil
}

// checkOwner 检查 fd 打开的内容：按需要的类型，是文件夹或普通
// 文件，且属于 owner（除非 owner 为负）。
func checkOwner(fd int, p string, owner int, dir bool) error {
	var st syscall.Stat_t
	if err := syscall.Fstat(fd, &st); err != nil {
		return &os.PathError{Op: "stat", Path: p, Err: err}
	}
	kind := uint32(syscall.S_IFREG)
	if dir {
		kind = syscall.S_IFDIR
	}
	if uint32(st.Mode)&syscall.S_IFMT != kind {
		return fmt.Errorf("%s is not a regular file or folder", p)
	}
	if owner >= 0 && int(st.Uid) != owner {
		return fmt.Errorf("%s does not belong to the site's user", p)
	}
	return nil
}

// readBelow 在不跟随链接的情况下读取文件夹 dir 中的文件 name，
// 最多 maxRecord 字节。
func readBelow(dir *os.File, name string, owner int) ([]byte, error) {
	if strings.Contains(name, "/") {
		return nil, fmt.Errorf("bad name %q", name)
	}
	p := dir.Name() + "/" + name
	fd, err := syscall.Openat(int(dir.Fd()), name, syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, &os.PathError{Op: "open", Path: p, Err: err}
	}
	f := os.NewFile(uintptr(fd), p)
	defer f.Close()
	if err := checkOwner(fd, p, owner, false); err != nil {
		return nil, err
	}
	data, err := io.ReadAll(io.LimitReader(f, maxRecord+1))
	if err != nil {
		return nil, err
	}
	if len(data) > maxRecord {
		return nil, fmt.Errorf("%s is too big", p)
	}
	return data, nil
}

// recordOwner 是记录文件必须拥有的所有者：站点用户，
// 但在模拟中除外，那里文件属于运行它的人。
func (m *Manager) recordOwner(u host.User) int {
	if m.sim() {
		return -1
	}
	return u.UID
}

func taskParts(domain string, id int) []string {
	return []string{".cpx", "cron", domain, strconv.Itoa(id)}
}

// records 读取任务最多 limit 条运行记录，最新在前。
func (m *Manager) records(u host.User, domain string, id, limit int) []Record {
	out := []Record{}
	owner := m.recordOwner(u)
	dir, err := openBelow(m.h.Path("/home/"+u.Name), append(taskParts(domain, id), "runs"), owner)
	if err != nil {
		return out
	}
	defer dir.Close()
	names, err := dir.Readdirnames(-1)
	if err != nil {
		return out
	}
	for _, name := range sortRecords(names) {
		if len(out) == limit {
			break
		}
		data, err := readBelow(dir, name, owner)
		if err != nil {
			continue
		}
		var r Record
		if err := json.Unmarshal(data, &r); err != nil || r.StartedAt.IsZero() {
			continue
		}
		r.ID = strings.TrimSuffix(name, ".json")
		out = append(out, r)
	}
	return out
}

// running 返回正在进行的运行的标记，或 nil。
func (m *Manager) running(u host.User, domain string, id int) (*marker, error) {
	owner := m.recordOwner(u)
	dir, err := openBelow(m.h.Path("/home/"+u.Name), taskParts(domain, id), owner)
	if err != nil {
		return nil, err
	}
	defer dir.Close()
	data, err := readBelow(dir, "running.json", owner)
	if err != nil {
		return nil, err
	}
	var r marker
	if err := json.Unmarshal(data, &r); err != nil {
		return nil, err
	}
	if r.PID < 1 || !alive(r.PID) {
		// 被终止的运行遗留的标记。
		return nil, nil
	}
	return &r, nil
}

func alive(pid int) bool {
	err := syscall.Kill(pid, 0)
	return err == nil || errors.Is(err, syscall.EPERM)
}

// spawn 以站点用户身份启动 "cron-exec --manual" 并立即
// 返回。在 systemd 下，该运行会获得自己的临时
// unit，因此 agent 重启（更新）不会停止它。
func (m *Manager) spawn(ctx context.Context, user, domain string, id int) error {
	if m.Spawn != nil {
		return m.Spawn(ctx, user, domain, id)
	}
	if !exeRe.MatchString(m.Exe) || !m.exists(m.Exe) {
		return fmt.Errorf("the agent binary %q is missing", m.Exe)
	}
	args := []string{"-u", user, "--", m.Exe, "cron-exec", "--manual", domain, strconv.Itoa(id)}
	if m.exists("/run/systemd/system") {
		unit := fmt.Sprintf("cpx-cron-%d-%d", id, m.now().UnixNano())
		_, err := m.h.Run(ctx, host.Command{Name: "systemd-run", Args: append([]string{
			"--unit", unit, "--collect", "--quiet",
			"--description", fmt.Sprintf("Cpx scheduled task %d of %s", id, domain),
			"runuser"}, args...)})
		return err
	}
	cmd := exec.Command("runuser", args...)
	cmd.Env = []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin"}
	cmd.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
	if err := cmd.Start(); err != nil {
		return err
	}
	go func() { _ = cmd.Wait() }()
	return nil
}

// SimulatedOutput 是试运行中手动运行的输出。
const SimulatedOutput = "Simulated run: the command was not executed (dry run).\n"

// simulateRun 立即记录一次手动运行：试运行不执行任何东西。
func (m *Manager) simulateRun(user, domain string, id int) error {
	start := m.now().UTC()
	return m.writeSimRecord(user, domain, id, Record{
		StartedAt: start, FinishedAt: start.Add(40 * time.Millisecond), DurationMS: 40,
		Output: SimulatedOutput, Trigger: TriggerManual,
	})
}

func (m *Manager) writeSimRecord(user, domain string, id int, rec Record) error {
	runs := m.h.Path(TaskDir(user, domain, id) + "/runs")
	if err := os.MkdirAll(runs, 0o700); err != nil {
		return err
	}
	return saveRecord(filepath.Clean(runs), rec)
}
