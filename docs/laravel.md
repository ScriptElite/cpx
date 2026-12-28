# Laravel 工具包

Cpx 将 Laravel 应用程序视为不止是站点上的文件：它构建发布版本、保留它们以便回滚、将队列、调度器和长时间运行的进程作为受管服务运行，并让开发者无需服务器账户即可拥有自己的访问权限。

侧边栏中的 **Laravel** 列出应用程序及其分支、上次部署和队列状态。应用程序页面有一个左侧菜单，分为三组：

- **应用程序**：概览、部署、预览、环境（.env）
- **运行中**：命令、队列、调度器、进程
- **维护**：日志、维护模式、备份、访问与 API

## 安装应用程序

Laravel → **安装 Laravel 应用程序**：

| 字段 | |
|-------|---|
| 站点 | 应用程序运行的站点；其文档根目录会成为应用程序的 `public/`。 |
| 来源 | **新项目**（纯 Laravel，或 React、Vue 或 Livewire 入门套件），或 **从 Git 仓库**（GitHub、GitLab 或 Bitbucket 上的 `user/repository`，或任意 https 或 SSH 地址）。 |
| 私有仓库 | Cpx 为站点创建一个只读的**部署密钥**（ed25519）并显示它；将其添加到仓库，然后继续。使用已连接的账户（见下文）时，可从列表中选择仓库和分支，Cpx 会自行添加密钥和 webhook。 |
| 分支 | 留空：仓库的默认分支。 |
| PHP 版本 | 设置为站点的 PHP 版本；Composer 和 Artisan 也会使用它。 |
| 数据库 | 为其新建一个 MySQL、MariaDB 或 PostgreSQL 数据库及用户（`<prefix>laravel`）、一个现有数据库、一个在各版本间共享的 SQLite 文件，或都不使用。`DB_*` 会写入 `.env`。 |
| 前端 | 使用 npm、pnpm、yarn 或 bun 安装依赖并构建。 |

当管理员在 工具与设置 → Git 提供商 下设置了 GitHub、GitLab 或 Bitbucket 后，选择该提供商时会要求你连接一次账户（你的名字 → Git 账户），然后列出你的仓库。应用程序通过其部署密钥获取，Cpx 会将密钥连同部署 webhook（push 和 pull request 事件）一起添加到仓库；**手动输入仓库地址** 会回到手动输入字段。当提供商拒绝该密钥时（你不是该仓库的管理员），会显示出来让你手动添加。

**查找现有应用程序** 会扫描各站点中已存在的 Laravel 应用程序并将其关联。

## 部署

每次部署都会在在线版本旁边构建一个新版本，因此访问者永远不会看到构建到一半的站点：

```
/home/<user>/web/<domain>/
  releases/<n>/        one directory per release
  current -> releases/<n>
  shared/.env          linked into every release
  shared/storage/      linked into every release
```

步骤如下：

1. 获取代码（对分支或标签执行 `git clone`，或对新项目执行 `composer create-project`）。
2. 链接共享的 `.env` 和 `storage`。如果在线版本的 `.env` 因手动编辑（`sed -i`、编辑器）变成了普通文件，会先把它交还给 `shared/.env`；被替换的那个保留为 `shared/.env.old`。
3. *构建之前* 钩子。
4. `composer install --no-dev --optimize-autoloader`；如果 `APP_KEY` 为空，则执行 `key:generate`。
5. 当前端有 `package.json` 时，进行前端的安装和构建。
6. `storage:link`、`migrate --force`（开启时）、`optimize`。
7. *上线之前* 钩子。
8. 以一步原子操作将 `current` 切换到新版本，重新加载 PHP-FPM 并平滑重启队列工作进程。
9. *上线之后* 钩子，然后是**健康检查**：通过站点自身的 Web 服务器向健康地址（默认 `/up`）发出请求。如果失败，`current` 会切回上一个版本。

