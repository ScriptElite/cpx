package update

import (
	"bytes"
	"context"
	"fmt"
	"os"
	"path/filepath"
	"text/template"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/panel"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// Setup 写入面板自身的单元（队列 worker 和调度器），并在 cpx-web 上提供
// 面板。install.sh 运行一次它，而每次更新都会运行新 agent 的版本，因此
// 每个发行版都带来自己的布局。已更改且在运行的单元会被重启；启动它们
// 留给调用方（它们需要已迁移的表）。
func (m *Manager) Setup(ctx context.Context) (SetupResult, error) {
	cfg, ok := panel.Load(m.h)
	if !ok || !panel.Installed(m.h) {
		return SetupResult{}, invalid("the panel is not installed from a release here (%s, %s)", panel.ConfigFile, panel.CurrentLink)
	}
	if _, err := m.h.LookupUser(panel.User); err != nil {
		return SetupResult{}, invalid("the panel's account %s does not exist", panel.User)
	}
	t := txn.New(m.h)
	var changed []string
	for _, u := range panelUnits {
		var b bytes.Buffer
		if err := unitTmpl.Execute(&b, map[string]string{
			"Marker": txn.Marker, "Description": u.description, "PHP": "/usr/bin/php" + cfg.PHP,
			"Artisan": panel.CurrentLink + "/panel/artisan", "Args": u.args, "Dir": panel.CurrentLink + "/panel",
			"User": panel.User, "Stop": u.stop,
		}); err != nil {
			return SetupResult{}, err
		}
		before := t.Changed
		t.Changed = false
		if err := t.WriteFile("/etc/systemd/system/"+u.name+".service", b.Bytes()); err != nil {
			_ = t.Rollback(context.WithoutCancel(ctx))
			return SetupResult{}, opError(err)
		}
		if t.Changed {
			changed = append(changed, u.name)
		}
		t.Changed = t.Changed || before
	}
	if err := writeNeedrestart(t); err != nil {
		_ = t.Rollback(context.WithoutCancel(ctx))
		return SetupResult{}, opError(err)
	}
	if len(changed) > 0 {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}}); err != nil {
			_ = t.Rollback(context.WithoutCancel(ctx))
			return SetupResult{}, opError(err)
		}
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"enable"}, panel.Units...)}); err != nil {
		return SetupResult{}, opError(err)
	}
	if len(changed) > 0 {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: append([]string{"try-restart"}, changed...)}); err != nil {
			return SetupResult{}, opError(err)
		}
	}
	res := SetupResult{Units: panel.Units, Changed: changed}
	if m.DefaultSite != nil {
		// 非致命：站点照常工作，下一次站点变更加时会报告同一问题并可修复。
		written, err := m.DefaultSite(ctx)
		res.DefaultSite = written
		if err != nil {
			res.DefaultSiteError = err.Error()
		}
	}
	if m.Mail != nil {
		// 同样非致命：被拒绝的改动会回退，邮件以旧设置继续流通。
		written, err := m.Mail(ctx)
		res.Mail = written
		if err != nil {
			res.MailError = err.Error()
		}
	}
	if m.Web != nil {
		web, err := m.Web(ctx)
		if err != nil {
			return SetupResult{}, fmt.Errorf("serving the panel on cpx-web: %w", err)
		}
		res.Web = web
	}
	return res, nil
}

// SetupResult 说明 Setup 写入了什么。
type SetupResult struct {
	Units   []string `json:"units"`
	Changed []string `json:"changed"`
	Web     any      `json:"web,omitempty"`
	// DefaultSite 表示 Nginx 默认服务器是否被（重新）写入。
	DefaultSite      bool   `json:"default_site,omitempty"`
	DefaultSiteError string `json:"default_site_error,omitempty"`
	// Mail 表示 Postfix 的配置是否被重写。
	Mail      bool   `json:"mail,omitempty"`
	MailError string `json:"mail_error,omitempty"`
}

// needrestartConf 阻止 Ubuntu 的 needrestart 在软件包升级后重启 Cpx 自身
// 的服务。一个 worker 在 agent 安装软件时会等待它；否则那次安装的 PHP 或
// 库升级会让它被中途杀死，任务的成果也会丢失。worker 会在每小时重启时
// 加载新的二进制（--max-time）。
const needrestartConf = "/etc/needrestart/conf.d/cpx.conf"

var needrestartTmpl = "# " + txn.Marker + `. Manual changes are overwritten.
# Cpx restarts its own services itself; a restart in the middle of a
# job (software install, deploy, update) would lose the job's outcome.
$nrconf{override_rc}->{qr(^cpx-agent\b)} = 0;
$nrconf{override_rc}->{qr(^cpx-panel-)} = 0;
$nrconf{override_rc}->{qr(^cpx-update-)} = 0;
`

// writeNeedrestart 在已安装 needrestart 的位置写入 needrestartConf。
func writeNeedrestart(t *txn.Tx) error {
	if _, err := os.Stat(t.H.Path("/etc/needrestart")); err != nil {
		return nil
	}
	if err := os.MkdirAll(t.H.Path(filepath.Dir(needrestartConf)), 0o755); err != nil {
		return err
	}
	return t.WriteFile(needrestartConf, []byte(needrestartTmpl))
}

type unitSpec struct{ name, description, args, stop string }

// 长任务（部署、安装）在 worker 停止时有一分钟时间完成；备份有自己的
// worker，更新会等待它们。
//
// 这些单元不设置 NoNewPrivileges：它们通过 sendmail 发送面板的邮件，而
// Postfix 的 set-group-ID postdrop 在其下无法写入邮件队列。它会永远等待
// 而不是失败，每一次有邮件要发送的定时运行也如此，各自持有数据库连接，
// 直到面板一个都不剩。
var panelUnits = []unitSpec{
	{panel.Units[0], "Cpx panel queue worker", "queue:work --sleep=1 --tries=1 --max-time=3600", "60"},
	{panel.Units[1], "Cpx panel backup worker", "queue:work backups --queue=backups --sleep=3 --tries=1 --max-time=86400", "60"},
	{panel.Units[2], "Cpx panel scheduler", "schedule:work", "15"},
}

var unitTmpl = template.Must(template.New("unit").Parse(`# {{.Marker}}. Manual changes are overwritten.
[Unit]
Description={{.Description}}
After=network-online.target postgresql.service cpx-agent.service
Wants=network-online.target

[Service]
User={{.User}}
Group={{.User}}
WorkingDirectory={{.Dir}}
ExecStart={{.PHP}} {{.Artisan}} {{.Args}}
Restart=always
RestartSec=3
TimeoutStopSec={{.Stop}}

[Install]
WantedBy=multi-user.target
`))
