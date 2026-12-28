<?php

namespace App\Services\Databases;

use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;

/**
 * 客户数据库所运行其上的数据库服务器：MySQL 或 MariaDB
 * （二者之一，服务器名为 "mysql"）以及 PostgreSQL，还有位于 Cpx 自有 Web 服务器上的
 * Web 数据库管理器（phpMyAdmin、Adminer）。
 *
 * 搭建进度保存在 "databases.setup" 设置中：state 为
 * installing、ready 或 failed，以及所请求的产品、正在运行的步骤
 * 和错误。
 */
class DatabaseServers
{
    public const MYSQL = 'mysql';

    public const POSTGRESQL = 'postgresql';

    /** 产品：键 => [服务器, 标签]。 */
    public const PRODUCTS = [
        'mysql' => [self::MYSQL, 'MySQL'],
        'mariadb' => [self::MYSQL, 'MariaDB'],
        'postgresql' => [self::POSTGRESQL, 'PostgreSQL'],
    ];

    /** Web 数据库管理器监听的端口（HTTPS）。 */
    public const DEFAULT_PORT = 8443;

    /** @var array<string, mixed>|null db.status，每个请求只取一次 */
    private ?array $status = null;

    /** @var array<string, string>|null */
    private ?array $products = null;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * agent 的 db.status：servers.{mysql,postgresql} 和 manager；无法
     * 连接 agent 时为 null。提供 $error 时会设置原因。
     *
     * @return array<string, mixed>|null
     */
    public function status(?string &$error = null): ?array
    {
        if ($this->status !== null) {
            return $this->status;
        }
        try {
            $this->status = (array) $this->agent->call('db.status');
        } catch (AgentException $e) {
            $error = $e instanceof AgentUnavailableException ? null : $e->reason;

            return null;
        }
        // 记住哪个产品为 "mysql" 提供服务，供标签使用。
        $products = [];
        foreach ($this->status['servers'] ?? [] as $server => $s) {
            if ($s['installed'] ?? false) {
                $products[$server] = $s['product'];
            }
        }
        if ($products !== $this->products()) {
            Setting::put('databases.products', $products);
            $this->products = $products;
        }

        return $this->status;
    }

    /**
     * 已安装的服务器，以 服务器 => 产品 表示，按最近一次所见。
     *
     * @return array<string, string>
     */
    public function products(): array
    {
        return $this->products ??= Setting::get('databases.products', []);
    }

    /**
     * 已安装的服务器：mysql 在前。
     *
     * @return list<string>
     */
    public function installed(): array
    {
        return array_values(array_intersect([self::MYSQL, self::POSTGRESQL], array_keys($this->products())));
    }

    public function isInstalled(string $server): bool
    {
        return isset($this->products()[$server]);
    }

    /**
     * 某服务器的 "MySQL"、"MariaDB" 或 "PostgreSQL"。
     */
    public function label(string $server): string
    {
        $product = $this->products()[$server] ?? $server;

        return self::PRODUCTS[$product][1] ?? ($server === self::POSTGRESQL ? 'PostgreSQL' : 'MySQL');
    }

    /**
     * 未指定时新数据库所使用的服务器。
     */
    public function defaultServer(): ?string
    {
        return $this->installed()[0] ?? null;
    }

    /**
     * @return array{state?: string, products?: list<string>, step?: ?string, error?: ?string}
     */
    public function setup(): array
    {
        return Setting::get('databases.setup', []);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function saveSetup(array $state): void
    {
        Setting::put('databases.setup', [...$this->setup(), ...$state, 'at' => now()->toIso8601String()]);
    }

    public function managerPort(): int
    {
        return (int) Setting::get('databases.manager_port', self::DEFAULT_PORT);
    }
}
