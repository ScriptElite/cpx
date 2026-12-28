<?php

namespace App\Services\Ai;

use App\Models\AiAction;
use App\Models\AiConversation;
use Illuminate\Support\Str;

/**
 * 把会话中存储的 API 消息转换为聊天界面展示的内容：
 * 提问，以及由文本、读取清单和操作卡片组成的回答。
 */
final class Transcript
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function items(AiConversation $conversation): array
    {
        $actions = $conversation->actions()->get()->keyBy('tool_use_id');
        $items = [];
        $answer = null;
        foreach ($conversation->messages()->get() as $m) {
            if ($m->kind === 'user') {
                if ($answer !== null) {
                    $items[] = $answer;
                    $answer = null;
                }
                $items[] = ['type' => 'user', 'text' => (string) $m->text, 'at' => $m->created_at];

                continue;
            }
            if ($m->kind !== 'assistant') {
                continue;
            }
            $answer ??= ['type' => 'answer', 'parts' => [], 'at' => $m->created_at, 'stop' => null];
            foreach ($m->content as $block) {
                $type = $block['type'] ?? null;
                if ($type === 'text' && trim((string) $block['text']) !== '') {
                    $answer['parts'][] = ['type' => 'text', 'html' => self::markdown((string) $block['text'])];
                } elseif ($type === 'tool_use' && isset(Tools::READS[$block['name']])) {
                    $label = Tools::STEP_LABELS[$block['name']].(is_string($block['input']['domain'] ?? null) ? ' · '.$block['input']['domain'] : '');
                    $last = array_key_last($answer['parts']);
                    if ($last !== null && $answer['parts'][$last]['type'] === 'steps') {
                        $answer['parts'][$last]['steps'][] = $label;
                    } else {
                        $answer['parts'][] = ['type' => 'steps', 'steps' => [$label]];
                    }
                } elseif ($type === 'tool_use' && ($action = $actions[$block['id']] ?? null) instanceof AiAction) {
                    $answer['parts'][] = ['type' => 'action', 'action' => $action];
                }
            }
            $answer['stop'] = $m->stop_reason;
        }
        if ($answer !== null) {
            $items[] = $answer;
        }

        return $items;
    }

    /**
     * 将 Claude 的 Markdown 转为 HTML。原始 HTML 会被丢弃，不安全的链接
     * 不会被跟随，因此回答无法向面板注入标记。
     * 图片会变为其文字：否则浏览器会自动加载它们，
     * 而被日志行误导的回答可能把数据带进地址中。
     */
    public static function markdown(string $text): string
    {
        $html = Str::markdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 20]);

        return (string) preg_replace_callback('/<img\b[^>]*>/i', fn (array $m) => preg_match('/\balt="([^"]*)"/i', $m[0], $alt) ? $alt[1] : '', $html);
    }
}
