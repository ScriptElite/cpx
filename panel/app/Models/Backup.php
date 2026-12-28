<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 一次拍摄的备份集：整机备份（所有站点与面板）或单个站点的备份。
 * 其中每个归档都是一个 BackupItem。
 */
#[Fillable(['key', 'scope', 'type', 'trigger', 'base_id', 'target_id', 'local', 'remote', 'encrypted', 'passphrase', 'remote_prefix', 'status', 'size', 'seconds',
    'run', 'error', 'source_host', 'user_id', 'customer_id', 'started_at', 'finished_at', 'cached_at'])]
#[Hidden(['passphrase'])]
class Backup extends Model
{
    public const TRIGGERS = ['scheduled' => 'Scheduled', 'manual' => 'Manual', 'safety' => 'Before restore', 'update' => 'Before update', 'delete' => 'Before deletion', 'import' => 'Imported', 'migration' => 'Migration'];

    /** 站点还原可以恢复的内容，按应用顺序排列。 */
    public const RESTORE_PARTS = ['files' => 'Files', 'databases' => 'Databases', 'mail' => 'Email', 'dns' => 'DNS', 'certificates' => 'SSL certificates'];

    protected $attributes = [
        'type' => 'full',
        'local' => true,
        'remote' => false,
        'encrypted' => false,
    ];

    protected function casts(): array
    {
        return [
            'local' => 'boolean',
            'remote' => 'boolean',
            'encrypted' => 'boolean',
            'passphrase' => 'encrypted',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cached_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<BackupItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BackupItem::class);
    }

    /**
     * @return BelongsTo<BackupTarget, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(BackupTarget::class, 'target_id')->withTrashed();
    }

    /**
     * 增量备份所延续的备份。
     *
     * @return BelongsTo<Backup, $this>
     */
    public function base(): BelongsTo
    {
        return $this->belongsTo(Backup::class, 'base_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * 可列出、还原和下载的备份。
     *
     * @param  Builder<Backup>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereIn('status', ['succeeded', 'partial']);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    public function isUsable(): bool
    {
        return in_array($this->status, ['succeeded', 'partial'], true);
    }

    /**
     * 当归档目前可以在此服务器上读取时为 true。
     */
    public function onServer(): bool
    {
        return $this->local || $this->cached_at !== null;
    }

    public function triggerLabel(): string
    {
        return isset(self::TRIGGERS[$this->trigger]) ? __(self::TRIGGERS[$this->trigger]) : $this->trigger;
    }

    public function typeLabel(): string
    {
        return $this->type === 'incremental' ? __('Incremental backup') : __('Full backup');
    }

    /**
     * "本地磁盘"、"Wasabi"、"本地磁盘 + Wasabi"。
     */
    public function destinationLabel(): string
    {
        $remote = $this->target?->name ?? __('Remote destination');

        return match (true) {
            $this->local && $this->remote => __('Local disk + :remote', ['remote' => $remote]),
            $this->remote => $remote,
            default => __('Local disk'),
        };
    }
}
