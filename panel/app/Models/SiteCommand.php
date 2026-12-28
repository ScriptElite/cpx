<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 在站点某个文件夹中运行的 Composer 或 Node.js 命令（站点 →
 * Composer 和 Node.js）。其输出为 agent 名为 run 的运行日志。
 */
#[Fillable(['site_id', 'user_id', 'tool', 'path', 'command', 'run', 'status', 'exit_code', 'error', 'finished_at'])]
class SiteCommand extends Model
{
    protected $attributes = [
        'path' => '',
        'status' => 'queued',
    ];

    protected function casts(): array
    {
        return [
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function isBusy(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }
}
