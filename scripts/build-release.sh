#!/usr/bin/env bash
# 把 Cpx VERSION 的发布文件构建到 OUTDIR：
#
#   cpx-VERSION-linux-amd64.tar.gz   面向 x86-64 服务器的面板 + agent
#   cpx-VERSION-linux-arm64.tar.gz   面向 ARM 服务器的面板 + agent
#   cpx-cli-{linux,darwin}-{amd64,arm64}  cpx 命令行
#   install-cli.sh                      命令行安装脚本
#   install.sh                          安装脚本
#   SHA256SUMS                          以上文件的校验和
#
# 归档解压后位于 /opt/cpx/releases/VERSION（见 install.sh）：
# VERSION、bin/cpx-agent、bin/cpx（命令行）、panel/（含生产依赖和
# 构建产物），以及 downloads/（各系统的命令行，面板在 /cli/download/
# 提供下载，供开发者的电脑使用）。需要 Go、带 Composer 的 PHP 和 Node.js。
#
#   scripts/build-release.sh 0.2.0 dist
#
# CPX_ARCHES 限制架构（"amd64"）。CPX_PANEL_BUILD 指定一个已构建的
# 面板目录直接打包，而不重新构建（CI 用同一份构建打包测试版本）。
set -euo pipefail

version=${1:?usage: build-release.sh VERSION OUTDIR}
out=${2:?usage: build-release.sh VERSION OUTDIR}
if ! [[ $version =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?$ ]]; then
	echo "版本号必须形如 1.2.3 或 1.2.3-beta.1（不带前缀 v）" >&2
	exit 2
fi
root=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$out"
out=$(cd "$out" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

panel=${CPX_PANEL_BUILD:-}
if [ -z "$panel" ]; then
	echo "▸ 正在构建面板"
	panel=$work/panel
	mkdir -p "$panel"
	if [ -d "$root/.git" ] && command -v git >/dev/null 2>&1; then
		# 已跟踪的文件和新文件，绝不含本地 .env、vendor 或 node_modules。
		(cd "$root/panel" && git ls-files -z --cached --others --exclude-standard | tar --null -T - -cf -) | tar -xf - -C "$panel"
	else
		# 没有 git 仓库：复制除明确排除内容之外的全部文件。
		shopt -s dotglob nullglob
		for item in "$root/panel"/* "$root/panel"/.[!.]*; do
			name=${item##*/}
			case "$name" in
				.git|.gitignore|.env|.env.*|vendor|node_modules|storage|tests|phpunit.xml|.phpunit.result.cache|.phpunit.cache|__pycache__|*.log) continue ;;
			esac
			cp -a "$item" "$panel/"
		done
		shopt -u dotglob nullglob
	fi
	# Laravel 在 composer 安装（package:discover）和构建期间需要这些目录。
	mkdir -p "$panel/bootstrap/cache" \
		"$panel/storage/app/public" "$panel/storage/app/private" \
		"$panel/storage/framework/cache/data" "$panel/storage/framework/cache/locks" \
		"$panel/storage/framework/sessions" "$panel/storage/framework/views" \
		"$panel/storage/logs"
	(
		cd "$panel"
		COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
		npm ci --no-audit --no-fund
		npm run build
	)
fi

echo "▸ 正在构建命令行"
cli=$work/downloads
mkdir -p "$cli"
for target in linux/amd64 linux/arm64 darwin/amd64 darwin/arm64; do
	(cd "$root/cli" && CGO_ENABLED=0 GOOS=${target%/*} GOARCH=${target#*/} go build -trimpath \
		-ldflags "-s -w -X github.com/ScriptElite/cpx/cli/internal/version.Version=$version" \
		-o "$cli/cpx-cli-${target%/*}-${target#*/}" ./cmd/cpx)
done
cp "$root/scripts/install-cli.sh" "$cli/install-cli.sh"
(cd "$cli" && sha256sum cpx-cli-* install-cli.sh > SHA256SUMS)

strip_panel() {
	local p=$1
	rm -rf "$p/node_modules" "$p/tests" "$p/storage" "$p/.env" "$p/.env.example" "$p/phpunit.xml" "$p/.phpunit.result.cache"
	find "$p/bootstrap/cache" -mindepth 1 ! -name .gitignore -delete
	# Composer 不得不克隆而非直接下载的软件包。
	find "$p/vendor" -name .git -prune -exec rm -rf {} +
}

for arch in ${CPX_ARCHES:-amd64 arm64}; do
	echo "▸ 正在打包 cpx-$version-linux-$arch"
	stage=$work/stage-$arch
	rm -rf "$stage"
	mkdir -p "$stage/bin"
	cp -a "$panel" "$stage/panel"
	strip_panel "$stage/panel"
	echo "$version" > "$stage/VERSION"
	echo "$version" > "$stage/panel/VERSION"
	(cd "$root/agent" && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go build -trimpath \
		-ldflags "-s -w -X github.com/ScriptElite/cpx/agent/internal/version.Version=$version" \
		-o "$stage/bin/cpx-agent" ./cmd/cpx-agent)
	cp "$cli/cpx-cli-linux-$arch" "$stage/bin/cpx"
	cp -a "$cli" "$stage/downloads"
	cp "$root/scripts/install.sh" "$stage/install.sh"
	tar --sort=name --owner=0 --group=0 --numeric-owner -C "$stage" -czf "$out/cpx-$version-linux-$arch.tar.gz" .
done

cp "$root/scripts/install.sh" "$out/install.sh"
cp "$cli"/cpx-cli-* "$cli/install-cli.sh" "$out/"
# 发布清单：更新类型供面板展示、供自动安全更新判断。
# CPX_RELEASE_TYPE=security|feature|major，默认 feature。
cat > "$out/manifest.json" <<MANIFEST
{"version":"$version","type":"${CPX_RELEASE_TYPE:-feature}","channel":"${CPX_RELEASE_CHANNEL:-stable}","min_upgrade_from":"${CPX_MIN_UPGRADE_FROM:-0.2.0}","notes_url":"https://github.com/ScriptElite/cpx/releases/tag/v$version"}
MANIFEST
(cd "$out" && sha256sum cpx-"$version"-linux-*.tar.gz cpx-cli-* install-cli.sh install.sh manifest.json > SHA256SUMS)
# 发布签名：CPX_SIGNING_KEY 为 Ed25519 私钥 PEM 内容（GitHub Actions
# 受保护环境注入）。没有密钥时不签名，agent 会拒绝安装 0.2.6+。
if [ -n "${CPX_SIGNING_KEY:-}" ]; then
	keyfile=$(mktemp)
	trap 'rm -rf "$work" "$keyfile"' EXIT
	printf '%s' "$CPX_SIGNING_KEY" > "$keyfile"
	openssl pkeyutl -sign -inkey "$keyfile" -rawin -in "$out/SHA256SUMS" | base64 -w0 > "$out/SHA256SUMS.sig"
	echo >> "$out/SHA256SUMS.sig"
	rm -f "$keyfile"
	echo "✓ SHA256SUMS signed"
else
	echo "⚠ CPX_SIGNING_KEY not set; release is unsigned" >&2
fi
echo "✓ $(ls "$out" | tr '\n' ' ')"
