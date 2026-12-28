# 架构

这是 Cpx 在 0.1 版本中的构建方式。要从代码检出运行它，请参见
[开发](development.md)。

```
 browser ──https:8443──▶ cpx-web (Nginx) ──▶ cpx-php (PHP-FPM 8.5, user cpx)
 cpx CLI ──/api/v1──▶        │                     │  Laravel 13 + Livewire 4 panel
 Git webhooks ─────────▶        │                     ├─▶ PostgreSQL cluster "cpx" :5433
                                │                     └─▶ queue workers + scheduler (systemd)
                                │                              │
                                │      JSON-RPC 2.0 over /run/cpx-agent/agent.sock
                                │                              ▼
                                │                      cpx-agent (Go, root)
                                │                              │
 visitors ──80/443──▶ Nginx (+ Apache) ─▶ PHP-FPM pool per site, as the site's user
 mail ──25/465/587/993──▶ Postfix, Dovecot, Rspamd       PowerDNS ◀── 53
```

## 三个程序

| | 语言 | 运行身份 | 角色 |
|-|----------|---------|------|
| `panel/` | PHP 8.5、Laravel 13、Livewire 4 | `cpx` | 界面、API、记录数据库、所有决策 |
| `agent/` | Go，单个静态二进制文件（其唯一依赖是用于 ACME 的 `golang.org/x/crypto`） | `root` | 对服务器的每一次更改 |
| `cli/` | Go，仅使用标准库 | 任何人 | `/api/v1` 的客户端 |

### 决定一切的原则

**面板从不以 root 运行，代理程序从不做决策。** 面板在 PostgreSQL 中保存状态
（站点、区域、邮箱、套餐），并请求代理程序让服务器与之匹配。代理程序只
提供范围狭窄且经过校验的方法（`site.apply`、`dns.zone.apply`、
`db.user.apply`……），从不提供“运行此命令”，因此即使面板被攻破，也只能
执行这些方法所允许的操作。

代理程序仅监听 Unix 套接字 `/run/cpx-agent/agent.sock`，权限 0660，
属组 `cpx`（`-socket-group`）。每个请求和响应都是一行 JSON-RPC 2.0。
错误使用 JSON-RPC 代码加上 Cpx 自己的代码：

| 代码 | |
|------|---|
| -32602 | 该请求按原样永远无法成功（域名错误、保留名称、缺少 PHP 版本） |
| -32000 | 一个有效的更改在服务器上失败；消息说明了原因 |
| -32001 / -32002 / -32003 | DNS 服务器 / 邮件服务器 / 数据库服务器尚未设置 |
| -32004 / -32005 | 某个组件正在使用中 / 另一个组件操作正在运行 |
| -32006 / -32007 | 备份 / 更新正在运行 |
| -32008 | 文件管理器操作被拒绝 |
| -32009 | 未安装 ModSecurity |
| -32010 | Web 服务器拒绝了该配置（包含输出） |
| -32011 | 无法联系证书颁发机构 |
| -32012 | 数据库服务器正在升级到新的主版本 |
| -32013 | 已打开的浏览器终端数量已达上限 |

消息使用英文：英文是面板、代理程序和命令行的源语言。

浏览器终端（SSH 终端）是不使用 JSON-RPC 的唯一部分。
`terminal.open` 返回一个票据：一个随机令牌，仅一次有效，有效期为 60 秒，
且只能由发起请求的地址使用。浏览器在 cpx-web 的 `/terminal/socket` 上
打开一个 WebSocket，Nginx 将其传递给代理程序的第二个套接字
`/run/cpx-agent/terminal.sock`（属组 `cpx-web`）。随后代理程序以该用户
身份在伪终端上启动站点用户的登录 shell，前提是该账户在 `cpx-shell` 中，
并在 15 分钟无输入后、2 小时后或面板将其关闭时结束它。

### 代理程序如何更改服务器

- **事务。** 更改会写入临时文件，经过测试
  （`nginx -t`、`php-fpm -t`、`postfix check`、`apachectl configtest`……）
  然后才正式生效；如果测试或重载失败，每个文件都会回滚。对同一请求应用
  两次不会有任何改变。
