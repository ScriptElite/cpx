<?php

namespace App\Services\Ai;

use App\Jobs\RunAssistantTurn;
use App\Models\AiAction;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiUsage;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Support\Str;

/**
 * AI 的会话管理：提问，以及让 Claude 调用面板工具直到
 * 得出答案的循环。
 */
class Assistant
{
    public function __construct(
        private readonly ClaudeClient $claude,
        private readonly Tools $tools,
        private readonly AiSettings $settings,
    ) {}

    /**
     * 向会话（为 null 时新建一个）添加问题，并将回答加入队列。
     */
    public function ask(User $user, string $text, ?AiConversation $conversation = null, ?string $clientIp = null): AiConversation
    {
        $text = trim($text);
        $conversation ??= AiConversation::create([
            'user_id' => $user->id,
            'title' => Str::limit(preg_replace('/\s+/', ' ', $text), 80, '…'),
        ]);
        $conversation->update(['status' => 'running', 'error' => null, 'client_ip' => $clientIp ?? $conversation->client_ip]);

        $context = 'Panel context (not typed by the administrator): now '.now()->timezone(config('cpx.timezone'))->format('Y-m-d H:i T')
            .', administrator '.$user->name.($clientIp ? ', connected from '.$clientIp : '')
            .', answer in '.Locales::name(Locales::forUser($user)).'.';
        $notes = $this->decisionNotes($conversation);
        $conversation->messages()->create([
            'kind' => 'user',
            'text' => $text,
            'content' => [
                ['type' => 'text', 'text' => $context.($notes !== '' ? "\n".$notes : '')],
                ['type' => 'text', 'text' => $text],
            ],
        ]);
        RunAssistantTurn::dispatch($conversation);

        return $conversation;
    }

    /**
     * 失败后重新运行该会话。
     */
    public function retry(AiConversation $conversation): void
    {
        $conversation->update(['status' => 'running', 'error' => null]);
        RunAssistantTurn::dispatch($conversation);
    }

    /**
     * 让 Claude 作答，持续调用工具，直到它停止或达到步数上限。
     */
    public function run(AiConversation $conversation): void
    {
        $model = $this->settings->model();
        try {
            $this->repairHistory($conversation);
            for ($step = 0; $step < (int) config('cpx.ai.max_steps'); $step++) {
                if (! $this->settings->ready()) {
                    throw new ClaudeException(__('AI is off or no Claude API key is saved.'));
                }
                if ($this->settings->overBudget()) {
                    throw new ClaudeException(__('This month\'s AI spending limit was reached. You can change the limit in the AI settings.'));
                }
                $messages = $conversation->messages()->get()->map(fn (AiMessage $m) => self::forApi($m->toApi()))->all();
                $response = $this->claude->send($model, [['type' => 'text', 'text' => Prompt::system()]], $this->tools->definitions(), $messages);
                $this->recordUsage($conversation, $response['model'], $response['usage']);

                $answer = $conversation->messages()->create([
                    'kind' => 'assistant',
                    'content' => $response['content'],
                    'model' => $response['model'],
                    'stop_reason' => $response['stop_reason'],
                ]);
                if ($response['stop_reason'] !== 'tool_use') {
                    $conversation->update(['status' => 'idle']);

                    return;
                }

                $results = [];
                foreach ($answer->toolUses() as $use) {
                    [$result, $error] = $this->tools->run((string) $use['name'], (array) ($use['input'] ?? []), (string) $use['id'], $conversation);
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => $use['id'], 'content' => $result] + ($error ? ['is_error' => true] : []);
                }
                $conversation->messages()->create(['kind' => 'tool_results', 'content' => $results]);
                $conversation->touch();
            }
            throw new ClaudeException(__('AI took too many steps for this question and was stopped. Narrow the question down and try again.'));
        } catch (ClaudeException $e) {
            $conversation->update(['status' => 'failed', 'error' => $e->getMessage()]);
        }
    }

    /**
     * 在工具调用与其结果之间被中断的会话会补上缺失的结果，
     * 从而保持历史记录有效。
     */
    private function repairHistory(AiConversation $conversation): void
    {
        $last = $conversation->messages()->reorder('id', 'desc')->first();
        if ($last?->kind !== 'assistant' || $last->toolUses() === []) {
            return;
        }
        $conversation->messages()->create(['kind' => 'tool_results', 'content' => array_map(fn ($u) => [
            'type' => 'tool_result', 'tool_use_id' => $u['id'], 'content' => 'Interrupted before this tool ran.', 'is_error' => true,
        ], $last->toolUses())]);
    }

    /**
     * 自上次提问以来管理员对各提议的决定，以便 Claude 了解
     * 哪些已被应用。
     */
    private function decisionNotes(AiConversation $conversation): string
    {
        $since = $conversation->messages()->where('kind', 'user')->reorder('id', 'desc')->value('created_at');
        if ($since === null) {
            return '';
        }
        $labels = ['applied' => 'applied', 'rejected' => 'cancelled', 'undone' => 'applied, then undone', 'failed' => 'failed'];

        return $conversation->actions()->where('updated_at', '>=', $since)->whereIn('status', array_keys($labels))->get()
            ->map(fn (AiAction $a) => "Since the last question \"{$a->title}\" was {$labels[$a->status]}".($a->error ? " ({$a->error})" : '').'.')
            ->implode("\n");
    }

    /**
     * @param  array{input: int, output: int, cache_read: int, cache_write: int}  $usage
     */
    private function recordUsage(AiConversation $conversation, string $model, array $usage): void
    {
        $id = Models::exists($model) ? $model : $this->settings->model();
        AiUsage::create([
            'user_id' => $conversation->user_id,
            'model' => $model,
            'input_tokens' => $usage['input'],
            'output_tokens' => $usage['output'],
            'cache_read_tokens' => $usage['cache_read'],
            'cache_write_tokens' => $usage['cache_write'],
            'cost' => Models::cost($id, $usage['input'], $usage['output'], $usage['cache_read'], $usage['cache_write']),
            'created_at' => now(),
        ]);
    }

    /**
     * JSON 会把空的工具输入对象变成空数组；而 API 期望收到的是
     * 一个对象。
     *
     * @param  array{role: string, content: list<array<string, mixed>>}  $message
     * @return array{role: string, content: list<array<string, mixed>>}
     */
    private static function forApi(array $message): array
    {
        foreach ($message['content'] as $i => $block) {
            if (($block['type'] ?? null) === 'tool_use' && ($block['input'] ?? []) === []) {
                $message['content'][$i]['input'] = new \stdClass;
            }
        }

        return $message;
    }
}
