<!-- This file is generated: cd cli && go test ./internal/app -run TestReferenceIsCurrent -update -->

# 命令行参考

Cpx 命令行：站点、域名、DNS、SSL、邮件、数据库、备份、服务和 Laravel 应用程序。

首先登录到面板：cpx login panel.example.com:8443

每个命令还可以通过 `--help` 显示自身的帮助：`cpx sites create --help`。

## 全局选项

这些选项适用于所有命令。

| 选项 | |
| --- | --- |
| `--profile <name>` | 要使用的配置文件（默认：最后登录的；CPX_PROFILE） |
| `--json` | 以 JSON 形式打印输出 |
| `--lang <en>` | 语言（英语） |
| `--url <address>` | 面板地址（CPX_URL） |
| `--token <key>` | API 密钥或应用程序令牌（CPX_TOKEN） |
| `-y, --yes` | 不询问直接执行 |
| `--no-color` | 输出不带颜色（NO_COLOR） |
| `-h, --help` | 显示帮助 |

## 账户

### cpx login

```
cpx login [panel-address] [options]
```

登录到 Cpx 面板。浏览器中会打开一个批准页面；批准后，会为本计算机创建一个密钥，并列在账户安全下。

对于 CI 或脚本，使用 --token 传入 API 密钥，或传入应用程序“访问与 API”部分中的令牌。在服务器本机上以 root 身份运行时，--local 无需浏览器即可登录。

| 选项 | |
| --- | --- |
| `--local` | 在服务器上以 root 身份运行，不使用浏览器 |
| `--email <email>` | --local：密钥所代表的管理员（默认：第一个完全管理员） |
| `--read-only` | --local：只能读取的密钥 |
| `--fingerprint <sha256>` | 面板证书的预期 SHA-256 指纹 |
| `--no-browser` | 不打开浏览器；仅打印链接 |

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

为尚无管理员的面板创建一个一次性设置链接。打开该链接的人将创建第一个管理员账户，并继续进入设置向导。链接有效期为 24 小时；更新的链接会替换它。

install.sh 在安装结束时写入第一个链接。在服务器本机上以 root 身份运行。

示例：

```sh
sudo cpx setup-url
```

### cpx reset-password

```
cpx reset-password <email>
```

为管理员、客户或团队成员账户创建一次性密码重置链接。打开链接的人可设置新密码；登录时仍会要求两步验证。链接有效期为 60 分钟；更新的链接会替换它。

当面板无法发送邮件或邮件未送达时使用。在服务器本机上以 root 身份运行。

示例：

```sh
sudo cpx reset-password jane@example.com
```

### cpx change-email

```
cpx change-email <old-email> <new-email>
```

无需等待验证链接即可更改管理员、客户或团队成员账户的登录地址。通知接收者、Let's Encrypt 联系地址和客户记录也会迁移到新地址；待处理的地址更改会被取消。

当发送到新地址的验证邮件未送达时使用。在服务器本机上以 root 身份运行。

示例：

```sh
sudo cpx change-email jane@example.com jane@example.com
```

### cpx logout

```
cpx logout
```

退出该配置文件，并在面板上关闭其密钥

### cpx profile

```
cpx profile <command>
```

列出你已登录的面板并在它们之间切换

别名：`profiles`

