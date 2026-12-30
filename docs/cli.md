<!-- 此文件由生成：cd cli && go test ./internal/app -run TestReferenceIsCurrent -update -->

# 命令行参考

Cpx 命令行：站点、域名、DNS、SSL、邮件、数据库、备份、服务与 Laravel 应用。

先登录面板：cpx login panel.example.com:8443

每个命令都可用 `--help` 查看自身帮助：`cpx sites create --help`。

## 全局选项

这些选项适用于所有命令。

| 选项 | |
| --- | --- |
| `--profile <名称>` | 使用的配置文件（默认：最近登录的；CPX_PROFILE） |
| `--json` | 以 JSON 输出 |
| `--lang <en>` | 语言（默认中文，可选用 en） |
| `--url <address>` | 面板地址（CPX_URL） |
| `--token <键>` | API 密钥或应用令牌（CPX_TOKEN） |
| `-y, --yes` | 不询问直接执行 |
| `--no-color` | 无颜色输出（NO_COLOR） |
| `-h, --help` | 显示帮助 |

## 账户

### cpx login

```
cpx login [panel-address] [options]
```

Signs in to a Cpx panel. An approval page opens in the browser; when you approve it, a key is created for this computer and listed under Account security.

For CI or scripts, pass an API key with --token, or a token from an application's Access and API section. On the server itself as root, --local signs in without a browser.

| 选项 | |
| --- | --- |
| `--local` | 在服务器上以 root 身份运行，无需浏览器 |
| `--email <邮箱>` | --local：该密钥所代表的管理员（默认：首位全权管理员） |
| `--read-only` | --local：只能读取的密钥 |
| `--fingerprint <sha256>` | 面板证书的预期 SHA-256 指纹 |
| `--no-browser` | 不打开浏览器，只打印链接 |

示例：

```sh
cpx login panel.example.com:8443
cpx login https://panel.example.com:8443 --token sfx_…
sudo cpx login --local
```

### cpx setup-url

```
cpx setup-url
```

Creates a one-time setup link for a panel that has no administrator yet. Whoever opens it creates the first administrator account and continues to the setup wizard. The link is valid for 24 hours; a newer one replaces it.

install.sh writes the first link at the end of installation. Runs on the server itself as root.

示例：

```sh
sudo cpx setup-url
```

### cpx reset-password

```
cpx reset-password <email>
```

Creates a one-time password reset link for an administrator, customer or team member account. Whoever opens it sets a new password; two-step verification is still asked at sign-in. The link is valid for 60 minutes; a newer one replaces it.

Use it when the panel cannot send mail or the message did not arrive. Runs on the server itself as root.

示例：

```sh
sudo cpx reset-password jane@example.com
```

### cpx change-email

```
cpx change-email <old-email> <new-email>
```

Changes the sign-in address of an administrator, customer or team member account without waiting for a verification link. Notification recipients, the Let's Encrypt contact address and the customer record move to the new address too; a pending address change is cancelled.

Use it when the verification email sent to the new address did not arrive. Runs on the server itself as root.

示例：

```sh
sudo cpx change-email jane@example.com jane@example.com
```

### cpx logout

```
cpx logout
```

退出配置文件并关闭其在面板上的密钥

### cpx profile

```
cpx profile <command>
```

列出你已登录的面板并在其间切换

也称： `profiles`