- **归属标记。** 它写入的文件以 `Managed by Cpx` 开头；它创建的系统账户
  带有注释 `Cpx site user`。没有该标记的文件或账户，它绝不会覆盖或删除。
  它接管的系统默认配置会以 `.before-cpx` 后缀保留。
- **以客户身份操作。** 客户主目录内的任何操作（创建站点、文件管理器、
  用于备份的归档、Laravel 构建、cron 任务）都通过 `runuser` 以该客户身份
  运行，因此主目录文件夹中植入的符号链接无法把 root 写入转向系统。
- **状态**保存在 `/etc/cpx/`（DNS、邮件、防火墙、cron、限制、FTP）
  和 `/var/lib/cpx/`（备份、组件、更新、统计）中。
- **试运行。** `cpx-agent -dry-run -root DIR` 会把所有更改保留在 `DIR`
  下，并只记录它将运行的命令。开发和面板的截图使用此模式。

### 按领域划分的代理程序方法

`agent/README.md` 记录了核心方法的参数。

| 领域 | 方法 |
|------|---------|
| 系统 | `system.ping`、`agent.info`、`system.info`、`system.addresses`、`system.hostname.set`、`system.timezone.set`、`system.timezones`、`usage.disk`、`logs.rotation.get`、`logs.rotation.set`、`quota.status`、`quota.enable`、`quota.report`、`quota.set` |
| 站点 | `site.apply`、`site.delete`、`site.logs`、`web.protect.apply`、`web.deny.apply`、`web.edge.apply`（为 Nginx 的真实 IP 提供 Cloudflare 的地址；为经代理的访客提供被阻止的地址） |
| PHP | `php.versions`、`php.info`、`php.settings.apply`、`php.extension.set`、`php.restart` |
| 文件、SFTP 与 SSH | `files.*`（列出、读取、保存、上传、移动、复制、删除、chmod、压缩、解压、搜索、回收站……）、`ftp.status`、`ftp.account.apply`、`ftp.account.delete`、`ftp.account.list`、`ssh.user.apply`、`terminal.open`、`terminal.list`、`terminal.get`、`terminal.close` |
| 计划任务 | `cron.apply`、`cron.remove`、`cron.run`、`cron.runs` |
| DNS | `dns.status`、`dns.setup`、`dns.zone.apply`、`dns.zone.get`、`dns.zone.delete` |
| 证书 | `ssl.issue`、`ssl.install`、`ssl.get`、`ssl.delete`、`ssl.panel.issue`、`ssl.panel.install`、`ssl.panel.get` |
| 邮件 | `mail.status`、`mail.setup`、`mail.domain.apply`、`mail.senders.apply`、`mail.domain.delete`、`mail.mailbox.purge`、`mail.usage`、`mail.webmail.login`、`mail.queue`、`mail.queue.flush`、`mail.queue.hold`、`mail.queue.release` |
| 数据库 | `db.status`、`db.server.install`、`db.manager.setup`、`db.manager.login`、`db.database.create`、`db.database.delete`、`db.user.apply`、`db.user.delete`、`db.extension.list`、`db.extension.set`、`db.list` |
| Laravel | `laravel.tools`、`laravel.deploy`、`laravel.rollback`、`laravel.run`、`laravel.package.install`、`laravel.setup`、`laravel.version`、`laravel.run.read`、`laravel.status`、`laravel.env.get`、`laravel.env.set`、`laravel.queue.apply`、`laravel.queue.restart`、`laravel.schedule.apply`、`laravel.process.apply`、`laravel.process.restart`、`laravel.process.log`、`laravel.maintenance`、`laravel.logs`、`laravel.probe`、`laravel.scan`、`laravel.key`、`laravel.health`、`laravel.tinker.start`、`laravel.tinker.send`、`laravel.tinker.status`、`laravel.tinker.stop`、`laravel.backup.create`、`laravel.backup.read`、`laravel.backup.restore`、`laravel.backup.delete`、`laravel.remove`、`redis.apply`、`redis.remove` |
| Git 部署 | `site.git.deploy`、`site.git.key`、`site.git.read`、`site.git.remove` |
| 监控与统计 | `monitor.live`、`monitor.limit.apply`、`monitor.limit.remove`、`monitor.limits`、`stats.collect` |
| 安全 | `firewall.block`、`firewall.unblock`、`firewall.list`、`firewall.rules`、`firewall.rules.apply`、`waf.site.apply`、`waf.events`、`scan.run`、`scan.files`、`scan.fix`、`fail2ban.status`、`fail2ban.refresh`、`fail2ban.ban`、`fail2ban.unban`、`ssh.status`、`ssh.apply`、`ssh.ports.apply` |
| 服务 | `service.list`、`service.action`、`service.logs`、`service.settings`、`service.settings.apply` |
| 软件 | `component.list`、`component.check`、`component.install`、`component.update`、`component.upgrade`、`component.remove-old`、`component.remove`、`component.configure`、`component.extension`、`component.run.read` |
| Ubuntu 软件包 | `packages.list`、`packages.upgrade`、`packages.auto`、`system.reboot` |
| 备份 | `backup.create`、`backup.restore`、`backup.status`、`backup.read`、`backup.run.read`、`backup.delete`、`backup.fetch`、`backup.import`、`backup.scan`、`backup.inspect`、`backup.member.read`、`backup.upload.write`、`backup.target.test` |
| 面板与更新 | `panel.setup`、`panel.web.status`、`panel.web.ports`、`update.status`、`update.check`、`update.start`、`update.rollback`、`update.run.read` |

