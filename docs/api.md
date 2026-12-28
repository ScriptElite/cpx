# API 参考

面板的 REST API 位于 `https://<panel>:8443/api/v1`。`cpx` 命令行使用它，你的计费系统、脚本或监控也可以使用。

## 认证

以 bearer token 的形式发送密钥：

```sh
curl -H "Authorization: Bearer sfx_panel_..." https://panel.example.com:8443/api/v1/sites
```

密钥有三种：

| 密钥 | 创建位置 | 作用 |
|-----|------------|---------|
| **面板 API 密钥**（`sfx_panel_…`） | 设置 → API 密钥（完全管理员） | 代表创建它的完全管理员。*读取*密钥只能执行 `GET`；*写入*密钥可以更改内容。可选的地址允许列表和过期时间（默认一年）。 |
| **命令行密钥**（`sfx_panel_…`） | `cpx login`，在浏览器中批准；列在账户安全下 | 代表其所属人员，限于其角色：客户只能访问自己的主机，只读管理员不能更改任何内容。有效期 365 天。 |
| **应用程序令牌**（`sfx_…`） | Laravel → 应用程序 → 访问与 API | 仅限一个 Laravel 应用程序。*部署*令牌可部署和管理预览；*开发者*令牌还可使用 `.env`、命令、队列、维护和日志。 |

每个密钥只存储哈希值；密钥在创建时仅显示一次。

## 约定

- 请求和响应均为 JSON。成功的响应带有 `data`；大多数更改还会带有便于阅读的 `message`。
- 消息遵循 `Accept-Language`（`tr` 或 `en`）。
- 长时间操作返回 `202 Accepted` 并在后台运行；通过响应中指定的 `GET` 端点或某次运行的日志来跟踪它们。
- 错误为 `{"message": "..."}`，并附带：

  | 状态码 | |
  |--------|---|
  | 401 | 没有密钥，或密钥未知、已吊销或已过期 |
  | 403 | 不允许：只读密钥、地址不在允许列表中、仅限管理员、套餐不包含的功能 |
  | 404 | 未找到，或不属于你 |
  | 409 | 当前无法执行（部署已在运行、服务器繁忙） |
  | 422 | 验证失败；`errors` 列出相关字段 |
  | 429 | 每分钟超过 60 个请求；`Retry-After` 说明何时重试 |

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

## 我的身份

| | |
|-|-|
| `GET /me` | 密钥对应的人员、角色、客户、应用程序以及服务器版本 |
| `DELETE /me` | 吊销发起请求的命令行密钥（`cpx logout`） |

## Laravel 应用程序

为应用程序令牌以及人员在其应用程序角色范围内的密钥而设。`{domain}` 是应用程序的站点。

| | 请求体 / 查询参数 | 需要 |
|-|--------------|-------|
| `GET /apps` | | 任意密钥 |
| `GET /apps/{domain}` | | view |
| `POST /apps/{domain}/deploy` | `ref`（分支、标签或提交）、`migrate`、`frontend` | deploy |
| `GET /apps/{domain}/deployments` | `?limit=` | view |
| `GET /apps/{domain}/deployments/{number}` | | view |
| `POST /apps/{domain}/rollback` | `to`（部署编号；默认前一个） | deploy |
| `POST /apps/{domain}/previews` | `branch` | deploy |
| `DELETE /apps/{domain}/previews/{name}` | | deploy |
| `GET /apps/{domain}/runs/{run}` | `?offset=`：部署或命令日志的下一部分，带有 `done` | view |
| `GET /apps/{domain}/env` | | operate |
| `PUT /apps/{domain}/env` | `content`：整个 `.env` | operate |
| `PATCH /apps/{domain}/env` | `set` {key: value}、`unset` [keys] | operate |
| `POST /apps/{domain}/commands` | `tool`：`artisan`、`composer`、`npm`、`pnpm`、`yarn` 或 `bun`；`command` | operate，客户还需套餐包含 shell 功能 |
| `GET /apps/{domain}/commands/{id}` | | view |
| `GET /apps/{domain}/queues` | | view |
| `GET /apps/{domain}/queues/failed` | | view |
| `POST /apps/{domain}/queues/restart` | | operate |
| `POST /apps/{domain}/queues/retry` | `id`（留空：全部） | operate |
| `GET /apps/{domain}/maintenance` | | view |
| `POST /apps/{domain}/maintenance` | `down`、`mode`（`cpx`、`custom`、`app`）、`allow` [addresses]、`secret`、`retry`、`html` | operate |
| `GET /apps/{domain}/logs` | `?level=&search=&file=&limit=` | view |

*view* 是任意令牌或应用程序成员；*deploy* 是部署令牌或开发者；*operate* 是开发者令牌或开发者。

从 CI 部署：

```sh
curl -X POST -H "Authorization: Bearer $CPX_TOKEN" -H "Content-Type: application/json" \
  -d "{\"ref\": \"$GITHUB_SHA\"}" https://panel.example.com:8443/api/v1/apps/api.example.com/deploy
```

