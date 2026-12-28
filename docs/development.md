# 开发

如何从代码检出运行 Cpx，以及保护它的测试。请阅读
[CONTRIBUTING.md](../CONTRIBUTING.md) 了解基本规则，阅读
[架构](architecture.md)了解各部分的组合方式。

您需要 PHP 8.3 或更新版本（生产环境运行 8.5）、Composer、Node.js 22 或
更新版本、PostgreSQL 16 或更新版本，以及 Go 1.26 或更新版本（go.mod 中的
工具链行会获取构建发行版所用的版本）。您不需要 root：代理程序有一个试运行模式，
会将其对服务器的每一处更改保留在临时目录下。

## 面板

```sh
cd panel
composer install
cp .env.example .env
php artisan key:generate
# create a PostgreSQL database and user, then set DB_* in .env
php artisan migrate
npm install && npm run build
php artisan cpx:admin   # create the administrator account
php artisan serve
php artisan queue:work     # in a second terminal: runs site jobs
php artisan queue:work backups --queue=backups  # backups and restores, which run for hours
php artisan schedule:work  # in a third terminal: certificate renewals
```

在生产环境中，调度器从 cron 运行（`* * * * * php artisan schedule:run`）。

使用试运行代理程序时，证书来自模拟的 CA。在 `panel/.env` 中设置
`CPX_SSL_CHECK_DNS=false`，使面板在请求证书之前不等待公共 DNS 指向您的机器，
并设置 `CPX_MAIL_CHECK_DNS=false` 以跳过邮件记录的公共查询。

若没有 root，请以试运行模式运行代理程序：它会将其对服务器的每一处更改保留在
临时目录下，并只记录它将运行的命令。

```sh
../agent/bin/cpx-agent -dry-run -root /tmp/cpx-root -socket /tmp/cpx-agent.sock
# and in panel/.env: CPX_AGENT_SOCKET=/tmp/cpx-agent.sock
```

Cpx AI 是内置助手，它使用管理员在 Cpx AI → 设置下输入的密钥调用 Claude API；
该密钥使用面板的 `APP_KEY` 加密存储。它的回答在队列上运行，因此在您试用时
请保持一个工作进程运行（`php artisan queue:work`）。它通过面板自己的服务读取
面板状态，并且只通过这些服务更改内容；它没有 shell，绝不直接与代理程序通信。
`CPX_AI_BASE_URL` 将其指向另一个 API 端点，例如代理。

客户登录同一面板，并且只能在自己的套餐范围内看到自己的站点、DNS、邮件、证书
和 Laravel 应用。磁盘使用量由代理程序每 30 分钟测量一次（`cpx:disk-usage`），
流量则通过监控样本每分钟累加，因此请保持调度器运行
（`php artisan schedule:work`）以观察配额的填充。

备份在它们自己的队列上运行，因此长时间备份绝不会耽误站点任务；请保持上面的
`backups` 工作进程运行。调度器会启动计划备份（`cpx:backups`，每五分钟一次）。
手动复制到服务器的归档放入 `/var/lib/cpx/backups/import/`，并显示在
备份 → 导入界面下。无法导入 cPanel 和 Plesk 备份。要从整机备份重建服务器，
请安装 Cpx、相同的数据库服务器和邮件，列出备份（打开导入，或扫描其目标），
然后运行：

```sh
php artisan cpx:restore-server            # lists the whole-server backups
php artisan cpx:restore-server KEY --panel --sites
```

测试需要一个名为 `cpx_test` 的 PostgreSQL 数据库（参见 `panel/phpunit.xml`）。
Cpx AI 测试使用假的 Claude API 应答，因此不需要密钥：

```sh
php artisan test
```

## 代理程序

```sh
cd agent
go test ./...
CGO_ENABLED=0 go build -o bin/cpx-agent ./cmd/cpx-agent
sudo ./bin/cpx-agent -socket /run/cpx-agent/agent.sock
```

代理程序针对真实 Nginx 和 PHP-FPM 的资源调配测试需要 root 并会更改机器，
因此仅在一次性服务器或虚拟机上运行：

```sh
sudo go test -tags realhost -run TestRealHost ./internal/site
```

备份测试会将一个真实站点（文件、一个 MySQL 数据库和一个邮箱）备份到本地磁盘、
兼容 S3 的存储以及同一台机器上的 SFTP，销毁它并恢复它。将它指向任何兼容 S3 的
服务器（CI 使用 moto 的），否则它使用进程内的 S3：

```sh
sudo env "PATH=$PATH" CPX_S3_ENDPOINT=http://127.0.0.1:9000 CPX_S3_ACCESS_KEY=... CPX_S3_SECRET_KEY=... \
  go test -tags realhost -run TestRealHost ./internal/backup
```

面板自己的真实服务器测试（客户的站点、磁盘配额和暂停）会与以 root 运行的
代理程序通信，在同类带有 Nginx 和 PHP-FPM 8.3 的一次性机器上：

```sh
sudo env "PATH=$PATH" CPX_REALHOST=1 CPX_AGENT_SOCKET=/run/cpx-agent/agent.sock php artisan test --testsuite=RealHost
```

要针对真实的代理程序二进制文件运行面板的代理程序集成测试：

```sh
CPX_AGENT_BIN=../agent/bin/cpx-agent php artisan test --testsuite=Integration
```

## 命令行

```sh
cd cli
go test ./...
go build -o bin/cpx ./cmd/cpx
./bin/cpx login http://localhost:8000
```

CI 针对真实面板和代理程序执行的端到端运行（创建站点、由 Nginx 提供服务并通过
`cpx` 删除）需要与代理程序的真实服务器测试相同的一次性机器：
`scripts/ci/cli-e2e.sh`。

## 翻译

面板的文本在 `__()` 内以英文书写，并在 `panel/lang/zh.json` 中翻译；代理程序
和命令行也以英文书写，`T()` 作为面向人员的消息标记。在提交拉取请求之前检查
面板和代理程序：

```sh
cd panel
php artisan cpx:lang-check --agent=../agent
```

Go 测试（在 `agent/` 和 `cli/` 中的 `go test ./internal/i18n`）会在代码中
任何位置残留土耳其字母时失败。

## 命令行参考

[`docs/cli.md`](cli.md) 由命令树生成。在更改命令、选项或帮助文本之后：

```sh
cd cli
go test ./internal/app -run TestReferenceIsCurrent -update
```

## 发行

推送 `v*` 标签，或从 Actions 标签页在 `main` 上以某个版本运行 Release 工作流，
会运行 [`.github/workflows/release.yml`](../.github/workflows/release.yml)，
它使用 [`scripts/build-release.sh`](../scripts/build-release.sh) 构建，并发布
一个 GitHub Release，其说明位于 `release-notes/<version>.md` 中，以英文书写
（参见 [release-notes/README.md](../release-notes/README.md)）。要在本地尝试
构建（需要上述工具以及 Composer 和 npm 的网络访问）：

```sh
CPX_ARCHES=amd64 scripts/build-release.sh 0.1.0 dist
```
