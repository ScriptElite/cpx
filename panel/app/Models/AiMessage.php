<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 对话中的一条消息：一个问题、Claude 的答复（按 API
 * 返回的原样），或面板对 Claude 工具调用的回应。
 */
#[Fillable(['ai_conversation_id', 'kind', 'content', 'text', 'model', 'stop_reason'])]
class AiMessage extends Model
{
    protected function casts(): array
    {
        return ['content' => 'array'];
    }

    /**
     * @return BelongsTo<AiConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    /**
     * 按 Messages API 所期望的格式表示的消息。
     *
     * @return array{role: string, content: list<array<string, mixed>>}
     */
    public function toApi(): array
    {
        return ['role' => $this->kind === 'assistant' ? 'assistant' : 'user', 'content' => $this->content];
    }

    /**
     * 答复中的工具调用。
     *
     * @return list<array<string, mixed>>
     */
    public function toolUses(): array
    {
        return array_values(array_filter($this->content, fn ($b) => ($b['type'] ?? null) === 'tool_use'));
    }
}
