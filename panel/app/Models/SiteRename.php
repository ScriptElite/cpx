<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 站点域名的一次更改（更改域名），或对其的撤销。
 * 其输出为 agent 名为 run 的备份运行日志。
 */
#[Fillable(['site_id', 'from_domain', 'to_domain', 'options', 'run', 'status', 'notes', 'before', 'error', 'undo_of_id', 'backup_id', 'user_id', 'started_at', 'finished_at'])]
class SiteRename extends Model
{
    /** 旧名称的处理方式：重定向到新名称。 */
    public const OLD_REDIRECT = 'redirect';

    /** 旧名称仍然可以打开站点（作为附加域名）。 */
    public const OLD_ALIAS = 'alias';

    /** 旧名称被移除。 */
    public const OLD_NONE = 'none';

    public const OLD = [self::OLD_REDIRECT, self::OLD_ALIAS, self::OLD_NONE];

    /** 重命名可以撤销的时长，以天计。 */
    public const UNDO_DAYS = 7;

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'notes' => 'array',
            'before' => 'array',
            'started_at' => 'datetime',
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

    /**
     * @return BelongsTo<Backup, $this>
     */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<SiteRename, $this>
     */
    public function undoOf(): BelongsTo
    {
        return $this->belongsTo(SiteRename::class, 'undo_of_id');
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    /**
     * 从站点页面撤销该重命名操作的截止时间。
     */
    public function undoUntil(): ?Carbon
    {
        return $this->status === 'succeeded' && $this->undo_of_id === null && $this->finished_at !== null
            ? $this->finished_at->copy()->addDays(self::UNDO_DAYS)
            : null;
    }
}