## 面板

- **Livewire 页面**位于 `app/Livewire/` 下，每个领域一个，遵循 `design/` 中
  已批准的线框图（规则见 `design/mockup/source/src/GUIDE.md`）：
  先是列表，然后是带有其工具的详情页。
- **服务**位于 `app/Services/` 下，保存业务逻辑（`Sites`、`Dns\Zones`、
  `Mail\MailDomains`、`Laravel\LaravelApps`、`Backups\Backups`……）。Livewire、
  API、Cpx AI 和控制台命令都通过它们；`Agent\AgentClient` 是通往代理程序的
  唯一途径。
- **任务**在数据库队列上执行任何耗时的操作（资源调配、证书、部署、组件安装）。
  备份和恢复有自己的队列（`backups`），因此长时间备份绝不会耽误站点工作。
  工作进程在运行任务时持有 PostgreSQL 咨询锁（`Queue\RunningJobs`）；
  仍被标记为已领取但其锁已释放的任务，是被停止的工作进程（一次更新、一次
  重启）中断的，`cpx:jobs-recover` 会在一分钟内将其标记为失败，以便其
  `failed()` 记录发生了什么。更新会在停止工作进程之前等待 `backups`
  队列上正在运行的任务完成。
- **计划命令**（`routes/console.php`），除另注外每分钟运行一次：
  `cpx:monitor-record`、`cpx:stats-collect`、`cpx:services-check`、
  `cpx:fail2ban-sync`、`cpx:settings-check`、`cpx:jobs-recover`；每 5 分钟
  `cpx:backups`、`cpx:laravel-backups`、`cpx:notify`、
  `cpx:cron-history`、`cpx:cloudflare-sync`；每 30 分钟 `cpx:disk-usage`、
  `cpx:mail-usage`；每小时 `cpx:ssl-renew`、`cpx:mail-senders`、`cpx:stats-rollup`；
  每天 `cpx:files-trash`（03:40）、`cpx:stats-prune`（04:10）、
  `cpx:components-check` 和 `cpx:update-check`（04:30）；每周
  `cpx:security-scan`（周日 03:20）、`cpx:cloudflare-ips`（周一 04:50）。
- **访问控制**分层实施：中间件（`EnsureHostingAccess`、
  `EnsureAdmin`、`EnsureFullAdmin`、`RefuseReadOnlyChanges`）、每个
  Livewire 挂载和操作上的 `Access` 检查，以及模型上的 `visibleTo()` 作用域，
  使客户的查询只能看到自己的数据行。只读管理员还会被数据库写入防护拦截。
- **审计**：每次更改都会成为一条活动日志记录，大多数支持
  10 分钟撤销。
