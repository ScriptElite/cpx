<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 复制站点的一次运行：创建暂存副本（create）、从线上站点更新
 * （refresh），或将其发布到线上站点（publish）。其输出为 agent 名为 run
 * 的备份运行日志。
 */
#[Fillable(['source_id', 'site_id', 'domain', 'kind', 'parts', 'run', 'status', 'notes', 'error', 'backup_id', 'restore_id', 'user_id', 'started_at', 'finished_at'])]
class SiteCopy extends Model
{
    public const CREATE = 'create';

    public const REFRESH = 'refresh';

    public const PUBLISH = 'publish';

    public const PARTS = ['files', 'databases'];

    protected function casts(): array
    {
        return [
            'parts' => 'array',
            'notes' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * 线上站点。
     *
     * @return BelongsTo<Site, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'source_id');
    }

    /**
     * 暂存副本；一旦被删除（或创建失败）即为 null。
     *
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 发布前对线上站点所做的备份。
     *
     * @return BelongsTo<Backup, $this>
     */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    /**
     * 撤销一次发布所对应的还原操作。
     *
     * @return BelongsTo<BackupRestore, $this>
     */
    public function restore(): BelongsTo
    {
        return $this->belongsTo(BackupRestore::class, 'restore_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isBusy(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    public function label(): string
    {
        return match ($this->kind) {
            self::CREATE => __('Making a copy'),
            self::REFRESH => __('Refresh from source'),
            default => __('Publish to the live site'),
        };
    }
}
