<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 通过面板、API 或由 AI 执行的一次操作：谁、做了什么（面板显示的
 * 消息）、在哪里，以及在仍可撤销时如何撤销。
 */
#[Fillable(['user_id', 'actor', 'via', 'customer_id', 'section', 'message', 'url', 'component', 'undo', 'undone_at', 'ip', 'created_at'])]
class AuditEntry extends Model
{
    /** 日志提供撤销的时间长度，与各页面自身的撤销时限一致。 */
    public const UNDO_MINUTES = 10;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'undo' => 'array',
            'undone_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /**
     * 当该条目仍可在日志中提供撤销时为 true。
     */
    public function undoable(): bool
    {
        return $this->undo !== null && $this->component !== null && $this->url !== null
            && $this->undone_at === null && $this->created_at->gt(now()->subMinutes(self::UNDO_MINUTES));
    }

    public function viaLabel(): string
    {
        return match ($this->via) {
            'api' => 'API',
            'ai' => 'AI',
            'system' => __('System'),
            default => 'Panel',
        };
    }
}
