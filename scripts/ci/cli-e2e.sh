#!/usr/bin/env bash
# 用 cpx 命令行对接真实的面板和真实的 agent（CI 任务
# “Command line drives a real panel”）。需要：以 root 运行且套接字对本用户
# 组开放的 agent、Nginx 和 PHP-FPM 8.3、带空的 "cpx" 数据库的
# PostgreSQL（用户 cpx/cpx），以及已安装面板依赖
# （composer install、npm run build）。
#
#   scripts/ci/cli-e2e.sh
#
# 它会启动面板（php artisan serve 和一个队列 worker），用 cpx:cli-key
# 生成命令行密钥，之后只通过 cpx 二进制操作：登录、创建站点并等待完成、
# 检查 Nginx 是否提供该站点、添加子域、列出服务和数据库、以英文读取
# JSON 结果、在缺少 --yes 时拒绝修改、删除站点并注销（同时在面板上
# 关闭该密钥）。
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
work=$(mktemp -d)
domain=cli-e2e.test
cli=$work/cpx
export CPX_CONFIG=$work/config.json NO_COLOR=1 LANG=zh_CN.UTF-8

step() { printf '\n▸ %s\n' "$*"; }
# serves 等待 Nginx 对某个名称返回 agent 为它写入的页面
# （Nginx 在重载后会短暂替换 worker）。
serves() {
	for i in $(seq 50); do
		curl -s -H "Host: $1" http://127.0.0.1/ | grep -q "<h1>$1</h1>" && return 0
		sleep 0.1
	done
	return 1
}
fail() {
	printf '✗ %s\n' "$*" >&2
	exit 1
}
cleanup() {
	[ -n "${serve:-}" ] && kill "$serve" 2> /dev/null || true
	[ -n "${worker:-}" ] && kill "$worker" 2> /dev/null || true
	if [ "${1:-}" != ok ]; then
		echo "--- panel log"
		tail -n 80 "$root/panel/storage/logs/laravel.log" 2> /dev/null || true
		echo "--- serve"
		tail -n 40 "$work/serve.log" 2> /dev/null || true
		echo "--- worker"
		tail -n 40 "$work/worker.log" 2> /dev/null || true
	fi
}
trap cleanup EXIT

step "正在构建命令行"
(cd "$root/cli" && CGO_ENABLED=0 go build -trimpath -ldflags "-X github.com/ScriptElite/cpx/cli/internal/version.Version=0.0.0-ci" -o "$cli" ./cmd/cpx)
"$cli" version

step "正在启动面板"
cd "$root/panel"
cp .env.example .env
sed -i -e 's/^DB_DATABASE=.*/DB_DATABASE=cpx/' -e 's/^DB_PASSWORD=.*/DB_PASSWORD=cpx/' -e 's#^APP_URL=.*#APP_URL=http://127.0.0.1:8000#' .env
php artisan key:generate --no-interaction
php artisan migrate --force --no-interaction
php artisan cpx:admin --email=ci@cpx.test --name=CI --password=ci-password-123
# CI 中不使用 Let's Encrypt。
php artisan tinker --execute "App\Models\Setting::put('ssl.auto', false);"
php artisan serve --host=127.0.0.1 --port=8000 > "$work/serve.log" 2>&1 &
serve=$!
php artisan queue:work --queue=default --sleep=1 --tries=1 > "$work/worker.log" 2>&1 &
worker=$!
for i in $(seq 50); do curl -fs -o /dev/null http://127.0.0.1:8000/up && break; sleep 0.2; done
key=$(php artisan cpx:cli-key --client "CI" | tail -n 1 | jq -r .key)
[[ $key == sfx_panel_* ]] || fail "cpx:cli-key 未生成密钥"

step "cpx login --token"
"$cli" login http://127.0.0.1:8000 --token "$key" --profile ci
"$cli" whoami
[ "$("$cli" whoami --json | jq -r .account)" = admin ] || fail "whoami 返回的不是管理员"

step "cpx sites create --wait"
"$cli" sites create "$domain" --php 8.3 --no-www --wait
[ "$("$cli" sites show "$domain" --json | jq -r .status)" = active ] || fail "$domain 未处于 active 状态"
serves "$domain" || fail "Nginx 未提供 $domain"
"$cli" sites list

step "cpx domains add"
"$cli" domains add "$domain" blog
"$cli" domains list "$domain" --json | jq -e '.subdomains[] | select(.name == "blog.'"$domain"'")' > /dev/null || fail "没有 blog 子域"
serves "blog.$domain" || fail "Nginx 未提供 blog.$domain"
"$cli" domains remove "$domain" blog --yes

step "cpx services, db, ssl"
"$cli" services list
[ "$("$cli" services status nginx --json | jq -r .state)" = active ] || fail "nginx 未处于 active 状态"
"$cli" db list
"$cli" ssl show "$domain"

step "语言与拒绝提示"
# 先保存输出：在 pipefail 下，grep -q 提前退出会让 CLI 收到 SIGPIPE。
shown=$("$cli" sites show "$domain")
grep -q '^State:' <<< "$shown" || fail "没有英文输出：$shown"
"$cli" sites show nowhere.test 2> "$work/err" && fail "找到了不存在的站点"
grep -q 'There is no site nowhere.test.' "$work/err" || fail "面板的拒绝提示未以英文显示：$(cat "$work/err")"
if "$cli" sites delete "$domain" < /dev/null 2> "$work/err"; then fail "未加 --yes 就删除了"; fi
grep -q -- '--yes' "$work/err" || fail "没有 --yes 提示"

step "cpx sites delete --yes"
"$cli" sites delete "$domain" --yes
for i in $(seq 100); do
	"$cli" sites show "$domain" > /dev/null 2>&1 || break
	sleep 0.2
done
"$cli" sites show "$domain" > /dev/null 2>&1 && fail "$domain 未被删除"

step "cpx logout"
"$cli" logout
"$cli" --url http://127.0.0.1:8000 --token "$key" whoami 2> "$work/err" && fail "注销后密钥仍然可用"
grep -q 'This API key was revoked.' "$work/err" || fail "意外的拒绝提示：$(cat "$work/err")"

cleanup ok
trap - EXIT
printf '\n✓ 命令行已驱动真实面板完成操作。\n'