保留最近 5 个版本（可更改）。其中任一版本上的 **返回此版本** 可在不中断服务的情况下切回（数据库迁移不会回滚）。**每次部署前备份数据库** 可作为安全网。每次部署的完整日志保留在页面上。

### 推送时部署

在 部署 下，**自动部署** 会提供一个 webhook URL：

```
https://panel.example.com:8443/hooks/deploy/<token>
```

通过已连接账户选择的仓库已经有它。否则，将其添加到仓库的 webhook 中（GitHub：内容类型 JSON，push 和 pull request 事件；GitLab：push 和 merge request 事件；Bitbucket：push 和 pull request）。推送到应用程序的分支会触发部署；推送到其他分支会被忽略。URL 中的令牌就是机密，请妥善保密。

从 CI 部署时，可以 POST 到同一 URL（带 `?ref=<branch, tag or commit>`），或使用带部署令牌的命令行（见下文）。

## 预览

开启 **Pull request 预览** 后，每个 pull request（或 merge request）都会在 `pr-<number>.<domain>` 获得应用程序的独立副本，拥有自己的 SQLite 数据库（安装时运行迁移）、自己的证书和 DNS 记录，以及仅用于预览的 `.env` 值。它会在每次推送到该 pull request 时更新，并在 pull request 关闭时删除。来自 fork 的 pull request 会被忽略。**打开分支预览** 可为分支手动执行同样的操作。默认每个应用程序最多 5 个预览。

## 环境

共享的 `.env` 以表格或文本形式呈现，带有搜索、与 `.env.example` 的比较（以及一个用于添加缺失项的按钮），以及每次保存的历史记录，可以恢复。保存会重建配置缓存并重启工作进程。

- **连接 Redis** 会为此应用程序启动一个专用的 Redis 实例（自己的密码、128 MB、以站点用户身份运行），并写入 `REDIS_*` 值。
- **创建并连接数据库** 对数据库执行同样的操作。

### 邮件

站点的邮件只有在使用邮箱登录时才能离开此服务器，就像任何邮件客户端一样：通过 SMTP 连接到邮件服务器的名称的 587 端口（STARTTLS），以邮箱地址作为用户名，并以该地址作为发件人。`sendmail`（PHP 的 `mail()`）对站点用户被拒绝，服务器上未经登录的 SMTP 不会被中继到任何地方，因为没有登录的邮件正是被入侵站点所发送的东西。

Laravel 的 `.env.example` 不会从这里发送任何内容（`MAIL_MAILER=log`，或 SMTP 到 `127.0.0.1:2525`，以及 `hello@example.com`）。当邮件服务器已设置好而应用程序的设置无法发送时，环境 会说明问题所在，概览 会在邮件一行上显示出来。**连接邮箱** 会选择站点的一个邮箱，检查其密码，并写入 `MAIL_MAILER=smtp`、`MAIL_HOST`、`MAIL_PORT=587`、`MAIL_USERNAME`、`MAIL_PASSWORD` 和 `MAIL_FROM_ADDRESS`（可撤销；之前的文件留在历史记录中）。如果没有邮箱，它会链接到邮件域名以创建一个。使用自己的 SMTP 服务器或 SES、Postmark 等邮件 API 的应用程序不会被改动；只会报告示例发件人地址。

## 命令

以站点用户的身份运行 Artisan、Composer 或包管理器的命令，实时显示输出，保存你常用的命令，并查看最近的运行。**Tinker** 在应用程序内打开交互式会话：变量在多次输入之间保留，你写的内容会针对真实数据库运行。

## 队列

队列工作进程作为 systemd 服务以站点用户身份运行：名称、按顺序排列的队列（`high,default`）、连接、进程数，以及 timeout、tries、backoff、sleep、max jobs、max time 和 memory。**失败的作业** 会列出它们，可重试和删除。工作进程会在每次部署时平滑重启。

## 调度器