| 命令 | |
| --- | --- |
| [`list`](#cpx-profile-list) | 列出配置文件 |
| [`use`](#cpx-profile-use) | 修改默认配置文件 |
| [`remove`](#cpx-profile-remove) | 删除配置文件并关闭其在面板上的密钥 |

### cpx profile list

```
cpx profile list
```

列出配置文件

也称： `ls`

### cpx profile use

```
cpx profile use <name>
```

修改默认配置文件

### cpx profile remove

```
cpx profile remove <name>
```

删除配置文件并关闭其在面板上的密钥

也称： `rm`

### cpx whoami

```
cpx whoami
```

显示你以何身份登录、登录的是哪个面板

### cpx status

```
cpx status
```

显示服务器状态及需要关注的事项

### cpx fingerprint

```
cpx fingerprint [panel-address]
```

打印面板所出示证书的 SHA-256 指纹。在服务器上不带地址运行，与首次登录时你电脑上显示的值比对。

## 主机

### cpx sites

```
cpx sites <command>
```

列出、创建和删除站点

也称： `site`

| 命令 | |
| --- | --- |
| [`list`](#cpx-sites-list) | 列出站点 |
| [`show`](#cpx-sites-show) | 显示站点详情 |
| [`create`](#cpx-sites-create) | 创建新站点 |
| [`delete`](#cpx-sites-delete) | 删除站点及其文件、数据库与邮件 |

### cpx sites list

```
cpx sites list
```

列出站点

也称： `ls`

### cpx sites show

```
cpx sites show <site>
```

显示站点详情

### cpx sites create

```
cpx sites create <domain> [options]
```

创建新站点：系统用户、Web 目录、Web 服务器配置与 DNS 区域，与面板中一致。

也称： `add`

| 选项 | |
| --- | --- |
| `--php <version>` | PHP 版本（默认：服务器的） |
| `--www` | www. 名称也会打开（默认：是；用 --no-www 关闭） |
| `--prefer <bare\|www\|none>` | 首选地址：bare（不带 www，默认）、www 或 none（两者都打开站点） |
| `--customer <id>` | 站点所属的客户（管理员） |
| `--account <名称>` | 系统用户名（默认：取自域名） |
| `--wait` | 等待站点就绪 |

示例：

```sh
cpx sites create store.example.com --php 8.4 --wait
```

### cpx sites delete

```
cpx sites delete <site> [options]
```

删除站点及其文件、数据库与邮件

也称： `rm`

| 选项 | |
| --- | --- |
| `--keep-dns` | 保留 DNS 区域 |
| `--no-backup` | 跳过删除前的备份（仅管理员） |

### cpx domains

```
cpx domains <command>
```

子域名、附加域名与重定向

也称： `domain`

| 命令 | |
| --- | --- |
| [`list`](#cpx-domains-list) | 列出站点的其他名称 |
| [`add`](#cpx-domains-add) | 添加子域名（blog）或附加域名（example.net） |
| [`redirect`](#cpx-domains-redirect) | 将路径（/old）或域名重定向到其他地址 |
| [`remove`](#cpx-domains-remove) | 移除子域名、附加域名或重定向 |

### cpx domains list

```
cpx domains list <site>
```

列出站点的其他名称

也称： `ls`

### cpx domains add

```
cpx domains add <site> <name> [options]
```

为站点添加一个名称。不含点或位于站点之下的名称（blog、blog.example.com）是带独立目录的子域名；其他域名（example.net）是打开同一站点的附加域名。DNS 与 Let's Encrypt 会自动为你配置。

| 选项 | |
| --- | --- |
| `--root <目录>` | 子域名目录，相对于站点目录（默认：subdomains/<name>） |
| `--dns` | 为附加域名创建 DNS 区域（默认：是） |

示例：

```sh
cpx domains add example.com blog
cpx domains add example.com example.net --no-dns
```

### cpx domains redirect

```
cpx domains redirect <site> <source> <target> [options]
```

将路径（/old）或域名重定向到其他地址

| 选项 | |
| --- | --- |
| `--code <301\|302>` | 重定向状态码（默认：301） |
| `--keep-path` | 在域名重定向中保留路径 |
| `--www` | 为域名重定向添加 www. 名称 |
| `--dns` | 为重定向域名创建 DNS 区域（默认：是） |

示例：

```sh
cpx domains redirect example.com /old https://example.com/new
cpx domains redirect example.com oldname.com https://example.com --keep-path
```

### cpx domains remove

```
cpx domains remove <site> <name>
```

移除子域名、附加域名或重定向

也称： `rm`

### cpx dns

```
cpx dns <command>
```

DNS 区域与记录

| 命令 | |
| --- | --- |
| [`zones`](#cpx-dns-zones) | 列出 DNS 区域 |
| [`records`](#cpx-dns-records) | 列出区域的记录 |
| [`add`](#cpx-dns-add) | 添加一条记录（名称：@ 表示区域本身） |
| [`delete`](#cpx-dns-delete) | 删除记录（其编号：cpx dns records） |

### cpx dns zones

```
cpx dns zones
```

列出 DNS 区域

也称： `list`, `ls`

### cpx dns records

```
cpx dns records <zone>
```

列出区域的记录

也称： `show`

### cpx dns add

```
cpx dns add <zone> <type> <name> <value> [options]
```

添加一条记录（名称：@ 表示区域本身）

| 选项 | |
| --- | --- |
| `--ttl <seconds>` | 记录的 TTL（默认：区域的） |
| `--priority <number>` | MX 与 SRV 优先级（默认：10） |

示例：

```sh
cpx dns add example.com A www 203.0.113.10
cpx dns add example.com MX @ mail.example.com --priority 10
cpx dns add example.com TXT @ "v=spf1 mx -all"
```

### cpx dns delete

```
cpx dns delete <zone> <record-no>
```

删除记录（其编号：cpx dns records）

也称： `rm`

### cpx ssl

```
cpx ssl <command>
```

站点的证书与 HTTPS

| 命令 | |
| --- | --- |
| [`list`](#cpx-ssl-list) | 列出站点的证书 |
| [`show`](#cpx-ssl-show) | 显示站点证书 |
| [`issue`](#cpx-ssl-issue) | 获取 Let's Encrypt 证书 |
| [`renew`](#cpx-ssl-renew) | 立即续期证书 |
| [`https`](#cpx-ssl-https) | 开启或关闭 HTTP 到 HTTPS 的重定向 |

### cpx ssl list

```
cpx ssl list
```

列出站点的证书

也称： `ls`

### cpx ssl show

```
cpx ssl show <site>
```

显示站点证书

### cpx ssl issue

```
cpx ssl issue <site> [options]
```

获取 Let's Encrypt 证书

| 选项 | |
| --- | --- |
| `--wildcard` | 同时适用于 *.domain（当 DNS 在本服务器上时） |
| `--only-domain` | 不含 www. 与附加域名 |
| `--wait` | 等待证书签发完成 |

### cpx ssl renew

```
cpx ssl renew <site> [options]
```

立即续期证书

| 选项 | |
| --- | --- |
| `--wait` | 等待证书续期完成 |

### cpx ssl https

```
cpx ssl https <site> on|off
```

开启或关闭 HTTP 到 HTTPS 的重定向

### cpx mail

```
cpx mail <command>
```

邮件域名、邮箱与转发器

| 命令 | |
| --- | --- |
| [`domains`](#cpx-mail-domains) | 列出已开启邮件的域名 |
| [`enable`](#cpx-mail-enable) | 为域名开启邮件（DNS 记录会自动写入） |
| [`list`](#cpx-mail-list) | 列出邮箱与转发器 |
| [`create`](#cpx-mail-create) | 创建邮箱 |
| [`password`](#cpx-mail-password) | 修改邮箱密码 |
| [`quota`](#cpx-mail-quota) | 修改邮箱配额（0 表示不限） |
| [`delete`](#cpx-mail-delete) | 删除邮箱 |
| [`forward`](#cpx-mail-forward) | 将地址转发到其他地址（*@domain：全局转发） |
| [`unforward`](#cpx-mail-unforward) | 删除转发器 |

### cpx mail domains

```
cpx mail domains
```

列出已开启邮件的域名

### cpx mail enable

```
cpx mail enable <domain>
```

为域名开启邮件（DNS 记录会自动写入）

### cpx mail list

```
cpx mail list <domain>
```

列出邮箱与转发器

也称： `ls`

### cpx mail create

```
cpx mail create <address> [options]
```

创建邮箱

也称： `add`

| 选项 | |
| --- | --- |
| `--password-stdin` | 从标准输入读取密码（不提供时面板生成强密码并只显示一次） |
| `--quota <MB>` | 配额（MB，默认：服务器的；0 表示不限） |

示例：

```sh
cpx mail create orders@example.com
printf '%s' "$PASSWORD" | cpx mail create info@example.com --password-stdin
```

### cpx mail password

```
cpx mail password <address> [options]
```

修改邮箱密码

| 选项 | |
| --- | --- |
| `--password-stdin` | 从标准输入读取密码（不提供时面板生成强密码并只显示一次） |

### cpx mail quota

```
cpx mail quota <address> <MB>
```

修改邮箱配额（0 表示不限）

### cpx mail delete

```
cpx mail delete <address>
```

删除邮箱

也称： `rm`

### cpx mail forward

```
cpx mail forward <address> <target>…
```

将地址转发到其他地址（*@domain：全局转发）

示例：

```sh
cpx mail forward sales@example.com alex@example.com jane@gmail.com
cpx mail forward '*@example.com' info@example.com
```

### cpx mail unforward

```
cpx mail unforward <address>
```

删除转发器

### cpx db

```
cpx db <command>
```

站点的数据库

也称： `databases`, `database`

| 命令 | |
| --- | --- |
| [`list`](#cpx-db-list) | 列出数据库 |
| [`create`](#cpx-db-create) | 创建数据库及其用户 |
| [`delete`](#cpx-db-delete) | 删除数据库（先备份） |

### cpx db list

```
cpx db list [options]
```

列出数据库

也称： `ls`

| 选项 | |
| --- | --- |
| `--site <site>` | 仅该站点的数据库 |

### cpx db create

```
cpx db create <site> <name> [options]
```

创建同名数据库与用户。名称会加上站点前缀（shop_）；不提供密码时面板会生成强密码并随连接信息只显示一次。

也称： `add`

| 选项 | |
| --- | --- |
| `--user <名称>` | 用户名（默认：数据库的） |
| `--no-user` | 不创建用户 |
| `--password-stdin` | 从标准输入读取用户密码 |
| `--access <all\|read>` | 用户权限（默认：全部） |
| `--server <mysql\|postgresql>` | 数据库服务器（默认：首个已安装的） |

示例：

```sh
cpx db create store.example.com shop
```

### cpx db delete

```
cpx db delete <name> [options]
```

删除数据库（先备份）

也称： `rm`

| 选项 | |
| --- | --- |
| `--no-backup` | 删除前不备份 |

### cpx backups

```
cpx backups <command>
```

备份与恢复

也称： `backup`

| 命令 | |
| --- | --- |
| [`list`](#cpx-backups-list) | 列出备份，最新的在前 |
| [`show`](#cpx-backups-show) | 显示备份内容 |
| [`create`](#cpx-backups-create) | 立即备份：备份站点或（管理员）整台服务器 |
| [`restore`](#cpx-backups-restore) | 从备份恢复站点 |

### cpx backups list

```
cpx backups list [options]
```

列出备份，最新的在前

也称： `ls`

| 选项 | |
| --- | --- |
| `--site <site>` | 仅该站点的备份 |
| `-n, --limit <number>` | 最多保留多少份备份（默认：20） |

### cpx backups show

```
cpx backups show <no>
```

显示备份内容

### cpx backups create

```
cpx backups create [site] [options]
```

立即备份：备份站点或（管理员）整台服务器

| 选项 | |
| --- | --- |
| `--wait` | 等待备份结束 |

### cpx backups restore

```
cpx backups restore <no> <site> [options]
```

从备份恢复站点。会先备份站点当前状态，因此恢复也可撤销。

| 选项 | |
| --- | --- |
| `--only <part>` | 仅这些：files、databases、mail、dns、certificates（逗号分隔） |
| `--no-safety` | 不先做安全备份 |
| `--wait` | 等待恢复结束 |

示例：

```sh
cpx backups restore 42 store.example.com --only files,databases --wait
```

## 服务器

### cpx services

```
cpx services <command>
```

服务器的服务（管理员）

也称： `service`

| 命令 | |
| --- | --- |
| [`list`](#cpx-services-list) | 列出服务 |
| [`status`](#cpx-services-status) | 显示服务状态 |
| [`start`](#cpx-services-start) | 启动服务 |
| [`stop`](#cpx-services-stop) | 停止服务 |
| [`restart`](#cpx-services-restart) | 测试配置并重启服务 |
| [`logs`](#cpx-services-logs) | 服务日志的最后几行 |

### cpx services list

```
cpx services list
```

列出服务

也称： `ls`

### cpx services status

```
cpx services status <service>
```

显示服务状态

也称： `show`

### cpx services start

```
cpx services start <service>
```

启动服务

### cpx services stop

```
cpx services stop <service>
```

停止服务

### cpx services restart

```
cpx services restart <service>
```

测试配置并重启服务

### cpx services logs

```
cpx services logs <service> [options]
```

服务日志的最后几行

| 选项 | |
| --- | --- |
| `-n, --lines <number>` | 显示多少行（默认：50） |

### cpx customers

```
cpx customers <command>
```

客户及其套餐（管理员）

也称： `customer`

| 命令 | |
| --- | --- |
| [`list`](#cpx-customers-list) | 列出客户 |
| [`show`](#cpx-customers-show) | 客户的站点与套餐用量 |
| [`suspend`](#cpx-customers-suspend) | 暂停客户（站点返回 503，邮件暂缓） |
| [`unsuspend`](#cpx-customers-unsuspend) | 解除暂停 |
| [`packages`](#cpx-customers-packages) | 列出套餐 |

### cpx customers list

```
cpx customers list
```

列出客户

也称： `ls`

### cpx customers show

```
cpx customers show <no>
```

客户的站点与套餐用量

### cpx customers suspend

```
cpx customers suspend <no> [options]
```

暂停客户（站点返回 503，邮件暂缓）

| 选项 | |
| --- | --- |
| `--reason <text>` | 客户看到的原因 |

### cpx customers unsuspend

```
cpx customers unsuspend <no>
```

解除暂停

### cpx customers packages

```
cpx customers packages
```

列出套餐

### cpx firewall

```
cpx firewall <command>
```

IP 封禁：重新放行被封禁的地址，解除国家/地区封禁

| 命令 | |
| --- | --- |
| [`countries`](#cpx-firewall-countries) | 国家/地区封禁 |
| [`unblock`](#cpx-firewall-unblock) | 解除所有封禁某 IP 地址的规则 |

### cpx firewall countries

```
cpx firewall countries <command>
```

国家/地区封禁

| 命令 | |
| --- | --- |
| [`off`](#cpx-firewall-countries-off) | 解除所有国家/地区封禁 |

### cpx firewall countries off

```
cpx firewall countries off
```

Lifts the block on every country blocked in Security -> IP blocks -> Countries. The scope (web sites only or the whole server) is kept for the next block; individually blocked addresses and allowed addresses are not changed.

Use it when you cannot reach the panel or the sites because your own country is blocked. It runs on the server itself as root; if SSH is closed too, connect from your provider's console.

示例：

```sh
sudo cpx firewall countries off
```

### cpx firewall unblock

```
cpx firewall unblock <address>
```

Lifts every block that keeps the address out: the address's own block, a blocked range that contains it, and Fail2ban bans. The lifted blocks show in the panel under Security -> IP blocks -> History.

Use it when you cannot enter the panel because your own address is blocked. It runs on the server itself as root; if SSH is closed too, connect from your provider's console.

示例：

```sh
sudo cpx firewall unblock 203.0.113.77
```

## Laravel

### cpx apps

```
cpx apps
```

列出你可访问的 Laravel 应用

### cpx deploy

```
cpx deploy [options]
```

从仓库部署应用：新版本安装在 releases/ 下，通过健康检查后上线；若失败，上一个版本继续在线。

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `--ref <branch\|tag\|commit>` | 要部署的分支、标签或提交（默认：应用的分支） |
| `--no-migrate` | 本次部署不执行迁移 |
| `--no-frontend` | 本次部署不构建前端（npm run build） |
| `--wait` | 显示输出直到结束；失败时以非零退出码退出 |
| `--timeout <duration>` | --wait 的最长等待时间（默认：60m） |

示例：

```sh
cpx deploy -a api.example.com --wait
CPX_URL=https://panel.example.com:8443 CPX_TOKEN=sfx_… cpx deploy --ref "$GITHUB_SHA" --wait
```

### cpx deployments

```
cpx deployments [options]
```

列出最近的部署

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `-n, --limit <number>` | 显示多少条部署记录（默认：10） |

### cpx rollback

```
cpx rollback [options]
```

回退到上一个版本

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `--to <否>` | 要回退到的部署编号（默认：上一个） |
| `--wait` | 显示输出直到结束；失败时以非零退出码退出 |
| `--timeout <duration>` | --wait 的最长等待时间（默认：60m） |

### cpx preview

```
cpx preview <command>
```

预览环境（<branch>.domain）

也称： `previews`

| 命令 | |
| --- | --- |
| [`create`](#cpx-preview-create) | 为分支打开预览环境 |
| [`delete`](#cpx-preview-delete) | 移除预览环境 |

### cpx preview create

```
cpx preview create <branch> [options]
```

为分支打开预览环境

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx preview delete

```
cpx preview delete <name> [options]
```

移除预览环境

也称： `rm`

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx env

```
cpx env [options]
```

查看并修改应用的 .env 文件。保存时会刷新 config:cache 并重启工作进程；面板会保留每个版本。

| 命令 | |
| --- | --- |
| [`list`](#cpx-env-list) | 列出密钥及其值（敏感内容已脱敏） |
| [`get`](#cpx-env-get) | 原样打印单个值 |
| [`set`](#cpx-env-set) | 修改或添加值 |
| [`unset`](#cpx-env-unset) | 删除密钥 |
| [`pull`](#cpx-env-pull) | 下载 .env 文件 |
| [`push`](#cpx-env-push) | 替换整个 .env 文件 |

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `--reveal` | 显示未脱敏的密码与密钥 |

### cpx env list

```
cpx env list [options]
```

列出密钥及其值（敏感内容已脱敏）

也称： `ls`

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `--reveal` | 显示未脱敏的密码与密钥 |

### cpx env get

```
cpx env get <KEY> [options]
```

原样打印单个值

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx env set

```
cpx env set <KEY=value>… [options]
```

修改或添加值

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

示例：

```sh
cpx env set APP_DEBUG=false MAIL_FROM_NAME="Cargo"
```

### cpx env unset

```
cpx env unset <KEY>… [options]
```

删除密钥

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx env pull

```
cpx env pull [options]
```

下载 .env 文件

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `-o, --output <文件>` | 写入的文件（默认：标准输出） |

### cpx env push

```
cpx env push <file> [options]
```

替换整个 .env 文件

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx artisan

```
cpx artisan <command>… [options]
```

以站点用户身份在应用目录中运行 artisan 并显示输出；退出码即该命令的退出码。cpx 的选项（-a）须放在命令之前。

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx composer

```
cpx composer <command>… [options]
```

以站点用户身份在应用目录中运行 composer 并显示输出；退出码即该命令的退出码。cpx 的选项（-a）须放在命令之前。

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx npm

```
cpx npm <command>… [options]
```

以站点用户身份在应用目录中运行 npm 并显示输出；退出码即该命令的退出码。cpx 的选项（-a）须放在命令之前。

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx queues

```
cpx queues [options]
```

队列工作进程与等待中的任务

也称： `queue`

| 命令 | |
| --- | --- |
| [`status`](#cpx-queues-status) | 显示工作进程与等待中的任务 |
| [`failed`](#cpx-queues-failed) | 列出失败的任务 |
| [`retry`](#cpx-queues-retry) | 将一个或全部失败任务重新入队 |
| [`restart`](#cpx-queues-restart) | 重启工作进程 |

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx queues status

```
cpx queues status [options]
```

显示工作进程与等待中的任务

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx queues failed

```
cpx queues failed [options]
```

列出失败的任务

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx queues retry

```
cpx queues retry [job-id] [options]
```

将一个或全部失败任务重新入队

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx queues restart

```
cpx queues restart [options]
```

重启工作进程

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx maintenance

```
cpx maintenance [options]
```

维护模式

也称： `down`

| 命令 | |
| --- | --- |
| [`status`](#cpx-maintenance-status) | 显示应用是否处于维护模式 |
| [`on`](#cpx-maintenance-on) | 开启维护模式 |
| [`off`](#cpx-maintenance-off) | 关闭维护模式 |

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx maintenance status

```
cpx maintenance status [options]
```

显示应用是否处于维护模式

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx maintenance on

```
cpx maintenance on [options]
```

开启维护模式

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `--mode <cpx\|custom\|app>` | Cpx 页面（默认）、自定义 HTML 或 php artisan down |
| `--allow <ip>` | 仍能访问站点的 IP 或网段（可多次） |
| `--secret <path>` | 绕过维护模式的秘密路径（默认：随机） |
| `--retry <seconds>` | Retry-After 头 |
| `--html-file <文件>` | --mode custom 所用的 HTML 文件 |

### cpx maintenance off

```
cpx maintenance off [options]
```

关闭维护模式

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |

### cpx logs

```
cpx logs [options]
```

应用的日志（storage/logs）

| 选项 | |
| --- | --- |
| `-a, --app <域名>` | Laravel 应用（CPX_APP；使用令牌时无需指定） |
| `--level <level>` | 该级别及以上：debug、info、warning、error、critical |
| `--file <文件>` | 日志文件（默认：最新的） |
| `--search <text>` | 包含此文本的 |
| `-n, --lines <number>` | 显示多少条记录（默认：50） |
| `-f, --follow` | 实时打印新出现的记录 |
| `--detail` | 同时打印错误详情（堆栈跟踪） |

示例：

```sh
cpx logs -a api.example.com --level error -n 20
cpx logs -f
```

## 其他

### cpx completion

```
cpx completion bash|zsh|fish
```

打印 shell 补全脚本。命令、选项以及站点、应用等名称都可用 Tab 补全。

示例：

```sh
source <(cpx completion bash)
cpx completion zsh > "${fpath[1]}/_cpx"
cpx completion fish > ~/.config/fish/completions/cpx.fish
```

### cpx version

```
cpx version
```

打印版本
