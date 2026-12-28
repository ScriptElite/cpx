# 更新

Cpx 从其 GitHub Releases 自行更新。更新会替换面板、代理程序和命令行；Ubuntu 的软件包和客户的软件（PHP、MySQL、Nginx……）在软件下单独更新（其 Ubuntu 更新标签页，参见[服务、PHP 与软件](services.md#ubuntu-updates)）。

## 从面板更新

**设置 → 更新** 每天 04:30 检查（`cpx:update-check`），并显示新版本及其发布说明。在你按下**更新**之前不会安装任何内容。之后：

1. 面板会自行备份（数据库和设置；这些备份保留 30 天）；
2. 新版本会解压到 `/opt/cpx/releases/<version>`，与正在运行的版本并列，其校验和会根据 `SHA256SUMS` 验证；
3. 面板进入维护状态约一分钟：站点、邮件和 DNS 继续运行；
4. 运行迁移，`/opt/cpx/current` 切换到新版本；
5. 代理程序和面板的服务重启，健康检查最多等待 90 秒，等待面板的 `/up` 及其 worker。

如果健康检查失败，上一个版本**及其数据库**会自行恢复。进度和完整日志会留在页面上，每次更新都会列在更新历史中。

**返回到上一个版本** 会回到前一个版本，并回滚其迁移。上一个版本会保留在服务器上，直到下一次更新。

## 更新策略

- **通道**：*稳定版* 只接收已发布的版本。*Beta* 还会接收预发布版本（如 `v0.2.0-beta.1` 的标签）；不建议在线上服务器使用。
- **保留的版本数量**（存放在磁盘上）。

## 从命令行

```sh
sudo -u cpx php8.5 /opt/cpx/current/panel/artisan cpx:update --check
sudo -u cpx php8.5 /opt/cpx/current/panel/artisan cpx:update
sudo -u cpx php8.5 /opt/cpx/current/panel/artisan cpx:update --rollback
```

## 说明

- 版本会使用同一版本中的 SHA-256 校验和进行验证；它们尚未签名。
- 更新来自 `https://api.github.com/repos/ScriptElite/cpx`（`/etc/cpx/panel.json` 中的 `source`，由 `install.sh --source` 设置）。
