#!/usr/bin/env bash
# CI：Cpx 在真实 Ubuntu 上完成安装、自我更新并回滚。
#
#   scripts/ci/update-e2e.sh build DIR        （以 CI 用户运行）
#   sudo scripts/ci/update-e2e.sh run DIR     （以 root 运行）
#
# build 会把当前检出的代码打成三个测试版本放到 DIR：
#   0.1.0-ci.1  原样的检出代码
#   0.1.0-ci.2  外加创建表 ci_update_probe 的迁移
#   0.1.0-ci.3  外加创建 ci_broken_probe 的迁移，以及返回 500 的 public/
#               index.php，使其健康检查失败
# 并生成 GitHub 格式的发布列表（DIR/api/releases）。
#
# run 在 127.0.0.1:8999 提供 DIR/api 作为发布源，用 install.sh 安装
# 0.1.0-ci.1，更新到 0.1.0-ci.2（cpx:update），尝试 0.1.0-ci.3 并
# 检查 Cpx 自行回到 0.1.0-ci.2（数据库也已回滚），然后手动回到
# 0.1.0-ci.1（cpx:update --rollback），并检查 ci.2 的迁移已回滚。
set -euo pipefail

cmd=${1:?usage: update-e2e.sh build|run DIR}
dir=${2:?usage: update-e2e.sh build|run DIR}
root=$(cd "$(dirname "$0")/../.." && pwd)
PORT=8999
V1=0.1.0-ci.1 V2=0.1.0-ci.2 V3=0.1.0-ci.3

build() {
	mkdir -p "$dir"
	dir=$(cd "$dir" && pwd)
	local base=$dir/work/panel
	rm -rf "$dir/work" && mkdir -p "$base"
	(cd "$root/panel" && git ls-files -z --cached --others --exclude-standard | tar --null -T - -cf -) | tar -xf - -C "$base"
	(cd "$base" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress && npm ci --no-audit --no-fund && npm run build)

	CPX_ARCHES=amd64 CPX_PANEL_BUILD=$base "$root/scripts/build-release.sh" "$V1" "$dir/dl/$V1"

	cp -a "$base" "$dir/work/panel-2"
	cat > "$dir/work/panel-2/database/migrations/2099_01_01_000001_ci_update_probe.php" <<-'PHP'
	<?php

	use Illuminate\Database\Migrations\Migration;
	use Illuminate\Database\Schema\Blueprint;
	use Illuminate\Support\Facades\Schema;

	return new class extends Migration
	{
	    public function up(): void
	    {
	        Schema::create('ci_update_probe', fn (Blueprint $t) => $t->id());
	    }

	    public function down(): void
	    {
	        Schema::dropIfExists('ci_update_probe');
	    }
	};
	PHP
	CPX_ARCHES=amd64 CPX_PANEL_BUILD=$dir/work/panel-2 "$root/scripts/build-release.sh" "$V2" "$dir/dl/$V2"

	cp -a "$dir/work/panel-2" "$dir/work/panel-3"
	sed -e 's/ci_update_probe/ci_broken_probe/g' "$dir/work/panel-2/database/migrations/2099_01_01_000001_ci_update_probe.php" \
		> "$dir/work/panel-3/database/migrations/2099_01_01_000002_ci_broken_probe.php"
	printf '<?php\nhttp_response_code(500);\necho "broken release";\n' > "$dir/work/panel-3/public/index.php"
	CPX_ARCHES=amd64 CPX_PANEL_BUILD=$dir/work/panel-3 "$root/scripts/build-release.sh" "$V3" "$dir/dl/$V3"
	rm -rf "$dir/work"

	mkdir -p "$dir/api"
	local releases=()
	for v in "$V3" "$V2" "$V1"; do
		local a=cpx-$v-linux-amd64.tar.gz
		releases+=("$(jq -n --arg v "$v" --arg a "$a" --arg url "http://127.0.0.1:$PORT/dl/$v" --argjson size "$(stat -c %s "$dir/dl/$v/$a")" '{
			tag_name: ("v" + $v), name: ("Cpx " + $v), body: ("## Cpx " + $v + "\n\n- CI test release"),
			draft: false, prerelease: false, published_at: "2026-10-19T10:00:00Z", html_url: ("https://example.invalid/" + $v),
			assets: [
				{name: $a, browser_download_url: ($url + "/" + $a), size: $size},
				{name: "SHA256SUMS", browser_download_url: ($url + "/SHA256SUMS"), size: 1},
				{name: "install.sh", browser_download_url: ($url + "/install.sh"), size: 1}
			]}')")
	done
	printf '%s\n' "${releases[@]}" | jq -s . > "$dir/api/releases"
	ln -s ../dl "$dir/api/dl"
	echo "✓ 测试版本已生成于 $dir"
}

# --- 运行 ----------------------------------------------------------------

fail() { printf '\n✗ %s\n' "$*" >&2; exit 1; }
ok() { printf '✓ %s\n' "$*"; }
current() { basename "$(readlink /opt/cpx/current)"; }
artisan() { runuser -u cpx -- env -C /opt/cpx/current/panel php8.5 artisan "$@"; }
agent() { /opt/cpx/current/bin/cpx-agent call "$@"; }
sql() { runuser -u postgres -- psql -X -At -p 5433 -d cpx -c "$1"; }
has_table() { [ "$(sql "SELECT to_regclass('public.$1') IS NOT NULL")" = t ]; }
code() { curl -sk -o /dev/null -w '%{http_code}' "https://127.0.0.1:8443$1"; }
last_update() { sql "SELECT kind || ' ' || to_version || ' ' || status FROM panel_updates ORDER BY id DESC LIMIT 1"; }

