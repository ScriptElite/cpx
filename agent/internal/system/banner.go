package system

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"unicode/utf8"
)

const (
	// BannerConfig 是管理员在面板中编辑的登录横幅。
	BannerConfig = "/etc/cpx/login-banner.json"
	// BannerProfile 只在交互式、非 root 登录时调用横幅程序。
	BannerProfile = "/etc/profile.d/cpx-login-banner.sh"
	bannerProgram = "/usr/lib/cpx/login-banner.py"
)

// BannerSpec 描述登录横幅。正文只作文本替换，不会作为 shell 或 Python 执行。
type BannerSpec struct {
	Enabled bool   `json:"enabled"`
	Text    string `json:"text"`
}

// DefaultBannerText 是首次打开设置时的正文；管理员可以完全替换。
const DefaultBannerText = `Cpx · {hostname}
{os} · {kernel}

=[ Account ]=
 Login: {username}
 Home: {home}
 Last login: {last_login} {last_ip}
`

// Banner 返回已保存的横幅；未配置时返回关闭状态和可编辑的默认正文。
func (m *Manager) Banner() BannerSpec {
	spec := BannerSpec{Text: DefaultBannerText}
	data, err := os.ReadFile(m.h.Path(BannerConfig))
	if err == nil {
		var saved BannerSpec
		if json.Unmarshal(data, &saved) == nil {
			spec = saved
		}
	}
	if spec.Text == "" {
		spec.Text = DefaultBannerText
	}
	return spec
}

// SetBanner 保存正文并安装或移除登录入口。root、SFTP 和非交互命令不会显示它。
func (m *Manager) SetBanner(_ context.Context, spec BannerSpec) (BannerSpec, error) {
	if !utf8.ValidString(spec.Text) || len(spec.Text) > 12000 {
		return spec, invalid("banner text must be valid UTF-8 and at most 12000 bytes")
	}
	for _, r := range spec.Text {
		if (r < 0x20 && r != '\n' && r != '\t' && r != '\r') || r == 0x7f {
			return spec, invalid("banner text cannot contain terminal control characters")
		}
	}
	if spec.Enabled && strings.TrimSpace(spec.Text) == "" {
		return spec, invalid("banner text cannot be empty when enabled")
	}
	if spec.Text == "" {
		spec.Text = DefaultBannerText
	}
	if err := os.MkdirAll(m.h.Path("/etc/cpx"), 0o755); err != nil {
		return spec, opError(err)
	}
	data, err := json.MarshalIndent(spec, "", "  ")
	if err != nil {
		return spec, opError(err)
	}
	if err := os.WriteFile(m.h.Path(BannerConfig), append(data, '\n'), 0o644); err != nil {
		return spec, opError(err)
	}
	if !spec.Enabled {
		if err := os.Remove(m.h.Path(BannerProfile)); err != nil && !os.IsNotExist(err) {
			return spec, opError(err)
		}
		return spec, nil
	}
	for _, dir := range []string{"/usr/lib/cpx", "/etc/profile.d"} {
		if err := os.MkdirAll(m.h.Path(dir), 0o755); err != nil {
			return spec, opError(err)
		}
	}
	if err := os.WriteFile(m.h.Path(bannerProgram), []byte(bannerRenderer), 0o755); err != nil {
		return spec, opError(err)
	}
	if err := os.WriteFile(m.h.Path(BannerProfile), []byte(bannerProfile), 0o644); err != nil {
		return spec, opError(err)
	}
	return spec, nil
}

const bannerProfile = `# Managed by Cpx. Interactive non-root shells only.
case $- in
  *i*)
    if [ "$(id -u)" -ne 0 ] && id -Gn | grep -qw cpx-shell && [ -t 1 ] && [ -r /etc/cpx/login-banner.json ] && [ -x /usr/lib/cpx/login-banner.py ]; then
      /usr/lib/cpx/login-banner.py
    fi
    ;;
esac
`

const bannerRenderer = `#!/usr/bin/env python3
import datetime
import getpass
import json
import os
import platform
import re
import socket
import subprocess

if os.geteuid() == 0:
    raise SystemExit(0)
try:
    with open("/etc/cpx/login-banner.json", encoding="utf-8") as f:
        config = json.load(f)
except (OSError, ValueError):
    raise SystemExit(0)
if not config.get("enabled"):
    raise SystemExit(0)

username = getpass.getuser()
pretty = platform.system()
try:
    with open("/etc/os-release", encoding="utf-8") as f:
        for line in f:
            if line.startswith("PRETTY_NAME="):
                pretty = line.split("=", 1)[1].strip().strip("\"'")
                break
except OSError:
    pass

def previous_login():
    try:
        tty = os.path.basename(os.ttyname(0))
    except OSError:
        tty = ""
    try:
        env = dict(os.environ, LC_ALL="C")
        output = subprocess.run(["last", "-i", "-F", "-n", "10", username], capture_output=True, text=True, env=env, timeout=2).stdout
    except (OSError, subprocess.SubprocessError):
        return "-", "-"
    for line in output.splitlines():
        fields = line.split()
        if len(fields) < 5 or fields[0] != username:
            continue
        if fields[1] == tty and "still logged in" in line:
            continue
        match = re.search(r"[A-Z][a-z]{2} [A-Z][a-z]{2} [ 0-9][0-9] [0-9:]{8} [0-9]{4}", line)
        when = "-"
        if match:
            try:
                when = datetime.datetime.strptime(match.group(0), "%a %b %d %H:%M:%S %Y").strftime("%Y-%m-%d %H:%M:%S")
            except ValueError:
                pass
        return when, fields[2]
    return "-", "-"

last_login, last_ip = previous_login()
values = {
    "{username}": username,
    "{hostname}": socket.gethostname(),
    "{os}": pretty,
    "{kernel}": platform.release(),
    "{home}": os.path.expanduser("~"),
    "{last_login}": last_login,
    "{last_ip}": last_ip,
}
text = str(config.get("text", ""))
for key, value in values.items():
    text = text.replace(key, value)
print(text, end="" if text.endswith("\n") else "\n")
`
