<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Laravel 应用的一组相同的 queue:work 进程。
 */
#[Fillable(['laravel_app_id', 'name', 'connection', 'queue', 'processes', 'timeout', 'tries', 'backoff', 'sleep', 'max_jobs', 'max_time', 'memory'])]
class LaravelWorker extends Model
{
    protected $attributes = [
        'queue' => 'default',
        'processes' => 1,
        'timeout' => 60,
        'tries' => 1,
        'backoff' => 0,
        'sleep' => 3,
        'max_jobs' => 1000,
        'max_time' => 3600,
        'memory' => 128,
    ];

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }

    /**
     * 以 agent 的 laravel.queue.apply 接收的形式表示该 worker。
     *
     * @return array<string, mixed>
     */
    public function agentSpec(): array
    {
        return [
            'name' => $this->name,
            // 不是 $this->connection：在模型内部那指的是 Eloquent 自身的
            // 数据库连接名（pgsql），而不是这一列。
            'connection' => (string) $this->getAttribute('connection'),
            'queue' => $this->queue,
            'processes' => $this->processes,
            'timeout' => $this->timeout,
            'tries' => $this->tries,
            'backoff' => $this->backoff,
            'sleep' => $this->sleep,
            'max_jobs' => $this->max_jobs,
            'max_time' => $this->max_time,
            'memory' => $this->memory,
        ];
    }

    /**
     * 要处理的队列，按先后顺序。
     *
     * @return list<string>
     */
    public function queues(): array
    {
        return array_values(array_filter(explode(',', $this->queue)));
    }
}
