#!/usr/bin/env bash
# 面向全新 Ubuntu Server 24.04 / 26.04 LTS、Debian 12 / 13（或更新版本）的 Cpx 安装脚本。
#
#   curl -fsSL https://github.com/ScriptElite/cpx/releases/latest/download/install.sh | sudo bash
#
# 结束时它会打印一个一次性安装链接（24 小时有效）：打开链接的人
# 创建第一个管理员并进入安装向导。链接丢失后可在服务器上重新生成：
# `sudo cpx setup-url`。
#
# 它会把最新版本（面板和 agent）安装到 /opt/cpx/releases/<version>，
# 安装面板自用的 PostgreSQL（名为 "cpx" 的集群，端口 5433，与客户的
# 数据库分开）、面板所用的 PHP（来自 packages.sury.org 的 8.5），并在
# https://<server>:8443 启动面板。后续版本从面板安装
# （工具与设置 → 更新），并会保留上一个版本以便回退。
#
# 选项：
#   --version V        安装版本 V，而非最新版本，例如：sudo bash install.sh --version 0.1.7
#   --channel C        stable（默认）或 beta：beta 也会包含预发布版本
#   --hostname H       面板的地址（默认：服务器的 FQDN）
#   --admin-email E    立即创建管理员，并在结束时打印密码，
#                      而不打印一次性安装链接（用于自动化）
#   --admin-name N     管理员的名称（默认：管理员）
#   --lang L           zh 或 en：面板的默认语言及本安装脚本的语言
#                      （默认：zh；安装页仍可把面板切换到其他语言）
#   --source URL       发布列表的地址（version.php 的地址）
#   --no-components    跳过客户网站所用的软件（PHP 8.4、Composer、Node.js 24、Fail2ban）
#   -y, --yes          开始前不再询问
#
# 输出的所有内容也会写入 /var/log/cpx/install.log。
set -euo pipefail

SOURCE=https://cpx.pp.ua/api/version.php
PANEL_PHP=8.5
DB_PORT=5433
WEB_PORT=8443
VERSION=
CHANNEL=stable
HOSTNAME_ARG=
ADMIN_EMAIL=
ADMIN_NAME=
LANG_CODE=
COMPONENTS=1
YES=0

while [ $# -gt 0 ]; do
	case $1 in
	--version) VERSION=${2#v}; shift 2 ;;
	--channel) CHANNEL=$2; shift 2 ;;
	--hostname) HOSTNAME_ARG=$2; shift 2 ;;
	--admin-email) ADMIN_EMAIL=$2; shift 2 ;;
	--admin-name) ADMIN_NAME=$2; shift 2 ;;
	--lang) LANG_CODE=$2; shift 2 ;;
	--source) SOURCE=${2%/}; shift 2 ;;
	--no-components) COMPONENTS=0; shift ;;
	-y | --yes) YES=1; shift ;;
	-h | --help) sed -n '2,/^set -euo/p' "$0" | sed -e '$d' -e 's/^# \{0,1\}//'; exit 0 ;;
	*) echo "未知选项：$1（见 --help）" >&2; exit 2 ;;
	esac
done

[ -n "$LANG_CODE" ] || LANG_CODE=zh
case $LANG_CODE in zh | en) ;; *) echo "--lang 只能是 zh 或 en。" >&2; exit 2 ;; esac
case $LANG_CODE in
en) ADMIN_NAME=${ADMIN_NAME:-Administrator} ;;
*) ADMIN_NAME=${ADMIN_NAME:-管理员} ;;
esac
# t "English" "简体中文"：按安装脚本当前语言返回消息。
t() {
	case $LANG_CODE in
	en) printf '%s' "$1" ;;
	*) printf '%s' "$2" ;;
	esac
}
step() { printf '\n▸ %s\n' "$*"; }
die() { printf '\n✗ %s\n' "$*" >&2; exit 1; }
agent() { /opt/cpx/current/bin/cpx-agent call "$@"; }
artisan() { runuser -u cpx -- env -C /opt/cpx/current/panel "php$PANEL_PHP" artisan "$@"; }
export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a APT_LISTCHANGES_FRONTEND=none
APT=(apt-get -y -q -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)