推送 webhook（`POST /hooks/deploy/<token>`）在 [Laravel](laravel.md#deploying-on-push) 中说明。

## 服务器、客户和服务

仅限管理员。只读管理员只能执行 `GET`。

| | 请求体 / 查询参数 |
|-|--------------|
| `GET /server` | 主机名、面板地址和端口、版本、时区、站点和客户数量，以及未解决的问题 |
| `GET /customers` | |
| `POST /customers` | `name`、`email`、`username`（系统用户）、`company`、`phone`、`package_id`。返回客户信息以及用于发送给客户的 `invitation_url`。 |
| `GET /customers/{id}` | 包含相对于套餐限额的使用情况 |
| `POST /customers/{id}/suspend` | `reason`（不会显示给客户） |
| `POST /customers/{id}/unsuspend` | |
| `GET /packages` | 套餐及其限额 |
| `GET /services` | |
| `GET /services/{unit}` | |
| `GET /services/{unit}/logs` | `?lines=` |
| `POST /services/{unit}/{start\|stop\|restart}` | |

## 主机

管理员可访问所有内容；客户可在其套餐范围内访问自己的主机。DNS、邮件和备份需要套餐包含相应功能。

### 站点和域名

| | 请求体 / 查询参数 |
|-|--------------|
| `GET /sites` | `?customer=<id>` |
| `POST /sites` | `domain`、`php_version`、`www`（默认 true）、`preferred_host`（`bare` = 不含 www，默认值；`www`；`none` = 两者都可打开站点）、`customer_id`、`account`（系统用户）。`202`：站点正在准备中。 |
| `GET /sites/{domain}` | |
| `DELETE /sites/{domain}` | 删除站点及其电子邮件、数据库（先转储）和系统用户，并在 备份 中保留整个站点的备份之后进行。`?keep_dns=1` 保留 DNS 区域；`?backup=0`（管理员）跳过备份。 |
| `GET /sites/{domain}/domains` | 子域名、别名和重定向 |
| `POST /sites/{domain}/subdomains` | `name`、`root`（站点内的文件夹） |
| `POST /sites/{domain}/aliases` | `name`、`dns`（创建一个区域） |
| `POST /sites/{domain}/redirects` | `source`（一个域名，或以 `/` 开头的路径）、`target`、`code`（301 或 302）、`keep_path`、`www`、`dns` |
| `DELETE /sites/{domain}/domains` | `?name=` 子域名、别名或重定向来源 |

### 证书

| | 请求体 |
|-|------|
| `GET /certificates` | |
| `GET /sites/{domain}/ssl` | |
| `POST /sites/{domain}/ssl` | `wildcard`、`only_domain` |
| `POST /sites/{domain}/ssl/renew` | |
| `PUT /sites/{domain}/ssl/https` | `redirect` |

### DNS

| | 请求体 |
|-|------|
| `GET /dns/zones` | |
| `GET /dns/zones/{zone}` | 包含其记录 |
| `POST /dns/zones/{zone}/records` | `type`（`A`、`AAAA`、`CNAME`、`MX`、`TXT`、`NS`、`SRV`、`CAA`）、`name`（留空：区域本身）、`content`、`priority`、`ttl`（60–604800） |
| `DELETE /dns/zones/{zone}/records/{id}` | |

### 邮件

| | 请求体 |
|-|------|
| `GET /mail/domains` | |
| `GET /mail/domains/{domain}` | 邮箱和转发器 |
| `POST /mail/domains` | `name`：为域名开启电子邮件 |
| `POST /mail/domains/{domain}/mailboxes` | `name`、`password`（留空：生成并只返回一次）、`quota_mb` |
| `PATCH /mail/domains/{domain}/mailboxes/{name}` | `password`、`generate`、`quota_mb` |
| `DELETE /mail/domains/{domain}/mailboxes/{name}` | |
| `PUT /mail/domains/{domain}/forwarders/{name}` | `to`（地址）。`{name}` 为 `*` 表示全收。 |
| `DELETE /mail/domains/{domain}/forwarders/{name}` | |

### 数据库

| | 请求体 / 查询参数 |
|-|--------------|
| `GET /databases` | `?site=&server=` |
| `POST /databases` | `site`、`name`、`user`、`password`（留空：生成并只返回一次）、`access`（`all`、`readwrite`、`readonly`）、`server`（`mysql` 或 `postgresql`） |
| `GET /databases/{name}` | |
| `DELETE /databases/{name}` | 转储会保留 30 天 |

### 备份

| | 请求体 / 查询参数 |
|-|--------------|
| `GET /backups` | `?site=&limit=` |
| `POST /backups` | `site`（留空：整个服务器，仅管理员） |
| `GET /backups/{id}` | |
| `POST /backups/{id}/restore` | `site`、`parts`（`files`、`databases`、`mail`、`dns`、`certificates`）、`safety`（先备份当前状态；默认 true） |
| `GET /restores/{id}` | |

## 命令行登录

`POST /cli/login` 和 `POST /cli/login/token` 是 `cpx login` 使用的、需在浏览器中批准的登录；你无需自己调用它们。
