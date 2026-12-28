<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 从面板运行的 Artisan、Composer 或 Node.js 命令。其输出是 agent
 * 名为 run 的运行日志。
 */
#[Fillable(['laravel_app_id', 'user_id', 'tool', 'command', 'run', 'status', 'exit_code', 'error', 'finished_at'])]
class LaravelCommand extends Model
{
    protected function casts(): array
    {
        return [
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }
}
