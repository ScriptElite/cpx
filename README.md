<h1> <picture> <source media="(prefers-color-scheme: dark)" srcset="docs/images/cpx-logo-dark.svg"> <img src="docs/images/cpx-mark.svg" alt="Cpx" height="48"> </picture> </h1>

**面向 Ubuntu 和 Debian 服务器的开源虚拟主机控制面板，内置一流的 Laravel 应用工具集。**

Cpx 在一个面板中为您和您的客户管理网站、DNS、邮件、数据库、SSL 证书和备份，并内置零停机发布、预览环境、队列管理及命令行工具，用于部署 Laravel 应用。

[![Latest release](https://img.shields.io/github/v/release/ScriptElite/cpx)](https://github.com/ScriptElite/cpx/releases/latest) [![License: AGPL-3.0](https://img.shields.io/badge/license-AGPL--3.0-blue)](LICENSE) ![Ubuntu 24.04+](https://img.shields.io/badge/Ubuntu-24.04%2B-E95420?logo=ubuntu&logoColor=white) ![Debian 12+](https://img.shields.io/badge/Debian-12%2B-A81D33?logo=debian&logoColor=white) ![Maintain Scriptelite] (https://img.shields.io/badge/Maintain-ScriptElite-A81D33)

[文档](docs/README.md) · [安装](docs/installation.md) · [命令行](docs/cli.md) · [API](docs/api.md)

![Cpx 概览：问题优先展示，随后是站点、资源与备份](https://cpx.pp.ua/assets/images/admin-dashboard.png)

> **状态说明：** Cpx 目前尚处于早期阶段（0.2 系列）且迭代迅速。下方列出的大多数功能在 CI 中均有真实服务器测试，但 Cpx 尚未在生产托管环境中长期运行。请先在全新服务器上进行试用；详情请参阅[状态与路线图](#%E7%8A%B6%E6%80%81%E4%B8%8E%E8%B7%AF%E7%BA%BF%E5%9B%BE)。

## 核心亮点

**Laravel 工具集。** 可从 Git 仓库添加应用，或直接新建一个应用（纯净版 Laravel，或 React、Vue、Livewire 入门套件）。Cpx 会在独立目录中构建每次发布，执行 Composer 安装、前端构建与数据库迁移，随后原子化切换并检查 `/up`。如果健康检查失败，将自动回滚。每个应用均享有：

* 直接从您绑定的 GitHub、GitLab 或 Bitbucket 账号中选择仓库与分支，自动为您添加部署密钥（Deploy key）与 Webhook；
* 通过推送 Webhook 或一键触发部署，支持构建钩子（Build hooks），并保留最近 5 个版本以便随时回滚；
* 为 Pull Request 提供 `pr-<n>.<domain>` 形式的预览环境；
* `.env` 文件编辑、实时输出结果的 Artisan / Composer / npm 命令执行，以及 Tinker；
* 作为托管进程运行的队列工作进程（Queue workers）、定时任务调度器（每个任务可单独暂停）、Horizon、Octane 和 Reverb；
* 日志查看、带 IP 白名单的维护模式、独立备份以及独立 Redis 实例；
* 面向开发者的按应用授权，以及用于 CI 的部署令牌（Deploy tokens）。

**应用模板。** 只需通过 Git 仓库或可后续自动更新的发布压缩包（zip）描述一次您的 Laravel 应用，包含其数据库配置、`.env` 变量、安装向导问题及初始化命令，即可一键将其安装到任意站点。模板保存在您的面板数据库中，而非本代码仓库内。

![Laravel 应用的部署界面](https://cpx.pp.ua/assets/images/laravel.png)

**命令行工具。** `cpx` 可在服务器或本地电脑上直接操控面板：管理站点、域名、DNS、证书、邮件、数据库、备份、服务、客户以及 Laravel 部署。它支持通过浏览器登录、输出适合脚本处理的 `--json` 格式，并可在 CI 中使用应用令牌运行。

```sh
cpx login panel.example.com:8443
cpx deploy -a api.example.com --wait
```

![命令行中的 cpx](https://cpx.pp.ua/assets/images/cli.png)

**全功能托管面板。**

* **网站管理**：每个站点拥有独立的系统用户与 PHP-FPM 进程池；可按站点选择 Nginx 或 Nginx 反代 Apache；支持 PHP 8.1 至 8.5 多版本共存；支持子域名、别名、首选地址（带或不带 `www.`）、重定向、错误页面、文件管理器、FTP 账户、SSH 访问（锁定在站点家目录的 SFTP，或支持浏览器终端的 Shell）、计划任务（Cron）、按站点配置 Composer 与 Node.js 版本、缓存与加速设置、流量统计及日志。服务器未托管的访问地址将显示“该地址没有站点”页面，绝不会错配到其他站点。
* **测试环境（Staging）**：将站点连同数据库一起复制到 `staging.<domain>`，并自动设置禁止搜索引擎抓取；可随时从线上站点同步刷新，也可在自动备份后推送回线上（支持撤销）。
* **迁移导入**：支持从 cPanel（完整账户备份包）或 Plesk（通过 SSH）迁入账户：涵盖网站、数据库、保留原密码的邮箱、DNS 区域及证书，并在实际变更前提供预览。
* **WordPress**：一键安装并配置独立数据库，或接管站点上已有的 WordPress；支持核心程序、插件及主题的更新（自动创建还原点并在失败时回滚）、一键免密登录、维护模式及安全加固规则。
* **DNS 解析**：内置权威 DNS 服务器（PowerDNS）。添加站点时自动生成解析区域，邮件与 SSL 证书会自动填充所需记录。一键开启 DNSSEC，支持通过 Catalog Zones 让从 DNS 服务器自动同步新区域。
* **SSL 证书**：为每个站点和别名自动签发 Let's Encrypt 证书；本地 DNS 下支持泛域名证书，同样支持 Cloudflare 代理后的域名；提前 30 天自动续期，支持上传第三方证书。
* **电子邮箱**：一步式安装配置 Postfix、Dovecot 和 Rspamd，自动写入 SPF、DKIM 和 DMARC 记录；支持容量配额、邮件转发、全收邮箱（Catch-all），以及 Roundcube 或 SnappyMail 网页邮箱。
* **数据库**：支持 MySQL 或 MariaDB，同时支持 PostgreSQL（含 pgvector 扩展）；提供用户、权限、远程访问管理，一键打开 phpMyAdmin 或 Adminer，并支持跨大版本升级（失败自动回滚）。
* **客户与套餐**：按套餐配置资源限制与功能开关，由文件系统强制执行的磁盘配额，支持账户暂停；提供仅展示客户自身托管资源的独立客户面板。
* **实时监控**：实时查看当前哪个站点正在占用 CPU、内存、PHP 进程或数据库资源，以及谁正在发起攻击，支持一键封禁 IP 和临时限制资源。
* **安全防护**：防火墙、ModSecurity WAF、恶意软件与过时软件扫描、Fail2ban、双重身份验证（2FA）、通过邮件重置密码、面板安全响应头以及 SSH 设置。
* **备份恢复**：支持整机或单站点备份，支持全量与增量备份；可备份至本地磁盘、S3 兼容对象存储或 SFTP，支持选择性恢复。
* **Cpx AI**：一个能够读取服务器状态、解释故障原因并提出修复建议（经您批准后执行）的智能助手。在无人干预的情况下，它仅被允许临时封禁 IP 或限制站点资源（您可以关闭此权限）。该功能使用您自己的 Claude API 密钥。
* **其他特性**：面板内在线更新（更新前自动备份、失败自动回滚）、支持撤销的操作日志、管理员角色权限、邮件与 Webhook 通知、REST API，以及全界面中英双语支持。

![站点管理工具](https://cpx.pp.ua/assets/images/sites.png)

![实时监控界面](https://cpx.pp.ua/assets/images/monitor.png)

## 安装教程

在全新的 Ubuntu Server 24.04 / 26.04 LTS 或 Debian 12 / 13（或更高版本）系统上（支持 amd64 或 arm64 架构），以 root 身份执行：

```sh
curl -fsSL https://github.com/ScriptElite/cpx/releases/latest/download/install.sh -o install.sh
sudo bash install.sh
```

在最后一行命令后加上 `--lang en` 可将面板设为英文（默认为中文）。安装过程需要几分钟，完成后会输出一个一次性初始化链接。在浏览器中打开该链接即可创建管理员账户（如果链接丢失，运行 `sudo cpx setup-url` 可重新生成）；随后的安装向导将引导您配置主机名、域名服务器、时区、面板地址与证书、通知、防火墙、默认设置及备份。其余组件（DNS、邮件、数据库服务、更多 PHP 版本等）均可在需要时直接从面板内按需安装。有关更多选项、端口及首次配置步骤，请参阅[安装文档](docs/installation.md)。

在 Linux 或 macOS 上单独安装命令行工具：

```sh
curl -fsSL https://github.com/ScriptElite/cpx/releases/latest/download/install-cli.sh | sh
```

## 环境要求

* 一台全新安装的服务器：Ubuntu Server 24.04 / 26.04 LTS 或 Debian 12 / 13（或更高版本），amd64 或 arm64 架构，并具有 root 权限。请勿将 Cpx 与其他控制面板安装在同一台服务器上。
* 一个公网 IPv4 地址（如果存在 IPv6 也会自动使用）以及一个解析到该 IP 的主机名（用于签发证书和收发邮件）。
* 内存建议：运行包含邮件与数据库的小型服务器至少需要 2 GB；如果托管带队列与构建任务的 Laravel 应用，建议 4 GB 或以上。

## 工作原理

Cpx 由本仓库中的三个程序组成：

| 目录 | 说明 | 运行身份 |
| --- | --- | --- |
| [`panel/`](panel) | Web 面板：基于 Laravel 13 和 Livewire 4 构建，使用独立的 PostgreSQL 数据库。 | `cpx` 用户 |
| [`agent/`](agent) | `cpx-agent`：单个静态 Go 二进制文件，负责执行需要 root 权限的操作（Web 服务器、PHP-FPM、DNS、邮件、证书、系统用户、防火墙、备份）。 | systemd 下的 `root` 用户 |
| [`cli/`](cli) | `cpx`：命令行工具，面板 `/api/v1` 接口的客户端。 | 任意用户 |

面板本身从不以 root 身份运行。它通过本地 Unix Socket 使用 JSON-RPC 2.0 协议向 agent 请求每一项变更，而 agent 仅提供受限且经过严格校验的方法（绝不提供“执行任意命令”的接口）。面板自身使用的 PHP、Web 服务器和 PostgreSQL 与客户站点使用的环境完全隔离。详情请阅读[架构文档](docs/architecture.md)。

## 状态与路线图

0.1 版本已经涵盖了单台服务器为付费客户托管网站、邮件及 Laravel 应用所需的全部核心功能。目前已知的待完善项（计划在后续版本中推出）：

* 独立备份邮箱数据，以及 CalDAV 和 CardDAV 支持；
* Slack 和 Telegram 通知渠道；
* 发布包数字签名（目前使用 SHA-256 校验）；
* 单面板管理多台服务器，以及支持 Ubuntu/Debian 之外的更多 Linux 发行版。

欢迎在 [Issues](https://github.com/ScriptElite/cpx/issues) 中提交 Bug 报告和功能建议。

## 相关文档

* [安装与入门步骤](docs/installation.md)
* [管理员指南](docs/README.md#administrator-guide)
* [客户指南](docs/customer-guide.md)
* [Laravel 工具集](docs/laravel.md)
* [命令行参考](docs/cli.md)
* [API 参考](docs/api.md)
* [系统架构](docs/architecture.md)
* [开发指南](docs/development.md)

## 参与贡献

请参阅 [CONTRIBUTING.md](CONTRIBUTING.md) 和 [开发指南](docs/development.md)。 如发现安全漏洞，请按照 [SECURITY.md](SECURITY.md) 中的说明进行私密报告。

## 开源协议

Cpx 是基于 [GNU Affero General Public License v3.0](LICENSE) 协议发布的自由软件。 如果您修改了 Cpx 并通过网络向他人提供服务，AGPL 协议要求您向用户提供所做的修改源码。
