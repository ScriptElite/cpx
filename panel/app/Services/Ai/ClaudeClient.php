<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as Guzzle;
use Psr\Http\Client\ClientInterface;

/**
 * 使用官方 SDK 将 AI 的请求发送到 Claude API。
 * 内容块以 API 自身的 JSON 数组形式传输，因此可以原样
 * 存储并再发回。
 */
class ClaudeClient
{
    /** 启用 API 的拒绝回退（"fallbacks": "default"）。 */
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /**
     * @param  ClientInterface|null  $transporter  HTTP 客户端；测试会传入一个假实现
     */
    public function __construct(private readonly AiSettings $settings, private readonly ?ClientInterface $transporter = null) {}

    /**
     * 向 Messages API 发起一次请求。
     *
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
        if ($this->settings->provider() === 'openai') {
            return app(OpenAiClient::class)->send($model, $system, $tools, $messages);
        }
        $key = $this->settings->apiKey() ?? throw new ClaudeException(__('No API key is saved.'));
        $fallbacks = Models::hasFallbacks($model);

        try {
            $message = $this->client($key)->beta->messages->create(
                maxTokens: (int) config('cpx.ai.max_tokens'),
                messages: $messages,
                model: $model,
                // 缓存系统提示词、工具以及此前的对话。
                cacheControl: ['type' => 'ephemeral'],
                fallbacks: $fallbacks ? 'default' : null,
                outputConfig: ['effort' => 'medium'],
                system: $system,
                tools: $tools,
                betas: $fallbacks ? [self::FALLBACK_BETA] : null,
            );
        } catch (APIException $e) {
            throw new ClaudeException(self::explain($e), previous: $e);
        }

        $data = json_decode(json_encode($message, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $usage = $data['usage'] ?? [];

        return [
            'content' => array_values($data['content'] ?? []),
            'stop_reason' => $data['stop_reason'] ?? null,
            'model' => (string) ($data['model'] ?? $model),
            'usage' => [
                'input' => (int) ($usage['input_tokens'] ?? 0),
                'output' => (int) ($usage['output_tokens'] ?? 0),
                'cache_read' => (int) ($usage['cache_read_input_tokens'] ?? 0),
                'cache_write' => (int) ($usage['cache_creation_input_tokens'] ?? 0),
            ],
        ];
    }

    /**
     * 校验某个密钥与模型是否可用：在当前设置的服务商上，
     * 或在正在编辑的服务商上。
     *
     * @throws ClaudeException
     */
    public function check(string $key, string $model, ?string $provider = null, ?string $baseUrl = null): void
    {
        if (($provider ?? $this->settings->provider()) === 'openai') {
            app(OpenAiClient::class)->check($key, $model, $baseUrl);

            return;
        }
        try {
            $this->client($key)->models->retrieve($model);
        } catch (APIException $e) {
            throw new ClaudeException(self::explain($e), previous: $e);
        }
    }

    private function client(string $key): Client
    {
        return new Client(
            apiKey: $key,
            baseUrl: config('cpx.ai.base_url'),
            requestOptions: [
                'transporter' => $this->transporter ?? new Guzzle([
                    'timeout' => (float) config('cpx.ai.timeout'),
                    'connect_timeout' => 10,
                ]),
                'maxRetries' => 2,
            ],
            openTelemetry: false,
        );
    }

    /**
     * 面向面板的消息（旧语言/历史遗留文本）。
     */
    public static function explain(APIException $e): string
    {
        return match (true) {
            $e instanceof AuthenticationException => __('The Claude API key is not valid. Check the key in the AI settings.'),
            $e instanceof PermissionDeniedException => __('This API key is not allowed to use the selected model.'),
            $e instanceof NotFoundException => __('The selected model was not found on this account. Choose another model in the settings.'),
            $e instanceof RateLimitException => __('Your Claude account reached its usage limit. Try again a little later.'),
            $e instanceof BadRequestException && str_contains(strtolower($e->getMessage()), 'credit') => __('Your Claude account does not have enough credit.'),
            $e instanceof BadRequestException => __('Claude did not accept the request: :value', ['value' => mb_substr(self::apiMessage($e), 0, 300)]),
            $e instanceof APITimeoutException => __('Claude did not answer in time. Try again.'),
            $e instanceof APIConnectionException => __('Could not connect to the Claude API. Check that the server can reach api.anthropic.com.'),
            ($e->status ?? 0) >= 500 => __('Claude cannot answer right now (high load or maintenance). Try again a little later.'),
            default => __('The Claude request failed: :value', ['value' => mb_substr(self::apiMessage($e), 0, 300)]),
        };
    }

    private static function apiMessage(APIException $e): string
    {
        $body = is_string($e->body) ? json_decode($e->body, true) : $e->body;
        if (is_array($body) && is_string($body['error']['message'] ?? null)) {
            return $body['error']['message'];
        }

        return $e->getMessage();
    }
}