[ "$(id -u)" -eq 0 ] || die "$(t "Run the installer as root (sudo bash install.sh)." "请以 root 身份运行安装脚本（sudo bash install.sh）。")"
OS_REQUIREMENT=$(t "Cpx runs on Ubuntu Server 24.04 / 26.04 LTS or Debian 12 / 13 (or newer)." "Cpx 支持 Ubuntu Server 24.04 / 26.04 LTS、Debian 12 / 13 或更新版本。")
[ -r /etc/os-release ] || die "$OS_REQUIREMENT"
# 在子 shell 中读取：os-release 会设置 VERSION，与我们自己的变量冲突。
read -r OS_ID OS_VERSION < <(. /etc/os-release && echo "${ID:-unknown} ${VERSION_ID:-0}")
PRETTY_NAME=$(. /etc/os-release && echo "${PRETTY_NAME:-unknown}")
# Ubuntu 从 24.04 起、Debian 从 12 起受支持；之后的版本也直接接受。
case $OS_ID in
ubuntu) MIN_OS_VERSION=24.04 ;;
debian) MIN_OS_VERSION=12 ;;
*) MIN_OS_VERSION= ;;
esac
if [ -z "$MIN_OS_VERSION" ] || ! dpkg --compare-versions "$OS_VERSION" ge "$MIN_OS_VERSION"; then
	die "$(t "$OS_REQUIREMENT This is $PRETTY_NAME." "$OS_REQUIREMENT 当前系统为 $PRETTY_NAME。")"
fi
command -v systemctl > /dev/null && [ -d /run/systemd/system ] || die "$(t "Cpx needs systemd." "Cpx 需要 systemd。")"
ARCH=$(dpkg --print-architecture)
case $ARCH in amd64 | arm64) ;; *) die "$(t "Cpx has releases for amd64 and arm64, not $ARCH." "Cpx 提供 amd64 和 arm64 版本，不支持 $ARCH。")" ;; esac
case $CHANNEL in stable | beta) ;; *) die "$(t "--channel must be stable or beta." "--channel 只能是 stable 或 beta。")" ;; esac
if [ -e /opt/cpx/current ]; then
	die "$(t "Cpx is already installed ($(cat /opt/cpx/current/VERSION 2>/dev/null)). Update it from the panel: Settings → Updates." "Cpx 已安装（$(cat /opt/cpx/current/VERSION 2>/dev/null)）。请在面板中更新：工具与设置 → 更新。")"
fi
PANEL_HOST=${HOSTNAME_ARG:-$(hostname -f 2>/dev/null || hostname)}

# 检测服务器可访问的地址：新机器的主机名常常是 localhost.localdomain，
# 无法从浏览器打开，所以安装成功后把主机名、内网 IPv4、外网 IPv4 都打印
# 出来，由用户自行选择能用的那个。
INTERNAL_IPS=
EXTERNAL_IP=
DISPLAY_HOST=$PANEL_HOST
detect_addresses() {
	INTERNAL_IPS=
	for ip in $(hostname -I 2>/dev/null); do
		case "$ip" in
			127.* | 169.254.* | *:*) continue ;;
			*) INTERNAL_IPS="$INTERNAL_IPS $ip" ;;
		esac
	done
	INTERNAL_IPS=${INTERNAL_IPS# }
	EXTERNAL_IP=$(curl -fsS --max-time 6 https://api.ipify.org 2>/dev/null || curl -fsS --max-time 6 https://ifconfig.me/ip 2>/dev/null || true)
	[ -n "$EXTERNAL_IP" ] || EXTERNAL_IP=
	if [ -n "$EXTERNAL_IP" ]; then
		DISPLAY_HOST=$EXTERNAL_IP
	elif [ -n "$INTERNAL_IPS" ]; then
		DISPLAY_HOST=${INTERNAL_IPS%% *}
	else
		DISPLAY_HOST=$PANEL_HOST
	fi
}
# 安装完成后展示的访问地址（去重，按主机名 → 内网 → 外网排序）。
panel_hosts() {
	local seen=" $PANEL_HOST " ip
	printf '%s\n' "$PANEL_HOST"
	for ip in $INTERNAL_IPS; do
		case " $seen " in *" $ip "*) continue ;; esac
		seen="$seen$ip "; printf '%s\n' "$ip"
	done
	if [ -n "$EXTERNAL_IP" ]; then
		case " $seen " in *" $EXTERNAL_IP "*) ;; *) printf '%s\n' "$EXTERNAL_IP" ;; esac
	fi
}
detect_addresses