每分钟开启 Laravel 的 `schedule:run`（一个 systemd 计时器），列出应用程序的计划任务及其下次和上次运行时间，并可立即运行其中一个。每个任务都有自己的开关：关闭的任务到期时会被跳过，而无需更改应用程序的代码（Cpx 随后通过一个小型运行器启动 `schedule:run`，将这些任务标记为已跳过）。**立即运行** 仍会运行已关闭的任务。

## 进程

长时间运行的进程，每个都是一个 systemd 服务：

- **Horizon**：开启后，它处理队列，队列 中的工作进程会停止。
- **Octane**（FrankenPHP、Swoole 或 RoadRunner）：Nginx 将动态请求发送给它；工作进程，以及一个请求上限，达到后工作进程会更新。
- **Reverb**：WebSockets，由 Nginx 代理。
- **自定义**：任意命令，例如 `php artisan mqtt:listen`。

Octane 和 Reverb 监听 127.0.0.1，端口由 Cpx 从 20000 到 29999 中选择。

## 日志

应用程序自己的日志文件，带有级别筛选、搜索和实时跟踪。发送失败（sendmail 被拒绝、未登录的 SMTP、邮箱密码错误、发件人不是该邮箱）会出现一行说明其含义，并附有邮件设置的链接。

## 维护模式

- **Cpx 维护页面** 或 **自定义 HTML**：在应用程序继续运行的同时，Nginx 以 503 显示该页面。**允许的 IP 地址** 和 **绕过链接**（为你的团队设置的 cookie）可以正常查看站点。
- **应用程序自己的页面**：使用你的 `errors/503` 视图运行 `php artisan down`；队列工作进程也会等待。

零停机部署无需维护模式。

## 备份

应用程序自己的备份，独立于站点备份：在线版本的代码（含 `vendor`，不含 `node_modules`）、`.env`、`storage` 中上传的文件（不含 cache、sessions 和 logs），以及数据库（mysqldump、pg_dump 或 SQLite 文件）。可立即创建，或按计划创建（每天或每周，并保留一定数量），可下载并部分恢复，并会先对当前状态进行安全备份。

## 应用程序模板

工具与设置 → **应用程序模板**（完全管理员）一次性描述你自己的 Laravel 应用程序，以便一步安装到任意站点，并将新版本推送到运行它的每个站点。模板是此服务器上面板数据库中的数据；Cpx 仓库中没有任何关于它们的内容。每次安装都是独立的：有自己的代码、数据库和 `.env`。

模板从两种来源之一获取代码：

| 来源 | |
|--------|---|
| **Git 仓库**（Cpx 负责安装和更新） | 从已连接的 Git 账户选择的仓库，或公共地址，位于某个**标签**或**分支**。每次安装都是普通的 Laravel 部署（版本、回滚、工作进程）。对于私有仓库，Cpx 会为每个站点创建一个只读部署密钥，并通过模板的账户添加它。 |
| **发布包**（应用程序自行更新） | 一个现成的 zip（含 `vendor/` 和已构建的前端）：最新的 GitHub release 中匹配名称模式（`*.zip`）的资源，或一个固定的 https 地址。它会被解压到站点的 `app/` 文件夹，站点根目录变为 `app/public`，Cpx 之后不会再部署它：应用程序从其自己的面板自行更新。**站点** 选项卡显示每个站点从其 `VERSION` 文件报告的版本。 |

模板页面有四个选项卡：

