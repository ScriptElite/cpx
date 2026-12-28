# Cpx 完整指南：安装 · 使用 · API

> 本文档把 Cpx 的安装、日常使用、命令行与 REST API 汇总在一处，便于从头到尾通读。
> 各主题的深入说明见 [文档首页](README.md) 中对应的细分文档。

- [1. 概述](#1-概述)
- [2. 安装](#2-安装)
- [3. 使用面板](#3-使用面板)
- [4. 命令行 cpx](#4-命令行-cpx)
- [5. REST API](#5-rest-api)
- [6. 故障排查](#6-故障排查)
- [7. 相关文档](#7-相关文档)

---

## 1. 概述

Cpx 是面向 **Ubuntu Server 24.04 / 26.04 LTS、Debian 12 / 13（或更新版本）** 的开源主机控制面板，把站点、DNS、邮件、数据库、SSL、备份、监控和零停机部署放进一个面板，并为 **Laravel** 应用提供一等公民级的工具链。永久免费，无授权费用，不限站点数量。

**核心特性**

- 站点：Nginx / PHP-FPM、多 PHP 版本、SFTP、子域名、别名、重定向、计划任务、访问统计与日志。
- DNS：自带 PowerDNS 权威服务器，可视化管理记录，支持二级 DNS。
- 邮件：Postfix + Dovecot + Rspamd，域名邮箱、转发、全收、Webmail。
- 数据库：MySQL / MariaDB / PostgreSQL，自动备份，phpMyAdmin / Adminer。
- SSL：Let's Encrypt 自动签发与续期，通配符证书，HTTPS 重定向。
- 备份：整机与单站备份，本地 + S3 / SFTP 远程目标，按需恢复。
- 安全：防火墙、WAF、国家/IP 封禁、恶意扫描、SSH 与登录安全、审计日志。
- Laravel：Git 部署、预览环境、`.env` 管理、队列、计划任务、维护模式、Tinker、日志。
- Cpx AI：基于 Claude 的运维助手，可诊断与执行操作。
- 多租户：客户与套餐、资源限额、独立系统用户与 PHP-FPM 池。

**技术栈**：面板基于 Laravel + Livewire；Agent 与 CLI 用 Go 编写；客户站点使用 Nginx、PHP-FPM、PowerDNS、Postfix/Dovecot、PostgreSQL/MySQL。面板自身运行在独立的 PHP 8.5、PostgreSQL 集群（端口 5433）与 Web 服务 `cpx-web` 上，与客户站点隔离。

---

## 2. 安装

### 2.1 系统要求

- 一台**全新**的服务器，运行 **Ubuntu Server 24.04 / 26.04 LTS 或 Debian 12 / 13**（或更新版本），amd64 或 arm64。
  Cpx 会自行配置 Nginx、PHP-FPM、PowerDNS、Postfix 等，且不会接管并非由它写入的配置；请不要与其他控制面板并存，也不要装在已托管站点的服务器上。
- 通过 SSH 的 **root** 访问权限。
- 一个公共 IPv4，以及服务器主机名（如 `server.example.com`）并带指向它的 A 记录（面板与邮件证书需要该名称可解析）。
- 若要用 Cpx 为域名解析 DNS，需在域名注册商处注册 `ns1` / `ns2` 两个名称服务器作为指向服务器的 glue 记录。

内存：2 GB 可满足带邮件与数据库的小型服务器；带队列与前端构建的 Laravel 应用建议 4 GB 或更多。

### 2.2 一键安装

```sh
curl -fsSL https://github.com/ScriptElite/cpx/releases/latest/download/install.sh -o install.sh
sudo bash install.sh
```

安装程序会先列出将执行的操作并询问确认（`-y` 跳过）。它会：

1. 检查操作系统与架构；
2. 下载最新发行版并校验 `SHA256SUMS`；
3. 安装面板自有的 PHP 8.5、位于端口 5433 的 PostgreSQL 集群 `cpx`、以及 Web 服务 `cpx-web`，与客户站点组件隔离；
4. 把 `cpx-agent` 安装为 systemd 服务，并安装 `cpx` 命令行；
5. 用自签名证书在 `https://<主机名>:8443` 启动面板；
6. 为客户站点安装默认组件：Nginx、PHP 8.4、Composer、Node.js 24、Fail2ban（`--no-components` 可跳过）；
7. 打印一次性设置链接（见下文）。

全部输出同时写入 `/var/log/cpx/install.log`。

> 安装结束时会打印主机名、内网 IP、外网 IP 及对应的安装链接，按需选择可访问的地址打开。

### 2.3 安装选项

| 选项 | 说明 |
|------|------|
| `--admin-email E` | 立即用此邮箱创建管理员并在末尾打印密码（自动化安装）；设置向导仍会在首次登录时打开。 |
| `--admin-name N` | 管理员名称。 |
| `--hostname H` | 面板地址，默认取服务器 FQDN。 |
| `--lang zh\|en` | 面板与安装程序默认语言，默认中文；设置页可随时切换。 |
| `--version V` | 安装指定版本而非最新版。 |
| `--channel stable\|beta` | `beta` 会纳入预发行版。 |
| `--no-components` | 暂不为站点安装 Nginx / PHP 8.4 / Composer / Node.js / Fail2ban。 |
| `--source URL` | 发行版列表来源（GitHub API 地址，用于 fork 或镜像）。 |
| `-y` / `--yes` | 开始前不询问。 |

### 2.4 端口与防火墙

在云厂商的安全组/防火墙中放行：

| 端口 | 用途 |
|------|------|
| 22 | SSH 与 SFTP 账户 |
| 80、443 | 站点，以及 Let's Encrypt HTTP 质询 |
| 8443 | 面板、phpMyAdmin、Adminer |
| 53（TCP+UDP） | DNS（安装 DNS 服务器后） |
| 25、465、587、110、995、143、993 | 邮件（SMTP/POP3/IMAP，安装邮件服务器后） |

Cpx 自带防火墙（**安全 → 防火墙**），默认关闭；开启后会自动放行已安装服务所需端口，且不会切断你当前到面板的连接。

### 2.5 首次设置

安装程序结束时给出一次性链接：

```
https://203.0.113.10:8443/install/Xk9…
```

在浏览器打开（接受自签名证书警告），选择面板语言、填写姓名、邮箱与至少 12 位的密码，创建首个管理员并进入**设置向导**。链接仅一次有效、24 小时内有效；使用前无人可登录。仅 root 可在服务器上重新生成：

```sh
sudo cpx setup-url
```

新链接会使旧链接失效；一旦存在管理员，该命令将拒绝执行。

**设置向导**（可点“稍后”留待以后，随时从 设置 → 设置向导 重跑）：

1. **服务器**：FQDN（同时请在厂商处把 IP 的 PTR 记录设为该名称，利于邮件）、DNS 用的 IPv4/IPv6、时区、服务器语言。
2. **名称服务器**：自己的域名及 `ns1`/`ns2` 与各自 IP；安装 DNS 服务器并创建域名区域。按向导提示在注册商处注册 glue 记录并把它们设为域名的 NS。
3. **面板地址**：在服务器自身名称（默认）、单独名称（如 `admin.example.com`）或仅 IP+端口上打开面板。用名称会自动申请 Let's Encrypt 证书（每小时重试直至解析生效）。
4. **通知**：问题邮件发往何处；若服务器暂不能发信会给出指引。
5. **防火墙**：开启 Cpx 防火墙并放行所需端口。
6. **默认值**：新站点的 Web 服务器与 PHP 版本、更新通道（稳定/测试）。更新不会自动安装。
7. **备份**：每日整机备份时间，并提醒添加远程目标（S3 或 SFTP）。

### 2.6 忘记密码与账户恢复

登录页的 **忘记密码？** 会把一次性链接邮件到账户地址：仅一次有效、60 分钟、仅最新一个有效；同一地址每分钟最多 1 个、每小时最多 5 个；无论地址是否有账户，页面回复相同。设置新密码会让该账户在所有位置登出并邮件通知；已开启两步验证的，下次登录仍需验证。请求与重置写入审计日志。

面板无法发信时，在服务器上以 root 执行：

```sh
sudo cpx reset-password jane@example.com          # 生成重置链接，不发邮件
sudo cpx change-email jane@example.com jane@example.org  # 立即更改登录邮箱
```

Cpx 不使用服务器 root 密码登录：PHP 从不以 root 运行，root 密码不经过浏览器，设置链接在仅允许 SSH 密钥的服务器上同样可用。

### 2.7 文件位置与服务

| 路径 | 说明 |
|------|------|
| `/opt/cpx/releases/<version>/` | 已安装发行版：`panel/`、`bin/cpx-agent`、`bin/cpx` |
| `/opt/cpx/current` | 指向当前运行发行版的符号链接 |
| `/etc/cpx/panel.env` | 面板设置（`APP_KEY`、数据库密码），仅 root 与 `cpx` 组可读 |
| `/etc/cpx/` | Agent 状态：DNS、邮件、防火墙、cron、限额 |
| `/var/lib/cpx/panel/storage` | 面板存储与日志 |
| `/var/lib/cpx/backups/` | 本地备份与导入目录 |
| `/var/log/cpx/` | 安装/更新日志、站点 Web 服务器日志 |
| `/home/<user>/web/<domain>/` | 站点文件 |

服务：`cpx-agent`、`cpx-web`、`cpx-php`、`postgresql@18-cpx`（面板数据库，数字为 PostgreSQL 版本）、`cpx-panel-queue`、`cpx-panel-backups`、`cpx-panel-scheduler`。服务页把它们与客户服务分开列出，避免误停。

### 2.8 更新

**设置 → 更新** 每天 04:30 检查新发行版；按下 **更新** 时，面板会先自备份、在旧版旁安装新版、迁移并健康检查；若检查失败，自动回滚旧版及其数据库。详见 [更新](admin/updates.md)。

---

## 3. 使用面板

完成向导后，建议按以下顺序上手：

1. **开启两步验证**：右上角你的名称 → 账户安全。
2. **（可选）安装邮件服务器**：邮件 → 邮件设置，填写邮件服务器名（如 `mail.example.com`）后安装。
3. **安装数据库服务器**：数据库 → 数据库服务器；默认 MySQL，可换 MariaDB 或并行运行 PostgreSQL。
4. **添加第一个站点**：见下文。
5. **（可选）Cpx AI**：Cpx AI → 设置，填入你的 Claude API 密钥。

### 3.1 登录与账户安全

- 面板地址：`https://<主机名或 IP>:8443`。
- 账户安全页可开启 **两步验证（TOTP）**、管理 SSH 密钥、查看与吊销登录会话与 CLI 密钥。
- 支持多管理员与只读管理员；客户通过邀请链接注册，受套餐限额约束。

### 3.2 添加站点

**站点 → 添加站点**：填写域名，选择 PHP 版本、是否带 `www`、首选主机（`bare` 不含 www / `www` / `none` 两者均可）、归属客户与系统用户。Cpx 会自动创建系统用户、PHP-FPM 池、Web 服务器配置、DNS 区域，并在域名指向服务器后立即签发证书。返回 `202` 表示站点正在后台准备。

站点页提供：文件管理（含 SFTP/SSH）、PHP 版本与设置、域名/子域名/别名/重定向、计划任务（cron）、访问统计与错误日志、保护目录、Git 部署、Laravel 工具、应用模板安装（WordPress 等）。

### 3.3 域名与 DNS

- 在 **站点 → 域名** 中添加子域名、别名与重定向（301/302，可保留路径）。
- 若使用 Cpx 的 DNS：**DNS → 区域** 管理 A/AAAA/CNAME/MX/TXT/NS/SRV/CAA 记录，TTL 范围 60–604800。
- 在域名注册商处把名称服务器指向 Cpx 生成的 `ns1`/`ns2`（glue 记录），解析即由面板接管。

### 3.4 SSL 证书

- **站点 → SSL**：签发单域名或通配符证书、手动续期、配置 HTTPS 重定向。
- Let's Encrypt 证书在域名解析生效后自动签发，到期前自动续期；失败会重试并通知。

### 3.5 邮件

- **邮件 → 邮件设置** 安装邮件服务器后，在 **邮件 → 域名** 为域名开启邮件。
- 创建邮箱（可自动生成密码，仅显示一次）、设置配额、配置转发器（含 `*` 全收）。
- 提供 Webmail、SPF/DKIM/DMARC 一键配置提示、Rspamd 反垃圾。

### 3.6 数据库

- **数据库 → 数据库** 创建 MySQL/MariaDB/PostgreSQL 数据库与用户，可设访问权限（`all`/`readwrite`/`readonly`），密码可自动生成。
- 删除数据库前会自动转储并保留 30 天。
- 内置 phpMyAdmin 与 Adminer（在 `:8443` 下）。

### 3.7 PHP 与服务管理

- **站点 → PHP** 可切换 PHP 版本、调整 FPM 参数与扩展、修改 `php.ini` 指令、查看慢日志。
- **服务** 页查看并启停/重启 Nginx、PHP-FPM、MySQL、Redis、Fail2ban 等客户服务，查看日志；面板自身服务单独列出。

### 3.8 Laravel 工具链

**Laravel** 区域为每个应用提供：

- **Git 部署**：连接仓库（GitHub/GitLab/自定义），推送触发部署或手动部署指定 ref；零停机切换。
- **预览环境**：为分支创建临时预览域名。
- **`.env`**：在线编辑、拉取/推送、按版本历史回滚。
- **命令**：`artisan` / `composer` / `npm` / `pnpm` / `yarn` / `bun` 在线运行。
- **队列与计划任务**：管理 Horizon/队列 worker、重试失败任务、调度命令。
- **维护模式**：`cpx` / `custom` / `app` 模式，可设允许 IP 与密钥。
- **日志与 Tinker**：在线查看日志、执行 Tinker。
- 应用令牌（`sfx_…`）：**部署**令牌可部署与管理预览；**开发者**令牌还可操作 `.env`、命令、队列、维护与日志。

从 CI 部署示例见 [第 5 节](#55-示例从-ci-部署) 与 [Laravel 文档](laravel.md)。

### 3.9 备份

- **备份 → 创建备份**：备份整个服务器或单个站点（文件、数据库、邮件、DNS、证书）。
- **备份目标**：添加 S3 或 SFTP 远程目标，定时异地备份。
- **恢复**：选择备份与恢复部件（`files`/`databases`/`mail`/`dns`/`certificates`），可先备份当前状态再恢复（安全网，默认开启）。

### 3.10 监控与 Cpx AI

- **监控**页实时展示 CPU/内存/磁盘/网络/负载、服务状态、站点流量与宕机检测、PHP-FPM 与数据库指标。
- **Cpx AI**：用自然语言诊断问题、执行操作（如清队列、重启服务、查看日志），所有操作可审计。

### 3.11 安全

- **防火墙**：管理端口、IP 黑白名单、按国家封禁（geoblock）。
- **WAF**：Web 应用防火墙规则与排除项。
- **扫描**：恶意文件扫描、SSH 配置审计、安全修复建议。
- **登录安全**：两步验证、IP 允许列表、会话管理、审计日志（设置 → 活动日志）。

### 3.12 客户与套餐

- **套餐**定义站点数、磁盘、流量、数据库、邮箱、DNS、备份、shell 等限额。
- **客户**：创建/暂停/恢复，查看相对套餐的用量；客户拥有独立系统用户与 PHP-FPM 池，彼此隔离。

### 3.13 设置

**设置** 中可配置：常规（面板地址/端口、语言、时区）、名称服务器、通知（SMTP）、管理员、API 密钥、活动日志、更新通道与备份策略。

各领域的详细操作见 [管理员指南](README.md#administrator-guide)。

---

## 4. 命令行 cpx

`cpx` 命令行由安装程序放入 `/usr/local/bin`，与面板 REST API 同源，适合脚本化与 CI。

### 4.1 登录

```sh
cpx login panel.example.com:8443          # 浏览器中批准
cpx login https://panel.example.com:8443 --token sfx_…   # CI/脚本用 API 密钥或应用令牌
sudo cpx login --local                     # 服务器本机 root，无需浏览器
```

- `--local`：在服务器上以 root 运行，不打开浏览器；`--email` 指定代表的管理员，`--read-only` 生成只读密钥。
- 登录后密钥列在 账户安全 下，有效期 365 天。
- `cpx logout` 退出当前配置文件并吊销其密钥；`cpx profile list/use/remove` 管理多面板。

本机无需浏览器即可操作：

```sh
sudo cpx login --local
cpx sites list
```

### 4.2 全局选项

| 选项 | 说明 |
|------|------|
| `--profile <name>` | 使用的配置文件（默认最后登录的；`CPX_PROFILE`） |
| `--json` | 以 JSON 打印输出 |
| `--lang <en>` | 语言（默认中文；`LANG`/`CPX_LANG` 环境变量亦可） |
| `--url <address>` | 面板地址（`CPX_URL`） |
| `--token <key>` | API 密钥或应用令牌（`CPX_TOKEN`） |
| `-y, --yes` | 不询问直接执行 |
| `--no-color` | 不带颜色（`NO_COLOR`） |
| `-h, --help` | 显示帮助 |

### 4.3 命令速查

每个命令都可用 `--help` 查看详细参数，例如 `cpx sites create --help`。

**账户**：`login`、`setup-url`、`reset-password`、`change-email`、`logout`、`profile`（`list`/`use`/`remove`）、`whoami`、`status`、`fingerprint`。

**主机**：

- 站点：`sites`（`list`/`show`/`create`/`delete`）
- 域名：`domains`（`list`/`add`/`redirect`/`remove`）
- DNS：`dns`（`zones`/`records`/`add`/`delete`）
- SSL：`ssl`（`list`/`show`/`issue`/`renew`/`https`）
- 邮件：`mail`（`domains`/`enable`/`list`/`create`/`password`/`quota`/`delete`/`forward`/`unforward`）
- 数据库：`db`（`list`/`create`/`delete`）
- 备份：`backups`（`list`/`show`/`create`/`restore`）
- 防火墙：`firewall`（`countries`/`countries off`/`unblock`）

**服务器**（管理员）：`services`（`list`/`status`/`start`/`stop`/`restart`/`logs`）、`customers`（`list`/`show`/`suspend`/`unsuspend`/`packages`）。

**Laravel**：`apps`、`deploy`、`deployments`、`rollback`、`preview`（`create`/`delete`）、`env`（`list`/`get`/`set`/`unset`/`pull`/`push`）、`artisan`、`composer`、`npm`、`queues`（`status`/`failed`/`retry`/`restart`）、`maintenance`（`status`/`on`/`off`）、`logs`。

**其他**：`completion`（生成 shell 补全）、`version`。

完整参考（含每个命令的参数与示例）见 [命令行参考](cli.md)。

---

## 5. REST API

面板的 REST API 位于 `https://<panel>:8443/api/v1`。`cpx` CLI、你的计费系统、脚本或监控都可使用。

### 5.1 基础地址与认证

基础地址：`https://<panel>:8443/api/v1`

以 bearer token 形式发送密钥：

```sh
curl -H "Authorization: Bearer sfx_panel_…" https://panel.example.com:8443/api/v1/sites
```

### 5.2 三种密钥

| 密钥 | 创建位置 | 作用 |
|------|----------|------|
| **面板 API 密钥**（`sfx_panel_…`） | 设置 → API 密钥（完全管理员） | 代表创建它的完全管理员。*读取*密钥只能 `GET`；*写入*密钥可更改。可选 IP 允许列表与过期时间（默认一年）。 |
| **命令行密钥**（`sfx_panel_…`） | `cpx login` 浏览器批准；列在账户安全 | 代表其所属人员，限于其角色：客户只能访问自己的主机，只读管理员不能更改。有效期 365 天。 |
| **应用程序令牌**（`sfx_…`） | Laravel → 应用程序 → 访问与 API | 仅限一个 Laravel 应用。*部署*令牌可部署与管理预览；*开发者*令牌还可操作 `.env`、命令、队列、维护、日志。 |

每个密钥只存哈希；创建时仅显示一次。

### 5.3 约定与错误码

- 请求与响应均为 JSON；成功响应带 `data`，多数更改还带便于阅读的 `message`。
- 消息语言遵循 `Accept-Language`（`zh` 或 `en`）。
- 长耗时操作返回 `202 Accepted` 后台运行，通过响应指定的 `GET` 端点或运行日志跟踪。
- 错误为 `{"message": "..."}`，常见状态码：

  | 状态码 | 含义 |
  |--------|------|
  | 401 | 无密钥，或密钥未知、已吊销、已过期 |
  | 403 | 不允许：只读密钥、IP 不在允许列表、仅管理员、套餐不含该功能 |
  | 404 | 未找到，或不属于你 |
  | 409 | 当前无法执行（部署进行中、服务器繁忙） |
  | 422 | 验证失败；`errors` 列出相关字段 |
  | 429 | 每分钟超过 60 请求；`Retry-After` 指示重试时间 |

示例响应：

```json
GET /api/v1/sites/example.com

{"data": {"id": 1, "domain": "example.com", "aliases": ["www.example.com"], "preferred_host": "bare",
  "status": "active", "php_version": "8.4", "web_server": "nginx",
  "account": "example", "customer": {"id": 1, "name": "Example Ltd"},
  "https": true, "https_redirect": true,
  "certificate_expires_at": "2027-01-18T11:53:10+00:00",
  "disk_bytes": 16384, "last_error": null,
  "created_at": "2026-10-20T11:53:09+00:00"}}
```

### 5.4 端点总览

**我的身份**：`GET /me`、`DELETE /me`（吊销当前 CLI 密钥，即 `cpx logout`）。

**Laravel 应用程序**（应用令牌或在应用角色范围内的人员密钥；`{domain}` 为应用站点）：

| 端点 | 说明 |
|------|------|
| `GET /apps` | 应用列表（任意密钥） |
| `GET /apps/{domain}` | 应用详情 |
| `POST /apps/{domain}/deploy` | 部署；参数 `ref`、`migrate`、`frontend` |
| `GET /apps/{domain}/deployments` | 部署历史（`?limit=`） |
| `GET /apps/{domain}/deployments/{number}` | 单次部署 |
| `POST /apps/{domain}/rollback` | 回滚；`to` 为部署编号（默认上一个） |
| `POST /apps/{domain}/previews` | 创建预览；参数 `branch` |
| `DELETE /apps/{domain}/previews/{name}` | 删除预览 |
| `GET /apps/{domain}/runs/{run}` | 部署/命令日志（`?offset=` 取下一段，含 `done`） |
| `GET /apps/{domain}/env` / `PUT /apps/{domain}/env` / `PATCH /apps/{domain}/env` | 读取/整体写入/局部修改 `.env`（`set`、`unset`） |
| `POST /apps/{domain}/commands` | 运行命令；`tool` 为 `artisan`/`composer`/`npm`/`pnpm`/`yarn`/`bun`，`command` 为内容 |
| `GET /apps/{domain}/commands/{id}` | 命令结果 |
| `GET /apps/{domain}/queues`、`/queues/failed`、`POST /queues/restart`、`POST /queues/retry` | 队列管理 |
| `GET /apps/{domain}/maintenance`、`POST /apps/{domain}/maintenance` | 维护模式（`down`、`mode`、`allow`、`secret`、`retry`、`html`） |
| `GET /apps/{domain}/logs` | 日志（`?level=&search=&file=&limit=`） |

权限：*view* = 任意令牌或应用成员；*deploy* = 部署令牌或开发者；*operate* = 开发者令牌或开发者。

**服务器、客户与服务**（仅管理员；只读管理员仅 `GET`）：

- `GET /server`：主机名、面板地址/端口、版本、时区、站点/客户数量、未解决问题。
- `GET/POST /customers`、`GET /customers/{id}`、`POST /customers/{id}/suspend`、`/unsuspend`。
- `GET /packages`、`GET /services`、`GET /services/{unit}`、`GET /services/{unit}/logs`、`POST /services/{unit}/{start|stop|restart}`。

**主机**（管理员可访问全部；客户在套餐范围内访问自己的）：

- **站点与域名**：`GET/POST /sites`、`GET/DELETE /sites/{domain}`、`GET /sites/{domain}/domains`、`POST /sites/{domain}/subdomains`、`/aliases`、`/redirects`、`DELETE /sites/{domain}/domains?name=`。
- **证书**：`GET /certificates`、`GET/POST /sites/{domain}/ssl`、`POST /sites/{domain}/ssl/renew`、`PUT /sites/{domain}/ssl/https`。
- **DNS**：`GET /dns/zones`、`GET /dns/zones/{zone}`、`POST /dns/zones/{zone}/records`（`type`/`name`/`content`/`priority`/`ttl`）、`DELETE /dns/zones/{zone}/records/{id}`。
- **邮件**：`GET /mail/domains`、`GET /mail/domains/{domain}`、`POST /mail/domains`、`POST /mail/domains/{domain}/mailboxes`、`PATCH/DELETE .../mailboxes/{name}`、`PUT/DELETE .../forwarders/{name}`。
- **数据库**：`GET/POST /databases`、`GET/DELETE /databases/{name}`。
- **备份**：`GET/POST /backups`、`GET /backups/{id}`、`POST /backups/{id}/restore`（`site`、`parts`、`safety`）、`GET /restores/{id}`。

**CLI 登录**：`POST /cli/login` 与 `POST /cli/login/token` 为 `cpx login` 使用的浏览器批准流程，无需自行调用。

### 5.5 示例：从 CI 部署

```sh
curl -X POST -H "Authorization: Bearer $CPX_TOKEN" -H "Content-Type: application/json" \
  -d "{\"ref\": \"$GITHUB_SHA\"}" https://panel.example.com:8443/api/v1/apps/api.example.com/deploy
```

推送 webhook（`POST /hooks/deploy/<token>`）见 [Laravel 文档](laravel.md#deploying-on-push)。

完整端点参数说明见 [API 参考](api.md)。

---

## 6. 故障排查

- **安装程序中途停止**：完整输出在 `/var/log/cpx/install.log`。安装程序拒绝在已装 Cpx 的服务器上再次运行——请改为从面板内更新。
- **面板打不开**：`systemctl status cpx-web cpx-php`、查看 `/var/log/cpx/web/` 与 `journalctl -u cpx-php`。
- **面板提示无法联系 Agent**：`systemctl status cpx-agent`、`journalctl -u cpx-agent`。
- **站点 502/空白**：检查 PHP-FPM 池状态与站点错误日志（站点 → 日志，或 `/var/log/cpx/`）。
- **证书签发失败**：确认域名 A/AAAA 记录已指向服务器、80/443 端口放行；面板每小时重试。
- **邮件收不到**：确认 25/465/587 端口、PTR 记录、SPF/DKIM/DMARC 配置。
- **忘记密码 / 收不到重置邮件**：见 [2.6 节](#26-忘记密码与账户恢复)。

---

## 7. 相关文档

- [文档首页](README.md)
- [安装与第一步](installation.md)
- [命令行参考](cli.md)
- [API 参考](api.md)
- [架构](architecture.md)
- [开发](development.md)
- [Laravel 工具包](laravel.md)
- [客户指南](customer-guide.md)（面向你托管的用户）
- 管理员指南：[站点](admin/sites.md) · [DNS](admin/dns.md) · [SSL](admin/ssl.md) · [邮件](admin/mail.md) · [数据库](admin/databases.md) · [客户与套餐](admin/customers.md) · [监控与 AI](admin/monitoring.md) · [安全](admin/security.md) · [备份](admin/backups.md) · [服务](admin/services.md) · [设置](admin/settings.md) · [更新](admin/updates.md)
- [发行说明](../release-notes/)
- 项目仓库：<https://github.com/ScriptElite/cpx>
- 官网：<https://cpx.pp.ua/>
