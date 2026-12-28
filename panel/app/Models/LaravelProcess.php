<?php

namespace App\Models;

use App\Services\Laravel\CommandLine;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Laravel 应用的一个长时间运行的进程，由 systemd 运行：
 * Horizon、Octane、Reverb 或客户自己的命令。
 */
#[Fillable(['laravel_app_id', 'name', 'kind', 'enabled', 'port', 'server', 'workers', 'max_requests', 'command'])]
class LaravelProcess extends Model
{
    public const KINDS = ['horizon' => 'Horizon', 'octane' => 'Octane', 'reverb' => 'Reverb', 'custom' => 'Custom process'];

    public const OCTANE_SERVERS = ['frankenphp' => 'FrankenPHP', 'swoole' => 'Swoole', 'roadrunner' => 'RoadRunner'];

    /** Octane 和 Reverb 在 127.0.0.1 上监听的端口。 */
    public const PORT_RANGE = [20000, 29999];

    protected $attributes = [
        'enabled' => true,
        'workers' => 0,
        'max_requests' => 500,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }

    public function label(): string
    {
        return $this->kind === 'custom' ? $this->name : self::KINDS[$this->kind];
    }

    /**
     * 以 agent 的 laravel.process.apply 接收的形式表示该进程。
     *
     * @return array<string, mixed>
     */
    public function agentSpec(): array
    {
        return [
            'name' => $this->name,
            'kind' => $this->kind,
            'enabled' => $this->enabled,
            'port' => (int) $this->port,
            'server' => (string) $this->server,
            'workers' => $this->workers,
            'max_requests' => $this->max_requests,
            'command' => $this->kind === 'custom' ? CommandLine::split((string) $this->command) : [],
        ];
    }

    /**
     * 为新的 Octane 或 Reverb 进程或 Redis 实例获取一个空闲端口。
     */
    public static function freePort(): int
    {
        // 各应用的 Redis 实例也从同一范围取端口。
        $used = [...static::query()->whereNotNull('port')->pluck('port')->all(), ...LaravelApp::whereNotNull('redis_port')->pluck('redis_port')->all(), ...Site::whereNotNull('redis_port')->pluck('redis_port')->all()];
        for ($p = self::PORT_RANGE[0]; $p <= self::PORT_RANGE[1]; $p++) {
            if (! in_array($p, $used, true)) {
                return $p;
            }
        }
        throw new \RuntimeException('No free port left for Laravel processes.');
    }
}
