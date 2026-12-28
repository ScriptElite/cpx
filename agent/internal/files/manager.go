// Package files 是站点的文件管理器：浏览、上传、
// 下载、编辑器、权限、归档、搜索和回收站。
//
// 每个操作都在以站点用户身份运行的 helper 进程中执行
// （runuser ... cpx-agent files-helper），绝不以 root 或
// 面板用户身份运行，因此内核的权限检查与
// 站点 PHP 完全一致。helper 还将所有路径限制在站点
// 文件夹内：".." 会被拒绝，符号链接只跟随到其内部
// 的位置。
//
// 布局（以用户 coffee 和站点 coffee.com 为例）：
//
//	/home/coffee/web/coffee.com/           文件管理器显示的内容
//	/home/coffee/.cpx/trash/coffee.com/  已删除和已覆盖的条目，TrashDays 天
package files

import (
	"bytes"
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// Spec 是来自面板的请求：站点（User、Domain）以及
// 操作自身的字段。
type Spec struct {
	User   string `json:"user"`
	Domain string `json:"domain"`
	Request
}

// Manager 为站点运行文件操作。
type Manager struct {
	h host.Host
	// Exe 是作为 helper 启动的 agent 二进制文件。
	Exe string
}

// NewManager 返回一个管理器。exe 是 agent 自己的二进制文件。
func NewManager(h host.Host, exe string) *Manager {
	return &Manager{h: h, Exe: exe}
}

// SiteDir 是文件管理器为站点显示的文件夹。
func SiteDir(user, domain string) string { return "/home/" + user + "/web/" + domain }

// TrashDir 是站点已删除条目等待的位置。
func TrashDir(user, domain string) string { return "/home/" + user + "/.cpx/trash/" + domain }

// Do 运行一个操作（Spec.Op 是 Ops 之一）。
func (m *Manager) Do(ctx context.Context, spec Spec) (any, error) {
	if err := site.ValidateUser(spec.User); err != nil {
		return nil, err
	}
	if err := site.ValidateDomain(spec.Domain); err != nil {
		return nil, err
	}
	known := false
	for _, op := range Ops {
		known = known || op == spec.Op
	}
	if !known {
		return nil, fail(CodeInvalid, "", "unknown operation %q", spec.Op)
	}
	u, err := m.h.LookupUser(spec.User)
	if err != nil {
		return nil, fail(CodeNotFound, "", "account %s: %v", spec.User, err)
	}
	if u.UID == 0 || filepath.Clean(u.Home) != "/home/"+spec.User {
		return nil, fail(CodeDenied, "", "account %s is not a site account", spec.User)
	}
	req := spec.Request
	req.Root = SiteDir(spec.User, spec.Domain)
	req.Trash = TrashDir(spec.User, spec.Domain)
	req.Now = time.Now().Unix()
	if _, err := os.Stat(m.h.Path(req.Root)); err != nil {
		return nil, fail(CodeNotFound, "", "the site folder %s is missing", req.Root)
	}
	return m.exec(ctx, spec.User, req)
}

// exec 以 user 身份运行 helper。模拟器会在本进程内、
// 在其根下运行它。
func (m *Manager) exec(ctx context.Context, user string, req Request) (any, error) {
	if sim, ok := m.h.(*host.Simulator); ok {
		return Execute(req, sim.Root)
	}
	in, err := json.Marshal(req)
	if err != nil {
		return nil, err
	}
	var out bytes.Buffer
	_, runErr := m.h.Run(ctx, host.AsUser(user, host.Command{Name: m.Exe, Args: []string{"files-helper"}, Stdin: in, Stdout: &out}))
	var res struct {
		Result json.RawMessage `json:"result"`
		Error  *Error          `json:"error"`
	}
	if err := json.Unmarshal(out.Bytes(), &res); err != nil {
		if runErr != nil {
			return nil, fail(CodeOperation, "", "the file helper failed: %v", runErr)
		}
		return nil, fail(CodeOperation, "", "the file helper answered %q", out.String())
	}
	if res.Error != nil {
		return nil, res.Error
	}
	if runErr != nil {
		return nil, fail(CodeOperation, "", "the file helper failed: %v", runErr)
	}
	return res.Result, nil
}
