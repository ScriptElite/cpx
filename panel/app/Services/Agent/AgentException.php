<?php

namespace App\Services\Agent;

use RuntimeException;

class AgentException extends RuntimeException
{
    /** JSON-RPC：请求因无效而被拒绝。 */
    public const INVALID_PARAMS = -32602;

    /** Cpx：请求有效，但服务器变更失败。 */
    public const OPERATION_FAILED = -32000;

    /** Cpx：测试时 Nginx 或 Apache 拒绝了该配置。 */
    public const CONFIG_REJECTED = -32010;

    /** Cpx：无法连接证书颁发机构；未向其发起任何请求。 */
    public const CA_UNREACHABLE = -32011;

    /** Cpx：数据库服务器正在升级到新的主版本。 */
    public const DATABASE_UPGRADING = -32012;

    /**
     * agent 自身的解释，不含面板添加的前缀。
     */
    public string $reason = '';

    /**
     * 面向发起变更者的原因说明（旧语言/历史遗留文本）：若为 Web
     * 服务器的拒绝，则使用其原始措辞，否则使用 agent 的说明。
     */
    public function forPeople(): string
    {
        if ($this instanceof AgentUnavailableException) {
            return __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".');
        }
        if ($this->getCode() === self::CONFIG_REJECTED) {
            $server = str_starts_with($this->reason, 'apache') ? 'Apache' : 'Nginx';
            $output = preg_replace('/^\w+ rejected the configuration: /', '', $this->reason);

            return __(':server did not accept the configuration; nothing changed: :output', ['server' => $server, 'output' => $output]);
        }

        return $this->reason;
    }

    public static function unavailable(string $socket, string $reason): self
    {
        $e = new AgentUnavailableException("Cpx agent is not reachable at [{$socket}]: {$reason}");
        $e->reason = $reason;

        return $e;
    }

    public static function rpcError(string $method, int $code, string $message): self
    {
        $e = new self("Agent call [{$method}] failed: {$message}", $code);
        // 每个数据库页面都会原样显示该原因。
        $e->reason = $code === self::DATABASE_UPGRADING ? __('The database server is being upgraded to a new version; try again when it has finished.') : $message;

        return $e;
    }
}