| 命令 | |
| --- | --- |
| [`list`](#cpx-profile-list) | 列出配置文件 |
| [`use`](#cpx-profile-use) | 更改默认配置文件 |
| [`remove`](#cpx-profile-remove) | 删除配置文件并在面板上关闭其密钥 |

### cpx profile list

```
cpx profile list
```

列出配置文件

别名：`ls`

### cpx profile use

```
cpx profile use <name>
```

更改默认配置文件

### cpx profile remove

```
cpx profile remove <name>
```

删除配置文件并在面板上关闭其密钥

别名：`rm`

### cpx whoami

```
cpx whoami
```

显示你以谁的身份登录，以及在哪个面板上

### cpx status

```
cpx status
```

显示服务器状态以及需要注意的事项

### cpx fingerprint

```
cpx fingerprint [panel-address]
```

打印面板所显示证书的 SHA-256 指纹。在服务器上不带地址运行它，并与你的计算机在首次登录时显示的内容进行比较。

## 主机

### cpx sites

```
cpx sites <command>
```

列出、创建和删除站点

别名：`site`

| 命令 | |
| --- | --- |
| [`list`](#cpx-sites-list) | 列出站点 |
| [`show`](#cpx-sites-show) | 显示站点详情 |
| [`create`](#cpx-sites-create) | 创建新站点 |
| [`delete`](#cpx-sites-delete) | 删除站点及其文件、数据库和邮件 |

### cpx sites list

```
cpx sites list
```

列出站点

别名：`ls`

### cpx sites show

```
cpx sites show <site>
```

显示站点详情

### cpx sites create

```
cpx sites create <domain> [options]
```

创建新站点：系统用户、Web 文件夹、Web 服务器配置和 DNS 区域，与在面板中操作相同。

别名：`add`

| 选项 | |
| --- | --- |
| `--php <version>` | PHP 版本（默认：服务器的） |
| `--www` | www. 名称也可访问（默认：是；使用 --no-www 关闭） |
| `--prefer <bare\|www\|none>` | 首选地址：bare（不含 www，默认）、www，或 none（两者都可打开站点） |
| `--customer <id>` | 站点所属的客户（管理员） |
| `--account <name>` | 系统用户的名称（默认：取自域名） |
| `--wait` | 等待站点就绪 |

示例：

```sh
cpx sites create store.example.com --php 8.4 --wait
```

### cpx sites delete

```
cpx sites delete <site> [options]
```

删除站点及其文件、数据库和邮件

别名：`rm`

| 选项 | |
| --- | --- |
| `--keep-dns` | 保留 DNS 区域 |
| `--no-backup` | 跳过删除前创建的备份（仅管理员） |

### cpx domains

```
cpx domains <command>
```

子域名、附加域名和重定向

别名：`domain`

| 命令 | |
| --- | --- |
| [`list`](#cpx-domains-list) | 列出站点的其他名称 |
| [`add`](#cpx-domains-add) | 添加子域名（blog）或附加域名（example.net） |
| [`redirect`](#cpx-domains-redirect) | 将路径（/old）或域名重定向到另一个地址 |
| [`remove`](#cpx-domains-remove) | 移除子域名、附加域名或重定向 |

### cpx domains list

```
cpx domains list <site>
```

列出站点的其他名称

别名：`ls`

### cpx domains add

```
cpx domains add <site> <name> [options]
```

为站点添加名称。不含点的名称或位于站点下的名称（blog、blog.example.com）是拥有自己文件夹的子域名；另一个域名（example.net）是打开同一站点的附加域名。DNS 和 Let's Encrypt 会为你设置好。

| 选项 | |
| --- | --- |
| `--root <folder>` | 子域名的文件夹，相对于站点的文件夹（默认：subdomains/<name>） |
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

将路径（/old）或域名重定向到另一个地址

| 选项 | |
| --- | --- |
| `--code <301\|302>` | 重定向代码（默认：301） |
| `--keep-path` | 在域名重定向中保留路径 |
| `--www` | 在域名重定向中添加 www. 名称 |
| `--dns` | 为被重定向的域名创建 DNS 区域（默认：是） |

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

别名：`rm`

### cpx dns

```
cpx dns <command>
```

DNS 区域和记录

| 命令 | |
| --- | --- |
| [`zones`](#cpx-dns-zones) | 列出 DNS 区域 |
| [`records`](#cpx-dns-records) | 列出区域的记录 |
| [`add`](#cpx-dns-add) | 添加记录（名称：@ 表示区域本身） |
| [`delete`](#cpx-dns-delete) | 删除记录（其编号：cpx dns records） |

### cpx dns zones

```
cpx dns zones
```

列出 DNS 区域

别名：`list`、`ls`

### cpx dns records

```
cpx dns records <zone>
```

列出区域的记录

别名：`show`

### cpx dns add

```
cpx dns add <zone> <type> <name> <value> [options]
```

添加记录（名称：@ 表示区域本身）

| 选项 | |
| --- | --- |
| `--ttl <seconds>` | 记录的 TTL（默认：区域的值） |
| `--priority <number>` | MX 和 SRV 优先级（默认：10） |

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

别名：`rm`

### cpx ssl

```
cpx ssl <command>
```

站点的证书和 HTTPS

| 命令 | |
| --- | --- |
| [`list`](#cpx-ssl-list) | 列出站点的证书 |
| [`show`](#cpx-ssl-show) | 显示站点的证书 |
| [`issue`](#cpx-ssl-issue) | 获取 Let's Encrypt 证书 |
| [`renew`](#cpx-ssl-renew) | 立即续订证书 |
| [`https`](#cpx-ssl-https) | 开启或关闭将 HTTP 请求重定向到 HTTPS |

### cpx ssl list

```
cpx ssl list
```

列出站点的证书

别名：`ls`

### cpx ssl show

```
cpx ssl show <site>
```

显示站点的证书

### cpx ssl issue

```
cpx ssl issue <site> [options]
```

获取 Let's Encrypt 证书

| 选项 | |
| --- | --- |
| `--wildcard` | 也用于 *.domain（当 DNS 位于此服务器上时） |
| `--only-domain` | 不包含 www. 和附加域名 |
| `--wait` | 等待证书签发完成 |

### cpx ssl renew

```
cpx ssl renew <site> [options]
```

立即续订证书

| 选项 | |
| --- | --- |
| `--wait` | 等待证书续订完成 |

### cpx ssl https

```
cpx ssl https <site> on|off
```

开启或关闭将 HTTP 请求重定向到 HTTPS

### cpx mail

```
cpx mail <command>
```

邮件域名、邮箱和转发

| 命令 | |
| --- | --- |
| [`domains`](#cpx-mail-domains) | 列出已开启邮件的域名 |
| [`enable`](#cpx-mail-enable) | 为域名开启邮件（DNS 记录会为你写入） |
| [`list`](#cpx-mail-list) | 列出邮箱和转发 |
| [`create`](#cpx-mail-create) | 创建邮箱 |
| [`password`](#cpx-mail-password) | 更改邮箱的密码 |
| [`quota`](#cpx-mail-quota) | 更改邮箱的配额（0 表示不限制） |
| [`delete`](#cpx-mail-delete) | 删除邮箱 |
| [`forward`](#cpx-mail-forward) | 将某个地址转发到其他地址（*@domain：全收） |
| [`unforward`](#cpx-mail-unforward) | 删除转发 |

### cpx mail domains

```
cpx mail domains
```

列出已开启邮件的域名

### cpx mail enable

```
cpx mail enable <domain>
```

为域名开启邮件（DNS 记录会为你写入）

### cpx mail list

```
cpx mail list <domain>
```

列出邮箱和转发

别名：`ls`

### cpx mail create

```
cpx mail create <address> [options]
```

创建邮箱

别名：`add`

| 选项 | |
| --- | --- |
| `--password-stdin` | 从标准输入读取密码（不使用它时，面板会生成一个强密码并只显示一次） |
| `--quota <MB>` | 配额，单位为 MB（默认：服务器的值；0 表示不限制） |

示例：

```sh
cpx mail create orders@example.com
printf '%s' "$PASSWORD" | cpx mail create info@example.com --password-stdin
```

### cpx mail password

```
cpx mail password <address> [options]
```

更改邮箱的密码

| 选项 | |
| --- | --- |
| `--password-stdin` | 从标准输入读取密码（不使用它时，面板会生成一个强密码并只显示一次） |

### cpx mail quota

```
cpx mail quota <address> <MB>
```

更改邮箱的配额（0 表示不限制）

### cpx mail delete

```
cpx mail delete <address>
```

删除邮箱

别名：`rm`

### cpx mail forward

```
cpx mail forward <address> <target>…
```

将某个地址转发到其他地址（*@domain：全收）

示例：

```sh
cpx mail forward sales@example.com ali@example.com jane@gmail.com
cpx mail forward '*@example.com' info@example.com
```

### cpx mail unforward

```
cpx mail unforward <address>
```

删除转发

### cpx db

```
cpx db <command>
```

站点的数据库

别名：`databases`、`database`

| 命令 | |
| --- | --- |
| [`list`](#cpx-db-list) | 列出数据库 |
| [`create`](#cpx-db-create) | 创建数据库及其用户 |
| [`delete`](#cpx-db-delete) | 删除数据库（先进行备份） |

### cpx db list

```
cpx db list [options]
```

列出数据库

别名：`ls`

| 选项 | |
| --- | --- |
| `--site <site>` | 仅此站点的数据库 |

### cpx db create

```
cpx db create <site> <name> [options]
```

创建数据库以及同名的用户。名称前会加上站点的前缀（shop_）；没有提供密码时，面板会生成一个强密码，并连同连接详情只显示一次。

别名：`add`

| 选项 | |
| --- | --- |
| `--user <name>` | 用户的名称（默认：与数据库相同） |
| `--no-user` | 不创建用户 |
| `--password-stdin` | 从标准输入读取用户密码 |
| `--access <all\|read>` | 用户的访问权限（默认：all） |
| `--server <mysql\|postgresql>` | 数据库服务器（默认：第一个安装的） |

示例：

```sh
cpx db create store.example.com shop
```

### cpx db delete

```
cpx db delete <name> [options]
```

删除数据库（先进行备份）

别名：`rm`

| 选项 | |
| --- | --- |
| `--no-backup` | 删除前不创建备份 |

### cpx backups

```
cpx backups <command>
```

备份和恢复

别名：`backup`

| 命令 | |
| --- | --- |
| [`list`](#cpx-backups-list) | 列出备份，最新的在前 |
| [`show`](#cpx-backups-show) | 显示备份中包含的内容 |
| [`create`](#cpx-backups-create) | 立即创建备份：某个站点的，或（管理员）整个服务器的 |
| [`restore`](#cpx-backups-restore) | 从备份恢复站点 |

### cpx backups list

```
cpx backups list [options]
```

列出备份，最新的在前

别名：`ls`

| 选项 | |
| --- | --- |
| `--site <site>` | 仅包含此站点的备份 |
| `-n, --limit <number>` | 最多多少个备份（默认：20） |

### cpx backups show

```
cpx backups show <no>
```

显示备份中包含的内容

### cpx backups create

```
cpx backups create [site] [options]
```

立即创建备份：某个站点的，或（管理员）整个服务器的

| 选项 | |
| --- | --- |
| `--wait` | 等待备份结束 |

### cpx backups restore

```
cpx backups restore <no> <site> [options]
```

从备份恢复站点。当前的站点状态会先被备份，因此该恢复也可以撤销。

| 选项 | |
| --- | --- |
| `--only <part>` | 仅这些部分：files、databases、mail、dns、certificates（逗号分隔） |
| `--no-safety` | 不先创建安全备份 |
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

别名：`service`

| 命令 | |
| --- | --- |
| [`list`](#cpx-services-list) | 列出服务 |
| [`status`](#cpx-services-status) | 显示服务的状态 |
| [`start`](#cpx-services-start) | 启动服务 |
| [`stop`](#cpx-services-stop) | 停止服务 |
| [`restart`](#cpx-services-restart) | 测试配置并重启服务 |
| [`logs`](#cpx-services-logs) | 服务日志的最后几行 |

### cpx services list

```
cpx services list
```

列出服务

别名：`ls`

### cpx services status

```
cpx services status <service>
```

显示服务的状态

别名：`show`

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
| `-n, --lines <number>` | 多少行（默认：50） |

### cpx customers

```
cpx customers <command>
```

客户及其套餐（管理员）

别名：`customer`

| 命令 | |
| --- | --- |
| [`list`](#cpx-customers-list) | 列出客户 |
| [`show`](#cpx-customers-show) | 客户的站点和套餐使用情况 |
| [`suspend`](#cpx-customers-suspend) | 暂停客户（站点返回 503，邮件被暂存） |
| [`unsuspend`](#cpx-customers-unsuspend) | 解除暂停 |
| [`packages`](#cpx-customers-packages) | 列出套餐 |

### cpx customers list

```
cpx customers list
```

列出客户

别名：`ls`

### cpx customers show

```
cpx customers show <no>
```

客户的站点和套餐使用情况

### cpx customers suspend

```
cpx customers suspend <no> [options]
```

暂停客户（站点返回 503，邮件被暂存）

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

IP 封禁：让被拦截的地址重新进入，解除国家/地区封禁

| 命令 | |
| --- | --- |
| [`countries`](#cpx-firewall-countries) | 国家/地区封禁 |
| [`unblock`](#cpx-firewall-unblock) | 解除所有阻止某个 IP 地址进入的封禁 |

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

解除在 安全 -> IP 封禁 -> 国家/地区 中被封禁的每个国家/地区的封禁。作用范围（仅网站或整个服务器）会保留供下次封禁使用；单独封禁的地址和允许的地址不会被更改。

当因你所在的国家/地区被封禁而无法访问面板或站点时使用。它在服务器本机上以 root 身份运行；如果 SSH 也被关闭，请从你的服务商控制台连接。

示例：

```sh
sudo cpx firewall countries off
```

### cpx firewall unblock

```
cpx firewall unblock <address>
```

解除所有阻止该地址进入的封禁：该地址自身的封禁、包含它的被封禁范围，以及 Fail2ban 封禁。被解除的封禁会显示在面板的 安全 -> IP 封禁 -> 历史 下。

当因你自己的地址被封禁而无法进入面板时使用。它在服务器本机上以 root 身份运行；如果 SSH 也被关闭，请从你的服务商控制台连接。

示例：

```sh
sudo cpx firewall unblock 203.0.113.77
```

## Laravel

### cpx apps

```
cpx apps
```

列出你可以访问的 Laravel 应用程序

### cpx deploy

```
cpx deploy [options]
```

从仓库部署应用程序：新版本安装在 releases/ 下，通过健康检查后上线；如果失败，上一个版本保持在线。

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `--ref <branch\|tag\|commit>` | 要部署的分支、标签或提交（默认：应用程序的分支） |
| `--no-migrate` | 本次部署不运行迁移 |
| `--no-frontend` | 本次部署不构建前端（npm run build） |
| `--wait` | 显示输出直到结束；失败时以非零状态退出 |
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

列出最新的部署

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `-n, --limit <number>` | 显示多少个部署（默认：10） |

### cpx rollback

```
cpx rollback [options]
```

回退到上一个版本

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `--to <no>` | 要回退到的部署编号（默认：前一个） |
| `--wait` | 显示输出直到结束；失败时以非零状态退出 |
| `--timeout <duration>` | --wait 的最长等待时间（默认：60m） |

### cpx preview

```
cpx preview <command>
```

预览环境（<branch>.domain）

别名：`previews`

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
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx preview delete

```
cpx preview delete <name> [options]
```

移除预览环境

别名：`rm`

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx env

```
cpx env [options]
```

显示和更改应用程序的 .env 文件。保存时会刷新 config:cache 并重启工作进程；面板保留每个版本。

| 命令 | |
| --- | --- |
| [`list`](#cpx-env-list) | 列出键及其值（机密被遮蔽） |
| [`get`](#cpx-env-get) | 按原样打印一个值 |
| [`set`](#cpx-env-set) | 更改或添加值 |
| [`unset`](#cpx-env-unset) | 删除键 |
| [`pull`](#cpx-env-pull) | 下载 .env 文件 |
| [`push`](#cpx-env-push) | 替换整个 .env 文件 |

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `--reveal` | 不遮蔽地显示密码和密钥 |

### cpx env list

```
cpx env list [options]
```

列出键及其值（机密被遮蔽）

别名：`ls`

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `--reveal` | 不遮蔽地显示密码和密钥 |

### cpx env get

```
cpx env get <KEY> [options]
```

按原样打印一个值

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx env set

```
cpx env set <KEY=value>… [options]
```

更改或添加值

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

示例：

```sh
cpx env set APP_DEBUG=false MAIL_FROM_NAME="Shipping"
```

### cpx env unset

```
cpx env unset <KEY>… [options]
```

删除键

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx env pull

```
cpx env pull [options]
```

下载 .env 文件

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `-o, --output <file>` | 要写入的文件（默认：标准输出） |

### cpx env push

```
cpx env push <file> [options]
```

替换整个 .env 文件

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx artisan

```
cpx artisan <command>… [options]
```

以站点用户的身份在应用程序文件夹中运行 artisan 并显示其输出；退出码为命令的退出码。cpx 的选项（-a）放在命令之前。

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx composer

```
cpx composer <command>… [options]
```

以站点用户的身份在应用程序文件夹中运行 composer 并显示其输出；退出码为命令的退出码。cpx 的选项（-a）放在命令之前。

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx npm

```
cpx npm <command>… [options]
```

以站点用户的身份在应用程序文件夹中运行 npm 并显示其输出；退出码为命令的退出码。cpx 的选项（-a）放在命令之前。

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx queues

```
cpx queues [options]
```

队列工作进程和等待中的作业

别名：`queue`

| 命令 | |
| --- | --- |
| [`status`](#cpx-queues-status) | 显示工作进程和等待中的作业 |
| [`failed`](#cpx-queues-failed) | 列出失败的作业 |
| [`retry`](#cpx-queues-retry) | 再次排队一个或全部失败的作业 |
| [`restart`](#cpx-queues-restart) | 重启工作进程 |

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx queues status

```
cpx queues status [options]
```

显示工作进程和等待中的作业

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx queues failed

```
cpx queues failed [options]
```

列出失败的作业

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx queues retry

```
cpx queues retry [job-id] [options]
```

再次排队一个或全部失败的作业

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx queues restart

```
cpx queues restart [options]
```

重启工作进程

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx maintenance

```
cpx maintenance [options]
```

维护模式

别名：`down`

| 命令 | |
| --- | --- |
| [`status`](#cpx-maintenance-status) | 显示应用程序是否处于维护模式 |
| [`on`](#cpx-maintenance-on) | 开启维护模式 |
| [`off`](#cpx-maintenance-off) | 关闭维护模式 |

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx maintenance status

```
cpx maintenance status [options]
```

显示应用程序是否处于维护模式

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx maintenance on

```
cpx maintenance on [options]
```

开启维护模式

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `--mode <cpx\|custom\|app>` | Cpx 的页面（默认）、你自己的 HTML 或 php artisan down |
| `--allow <ip>` | 仍可看到站点的 IP 或网络（可多次使用） |
| `--secret <path>` | 绕过维护的机密路径（默认：随机） |
| `--retry <seconds>` | Retry-After 头 |
| `--html-file <file>` | 用于 --mode custom 的 HTML 文件 |

### cpx maintenance off

```
cpx maintenance off [options]
```

关闭维护模式

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |

### cpx logs

```
cpx logs [options]
```

应用程序的日志（storage/logs）

| 选项 | |
| --- | --- |
| `-a, --app <domain>` | Laravel 应用程序（CPX_APP；使用令牌时不需要） |
| `--level <level>` | 此级别及以上：debug、info、warning、error、critical |
| `--file <file>` | 日志文件（默认：最新的） |
| `--search <text>` | 包含此文本的条目 |
| `-n, --lines <number>` | 多少条条目（默认：50） |
| `-f, --follow` | 随新条目出现实时打印 |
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

打印 shell 补全脚本。命令、选项以及站点和应用程序等名称可通过 Tab 补全。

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
