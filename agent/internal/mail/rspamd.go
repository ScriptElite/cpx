package mail

import (
	"bytes"
	"context"
	"net"
	"os"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// 当 Rspamd 的 milter 不应答时，Postfix 会以未签名的方式转发邮件
// （milter_default_action = accept），而 systemctl 会在 Rspamd 加载完
// 设置之前就返回：首次启动需要数秒，重载后旧 worker 会继续沿用旧设置
// 直到退出。因此 agent 在发信前会用下面的时限等待两者就绪。
const (
	rspamdOldWorkers = 20 * time.Second
	rspamdListening  = 30 * time.Second
)

// reloadRspamd 重载 Rspamd，并等待运行旧设置的 worker 退出、新 worker 应答。
func (m *Manager) reloadRspamd(ctx context.Context) error {
	old := m.rspamdWorkers()
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "rspamd"}}); err != nil {
		return err
	}
	for end := time.Now().Add(rspamdOldWorkers); len(old) > 0 && time.Now().Before(end); {
		if err := pause(ctx); err != nil {
			return err
		}
		now := m.rspamdWorkers()
		for pid := range old {
			if !now[pid] {
				delete(old, pid)
			}
		}
	}
	return m.waitRspamd(ctx)
}

// waitRspamd 等待 Rspamd 的 milter 接受连接。超过时限后会安静放弃：
// 邮件仍会流通，只是不签名。
func (m *Manager) waitRspamd(ctx context.Context) error {
	if _, sim := m.h.(*host.Simulator); sim {
		return nil
	}
	for end := time.Now().Add(rspamdListening); time.Now().Before(end); {
		if c, err := net.DialTimeout("tcp", milterAddr, time.Second); err == nil {
			c.Close()
			return nil
		}
		if err := pause(ctx); err != nil {
			return err
		}
	}
	return nil
}

func pause(ctx context.Context) error {
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-time.After(100 * time.Millisecond):
		return nil
	}
}

// rspamdWorkers 返回 Rspamd 的 worker 进程 PID（除主进程外的所有进程）。
func (m *Manager) rspamdWorkers() map[string]bool {
	out := map[string]bool{}
	entries, err := os.ReadDir(m.h.Path("/proc"))
	if err != nil {
		return out
	}
	for _, e := range entries {
		pid := e.Name()
		if pid[0] < '0' || pid[0] > '9' {
			continue
		}
		comm, err := os.ReadFile(m.h.Path("/proc/" + pid + "/comm"))
		if err != nil || string(bytes.TrimSpace(comm)) != "rspamd" {
			continue
		}
		cmd, err := os.ReadFile(m.h.Path("/proc/" + pid + "/cmdline"))
		if err != nil || bytes.Contains(cmd, []byte("main process")) {
			continue
		}
		out[pid] = true
	}
	return out
}