- **常规**：名称和描述、来源和版本、PHP 版本、数据库（新建一个名为 `<prefix>_<template>` 的 MySQL 或 PostgreSQL 数据库、SQLite，或不使用）、前端构建、队列工作进程、调度器、更新行为和谁可以安装它。**客户也可以在自己的站点上安装它** 默认关闭；客户只能看到名称和描述。
- **环境（.env）**：安装时写在 `.env.example` 之上的行（留空：由应用程序自己的安装程序写入 `.env`），以及最多 10 个**安装问题**：文本、机密文本或文件（最大 256 KB，写入 `storage/app/cpx/`，例如许可证文件）。更新永远不会触及 `.env`。
- **设置步骤**：首次安装后运行的一次性命令，每行一条，以 `php artisan`、`composer`、`npm`、`pnpm`、`yarn` 或 `bun` 开头（最多 20 条）。它们以站点用户身份按顺序运行，并在首次失败时停止。**创建第一个管理员** 会在安装表单上要求输入名称和电子邮件；Cpx 生成密码，向发起安装的人显示一次，在日志中隐藏它，并在设置完成时忘记它。Git 模板还会在这里有其部署钩子和迁移。
- **站点**：运行该模板的站点及其版本，针对单个站点的 **更新**，针对所有落后站点的 **全部更新到 …**（逐个进行，可选择在首次失败时停止），以及 **安装到站点**。

占位符可用于 `.env` 行和命令中：

| 占位符 | |
|-------------|---|
| `{site.domain}`、`{site.url}`、`{site.path}` | 站点的名称、地址（获得证书后为 https）和应用程序的文件夹。 |
| `{customer.name}`、`{customer.email}` | 站点的客户。 |
| `{db.connection}`、`{db.host}`、`{db.port}`、`{db.name}`、`{db.user}`、`{db.password}` | 安装所用的数据库。 |
| `{admin.name}`、`{admin.email}`、`{admin.password}` | 第一个管理员。 |
| `{ask.KEY}`、`{file.KEY}` | 一个答案，或已上传文件的完整路径。 |
| `{random:N}` | N 个随机字母和数字（8 到 64）。 |

数据库密码、管理员密码和机密答案在安装日志中会被替换为 `••••••`。答案在设置运行之前以加密形式存储。

**安装。** 站点 → **添加站点** → **应用程序** 会创建站点、获取其证书，然后安装模板；Laravel → **安装 Laravel 应用程序** → **从模板** 会在现有站点上安装。进度会实时显示在应用程序页面上；安装失败会保留其答案，以便 **重试** 可以重复执行。

**更新** Git 模板：更改其标签（或推送到其分支），然后从 站点 选项卡更新。每个站点都会获得数据库备份、维护页面（健康检查会被放行）、带迁移的新版本，并在无法启动时回到上一个版本。

**导出 / 导入** 以 JSON 在面板之间移动模板。Git 账户和关联的站点不会包含在内；`.env` 行会包含在内。导入的模板在你明确允许之前永远不会对客户开放。

示例，一个从发布包安装的自更新应用程序（设置命令写成一行）：

```
php artisan app:install --no-interaction --url={site.url} --db-database={db.name} --db-username={db.user} --db-password={db.password} --admin-email={admin.email} --admin-password={admin.password} --license={file.LICENSE}
```

## 访问与 API

无需服务器账户或主机登录即可让人们访问某个应用程序。通过电子邮件邀请；他们通过链接设置密码。

| 角色 | 可以 |
|------|-----|
| 所有者 | 一切，包括人员、API 密钥、恢复备份和移除应用程序 |
| 开发者 | 部署、预览、命令和 Tinker、`.env`、队列、进程、创建备份、维护模式 |
| 只读 | 查看状态、部署和日志；不能查看 `.env` 或备份；不能更改任何内容 |

服务器管理员拥有每个应用程序。团队成员只能看到他们被添加到的应用程序。

**部署密钥**（`sfx_…`）用于 CI。*部署* 密钥可部署、跟踪部署以及打开和移除预览；*开发者* 密钥还可使用 `.env`、命令、队列、维护模式和日志。

### GitHub Actions 示例

```yaml
- name: Deploy
  run: |
    curl -fsSL https://panel.example.com:8443/cli/install.sh | sh
    cpx deploy --ref "$GITHUB_SHA" --wait
  env:
    CPX_URL: https://panel.example.com:8443
    CPX_TOKEN: ${{ secrets.CPX_TOKEN }}
```

`--wait` 会跟踪部署，如果失败则使作业失败。请参阅[命令行参考](cli.md)和 [API](api.md)。
