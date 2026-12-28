<?php

namespace App\Services\Laravel;

use App\Models\LaravelApp;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;

/**
 * 应用的维护模式：由 Nginx 展示 Cpx 的页面或自定义 HTML（应用继续
 * 运行；名单中的地址和持有绕过链接的人可以访问），或使用应用自身的
 * php artisan down。每个方法成功时返回 null，失败时返回原因。
 */
class Maintenance
{
    public function __construct(private readonly AgentClient $agent, private readonly Processes $processes) {}

    /**
     * @param  array{maintenance_secret: string, maintenance_retry: int, maintenance_allow: string|null, maintenance_html: string|null}  $settings
     */
    public function down(LaravelApp $app, string $mode, array $settings): ?string
    {
        if ($mode === 'app') {
            $error = $this->artisan($app, true, $settings['maintenance_secret'], $settings['maintenance_retry']);
            if ($error === null) {
                $app->update(['maintenance_mode' => 'app'] + $settings);
            }

            return $error;
        }

        return $this->web($app, ['maintenance_on' => true, 'maintenance_mode' => $mode] + $settings);
    }

    public function up(LaravelApp $app): ?string
    {
        if ($app->nginxMaintenance() && ($error = $this->web($app, ['maintenance_on' => false])) !== null) {
            return $error;
        }
        if (($this->status($app)['maintenance'] ?? null) !== null) {
            return $this->artisan($app, false, (string) $app->maintenance_secret, $app->maintenance_retry);
        }

        return null;
    }

    /**
     * laravel.status 返回的内容；agent 无法告知时为 []。
     *
     * @return array<string, mixed>
     */
    public function status(LaravelApp $app): array
    {
        try {
            return (array) $this->agent->call('laravel.status', $app->agentApp(), config('cpx.agent.job_timeout'));
        } catch (AgentException) {
            return [];
        }
    }

    /**
     * 更改应用并重写其 Nginx 配置；服务器拒绝时恢复
     * 原来的值。
     *
     * @param  array<string, mixed>  $values
     */
    public function web(LaravelApp $app, array $values): ?string
    {
        $before = $app->only(array_keys($values));
        $app->update($values);
        try {
            $this->processes->applyWeb($app);
        } catch (AgentException $e) {
            $app->update($before);

            return self::message($e);
        }

        return null;
    }

    public function artisan(LaravelApp $app, bool $down, string $secret, int $retry): ?string
    {
        try {
            $result = $this->agent->call('laravel.maintenance', $app->agentApp() + ['down' => $down, 'secret' => $secret, 'retry' => $retry], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            return self::message($e);
        }
        if (($result['exit_code'] ?? 1) !== 0) {
            return __('The command failed: :output', ['output' => trim((string) ($result['output'] ?? ''))]);
        }

        return null;
    }

    private static function message(AgentException $e): string
    {
        return $e instanceof AgentUnavailableException
            ? __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')
            : $e->reason;
    }
}
