<?php

namespace App\Services\Ai;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\GuzzleException;

/**
 * 将 AI 的请求发送到兼容 OpenAI 的 chat completions API：
 * OpenAI 本身、OpenRouter、Ollama、vLLM、LM Studio，或任何
 * 使用同一协议的网关。
 *
 * 会话以 Anthropic 的块格式存储（text、tool_use 和
 * tool_result），因此本类负责双向转换：存储的块会变为
 * chat 消息和函数调用，而回答则转回面板其余部分
 * 已经理解的相同块。
 */
class OpenAiClient
{
    public function __construct(private readonly AiSettings $settings) {}

    /**
     * @param  list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $tools
     * @param  list<array<string, mixed>>  $messages
     * @return array{content: list<array<string, mixed>>, stop_reason: ?string, model: string,
     *     usage: array{input: int, output: int, cache_read: int, cache_write: int}}
     *
     * @throws ClaudeException
     */
    public function send(string $model, array $system, array $tools, array $messages): array
    {
        $key = $this->settings->apiKey()
            ?? throw new ClaudeException(__('No API key is saved.'));
        $body = [
            'model' => $model,
            'messages' => $this->messages($system, $messages),
            'max_tokens' => (int) config('cpx.ai.max_tokens'),
        ];
        if ($tools !== []) {
            $body['tools'] = $this->tools($tools);
            $body['tool_choice'] = 'auto';
        }

        [$status, $data] = $this->post($key, '/chat/completions', $body);
        if ($status >= 400 || ! is_array($data)) {
            throw new ClaudeException(self::explain($status, $data));
        }

        $choice = $data['choices'][0] ?? [];
        $message = (array) ($choice['message'] ?? []);
        $content = [];
        if (is_string($message['content'] ?? null) && trim($message['content']) !== '') {
            $content[] = ['type' => 'text', 'text' => $message['content']];
        }
        foreach ((array) ($message['tool_calls'] ?? []) as $call) {
            if (! is_array($call)) {
                continue;
            }
            $input = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
            $content[] = [
                'type' => 'tool_use',
                'id' => (string) ($call['id'] ?? ''),
                'name' => (string) ($call['function']['name'] ?? ''),
                'input' => is_array($input) ? $input : [],
            ];
        }
        $usage = (array) ($data['usage'] ?? []);

        return [
            'content' => $content,
            'stop_reason' => ($message['tool_calls'] ?? []) !== [] ? 'tool_use' : 'end_turn',
            'model' => (string) ($data['model'] ?? $model),
            'usage' => [
                'input' => (int) ($usage['prompt_tokens'] ?? 0),
                'output' => (int) ($usage['completion_tokens'] ?? 0),
                'cache_read' => (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0),
                'cache_write' => 0,
            ],
        ];
    }

    /**
     * 校验密钥与模型：401 和 403 属于拒绝，404 表示服务商不提供
     * 模型列表，因此这里无法校验回答。
     *
     * @throws ClaudeException
     */
    public function check(string $key, string $model, ?string $baseUrl = null): void
    {
        [$status, $data] = $this->get($key, '/models/'.rawurlencode($model), $baseUrl);
        if ($status === 401 || $status === 403) {
            throw new ClaudeException(__('The API key is invalid, or it is not allowed to use this model.'));
        }
        if ($status >= 400 && $status !== 404) {
            throw new ClaudeException(self::explain($status, $data));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    private function messages(array $system, array $messages): array
    {
        $out = [];
        $text = trim(implode("\n\n", array_map(fn ($b) => (string) ($b['text'] ?? ''), $system)));
        if ($text !== '') {
            $out[] = ['role' => 'system', 'content' => $text];
        }
        foreach ($messages as $message) {
            $texts = [];
            $calls = [];
            foreach ((array) ($message['content'] ?? []) as $block) {
                if (! is_array($block)) {
                    continue;
                }
                switch ($block['type'] ?? '') {
                    case 'text':
                        $texts[] = (string) ($block['text'] ?? '');
                        break;
                    case 'tool_use':
                        $calls[] = [
                            'id' => (string) ($block['id'] ?? ''),
                            'type' => 'function',
                            'function' => [
                                'name' => (string) ($block['name'] ?? ''),
                                'arguments' => json_encode((object) ($block['input'] ?? [])),
                            ],
                        ];
                        break;
                    case 'tool_result':
                        $result = $block['content'] ?? '';
                        $out[] = [
                            'role' => 'tool',
                            'tool_call_id' => (string) ($block['tool_use_id'] ?? ''),
                            'content' => is_string($result) ? $result : (string) json_encode($result),
                        ];
                        break;
                }
            }
            if ($calls !== []) {
                $out[] = [
                    'role' => 'assistant',
                    'content' => $texts === [] ? null : implode("\n\n", $texts),
                    'tool_calls' => $calls,
                ];
            } elseif ($texts !== []) {
                $out[] = [
                    'role' => ($message['role'] ?? '') === 'assistant' ? 'assistant' : 'user',
                    'content' => implode("\n\n", $texts),
                ];
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $tools
     * @return list<array<string, mixed>>
     */
    private function tools(array $tools): array
    {
        $out = [];
        foreach ($tools as $tool) {
            $schema = (array) ($tool['input_schema'] ?? ['type' => 'object', 'properties' => new \stdClass]);
            if (($schema['properties'] ?? []) === []) {
                $schema['properties'] = new \stdClass;
            }
            $out[] = [
                'type' => 'function',
                'function' => [
                    'name' => (string) ($tool['name'] ?? ''),
                    'description' => (string) ($tool['description'] ?? ''),
                    'parameters' => $schema,
                ],
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: mixed}
     */
    private function post(string $key, string $path, array $body): array
    {
        try {
            $res = $this->http()->post($this->url($path), [
                'headers' => ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'],
                'json' => $body,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new ClaudeException(__('Could not reach the AI service: :error', ['error' => $e->getMessage()]));
        }

        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true)];
    }

    /**
     * @return array{0: int, 1: mixed}
     */
    private function get(string $key, string $path, ?string $baseUrl = null): array
    {
        try {
            $res = $this->http()->get($this->url($path, $baseUrl), [
                'headers' => ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'],
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new ClaudeException(__('Could not reach the AI service: :error', ['error' => $e->getMessage()]));
        }

        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true)];
    }

    private function url(string $path, ?string $baseUrl = null): string
    {
        $base = $baseUrl ?: $this->settings->baseUrl() ?: 'https://api.openai.com/v1';

        return rtrim($base, '/').$path;
    }

    private function http(): Guzzle
    {
        return new Guzzle([
            'timeout' => (float) config('cpx.ai.timeout'),
            'connect_timeout' => 10,
        ]);
    }

    private static function explain(int $status, mixed $data): string
    {
        $message = is_array($data) && is_string($data['error']['message'] ?? null)
            ? $data['error']['message']
            : mb_substr((string) json_encode($data), 0, 300);

        return match (true) {
            $status === 401 => __('The API key is invalid. Check the key in Settings.'),
            $status === 403 => __('This API key is not allowed to use the selected model.'),
            $status === 404 => __('Address or model not found. Check the provider address and model name.'),
            $status === 429 => __('The provider\'s usage limit was reached. Try again in a moment.'),
            $status >= 500 => __('The AI service cannot answer right now. Try again in a moment.'),
            default => __('The AI request failed: :value', ['value' => $message]),
        };
    }
}
