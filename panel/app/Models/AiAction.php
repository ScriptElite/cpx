<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * AI 自主执行的一项变更（kind 为 auto：IP 封禁或
 * 临时限制），或为供人工应用而提出的变更（kind 为 proposal）。
 */
#[Fillable(['ai_conversation_id', 'tool_use_id', 'kind', 'action', 'params', 'title', 'reason', 'status', 'undo', 'error',
    'user_id', 'decided_at', 'undone_at'])]
class AiAction extends Model
{
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'undo' => 'array',
            'decided_at' => 'datetime',
            'undone_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<AiConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
