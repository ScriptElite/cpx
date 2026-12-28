# 服务、PHP 与软件

## 服务

**服务** 按三个分组列出服务器上的 systemd 服务：

- **面板**：Cpx 自身需要的服务（`cpx-agent`、`cpx-web`、`cpx-php`，面板的 PostgreSQL 及其队列、备份和调度 worker）。客户站点从不使用它们。SSH、代理程序和面板无法从面板中停止。
- **共享服务**：所有站点使用的 Web、PHP、数据库和邮件服务器。
- **其他系统服务**：操作系统的其他系统服务。

当服务已失败，或在开机时启动但未运行时，它就是一个问题；你故意禁用的服务不计入。Cpx 每分钟检查一次并通知你。

启动、停止、重启和重载会在影响站点时先询问，并且可以撤销。重启或重载前会测试配置（`nginx -t`、`php-fpm -t`、`postfix check`……）；如果测试失败，则不会重启任何服务，服务会继续以旧设置运行。

服务页面显示其运行时间、CPU 和内存、日志，某些服务还有**设置**标签页：

| 服务 | 设置（默认值） |
|---------|---------------------|
| Nginx | worker 进程（自动）、连接数（768）、keepalive（65 秒）、请求大小（64 MB） |
| MySQL / MariaDB | 连接数（151）、缓冲池（128 MB）、数据包大小（64 MB） |
| Postfix | 邮件大小（50 MB） |

Apache 和 PowerDNS 在 0.1 中还没有设置标签页。

## PHP 版本

**服务 → PHP 版本** 安装和移除 PHP 8.1 至 8.5（来自 Ondřej Surý 软件源，Ubuntu 自带的 8.3 除外），并为新站点选择版本（默认：已安装的最新版本）。正在使用的版本无法移除。

每个版本的页面会为站点设置起始的 `php.ini` 值，之后每个站点可以在其套餐范围内更改：

| 设置 | 默认值 |
|---------|---------|
| `memory_limit` | 256M |
| `upload_max_filesize`、`post_max_size` | 64M |
| `max_execution_time` | 60 |
| `max_input_vars` | 3000 |
| `display_errors` | 关闭 |
| `date.timezone` | 服务器的时区 |
| OPcache | 开启，128 MB |

它还会安装和移除扩展。**客户站点上禁用的函数**（默认为 `exec`、`passthru`、`shell_exec`、`system`、`proc_open`、`popen`、`pcntl_exec`、`show_source`）适用于每个客户站点；管理员可以在站点的 PHP 页面上为单个站点允许它们。

这些值适用于 PHP-FPM 和命令行 PHP（Artisan、队列 worker、调度器、cron 任务、Composer），后者会读取 `/etc/php/<version>/cli/conf.d/90-cpx.ini` 中的副本。标记为 *仅 Web* 的设置（`memory_limit`、`max_execution_time`、`max_input_time`、`display_errors`）保持命令行自身的值：没有内存或时间限制，错误打印到终端。站点自己的 PHP 设置仅适用于其 Web 请求。

每个站点的 PHP-FPM 池以 `ondemand` 运行，最多 10 个 worker（客户可提高到 20），每处理 500 个请求后重建。

## 软件

**软件** 会逐步安装、更新和移除可选组件，并显示实时日志；失败的步骤会回滚已完成的操作。正在使用的组件无法移除（页面会说明被什么使用），其配置会在移除前归档。更新每天 04:30 检查。

