#!/bin/sh
# 在 Linux 或 macOS（amd64 或 arm64）上安装 cpx 命令行。
#
#   curl -fsSL https://github.com/ScriptElite/cpx/releases/latest/download/install-cli.sh | sh
#
# Cpx 面板也会提供自己的副本，安装的是面板对应的版本：
#
#   curl -fsSL https://panel.example.com:8443/cli/install.sh | sh
#
# 环境变量：
#   CPX_INSTALL_DIR  cpx 的安装位置（默认：/usr/local/bin，若不可写
#                       则用 ~/.local/bin）
#   CPX_INSECURE=1   接受面板的自签名证书（在取得 Let's Encrypt 证书
#                       之前）；下载内容仍会与面板的 SHA256SUMS 校验
set -eu

# 面板会把这一行替换为自己的地址。
SOURCE='https://github.com/ScriptElite/cpx/releases/latest/download'

# 消息语言：中文为默认，LANG/LC_ALL 为 en 时切换。
case ${LC_ALL:-${LANG:-}} in
en* | *en_* | *en.*) lang=en ;;
*) lang=zh ;;
esac
# say "English" "简体中文"
say() {
	case $lang in
	en) printf '%s\n' "$1" ;;
	*) printf '%s\n' "$2" ;;
	esac
}
die() {
	say "cpx: $1" "cpx: $2" >&2
	exit 1
}

case $(uname -s) in
Linux) os=linux ;;
Darwin) os=darwin ;;
*) die "This system is not supported: $(uname -s) (Linux or macOS is needed)." "不支持当前系统：$(uname -s)（需要 Linux 或 macOS）。" ;;
esac
case $(uname -m) in
x86_64 | amd64) arch=amd64 ;;
aarch64 | arm64) arch=arm64 ;;
*) die "This processor is not supported: $(uname -m)." "不支持当前处理器：$(uname -m)。" ;;
esac
file=cpx-cli-$os-$arch

insecure=
[ "${CPX_INSECURE:-}" = 1 ] && insecure=-k
fetch() {
	if command -v curl > /dev/null 2>&1; then
		curl -fsSL $insecure -o "$2" "$1"
	elif command -v wget > /dev/null 2>&1; then
		wget -q ${insecure:+--no-check-certificate} -O "$2" "$1"
	else
		die "curl or wget is needed." "需要 curl 或 wget。"
	fi
}

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
say "▸ Downloading $file ($SOURCE)" "▸ 正在下载 $file（$SOURCE）"
fetch "$SOURCE/$file" "$tmp/cpx" || die "$file could not be downloaded." "$file 下载失败。"
fetch "$SOURCE/SHA256SUMS" "$tmp/SHA256SUMS" || die "SHA256SUMS could not be downloaded." "SHA256SUMS 下载失败。"

want=$(awk -v f="$file" '$2 == f || $2 == "*" f { print $1 }' "$tmp/SHA256SUMS")
[ -n "$want" ] || die "SHA256SUMS does not list $file." "SHA256SUMS 中没有 $file。"
if command -v sha256sum > /dev/null 2>&1; then
	got=$(sha256sum "$tmp/cpx" | awk '{ print $1 }')
else
	got=$(shasum -a 256 "$tmp/cpx" | awk '{ print $1 }')
fi
[ "$got" = "$want" ] || die "$file failed verification (SHA-256 mismatch)." "$file 校验失败（SHA-256 不匹配）。"
chmod 0755 "$tmp/cpx"

dir=${CPX_INSTALL_DIR:-}
if [ -z "$dir" ]; then
	if [ -w /usr/local/bin ]; then
		dir=/usr/local/bin
	else
		dir=$HOME/.local/bin
	fi
fi
mkdir -p "$dir"
mv "$tmp/cpx" "$dir/cpx"
[ "$os" = darwin ] && xattr -d com.apple.quarantine "$dir/cpx" 2> /dev/null || true

say "✓ $("$dir/cpx" version) installed: $dir/cpx" "✓ 已安装 $("$dir/cpx" version)：$dir/cpx"
case ":$PATH:" in
*":$dir:"*) ;;
*) say "  $dir is not on your PATH; add it in your shell's settings: export PATH=\"$dir:\$PATH\"" "  $dir 不在 PATH 中；请加入 shell 配置：export PATH=\"$dir:\$PATH\"" ;;
esac
say "  To sign in: cpx login <panel-address>" "  登录面板：cpx login <面板地址>"
say "  Shell completion:  cpx completion --help" "  Shell 补全：  cpx completion --help"