<?php

namespace App\Services\Laravel;

/**
 * Laravel 应用 .env 里 Redis 相关的 7 行。
 *
 * 真正的 Redis 实例由站点级的 App\Services\Sites\SiteRedis 管理（每个
 * 域名一个 systemd 单元）；Laravel 应用的 .env 只是这个站点实例的
 * 视图层。连接参数的权威来源是 sites.redis_port / redis_password。
 */
class Redis
{
    /**
     * @return array<string, string>
     */
    public static function env(int $port, string $password): array
    {
        return [
            'REDIS_CLIENT' => 'phpredis',
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => (string) $port,
            'REDIS_PASSWORD' => $password,
            'CACHE_STORE' => 'redis',
            'SESSION_DRIVER' => 'redis',
            'QUEUE_CONNECTION' => 'redis',
        ];
    }
}
