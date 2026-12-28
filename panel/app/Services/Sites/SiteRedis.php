<?php

namespace App\Services\Sites;

use App\Models\LaravelProcess;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Str;

/**
 * 站点级 Redis：每个域名恰好一个 systemd 单元（cpx-redis-<domain>），
 * 以站点账户身份在 127.0.0.1 上运行。sites.redis_port / redis_password
 * 是连接参数的唯一权威来源；Laravel 应用的 .env 只是这些参数的视图层。
 * 实例的启停、改名、复制、暂存、删除全部由此类处理。
 */
class SiteRedis
{
    public const HOST = '127.0.0.1';

    public const DATABASE = 0;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 实例的连接参数；尚未创建时为 null。
     *
     * @return array{port: int, password: string}|null
     */
    public function credentials(Site $site): ?array
    {
        // 历史兼容：若 sites 表未填但 laravel_apps 表填了，回退读取。
        // 正常情况下两个字段只应出现在 sites 表。
        if ($site->redis_port === null && $site->redis_password === null) {
            $site->loadMissing('laravelApp');
            if ($site->laravelApp?->redis_port !== null && $site->laravelApp?->redis_password !== null) {
                // 把参数回写到 sites 表，此后以 sites 为准。
                try {
                    $site->update(['redis_port' => $site->laravelApp->redis_port, 'redis_password' => $site->laravelApp->redis_password]);
                    $site->laravelApp->update(['redis_port' => null, 'redis_password' => null]);
                } catch (\Throwable) {
                    // 写回失败不阻塞读取。
                }

                return ['port' => (int) $site->redis_port, 'password' => (string) $site->redis_password];
            }

            return null;
        }

        return ['port' => (int) $site->redis_port, 'password' => (string) $site->redis_password];
    }

    /**
     * 启动实例（已存在时确保其运行）并返回连接参数。
     *
     * @return array{port: int, password: string}
     */
    public function enable(Site $site): array
    {
        $site->loadMissing('systemUser', 'laravelApp');
        $current = $this->credentials($site);
        if ($current !== null) {
            $this->apply($site, $current['port'], $current['password']);

            return $current;
        }
        $port = LaravelProcess::freePort();
        $password = Str::random(40);
        $this->apply($site, $port, $password);
        $site->update(['redis_port' => $port, 'redis_password' => $password]);

        return ['port' => $port, 'password' => $password];
    }

    /**
     * 停止实例并删除其数据（无论该站点是否有 Laravel 应用）。
     */
    public function disable(Site $site): void
    {
        $this->agent->call('redis.remove', ['domain' => $site->domain], config('cpx.agent.job_timeout'));
        $site->update(['redis_port' => null, 'redis_password' => null]);
        // 清理 laravel_apps 上遗留的旧字段。
        if ($site->laravelApp !== null) {
            $site->laravelApp->update(['redis_port' => null, 'redis_password' => null]);
        }
    }

    /**
     * 站点改名后，以相同端口和密码在新域名下重新启动。
     */
    public function restart(Site $site): void
    {
        if ($site->redis_port === null || $site->redis_password === null) {
            return;
        }
        $site->loadMissing('systemUser');
        $this->apply($site, (int) $site->redis_port, (string) $site->redis_password);
    }

    /**
     * 把站点的 Redis 参数写入该站点 Laravel 应用的 .env。
     * 只有 .env 中没有 REDIS_HOST 时才覆盖，避免改坏用户手动配置的外部 Redis。
     * 调用者需自行 save / config:cache。
     *
     * @throws AgentException
     */
    public function syncEnvToLaravel(Site $site): ?array
    {
        $site->loadMissing('laravelApp');
        $app = $site->laravelApp;
        if ($app === null) {
            return null;
        }
        $cred = $this->credentials($site);
        if ($cred === null) {
            return null;
        }

        $current = (string) $this->agent->call('laravel.env.get', $app->agentApp())['env'];
        $keys = [
            'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD',
            'REDIS_CLIENT', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION',
        ];
        $values = \App\Services\Laravel\Redis::env($cred['port'], $cred['password']);
        $existing = \App\Services\Laravel\EnvFile::values($current);

        // 用户已手动配置外部 Redis 时（REDIS_HOST != 127.0.0.1），
        // 不主动覆盖，只返回差异供 UI 决定。
        $external = ($existing['REDIS_HOST'] ?? '') !== ''
            && $existing['REDIS_HOST'] !== self::HOST;
        $patch = $external ? [] : $values;

        return [
            'app' => $app,
            'external' => $external,
            'needs_write' => ! $external && ! $this->envMatches($existing, $values),
            'keys' => $keys,
        ] + $values;
    }

    /**
     * 当前 .env 的 redis 相关值是否与站点实例参数完全一致。
     *
     * @param  array<string, string>  $existing
     * @param  array<string, string>  $want
     */
    private function envMatches(array $existing, array $want): bool
    {
        foreach ($want as $k => $v) {
            if (($existing[$k] ?? null) !== $v) {
                return false;
            }
        }

        return true;
    }

    private function apply(Site $site, int $port, string $password): void
    {
        $this->agent->call('redis.apply', [
            'domain' => $site->domain,
            'user' => $site->systemUser->name,
            'port' => $port,
            'password' => $password,
            // 0：Cpx 的默认内存上限（128 MB）。
            'max_memory_mb' => 0,
        ], config('cpx.agent.job_timeout'));
    }
}