mkdir -p /var/log/cpx
exec > >(tee -a /var/log/cpx/install.log) 2>&1
echo "$(t "Cpx installer" "Cpx 安装程序") · $(date -u '+%Y-%m-%d %H:%M UTC') · $PRETTY_NAME · $ARCH"

if [ "$YES" -eq 0 ] && [ -r /dev/tty ]; then
	if [ "$LANG_CODE" = en ]; then
		cat <<-INFO

		This installs Cpx on $DISPLAY_HOST:
		  the panel on https://$DISPLAY_HOST:$WEB_PORT (all of the server's addresses are printed at the end), its PostgreSQL on port $DB_PORT,
		  PHP $PANEL_PHP for the panel, Nginx$([ "$COMPONENTS" -eq 1 ] && echo ", PHP 8.4, Composer, Node.js 24 and Fail2ban for sites").
		INFO
	else
		cat <<-INFO

		即将在 $DISPLAY_HOST 上安装 Cpx：
		  面板地址 https://$DISPLAY_HOST:$WEB_PORT（服务器的全部地址会在安装完成后列出），面板自用的 PostgreSQL 监听 $DB_PORT 端口，
		  面板使用 PHP $PANEL_PHP，Web 服务器为 Nginx$([ "$COMPONENTS" -eq 1 ] && echo "；网站环境包含 PHP 8.4、Composer、Node.js 24 和 Fail2ban")。
		INFO
	fi
	read -r -p "$(t "Continue? [y/N] " "是否继续？[y/N] ")" answer < /dev/tty
	case $answer in y | Y | yes | 是) ;; *) die "$(t "Nothing was changed." "已取消，未做任何修改。")" ;; esac
fi

step "$(t "Base packages" "基础软件包")"
"${APT[@]}" update
"${APT[@]}" install --no-install-recommends ca-certificates curl jq tar gzip gnupg

step "$(t "Finding the release" "正在查找可用版本")"
releases=$(curl -fsSL -H 'Accept: application/json' -H 'User-Agent: cpx-installer' "$SOURCE") ||
	die "$(t "Could not list releases at $SOURCE." "无法从 $SOURCE 获取版本列表。")"