在安装组件之前，其版本列会显示安装将带来的版本及其来源（Ubuntu 软件源、`ppa:ondrej/php`、repo.mysql.com、dlm.mariadb.com、apt.postgresql.org、nodejs.org 或 getcomposer.org）；安装确认和数据库设置卡片会重复显示。对于 apt 已列出的软件包，这是 apt 自己的候选版本。数据库服务器只能安装 Cpx 支持的版本，其确认对话框允许你选择一个（参见[数据库](databases.md#supported-versions)）。Node.js、Composer 以及 apt 尚未列出的数据库软件源由**检查更新**和夜间检查查找：每个软件源的列表会读取到 `/var/lib/cpx/components/probe`，而不会将其添加到 apt。

操作的生命周期长于页面和面板的 worker：如果 worker 在其等待期间被重启（例如某个软件包升级重启了服务），页面会从操作的日志中读取结果，而不是无限等待。Cpx 还会告知 Ubuntu 的 `needrestart` 在软件包升级后不要动它自己的服务（`cpx-agent`、`cpx-panel-*`）；worker 会在每小时的重新启动中采用新的 PHP 二进制文件。

| 标签页 | 组件 |
|-----|------------|
| Web 服务器 | Nginx（始终在前端）、Apache（在 Nginx 后面，监听 127.0.0.1:7080，供选择它的站点使用），以及新站点的默认栈 |
| 数据库服务器 | MySQL 或 MariaDB、PostgreSQL、phpMyAdmin 和 Adminer |
| 其他组件 | Redis、Memcached、Supervisor、Node.js（22、24、26，来自 nodejs.org，位于 `/opt/cpx/node`）、Composer、Python、Fail2ban、ModSecurity、ClamAV；Roundcube 或 SnappyMail 在邮件设置中选择 |
| Ubuntu 更新 | 有更新版本的 Ubuntu 自带软件包、它们要求的重启以及自动安全更新（见下文） |

说明：

- **Redis** 为每个 Laravel 应用提供各自受密码保护的实例（128 MB，以站点用户的身份运行），可在应用的 Environment 部分通过**连接 Redis**进行连接。
- **ModSecurity** 以 *仅监控* 模式和偏执等级 1 启动；可在其设置或安全 → WAF 中更改。
- **ClamAV** 通过 Rspamd 扫描传入邮件（受感染的邮件会被拒绝），并被安全扫描使用。
- **Fail2ban** 会自行使其 jail 与服务器保持同步：邮件 jail 会在邮件服务器设置好后立即添加（即使 Fail2ban 是先安装的），面板的 jail 会在一分钟内跟随新的面板端口。已停止的 Fail2ban 不会因此被启动。

### Ubuntu 更新

**Ubuntu 更新**标签页列出每个有更新版本的已安装软件包，安全更新在前，并显示已安装版本、新版本及其来源。完全管理员可以一次性更新全部（**全部更新**）或勾选几个（**更新所选**，或某一行上的**更新**）；进度窗口会实时显示 apt 的输出。支持管理员和只读管理员可以查看，但不能更新。

- **"全部更新"安装什么**：即 `apt upgrade` 会安装的内容——apt 在不移除任何软件包的情况下能做的每个升级，以及它们所需的新软件包（新内核的镜像会列为*新软件包*）。apt 因需要更多更改而留下的软件包会被标记，可以单独更新。
- **不会移除任何东西。** 一个 apt 只能通过移除另一个软件包才能安装的选择会被拒绝；请在服务器上用 apt 完成它。
- **在服务器上更改过的配置文件会保留**（`--force-confold`），并且 apt 会先等待 unattended-upgrades 最多十分钟完成。
- **被保持的软件包**（`apt-mark hold`）会显示出来，且永远不会更新。**分阶段**更新（Ubuntu 会逐步向服务器推送）会等到 Ubuntu 向此服务器提供时再进行。
- **Cpx 组件**：属于某个组件的软件包（Nginx、某个 PHP 版本、某个数据库服务器、Redis……）会以其名称标记。升级后，Cpx 会重新写入该组件的配置、重启并检查它，与组件自身的**更新**所做的一样；如果检查失败，则恢复之前的配置，日志会说明是哪一个。
- **重启**：当升级要求重启时（`/run/reboot-required`，通常是新内核或 OpenSSL），该标签页和概览会显示提示。**重启**会在一分钟后重启服务器（`shutdown -r +1`）；通知中的**撤销**或**取消重启**会阻止它。
- **自动安全更新**：Ubuntu 的 unattended-upgrades 默认每天安装安全更新，Cpx 保持这一设置。该标签页显示它是否开启、是否只安装安全更新、是否自行重启服务器（默认关闭）以及上次运行的时间。**关闭** / **开启** 会写入 `/etc/apt/apt.conf.d/20auto-upgrades`（在缺失时安装 unattended-upgrades），并支持撤销。

该列表来自 `apt-get -s upgrade --with-new-pkgs`（一次试运行），并会在 dpkg 状态或软件包列表变化时重新计算，因此由 unattended-upgrades 或手动安装的升级无需检查就会出现。**检查更新**和夜间检查会先刷新软件包列表。当有安全更新等待或需要重启时，概览的**更新**检查会变为琥珀色。
