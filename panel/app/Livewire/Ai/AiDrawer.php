<?php

namespace App\Livewire\Ai;

use App\Models\AiConversation;
use App\Services\Ai\Actions;
use App\Services\Ai\AiSettings;
use App\Services\Ai\Assistant;
use App\Services\Ai\Transcript;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * 顶栏 AI 按钮后的抽屉：显示最新的对话，
 * 也是「询问 AI」按钮发送问题的地方。
 */
class AiDrawer extends Component
{
    use TalksToAssistant;

    public bool $open = false;

    public function mount(): void
    {
        $this->conversationId = AiConversation::where('user_id', auth()->id())
            ->where('updated_at', '>=', now()->subHours(12))->latest('updated_at')->value('id');
    }

    /**
     * 「询问 AI」按钮：在一个新对话中打开抽屉。
     */
    #[On('ai-ask')]
    public function onAsk(string $text, Assistant $assistant, AiSettings $settings): void
    {
        $this->open = true;
        $this->askNew($text, $assistant, $settings);
    }

    public function render(AiSettings $settings, Actions $actions): View
    {
        $conversation = $this->open ? $this->conversation() : null;

        return view('livewire.ai.drawer', [
            'conversation' => $conversation,
            'items' => $conversation ? Transcript::items($conversation) : [],
            'ready' => $settings->ready(),
            'hasKey' => $settings->apiKey() !== null,
            'actions' => $actions,
        ]);
    }
}
