// Package panel 描述已安装的 Cpx 面板在服务器上的布局。
// 安装程序（install.sh）写入 Config；更新程序、面板自身的
// Web 服务器（cpx-web、cpx-php）以及软件管理都会读取它。
//
// 从发行版安装的服务器布局：
//
//	/opt/cpx/releases/<version>/      一个发行版：VERSION、bin/cpx-agent、panel/
//	/opt/cpx/current                  指向正在运行的发行版的符号链接
//	/etc/cpx/panel.json               配置文件
//	/etc/cpx/panel.env                面板的 .env（root:cpx 0640），链接到每个发行版
//	/var/lib/cpx/panel/storage        面板的存储目录，链接到每个发行版
//
// 面板以 cpx 账户运行：由 cpx-php（PHP-FPM）和 cpx-web（Nginx）
// 在 8443 端口提供服务，其队列工作进程和调度器为 cpx-panel-* 单元。
// 发行版从不保存状态，因此切换 current 符号链接就只切换代码，别的不变。
package panel

import (
	"encoding/json"
	"errors"
	"os"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

const (
	OptDir      = "/opt/cpx"
	ReleasesDir = OptDir + "/releases"
	CurrentLink = OptDir + "/current"
	// CLILink 将发行版的 cpx 命令行放入 PATH。
	CLILink    = "/usr/local/bin/cpx"
	ConfigFile = "/etc/cpx/panel.json"
	EnvFile    = "/etc/cpx/panel.env"
	StateDir   = "/var/lib/cpx/panel"
	StorageDir = StateDir + "/storage"

	// User 运行面板的 PHP、队列工作进程和调度器。
	User = "cpx"
	// Socket 是面板在 cpx-php 中的 PHP-FPM 池。
	Socket = "/run/cpx-php/panel.sock"

	// DefaultSource 是发行版的发布位置：Cpx 的版本端点，一个 JSON
	// 发行版列表。提供相同 JSON 的镜像也可以。
	DefaultSource = "https://cpx.pp.ua/api/version.php"
)

// Units 是面板自身除 cpx-web 和 cpx-php 之外的服务。
var Units = []string{"cpx-panel-queue", "cpx-panel-backups", "cpx-panel-scheduler"}

// Config 是安装程序所做的选择。
type Config struct {
	// PHP 是面板运行的 PHP 版本（cpx-php 使用它）。
	PHP string `json:"php"`
	// Source 是发行版来源：仓库的 GitHub API URL。
	Source string `json:"source,omitempty"`
	// Hostname 是面板的地址，用于健康检查的 Host 头。
	Hostname string `json:"hostname,omitempty"`
}

// Load 读取配置。当面板不是从发行版安装时（开发环境），
// ok 为 false。
func Load(h host.Host) (Config, bool) {
	data, err := os.ReadFile(h.Path(ConfigFile))
	if err != nil {
		return Config{}, false
	}
	var c Config
	if err := json.Unmarshal(data, &c); err != nil || c.PHP == "" {
		return Config{}, false
	}
	if c.Source == "" {
		c.Source = DefaultSource
	}
	return c, true
}

// Installed 报告是否有发行版从 CurrentLink 运行。
func Installed(h host.Host) bool {
	_, err := os.Stat(h.Path(CurrentLink + "/panel/public/index.php"))
	return err == nil
}

// CurrentVersion 是 CurrentLink 所指向发行版的版本。
func CurrentVersion(h host.Host) (string, error) {
	data, err := os.ReadFile(h.Path(CurrentLink + "/VERSION"))
	if errors.Is(err, os.ErrNotExist) {
		return "", nil
	}
	return strings.TrimSpace(string(data)), err
}

// Env 读取面板的 .env，返回 name => value（已去除引号）。
func Env(h host.Host) (map[string]string, error) {
	data, err := os.ReadFile(h.Path(EnvFile))
	if err != nil {
		return nil, err
	}
	out := map[string]string{}
	for _, line := range strings.Split(string(data), "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		v = strings.TrimSpace(v)
		if len(v) >= 2 && (v[0] == '"' && v[len(v)-1] == '"' || v[0] == '\'' && v[len(v)-1] == '\'') {
			v = v[1 : len(v)-1]
		}
		out[strings.TrimSpace(k)] = v
	}
	return out, nil
}
