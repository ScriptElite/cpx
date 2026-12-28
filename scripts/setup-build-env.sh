#!/usr/bin/env bash
# 在空白的 Debian / Ubuntu 机器上安装编译 Cpx 所需的环境。
#
#   sudo bash setup-build-env.sh
#
# 安装内容：
#   - 基础工具：curl、git、unzip、tar、gzip、jq、build-essential
#   - PHP 8.4（来自 packages.sury.org）+ 面板需要的扩展
#   - Composer（/usr/local/bin/composer）
#   - Node.js 22（来自 deb.nodesource.com）+ npm
#   - Go 1.27.5（/usr/local/go），满足 agent/go.mod 的 toolchain 要求
#
# 选项：
#   --php-version V   PHP 主次版本，默认 8.4（面板要求 ^8.3）
#   --node-major N    Node.js 大版本，默认 22（Vite 8 要求 >=22.12）
#   --go-version V    Go 版本，默认 1.27.5（go.mod 声明 toolchain go1.27.5）
#   --skip-php / --skip-node / --skip-go   跳过对应组件（已自行安装时）
#   -y, --yes         不询问直接开始
#   -h, --help        显示帮助
set -euo pipefail

PHP_VERSION=8.4
NODE_MAJOR=22
GO_VERSION=1.27.5
INSTALL_PHP=1
INSTALL_NODE=1
INSTALL_GO=1
YES=0

while [ $# -gt 0 ]; do
	case $1 in
	--php-version) PHP_VERSION=$2; shift 2 ;;
	--node-major) NODE_MAJOR=$2; shift 2 ;;
	--go-version) GO_VERSION=$2; shift 2 ;;
	--skip-php) INSTALL_PHP=0; shift ;;
	--skip-node) INSTALL_NODE=0; shift ;;
	--skip-go) INSTALL_GO=0; shift ;;
	-y | --yes) YES=1; shift ;;
	-h | --help) sed -n '2,/^set -euo/p' "$0" | sed -e '$d' -e 's/^# \{0,1\}//'; exit 0 ;;
	*) echo "未知选项：$1（见 --help）" >&2; exit 2 ;;
	esac
done

step() { printf '\n▸ %s\n' "$*"; }
ok() { printf '✓ %s\n' "$*"; }
die() { printf '\n✗ %s\n' "$*" >&2; exit 1; }

export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a
APT=(apt-get -y -q -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)

[ "$(id -u)" -eq 0 ] || die "请以 root 身份运行（sudo bash setup-build-env.sh）。"
[ -r /etc/os-release ] || die "无法读取 /etc/os-release，仅支持 Debian / Ubuntu。"

# 在子 shell 中读取，避免 os-release 的 VERSION 覆盖本脚本变量。
read -r OS_ID OS_VERSION < <(. /etc/os-release && echo "${ID:-unknown} ${VERSION_ID:-0}")
CODENAME=$(. /etc/os-release && echo "${VERSION_CODENAME:-}")
PRETTY_NAME=$(. /etc/os-release && echo "${PRETTY_NAME:-unknown}")
[ -n "$CODENAME" ] || die "无法识别系统代号（VERSION_CODENAME），请确认系统版本。"

case $OS_ID in
debian | ubuntu) ;;
*) die "仅支持 Debian 或 Ubuntu，当前系统为 $PRETTY_NAME。" ;;
esac

ARCH=$(dpkg --print-architecture)
case $ARCH in
amd64 | arm64) ;;
*) die "仅支持 amd64 和 arm64，当前架构为 $ARCH。" ;;
esac

if [ "$YES" -eq 0 ] && [ -r /dev/tty ]; then
	printf '\n将在 %s (%s) 上安装 Cpx 编译环境：\n' "$PRETTY_NAME" "$ARCH"
	printf '  PHP %s（packages.sury.org）、Composer\n' "$PHP_VERSION"
	printf '  Node.js %s、Go %s\n' "$NODE_MAJOR" "$GO_VERSION"
	printf '  以及 curl、git、unzip、tar、gzip、jq、build-essential\n\n'
	read -r -p "是否继续？[y/N] " answer < /dev/tty
	case $answer in y | Y | yes | 是) ;; *) die "已取消，未做任何修改。" ;; esac
fi