# 不依赖接口或镜像的排列顺序：按语义化版本选择最高版本。
# 数组最后一项让正式版高于同版本号的预发布版。
pick='def version_key:
	(.tag_name | ltrimstr("v") | split("-")) as $parts
	| ($parts[0] | split(".") | map(tonumber? // 0)) as $n
	| [($n[0] // 0), ($n[1] // 0), ($n[2] // 0),
	   (if ($parts | length) == 1 then 1 else 0 end), ($parts[1] // "")];
[.[] | select(.draft | not) | select($ch == "beta" or (.prerelease | not))
	| select($v == "" or .tag_name == ("v" + $v) or .tag_name == $v)
	| (.tag_name | ltrimstr("v")) as $tv
	| select(any(.assets[]; .name == ("cpx-" + $tv + "-linux-" + $arch + ".tar.gz")))]
| sort_by(version_key) | reverse | .[0]'
release=$(jq -c --arg ch "$CHANNEL" --arg v "$VERSION" --arg arch "$ARCH" "$pick" <<< "$releases")
[ "$release" != null ] || die "$(t "No ${VERSION:+$VERSION }release for linux-$ARCH on the $CHANNEL channel at $SOURCE." "$SOURCE 上没有 $CHANNEL 通道的 linux-$ARCH 安装包${VERSION:+（$VERSION）}。")"
requested_version=$VERSION
VERSION=$(jq -r '.tag_name | ltrimstr("v")' <<< "$release")
archive=cpx-$VERSION-linux-$ARCH.tar.gz
asset() { jq -r --arg n "$1" ".assets[] | select(.name == \$n) | .browser_download_url" <<< "$release"; }
if [ -n "$requested_version" ]; then
	echo "$(t "Requested version: Cpx $VERSION (release list: $SOURCE)" "指定安装版本：Cpx $VERSION（版本列表：$SOURCE）")"
else
	echo "$(t "Default version fetched from $SOURCE: Cpx $VERSION" "已从 $SOURCE 获取默认安装版本：Cpx $VERSION")"
fi

step "$(t "Downloading and verifying $archive" "正在下载并校验 $archive")"
dl=$(mktemp -d)
trap 'rm -rf "$dl"' EXIT
curl -fL --retry 3 -o "$dl/$archive" "$(asset "$archive")"
curl -fsSL --retry 3 -o "$dl/SHA256SUMS" "$(asset SHA256SUMS)"
(cd "$dl" && grep -E "  \*?$archive\$" SHA256SUMS | sha256sum -c -) || die "$(t "$archive does not match SHA256SUMS." "$archive 与 SHA256SUMS 不匹配。")"

step "$(t "PHP $PANEL_PHP for the panel" "为面板安装 PHP $PANEL_PHP")"
# PHP 软件源为 packages.sury.org（Ondřej Surý），同时支持 Ubuntu 和 Debian。
# 系统自带的 PHP 对面板来说版本太旧。
SURY_KEY=/usr/share/keyrings/sury-php.gpg
SURY_LIST=/etc/apt/sources.list.d/sury-php.list
if ! apt-cache policy "php$PANEL_PHP-fpm" | grep -q 'Candidate: [0-9]'; then
	install -d -m 0755 /usr/share/keyrings
	curl -fsSL https://packages.sury.org/php/apt.gpg -o "$SURY_KEY"
	chmod 0644 "$SURY_KEY"
	CODENAME=$(. /etc/os-release && echo "${VERSION_CODENAME:-}")
	[ -n "$CODENAME" ] || die "$(t "Cannot determine the distribution codename from /etc/os-release; refusing to add the PHP archive with the wrong suite." "无法从 /etc/os-release 确定系统的版本代号，拒绝使用错误的套件添加 PHP 软件源。")"
	echo "deb [signed-by=$SURY_KEY] https://packages.sury.org/php/ $CODENAME main" > "$SURY_LIST"
	chmod 0644 "$SURY_LIST"
	"${APT[@]}" update
fi
"${APT[@]}" install --no-install-recommends nginx \
	php$PANEL_PHP-cli php$PANEL_PHP-fpm php$PANEL_PHP-pgsql php$PANEL_PHP-mbstring php$PANEL_PHP-xml \
	php$PANEL_PHP-curl php$PANEL_PHP-intl php$PANEL_PHP-zip php$PANEL_PHP-bcmath

step "$(t "The panel's PostgreSQL (cluster cpx, port $DB_PORT)" "面板自用的 PostgreSQL（集群 cpx，端口 $DB_PORT）")"
# 从面板安装的客户 PostgreSQL 属于 "main" 集群；
# 面板保留自己的集群。
mkdir -p /etc/postgresql-common/createcluster.d
echo "create_main_cluster = false" > /etc/postgresql-common/createcluster.d/cpx.conf
# 最新的稳定版 PostgreSQL 来自 PostgreSQL 项目自己的软件源
# （系统每个发行版只保留一个版本）；postgresql-common 带有其密钥
# 和添加软件源的脚本，支持 Ubuntu 和 Debian。没有该软件源时，使用系统自带版本。
"${APT[@]}" install --no-install-recommends postgresql-common
PG=
# apt-get update 对无法获取的列表只给出警告；--error-on=any
# 会让它视为失败。
if /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh -y > /dev/null 2>&1 && apt-get -q update --error-on=any > /dev/null 2>&1; then
	PG=$(apt-cache pkgnames postgresql- | grep -E '^postgresql-[0-9]+$' | sed 's/^postgresql-//' | sort -n | tail -n 1 || true)
else
	echo "$(t "The PostgreSQL archive (apt.postgresql.org) could not be read; installing the distribution's version." "无法访问 PostgreSQL 官方源（apt.postgresql.org）；改为安装系统自带版本。")"
	rm -f /etc/apt/sources.list.d/pgdg.sources
	"${APT[@]}" update
fi
if [ -n "$PG" ]; then
	"${APT[@]}" install --no-install-recommends "postgresql-$PG" "postgresql-client-$PG"
else
	"${APT[@]}" install --no-install-recommends postgresql postgresql-client
fi
PG=$(ls /usr/lib/postgresql | sort -V | tail -n 1)
if ! pg_lsclusters -h | awk '{print $2}' | grep -qx cpx; then
	pg_createcluster "$PG" cpx --port "$DB_PORT" --start-conf auto -- --auth-local=peer --auth-host=scram-sha-256
fi
systemctl enable --now "postgresql@$PG-cpx"
DB_PASSWORD=$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 32)
psql_admin() { runuser -u postgres -- psql -X -q -p "$DB_PORT" -v ON_ERROR_STOP=1 "$@"; }
for i in $(seq 30); do psql_admin -c 'SELECT 1' > /dev/null 2>&1 && break; sleep 1; done
if [ "$(psql_admin -At -c "SELECT 1 FROM pg_roles WHERE rolname = 'cpx'")" = 1 ]; then
	psql_admin -c "ALTER ROLE cpx WITH LOGIN PASSWORD '$DB_PASSWORD'"
else
	psql_admin -c "CREATE ROLE cpx LOGIN PASSWORD '$DB_PASSWORD'"
fi
if [ "$(psql_admin -At -c "SELECT 1 FROM pg_database WHERE datname = 'cpx'")" != 1 ]; then
	psql_admin -c "CREATE DATABASE cpx OWNER cpx"
fi

step "$(t "Cpx $VERSION into /opt/cpx/releases/$VERSION" "正在把 Cpx $VERSION 解压到 /opt/cpx/releases/$VERSION")"
id cpx > /dev/null 2>&1 || useradd --system --user-group --home-dir /var/lib/cpx/panel --shell /usr/sbin/nologin --comment "Cpx panel" cpx
install -d -m 0755 /etc/cpx /var/lib/cpx /opt/cpx /opt/cpx/releases
install -d -m 0750 -o cpx -g cpx /var/lib/cpx/panel /var/lib/cpx/panel/storage
for d in app app/private app/public framework framework/cache framework/cache/data framework/sessions framework/views logs; do
	install -d -m 0750 -o cpx -g cpx "/var/lib/cpx/panel/storage/$d"
done
rel=/opt/cpx/releases/$VERSION
rm -rf "$rel" "$rel.tmp"
mkdir -p "$rel.tmp"
tar -xzf "$dl/$archive" -C "$rel.tmp" --no-same-owner --no-same-permissions
[ "$(cat "$rel.tmp/VERSION")" = "$VERSION" ] || die "$(t "$archive is not release $VERSION." "$archive 不是 $VERSION 版本。")"
[ "$("$rel.tmp/bin/cpx-agent" -version)" = "$VERSION" ] || die "$(t "The agent in $archive does not run here." "$archive 中的 agent 无法在本机运行。")"
mv "$rel.tmp" "$rel"
ln -sfn ../../../../../etc/cpx/panel.env "$rel/panel/.env"
rm -rf "$rel/panel/storage"
ln -sfn ../../../../../var/lib/cpx/panel/storage "$rel/panel/storage"
chown cpx:cpx "$rel/panel/bootstrap/cache"
ln -sfn "releases/$VERSION" /opt/cpx/current.new
mv -T /opt/cpx/current.new /opt/cpx/current
# cpx 命令行，以及 bash、zsh 和 fish 的 Tab 补全。
if [ -x /opt/cpx/current/bin/cpx ]; then
	ln -sfn /opt/cpx/current/bin/cpx /usr/local/bin/cpx
	mkdir -p /usr/share/bash-completion/completions /usr/share/zsh/vendor-completions /usr/share/fish/vendor_completions.d
	/usr/local/bin/cpx completion bash > /usr/share/bash-completion/completions/cpx
	/usr/local/bin/cpx completion zsh > /usr/share/zsh/vendor-completions/_cpx
	/usr/local/bin/cpx completion fish > /usr/share/fish/vendor_completions.d/cpx.fish
fi

step "$(t "Settings" "写入配置")"
if [ ! -f /etc/cpx/panel.env ]; then
	umask 027
	cat > /etc/cpx/panel.env <<-ENV
	APP_NAME=Cpx
	APP_ENV=production
	APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
	APP_DEBUG=false
	APP_URL=https://$DISPLAY_HOST:$WEB_PORT
	APP_LOCALE=$LANG_CODE
	CPX_LOCALE=$LANG_CODE
		APP_MAINTENANCE_DRIVER=file

	LOG_CHANNEL=daily
	LOG_LEVEL=info

	DB_CONNECTION=pgsql
	DB_HOST=127.0.0.1
	DB_PORT=$DB_PORT
	DB_DATABASE=cpx
	DB_USERNAME=cpx
	DB_PASSWORD=$DB_PASSWORD

	CPX_AGENT_SOCKET=/run/cpx-agent/agent.sock

	SESSION_DRIVER=database
	SESSION_LIFETIME=120
	SESSION_SECURE_COOKIE=true
	QUEUE_CONNECTION=database
	CACHE_STORE=database
	BROADCAST_CONNECTION=log
	FILESYSTEM_DISK=local
	MAIL_MAILER=log
	ENV
	umask 022
else
	# 重新安装会保留密钥和设置；密码会更新。
	sed -i "s/^DB_PASSWORD=.*/DB_PASSWORD=$DB_PASSWORD/" /etc/cpx/panel.env
fi
chown root:cpx /etc/cpx/panel.env
chmod 0640 /etc/cpx/panel.env
jq -n --arg php "$PANEL_PHP" --arg source "$SOURCE" --arg host "$PANEL_HOST" \
	'{php: $php, source: $source, hostname: $host}' > /etc/cpx/panel.json

step "$(t "Cpx agent" "启动 Cpx agent")"
cat > /etc/systemd/system/cpx-agent.service <<-UNIT
# Cpx：由 install.sh 写入。
[Unit]
Description=Cpx agent
After=network-online.target
Wants=network-online.target

[Service]
ExecStart=/opt/cpx/current/bin/cpx-agent -socket /run/cpx-agent/agent.sock -socket-group cpx
Restart=always
RestartSec=2
RuntimeDirectory=cpx-agent
RuntimeDirectoryMode=0755

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable cpx-agent
systemctl restart cpx-agent
for i in $(seq 50); do agent system.ping > /dev/null 2>&1 && break; sleep 0.2; done
agent system.ping > /dev/null || die "$(t "The agent did not start: journalctl -u cpx-agent" "agent 未能启动：journalctl -u cpx-agent")"

step "$(t "The panel on port $WEB_PORT" "面板启动于 $WEB_PORT 端口")"
agent panel.setup > /dev/null
artisan migrate --force --no-interaction
artisan optimize
systemctl start cpx-panel-queue cpx-panel-backups cpx-panel-scheduler

# 客户的磁盘限制通过包含 /home 的文件系统上的用户配额实施。
# 在无法实施的地方（btrfs、不支持配额的内核），限制只作为警告，
# 面板会说明原因。
step "$(t "Disk quotas" "磁盘配额")"
QUOTA=$(agent quota.enable 2> /dev/null | jq -r '.state // empty' 2> /dev/null || true)
case $QUOTA in
on) echo "  $(t "On: customers cannot use more disk space than their plan." "已启用：客户无法超出套餐的磁盘配额。")" ;;
*) echo "  $(t "Could not be turned on here; disk limits stay warnings (Tools & Settings → Server)." "本机无法启用；磁盘限制仅作警告（工具与设置 → 服务器）。")" ;;
esac
artisan cpx:disk-quota > /dev/null 2>&1 || true

if [ "$COMPONENTS" -eq 1 ]; then
	# 软件管理中的默认项，按面板中的方式安装。
	for c in nginx php8.4 composer node24 fail2ban; do
		step "$(t "Installing $c" "正在安装 $c")"
		agent component.install "{\"id\":\"$c\",\"run\":\"install-${c//./}-$(date +%s)\"}" > /dev/null ||
			echo "  $(t "$c could not be installed now; install it later from Software." "$c 暂时无法安装；稍后可在软件管理中安装。")"
	done
fi

ADMIN_PASSWORD=
if [ -n "$ADMIN_EMAIL" ]; then
	step "$(t "Administrator $ADMIN_EMAIL" "管理员 $ADMIN_EMAIL")"
	ADMIN_PASSWORD=$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 20)
	artisan cpx:admin --email="$ADMIN_EMAIL" --name="$ADMIN_NAME" --password="$ADMIN_PASSWORD"
fi

step "$(t "Checking the panel" "正在检查面板")"
ok=0
for i in $(seq 30); do
	if curl -fsk -o /dev/null "https://127.0.0.1:$WEB_PORT/up"; then ok=1; break; fi
	sleep 2
done
[ "$ok" -eq 1 ] || die "$(t "The panel does not answer on https://127.0.0.1:$WEB_PORT/up; see /var/log/cpx/web/ and journalctl -u cpx-php." "面板在 https://127.0.0.1:$WEB_PORT/up 无响应；请查看 /var/log/cpx/web/ 和 journalctl -u cpx-php。")"

# 进入方式：上面创建的管理员，或一次性安装链接。
SETUP_URLS=
if [ -z "$ADMIN_PASSWORD" ]; then
	SETUP_URLS=$(artisan cpx:setup-url --json 2> /dev/null | tail -n 1 | jq -r '.urls[]?' 2> /dev/null || true)
fi

printf '\n✓ %s\n' "$(t "Cpx $VERSION is installed." "Cpx $VERSION 安装完成。")"
printf '\n  %s\n' "$(t "Panel addresses — open whichever your browser can reach:" "面板地址（打开浏览器能访问的那个）：")"
while IFS= read -r h; do
	printf '    https://%s:%s\n' "$h" "$WEB_PORT"
done < <(panel_hosts)
if [ -n "$ADMIN_PASSWORD" ]; then
	printf "  $(t 'Sign in: %s / %s  (change the password after signing in)' '登录：%s / %s（登录后请修改密码）')\n" "$ADMIN_EMAIL" "$ADMIN_PASSWORD"
elif [ -n "$SETUP_URLS" ]; then
	# 取安装链接的路径部分（/install/<token>），与上面每个地址组合；
	# 令牌对所有地址都有效，内网/外网都能直接点开。
	setup_path=$(printf '%s\n' "$SETUP_URLS" | head -n 1 | sed -n 's#^https\{0,1\}://[^/]*\(/.*\)#\1#p')
	printf '\n  %s\n' "$(t "To finish, open one of these links in a browser; you create the administrator account and go on to the setup wizard:" "请在浏览器中打开下面任一链接完成安装：创建管理员账户并进入安装向导：")"
	while IFS= read -r h; do
		printf '    https://%s:%s%s\n' "$h" "$WEB_PORT" "$setup_path"
	done < <(panel_hosts)
	printf '\n  %s\n' "$(t "The link works once, for 24 hours. If you lose it: sudo cpx setup-url" "该链接只能使用一次，有效期 24 小时。若丢失链接：sudo cpx setup-url")"
else
	printf "  $(t 'Sign in with your existing administrator account.' '请使用现有管理员账户登录。')\n"
fi
[ -x /usr/local/bin/cpx ] && [ -z "$SETUP_URLS" ] && printf "  $(t 'Command line: %s' '命令行：%s')\n" "sudo cpx login --local"
printf '\n  %s\n  %s\n' \
	"$(t "The panel uses a self-signed certificate until it gets its own: SSL → Settings." "在面板取得自己的证书之前会使用自签名证书：SSL → 设置。")" \
	"$(t "Open ports 80, 443 and $WEB_PORT (and 53, 25, 587, 993 for DNS and mail) in your firewall." "请在防火墙中放行 80、443 和 $WEB_PORT 端口（DNS 与邮件另需 53、25、587、993）。")"