- **语言**：英文文本是键（`__('Sites')`），中文位于
  `lang/zh.json` 中；`cpx:lang-check` 会在文本缺失、未使用或未翻译时
  使 CI 失败。

### 谁登录

| | 可见范围 |
|-|------|
| 管理员（完整、支持、只读） | 在角色范围内的一切 |
| 客户 | 自己的托管，限于其套餐功能 |
| Laravel 团队成员 | 仅他们被添加的应用，限于其角色 |

## 隔离

面板的技术栈与客户的分开：

| | 面板 | 客户站点 |
|-|-------|----------------|
| Web 服务器 | `cpx-web`（自己的 Nginx 配置位于 `/etc/cpx/web`），端口 8443 | `nginx`（以及 127.0.0.1:7080 上的 `apache2`），端口 80/443 |
| PHP | `cpx-php`，PHP 8.5，用户 `cpx` | 每个站点每个版本一个 PHP-FPM 池，以站点用户身份运行 |
| 数据库 | 端口 5433 上的 PostgreSQL 集群 `cpx` | 3306 上的 MySQL 或 MariaDB，5432 上的 PostgreSQL |
| 缓存、队列、会话 | 面板的 PostgreSQL | 每个应用独立的 Redis 实例 |

phpMyAdmin 和 Adminer 由 `cpx-web` 从 `cpx-php` 中它们自己的池（`dbadmin`）
提供，与面板的池（`panel`）分开。

## 可选组件

`install.sh` 只安装每台服务器都需要的组件（面板、代理程序、Nginx、
PHP 8.4、Composer、Node.js 24、Fail2ban）。其他所有组件都在需要时从
软件、数据库、电子邮件或域名与 DNS 中，通过 `component.install` 和
`*.setup` 方法安装：Apache、PHP 8.1–8.5、MySQL 或 MariaDB、PostgreSQL、
phpMyAdmin 和 Adminer、PowerDNS、Postfix、Dovecot、Rspamd 和 Roundcube
或 SnappyMail、Redis、Memcached、Supervisor、Node.js 22/24/26、Python、
带 OWASP CRS 的 ModSecurity、ClamAV。每次安装都是一次有日志的分步运行，
失败时会回滚；正在使用中的组件无法移除。

## 发行与更新

`v*` 标签会用 `scripts/build-release.sh` 构建一个 GitHub Release：

| 资产 | |
|-------|---|
| `cpx-<version>-linux-{amd64,arm64}.tar.gz` | `VERSION`、`bin/cpx-agent`、`bin/cpx`、`panel/`（含 `vendor/` 和构建后的资产）、`downloads/`（CLI 构建并由面板提供的文件） |
| `cpx-cli-{linux,darwin}-{amd64,arm64}` | 命令行 |
| `install.sh`、`install-cli.sh` | 安装程序 |
| `SHA256SUMS` | 上述所有文件的校验和 |

在服务器上：

```
/opt/cpx/releases/<version>/   one directory per release
/opt/cpx/current -> releases/<version>
/etc/cpx/panel.env             linked as panel/.env (root:cpx 0640)
/etc/cpx/panel.json            PHP version, release source, host name
/var/lib/cpx/panel/storage     linked as panel/storage
/usr/local/bin/cpx -> current/bin/cpx
```

一次更新（`update.start`）在其自己的临时 systemd 单元中运行，因此即使
面板和代理程序重启也能继续：下载、校验、解包、将面板置于维护模式、
快照面板数据库、迁移、切换 `current`、重启、健康检查；失败时恢复快照并
切回。参见[更新](admin/updates.md)。

## 测试

- 针对代理程序和命令行的 Go 单元测试，使用试运行主机。
- 针对面板的 PHP 功能测试，基于 PostgreSQL，使用模拟代理程序和模拟
  Claude API。
- CI 中的**真实服务器任务**，每个领域一个或多个，在全新的 Ubuntu runner
  上以 root 身份运行代理程序，针对真实的 Nginx、PHP-FPM、PowerDNS、Postfix、
  MySQL、Let's Encrypt 的测试服务器（Pebble）、S3 和 SFTP，以及端到端的面板
  和 CLI。它们会更改机器，因此仅在一次性服务器上运行（`-tags realhost`）。
