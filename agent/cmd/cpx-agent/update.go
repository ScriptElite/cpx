package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"runtime"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/rpc"
	"github.com/ScriptElite/cpx/agent/internal/update"
	"github.com/ScriptElite/cpx/agent/internal/version"
)

// spawnUpdate 以本二进制在临时 systemd 单元中启动更新：
// 更新会重启代理，而更新进程自身不能被随之中断。
func spawnUpdate(h host.Host, socket string) func(context.Context, string) error {
	return func(ctx context.Context, run string) error {
		exe, err := os.Executable()
		if err != nil {
			return err
		}
		_, err = h.Run(ctx, host.Command{Name: "systemd-run", Args: []string{
			"--unit", "cpx-update-" + run, "--collect", "--quiet",
			"--description", "Cpx update " + run,
			"--property", "TimeoutStopSec=30min",
			exe, "-socket", socket, "-update-run", run,
		}})
		return err
	}
}

// runUpdate 是更新进程：执行本次更新后退出。
func runUpdate(socket, run string, log *slog.Logger) int {
	h := host.System{}
	m := update.NewManager(h, version.Version, runtime.GOARCH)
	m.WebPort = database.NewManager(h).WebPort
	m.RestartAgent = func(ctx context.Context, want string) error {
		if _, err := h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"restart", update.AgentUnit}}); err != nil {
			return err
		}
		return waitForAgent(ctx, socket, want, time.Minute)
	}
	m.ApplyPanel = func(ctx context.Context) error {
		cctx, cancel := context.WithTimeout(ctx, 10*time.Minute)
		defer cancel()
		return rpc.Call(cctx, socket, "panel.setup", nil, nil)
	}
	if err := m.Execute(context.Background(), run); err != nil {
		log.Error("update failed", "run", run, "err", err)
		return 1
	}
	return 0
}

// waitForAgent 等待 socket 上的代理以版本 want 应答。
func waitForAgent(ctx context.Context, socket, want string, limit time.Duration) error {
	deadline := time.Now().Add(limit)
	var last error
	for time.Now().Before(deadline) {
		var info struct {
			Version string `json:"version"`
		}
		cctx, cancel := context.WithTimeout(ctx, 5*time.Second)
		err := rpc.Call(cctx, socket, "agent.info", nil, &info)
		cancel()
		if err == nil && info.Version == want {
			return nil
		}
		if err == nil {
			err = fmt.Errorf("the agent answers as %s", info.Version)
		}
		last = err
		time.Sleep(time.Second)
	}
	return fmt.Errorf("no answer from the agent as %s within %s: %w", want, limit, last)
}

// call 对应 "cpx-agent call METHOD [JSON]"：向运行中的代理发送一次请求，
// 结果以 JSON 打印（供 install.sh 与管理员使用）。
func call(socket string, args []string) int {
	if len(args) == 0 || len(args) > 2 {
		fmt.Fprintln(os.Stderr, "usage: cpx-agent [-socket S] call METHOD [JSON]")
		return 2
	}
	var params any = struct{}{}
	if len(args) == 2 {
		params = json.RawMessage(args[1])
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Hour)
	defer cancel()
	var out json.RawMessage
	if err := rpc.Call(ctx, socket, args[0], params, &out); err != nil {
		var re *rpc.Error
		if errors.As(err, &re) {
			fmt.Fprintf(os.Stderr, "%s (%d)\n", re.Message, re.Code)
		} else {
			fmt.Fprintln(os.Stderr, err)
		}
		return 1
	}
	if len(out) == 0 {
		out = json.RawMessage("null")
	}
	fmt.Println(string(out))
	return 0
}
