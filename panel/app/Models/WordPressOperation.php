<?php

namespace App\Models;

use App\Enums\WordPressOperationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 对站点 WordPress 的安装、更新或回到还原点。其输出为 agent 名为 run
 * 的运行日志。更新会将其还原点（point）在服务器上保留 RESTORE_DAYS 天。
 */
#[Fillable(['wordpress_install_id', 'kind', 'run', 'status', 'request', 'changes', 'point', 'restored_at', 'error', 'user_id', 'triggered_by', 'started_at', 'finished_at'])]
class WordPressOperation extends Model
{
    /** agent 保留还原点的时长。 */
    public const RESTORE_DAYS = 7;

    protected $table = 'wordpress_operations';

    protected $attributes = [
        'status' => 'queued',
    ];

    protected function casts(): array
    {
        return [
            'status' => WordPressOperationStatus::class,
            'request' => 'array',
            'changes' => 'array',
            'restored_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<WordPressInstall, $this>
     */
    public function install(): BelongsTo
    {
        return $this->belongsTo(WordPressInstall::class, 'wordpress_install_id');
    }

    /**
     * 当该更新的还原点仍可恢复时为 true。
     */
    public function canRestore(): bool
    {
        return $this->kind === 'update' && $this->point !== null && $this->restored_at === null
            && in_array($this->status, [WordPressOperationStatus::Succeeded, WordPressOperationStatus::Partial], true)
            && ($this->finished_at ?? $this->created_at)->gt(now()->subDays(self::RESTORE_DAYS)->addHour());
    }
}
