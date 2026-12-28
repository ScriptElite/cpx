<?php

namespace App\Services\Agent;

use App\Support\ReadOnlyGuard;
use Illuminate\Foundation\Application;

/**
 * cpx-agent 的 JSON-RPC 2.0 客户端。
 *
 * 每个连接只发一个请求，在 Unix socket 上传输以换行分隔的 JSON。
 */
class AgentClient
{
    private int $nextId = 1;

    public function __construct(
        private readonly string $socket,
        private readonly float $timeout = 5.0,
    ) {}

    /**
     * 调用 agent 上的方法并返回其结果。
     *
     * site.apply 等服务器变更会校验并重载服务，因此调用方会传入
     * 比默认值更长的 $timeout。
     *
     * @param  array<string, mixed>  $params
     *
     * @throws AgentException
     */
    public function call(string $method, array $params = [], ?float $timeout = null): mixed
    {
        ReadOnlyGuard::agent($method);
        $id = $this->nextId++;

        // locale：agent 的进度行与消息所使用的语言。
        // 若没有应用实例（agent 集成测试中），agent 会使用它自己的默认值。
        $request = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
        if (app() instanceof Application && app()->bound('config')) {
            $request['locale'] = app()->getLocale();
        }
        if ($params !== []) {
            $request['params'] = $params;
        }

        $response = $this->send(json_encode($request, JSON_THROW_ON_ERROR), $timeout ?? $this->timeout);

        if (($response['id'] ?? null) !== $id) {
            throw AgentException::rpcError($method, -32603, 'response id mismatch');
        }

        if (isset($response['error'])) {
            throw AgentException::rpcError(
                $method,
                (int) ($response['error']['code'] ?? -32603),
                (string) ($response['error']['message'] ?? 'unknown error'),
            );
        }

        return $response['result'] ?? null;
    }

    /**
     * agent 响应 ping 时返回 true。
     */
    public function ping(): bool
    {
        try {
            return $this->call('system.ping') === 'pong';
        } catch (AgentException) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function send(string $payload, float $timeout): array
    {
        $stream = @stream_socket_client(
            'unix://'.$this->socket,
            $errno,
            $errstr,
            $this->timeout,
        );

        if ($stream === false) {
            throw AgentException::unavailable($this->socket, $errstr ?: 'connection failed');
        }

        try {
            stream_set_timeout($stream, (int) ceil($timeout));
            fwrite($stream, $payload."\n");
            $line = fgets($stream);
        } finally {
            fclose($stream);
        }

        if ($line === false) {
            throw AgentException::unavailable($this->socket, 'no response');
        }

        try {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw AgentException::unavailable($this->socket, 'invalid response');
        }

        return is_array($decoded) ? $decoded : [];
    }
}
