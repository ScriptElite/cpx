<?php

return [

    // 发行版的 VERSION 文件（由 scripts/build-release.sh 写入）；
    // 从 git 检出的版本则为 "dev"。
    'version' => is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : env('CPX_VERSION', 'dev'),

    // 面板显示时间及运行计划任务所用的时区。在“工具与设置 → 常规”
    // 中与服务器自身的时区一起设置；无论如何，日期都以 UTC 存储。
    'timezone' => env('CPX_TIMEZONE', 'UTC'),

    // 面板支持的语言，各以其本名列出。英语是源语言：视图和代码以英文
    // 编写，lang/zh.json 保存中文。服务器的默认语言（工具与设置 → 常规）
    // 初始取自 CPX_LOCALE：当 install.sh 以 --lang zh 或 --lang en 运行时，
    // 分别为中文或英文。安装页面的语言选择会替换它。
    'locales' => ['zh' => '简体中文', 'en' => 'English'],
    'locale' => env('CPX_LOCALE', 'zh'),

    // 供开发者电脑使用的 cpx 命令行二进制文件（linux 和 darwin、amd64 和
    // arm64），以及 SHA256SUMS 和 install-cli.sh：位于发行版的 downloads/
    // 文件夹中。面板在 /cli/install.sh 和 /cli/download/<file> 处提供它们。
    'cli_downloads' => env('CPX_CLI_DOWNLOADS', dirname(base_path()).'/downloads'),

    // 监控可用空间的文件系统（通知）。
    'disk_paths' => ['/', '/home', '/var'],

    /*
    |--------------------------------------------------------------------------
    | Cpx 代理
    |--------------------------------------------------------------------------
    |
    | 面板从不以 root 身份运行。特权服务器操作通过本地 Unix 套接字、
    | 使用 JSON-RPC 2.0 发送给 cpx-agent。
    |
    */

    'agent' => [
        'socket' => env('CPX_AGENT_SOCKET', '/run/cpx-agent/agent.sock'),
        'timeout' => (float) env('CPX_AGENT_TIMEOUT', 5),
        // 等待验证并重新加载服务的更改的秒数。
        'job_timeout' => (float) env('CPX_AGENT_JOB_TIMEOUT', 120),
        // 等待证书（含验证）的秒数。
        'ssl_timeout' => (float) env('CPX_AGENT_SSL_TIMEOUT', 300),
        // 等待 Laravel 部署或从面板运行的命令的秒数；
        // 代理会在 30 分钟后停止命令。
        'deploy_timeout' => (float) env('CPX_AGENT_DEPLOY_TIMEOUT', 1900),
        // 等待应用备份或还原的秒数；代理会在两小时后停止。
        'backup_timeout' => (float) env('CPX_AGENT_BACKUP_TIMEOUT', 7300),
        // 等待整机备份或从备份还原站点的秒数；代理会在十二小时后
        // 停止。
        'server_backup_timeout' => (float) env('CPX_AGENT_SERVER_BACKUP_TIMEOUT', 43300),
        // 等待从“软件”安装软件的秒数；仅 ClamAV 首次下载病毒库
        // 就可能需要数分钟。
        'component_timeout' => (float) env('CPX_AGENT_COMPONENT_TIMEOUT', 1750),
        // 等待数据库服务器主版本升级的秒数：每个数据库都会被
        // 导出、复制和统计。
        'upgrade_timeout' => (float) env('CPX_AGENT_UPGRADE_TIMEOUT', 43300),
        // 等待 Ubuntu 软件包升级的秒数；apt 会先等待
        // unattended-upgrades 最多十分钟。
        'packages_timeout' => (float) env('CPX_AGENT_PACKAGES_TIMEOUT', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | SSL 证书
    |--------------------------------------------------------------------------
    |
    | 在向 Let's Encrypt 申请之前，面板会检查每个名称是否解析到本服务器，
    | 因此 DNS 在别处的域名会改为等待，而不会耗尽 Let's Encrypt 的
    | 验证失败次数上限。使用 dry-run 代理进行本地开发时，可关闭此检查。
    |
    */

    'cloudflare' => [
        // Cloudflare 的 v4 API；仅在开发时使用其他地址。
        'api' => env('CPX_CLOUDFLARE_API', 'https://api.cloudflare.com/client/v4'),
    ],

    'ssl' => [
        'check_dns' => (bool) env('CPX_SSL_CHECK_DNS', true),
        // Let's Encrypt 证书在到期前这么多天续期。
        'renew_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | 电子邮件
    |--------------------------------------------------------------------------
    |
    | 邮件域页面会在公共 DNS 中查找该域的记录，以显示 MX、SPF、DKIM 和
    | DMARC 是否已生效。本地开发和测试时可关闭这些查找。
    |
    */

    'mail' => [
        'check_dns' => (bool) env('CPX_MAIL_CHECK_DNS', true),
        // 面板自身的邮件（通知、邀请）经由本服务器的邮件服务器交给
        // sendmail。当 Postfix 的 sendmail 无法写入邮件队列时会无限等待，
        // 因此超过这么多秒仍未完成的会被终止。
        'sendmail' => env('CPX_SENDMAIL', '/usr/sbin/sendmail'),
        'sendmail_timeout' => (int) env('CPX_SENDMAIL_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI
    |--------------------------------------------------------------------------
    |
    | 助手会与 Anthropic 的 API 或任何兼容 OpenAI 的 API 通信；提供方、
    | 模型和可选的基础地址保存在 AI 设置页面。此处的 base_url 是备用
    | 地址，例如代理。
    |
    */

    'ai' => [
        'base_url' => env('CPX_AI_BASE_URL') ?: null,
        // 一次回答中向模型发起的请求数，包含工具调用。
        'max_steps' => 16,
        'max_tokens' => 16000,
        // 等待一次响应的秒数。
        'timeout' => (float) env('CPX_AI_TIMEOUT', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | 软件目录
    |--------------------------------------------------------------------------
    |
    | 一个可选的 JSON 文件，其名称、描述和隐藏条目可在不发布新版本的
    | 情况下调整软件页面（参见 RemoteCatalog）。
    |
    */

    'components' => [
        'catalog_url' => env('CPX_CATALOG_URL', 'https://cpx.pp.ua/api/software.json'),
    ],

];