step "更新软件包索引并安装基础工具"
"${APT[@]}" update
"${APT[@]}" install --no-install-recommends \
	ca-certificates curl gnupg git unzip tar gzip jq xz-utils \
	build-essential pkg-config libssl-dev
ok "基础工具已就绪"

# ---------------------------------------------------------------- PHP + Composer
if [ "$INSTALL_PHP" -eq 1 ]; then
	step "安装 PHP $PHP_VERSION（packages.sury.org）"
	# Debian 自带的 PHP 低于面板要求的 ^8.3，因此统一使用 sury 源。
	install -d -m0755 /usr/share/keyrings
	curl -fsSL https://packages.sury.org/php/apt.gpg \
		| gpg --dearmor --yes -o /usr/share/keyrings/sury-php.gpg
	echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $CODENAME main" \
		> /etc/apt/sources.list.d/sury-php.list

	"${APT[@]}" update
	"${APT[@]}" install --no-install-recommends \
		"php$PHP_VERSION-cli" "php$PHP_VERSION-common" "php$PHP_VERSION-curl" \
		"php$PHP_VERSION-mbstring" "php$PHP_VERSION-xml" "php$PHP_VERSION-zip" \
		"php$PHP_VERSION-bcmath" "php$PHP_VERSION-intl" "php$PHP_VERSION-sqlite3"

	# /usr/local/bin 在 PATH 中优先，保证 php 和 Composer 都使用该版本。
	ln -sf "/usr/bin/php$PHP_VERSION" /usr/local/bin/php
	ok "PHP 已安装：$(/usr/local/bin/php -r 'echo PHP_VERSION;')"

	step "安装 Composer"
	curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
	/usr/local/bin/php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
	rm -f /tmp/composer-setup.php
	ok "Composer 已安装：$(composer --version --no-ansi)"
fi

# ---------------------------------------------------------------- Node.js
if [ "$INSTALL_NODE" -eq 1 ]; then
	step "安装 Node.js $NODE_MAJOR 与 npm"
	curl -fsSL "https://deb.nodesource.com/setup_${NODE_MAJOR}.x" | bash -
	"${APT[@]}" install --no-install-recommends nodejs
	ok "Node.js 已安装：$(node --version)，npm $(npm --version)"
fi

# ---------------------------------------------------------------- Go
if [ "$INSTALL_GO" -eq 1 ]; then
	step "安装 Go $GO_VERSION"
	if [ -x /usr/local/go/bin/go ] && /usr/local/go/bin/go version 2>/dev/null | grep -q "go$GO_VERSION"; then
		ok "Go $GO_VERSION 已存在，跳过"
	else
		tarball="/tmp/go${GO_VERSION}.linux-${ARCH}.tar.gz"
		curl -fsSL "https://go.dev/dl/go${GO_VERSION}.linux-${ARCH}.tar.gz" -o "$tarball" ||
			die "下载 Go $GO_VERSION 失败，请检查版本号是否正确。"
		rm -rf /usr/local/go
		tar -C /usr/local -xzf "$tarball"
		rm -f "$tarball"
	fi
	printf '%s\n' 'export PATH=$PATH:/usr/local/go/bin' > /etc/profile.d/go.sh
	chmod 0644 /etc/profile.d/go.sh
	ln -sf /usr/local/go/bin/go /usr/local/bin/go
	ln -sf /usr/local/go/bin/gofmt /usr/local/bin/gofmt
	ok "Go 已安装：$(/usr/local/bin/go version)"
fi

# ---------------------------------------------------------------- 验证
step "验证编译工具链"
missing=0
check() {
	local name=$1
	shift
	if out=$("$@" 2>&1); then
		printf '  ✓ %-10s %s\n' "$name" "${out%%$'\n'*}"
	else
		printf '  ✗ %-10s 无法执行\n' "$name"
		missing=1
	fi
}
check php php -r 'echo "PHP ".PHP_VERSION;'
check composer composer --version --no-ansi
check node node --version
check npm npm --version
check go go version
check git git --version
check tar tar --version
check sha256sum sha256sum --version

if [ "$missing" -ne 0 ]; then
	die "部分工具不可用，请检查上方输出。"
fi

printf '\n✓ Cpx 编译环境已就绪。\n\n'