expect_running() {
	local v=$1
	[ "$(current)" = "$v" ] || fail "current 指向 $(current)，而不是 $v"
	[ "$(cat /opt/cpx/current/VERSION)" = "$v" ] || fail "current 中的版本不是 $v"
	local st
	st=$(agent update.status)
	[ "$(jq -r .version <<< "$st")" = "$v" ] || fail "agent 报告的是 $(jq -r .version <<< "$st")，而不是 $v"
	[ "$(jq -r .agent <<< "$st")" = "$v" ] || fail "运行中的 agent 是 $(jq -r .agent <<< "$st")，而不是 $v"
	[ "$(code /up)" = 200 ] || fail "/up 在 $v 上返回 $(code /up)"
	[ "$(code /login)" = 200 ] || fail "/login 在 $v 上返回 $(code /login)（维护模式是否未关闭？）"
	for u in cpx-panel-queue cpx-panel-backups cpx-panel-scheduler cpx-agent; do
		systemctl is-active --quiet "$u" || fail "$u 未在 $v 上运行"
	done
	ok "Cpx $v 运行正常（面板、agent、worker）"
}

run() {
	dir=$(cd "$dir" && pwd)
	[ "$(id -u)" -eq 0 ] || fail "请以 root 运行"
	(cd "$dir/api" && exec python3 -m http.server "$PORT" --bind 127.0.0.1 > /tmp/release-source.log 2>&1) &
	for i in $(seq 30); do curl -fs -o /dev/null "http://127.0.0.1:$PORT/releases" && break; sleep 0.5; done

	echo "▸ install.sh --version $V1"
	bash "$root/scripts/install.sh" --version "$V1" --source "http://127.0.0.1:$PORT" --hostname panel.ci.test \
		--no-components --yes --lang en | tee /tmp/install.out
	expect_running "$V1"

	# 不带 --admin-email 时，安装脚本会打印一次性安装链接。
	link=$(grep -oE 'https://[^ ]+/install/[A-Za-z0-9]{48}' /tmp/install.out | head -n 1)
	[ -n "$link" ] || fail "install.sh 未打印安装链接"
	setup_path=${link#https://*/}
	[ "$(code "/$setup_path")" = 200 ] || fail "安装链接返回 $(code "/$setup_path")"
	[ "$(sql "SELECT count(*) FROM users")" = 0 ] || fail "使用安装链接之前已存在账户"
	cpx setup-url > /tmp/setup-url.out || fail "cpx setup-url 失败"
	grep -q '/install/' /tmp/setup-url.out || fail "cpx setup-url 未打印链接"
	[ "$(code "/$setup_path")" = 410 ] || fail "生成新链接后旧链接仍然可用"
	ok "install.sh 打印了安装链接；cpx setup-url 已将其替换"

	artisan cpx:admin --email=ci@cpx.test --name=CI --password=ci-password-123
	[ "$(sql "SELECT count(*) FROM users WHERE email = 'ci@cpx.test' AND is_admin")" = 1 ] || fail "没有管理员"
	! cpx setup-url > /dev/null 2>&1 || fail "已有管理员时 cpx setup-url 仍生成了链接"

	echo "▸ cpx:update --check"
	artisan cpx:update --check | tee /tmp/check.out
	grep -q "Cpx $V3 is ready" /tmp/check.out || fail "检查未发现 $V3"

	echo "▸ cpx:update --target=$V2"
	artisan cpx:update --target="$V2" --yes || fail "更新到 $V2 失败（退出码 $?）"
	expect_running "$V2"
	has_table ci_update_probe || fail "$V2 的迁移未运行"
	[ "$(agent update.status | jq -r .previous)" = "$V1" ] || fail "$V1 未保留为上一个版本"
	[ "$(last_update)" = "upgrade $V2 succeeded" ] || fail "记录为：$(last_update)"
	[ "$(sql "SELECT count(*) FROM backups WHERE scope = 'panel' AND trigger = 'update' AND status = 'succeeded'")" = 1 ] ||
		fail "更新前没有面板备份"
	ok "在面板备份之后更新到 $V2"

	echo "▸ cpx:update --target=$V3（健康检查失败的版本）"
	set +e
	artisan cpx:update --target="$V3" --yes
	rc=$?
	set -e
	[ "$rc" = 2 ] || fail "cpx:update 退出码为 $rc，而不是 2（已回到上一个版本）"
	expect_running "$V2"
	has_table ci_update_probe || fail "从 $V3 返回后 $V2 的表丢失了"
	! has_table ci_broken_probe || fail "$V3 的迁移未被撤销"
	[ ! -e "/opt/cpx/releases/$V3" ] || fail "失败的版本 $V3 被保留了下来"
	[ "$(agent update.status | jq -r .previous)" = "$V1" ] || fail "$V1 不再是上一个版本"
	[ "$(last_update)" = "upgrade $V3 rolled_back" ] || fail "记录为：$(last_update)"
	ok "$V3 的健康检查失败；Cpx 自行回到 $V2，数据库也已回滚"

	echo "▸ cpx:update --rollback"
	artisan cpx:update --rollback --yes || fail "回滚到 $V1 失败"
	expect_running "$V1"
	! has_table ci_update_probe || fail "$V2 的迁移未回滚"
	[ -e "/opt/cpx/releases/$V2/VERSION" ] || fail "cpx:update 仍在运行其代码时 $V2 已被删除"
	[ "$(agent update.status | jq -r '.previous // ""')" = "" ] || fail "仍在提供上一个版本"
	[ "$(last_update)" = "rollback $V1 succeeded" ] || fail "记录为：$(last_update)"
	ok "已手动回到 $V1，其迁移已回滚"
}

case $cmd in
build) build ;;
run) run ;;
*) fail "用法：update-e2e.sh build|run DIR" ;;
esac
