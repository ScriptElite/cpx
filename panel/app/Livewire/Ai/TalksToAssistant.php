<?php

namespace App\Livewire\Ai;

use App\Models\AiAction;
use App\Models\AiConversation;
use App\Services\Ai\Actions;
use App\Services\Ai\AiSettings;
use App\Services\Ai\Assistant;
use App\Services\Monitor\MonitorException;

/**
 * 向 AI 提问并对其建议做出决定，由 Cpx AI 页面
 * 和顶栏按钮后的抽屉共用。
 */
trait TalksToAssistant
{
    public ?int $conversationId = null;

    public string $question = '';

    protected function conversation(): ?AiConversation
    {
        return $this->conversationId === null ? null
            : AiConversation::where('user_id', auth()->id())->find($this->conversationId);
    }

    public function send(Assistant $assistant, AiSettings $settings): void
    {
        $text = trim($this->question);
        if ($text === '') {
            return;
        }
        if (mb_strlen($text) > 4000) {
            $this->addError('question', __('A message can be 4000 characters at most.'));

            return;
        }
        $conversation = $this->conversation();
        if (! $settings->ready() || $conversation?->isRunning()) {
            return;
        }
        $conversation = $assistant->ask(auth()->user(), $text, $conversation, request()->ip());
        $this->conversationId = $conversation->id;
        $this->question = '';
        $this->resetValidation();
        $this->dispatch('ai-scroll');
    }

    /**
     * 用一个问题开始新的对话，用于「询问 AI」。
     */
    public function askNew(string $text, Assistant $assistant, AiSettings $settings): void
    {
        $this->conversationId = null;
        $this->question = mb_substr($text, 0, 4000);
        $this->send($assistant, $settings);
    }

    public function startNew(): void
    {
        $this->conversationId = null;
        $this->question = '';
        $this->resetValidation();
    }

    public function retry(Assistant $assistant): void
    {
        $conversation = $this->conversation();
        if ($conversation?->status === 'failed') {
            $assistant->retry($conversation);
        }
    }

    public function apply(int $id, Actions $actions): void
    {
        $action = $this->action($id);
        if ($action === null) {
            return;
        }
        try {
            $actions->apply($action, auth()->user());
        } catch (MonitorException $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }
        $this->dispatch('toast', message: __('Applied: :title.', ['title' => $action->title]), source: $this->getId(),
            undo: $actions->canUndo($action->refresh()) ? ['method' => 'undo', 'args' => [$action->id]] : null);
    }

    public function reject(int $id, Actions $actions): void
    {
        $action = $this->action($id);
        if ($action !== null) {
            $actions->reject($action, auth()->user());
            $this->dispatch('toast', message: __('The suggestion was not applied.'));
        }
    }

    public function undo(int $id, Actions $actions): void
    {
        $action = $this->action($id);
        if ($action === null) {
            return;
        }
        try {
            $actions->undo($action, auth()->user());
        } catch (MonitorException $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }
        $this->dispatch('toast', message: __('Undone: :title.', ['title' => $action->title]));
    }

    private function action(int $id): ?AiAction
    {
        return AiAction::whereHas('conversation', fn ($q) => $q->where('user_id', auth()->id()))->find($id);
    }
}
