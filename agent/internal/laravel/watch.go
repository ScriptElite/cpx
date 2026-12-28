package laravel

import (
	"context"
	"fmt"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// WatchSpec 指定面板每分钟检查的应用。
type WatchSpec struct {
	Domains []string `json:"domains"`
}

// Watch 描述应用后台工作的运行状况：已启用的队列 worker 和进程、
// systemd 重启它们的次数，以及调度器的任务及其连续失败次数。
type Watch struct {
	Domain    string      `json:"domain"`
	Units     []UnitWatch `json:"units"`
	Scheduler bool        `json:"scheduler"`
	Tasks     []TaskRun   `json:"tasks"`
}

// UnitWatch 是应用的一个 systemd 单元。
type UnitWatch struct {
	Unit string `json:"unit"`
	// Kind 是 "worker" 或 "process"。
	Kind string `json:"kind"`
	// Name 是面板中 worker 或进程的名称。
	Name string `json:"name"`
	// State 是 systemd 的 ActiveState：active、activating（等待重启）、
	// failed、inactive……
	State string `json:"state"`
	// Crashes 统计最近 WatchWindow 内该单元主进程失败的次数（因错误退出
	// 或被杀死）；在 --max-jobs 或 --max-time 之后正常停止的 worker 不计入。
	Crashes int `json:"crashes"`
}

const maxWatch = 500

// WatchWindow 是统计崩溃的回溯时间窗口。
const WatchWindow = 10 * time.Minute

// failedLine 是 systemd 日志中表示单元进程失败的行：
// "cpx-queue-a.test_default@1.service: Failed with result 'exit-code'."
var failedLine = regexp.MustCompile(`^(\S+\.service): Failed with result '`)

// Watch 报告每个应用的单元和定时任务。它只读取：对所有单元调用一次
// systemctl 和一次 journalctl，以及各调度器的日志。
func (m *Manager) Watch(ctx context.Context, spec WatchSpec) ([]Watch, error) {
	if len(spec.Domains) > maxWatch {
		return nil, invalid("at most %d domains", maxWatch)
	}
	for _, d := range spec.Domains {
		if err := site.ValidateDomain(d); err != nil {
			return nil, err
		}
	}
	out := make([]Watch, 0, len(spec.Domains))
	var units []string
	for _, d := range spec.Domains {
		w := Watch{Domain: d, Units: []UnitWatch{}, Tasks: []TaskRun{}}
		for _, u := range m.enabledWorkers(d) {
			w.Units = append(w.Units, UnitWatch{Unit: u, Kind: "worker", Name: workerName(d, u), State: "unknown"})
		}
		for _, u := range m.enabledProcesses(d) {
			w.Units = append(w.Units, UnitWatch{Unit: u, Kind: "process", Name: strings.TrimSuffix(strings.TrimPrefix(u, procPrefix(d)), ".service"), State: "unknown"})
		}
		for _, u := range w.Units {
			units = append(units, u.Unit)
		}
		st := m.scheduleState(d)
		w.Scheduler = st.Enabled
		if st.Enabled {
			w.Tasks = st.Tasks
		}
		out = append(out, w)
	}
	if len(units) == 0 {
		return out, nil
	}
	sort.Strings(units)
	res, _ := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"show", "--property=Id,ActiveState", "--"}, units...)})
	shown := parseUnitShow(res)
	args := []string{"--no-pager", "--quiet", "-o", "cat", "--since", fmt.Sprintf("%d min ago", int(WatchWindow.Minutes()))}
	for _, u := range units {
		args = append(args, "-u", u)
	}
	journal, _ := m.h.Run(ctx, host.Command{Name: "journalctl", Args: args})
	crashes := countFailures(journal)
	for i := range out {
		for j, u := range out[i].Units {
			if s, ok := shown[u.Unit]; ok {
				out[i].Units[j].State = s.State
			}
			out[i].Units[j].Crashes = crashes[u.Unit]
		}
	}
	return out, nil
}

// countFailures 按单元统计 systemd 的 "Failed with result" 行。
func countFailures(journal string) map[string]int {
	out := map[string]int{}
	for _, line := range strings.Split(journal, "\n") {
		if g := failedLine.FindStringSubmatch(strings.TrimSpace(line)); g != nil {
			out[g[1]]++
		}
	}
	return out
}

// parseUnitShow 将 systemctl show 的块（Key=Value 行，单元之间空行分隔）
// 解析为 unit => state 映射。
func parseUnitShow(out string) map[string]UnitWatch {
	res := map[string]UnitWatch{}
	var cur UnitWatch
	flush := func() {
		if cur.Unit != "" {
			res[cur.Unit] = cur
		}
		cur = UnitWatch{}
	}
	for _, line := range strings.Split(out, "\n") {
		line = strings.TrimSpace(line)
		if line == "" {
			flush()
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		switch k {
		case "Id":
			cur.Unit = v
		case "ActiveState":
			cur.State = v
		}
	}
	flush()
	return res
}
