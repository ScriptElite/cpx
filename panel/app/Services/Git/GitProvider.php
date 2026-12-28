<?php

namespace App\Services\Git;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cpx 通过 OAuth 登录的一个 Git 主机：OAuth 端点，以及仓库选择器
 * 所需的少量 API 调用（用户的仓库与分支、只读部署密钥，以及所选
 * 仓库上的推送 Webhook）。
 *
 * 仓库以其完整路径命名（"owner/name"、"group/sub/name"、
 * "workspace/slug"）。
 */
abstract class GitProvider
{
    /** 最多读取 5 页、每页 100 个仓库。 */
    protected const MAX_PAGES = 5;

    /**
     * @param  array{client_id: string, client_secret: string, url?: string}  $config
     */
    public function __construct(protected readonly array $config) {}

    abstract public function key(): string;

    abstract public function label(): string;

    /** 主机的 Web 地址，例如 https://github.com 或某个 GitLab 服务器。 */
    abstract public function webUrl(): string;

    /** 管理员创建 OAuth 应用的位置。 */
    abstract public function registerUrl(): string;

    abstract public function authorizeUrl(string $redirect, string $state): string;

    /**
     * 主机回传的授权码所对应的令牌。
     *
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int}
     */
    abstract public function exchange(string $redirect, string $code): array;

    /**
     * 用刷新令牌换取新令牌。
     *
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int}
     */
    abstract public function refresh(string $redirect, string $refreshToken): array;

    /**
     * @return array{id: string, username: string}
     */
    abstract public function user(string $token): array;

    /**
     * 该账户可以使用的仓库，最近更改的排在前面。
     *
     * @return list<array{name: string, ssh_url: string, private: bool, default_branch: ?string, admin: bool}>
     */
    abstract public function repositories(string $token): array;

    /**
     * @return list<string>
     */
    abstract public function branches(?string $token, string $repository): array;

    /** 添加只读部署密钥；返回其 id。 */
    abstract public function addDeployKey(string $token, string $repository, string $title, string $publicKey): string;

    abstract public function removeDeployKey(string $token, string $repository, string $id): void;

    /**
     * 添加用于推送的 Webhook（$pullRequests 为真时也包含拉取请求），
     * 使用 $secret 签名；返回其 id。
     */
    abstract public function addWebhook(string $token, string $repository, string $url, string $secret, bool $pullRequests, bool $verifySsl): string;

    abstract public function removeWebhook(string $token, string $repository, string $id): void;

    /**
     * 某个分支或标签所指向的提交。没有令牌时只能读取公开
     * 仓库。
     *
     * @return array{sha: string, message: string}
     */
    abstract public function commit(?string $token, string $repository, string $ref): array;

    /**
     * 仓库的标签，最新的排在前面。
     *
     * @return list<string>
     */
    abstract public function tags(?string $token, string $repository): array;

    /**
     * 最新发布的版本：其标签以及随附的文件（用令牌和
     * Accept: application/octet-stream 通过 url 下载其中一个）。
     *
     * @return array{tag: string, assets: list<array{name: string, url: string, size: int, sha256: ?string}>}
     */
    public function latestRelease(?string $token, string $repository): array
    {
        throw new GitProviderException(__(':provider does not list release packages; enter the package address.', ['provider' => $this->label()]));
    }

    public function clientId(): string
    {
        return $this->config['client_id'];
    }

    protected function http(?string $token = null): PendingRequest
    {
        $request = Http::timeout(15)->connectTimeout(5)->acceptJson()->withUserAgent('Cpx');

        return $token !== null ? $request->withToken($token) : $request;
    }

    /**
     * 发送请求并返回解码后的 JSON；出错时抛出
     * 说明问题所在的 GitProviderException。
     *
     * @return array<mixed>
     */
    protected function send(callable $request): array
    {
        try {
            /** @var Response $response */
            $response = $request();
        } catch (ConnectionException) {
            throw new GitProviderException(__('Could not reach :host.', ['host' => parse_url($this->webUrl(), PHP_URL_HOST)]));
        }
        if ($response->successful()) {
            return (array) ($response->json() ?? []);
        }
        $status = $response->status();
        $detail = $this->errorDetail($response);
        if ($status === 401) {
            throw new GitProviderException(__('The :provider sign-in has expired or its access was revoked; connect the account again.', ['provider' => $this->label()]), 401, true);
        }

        throw new GitProviderException(match (true) {
            $status === 403, $status === 404 => __(':provider did not allow this (you may not be an administrator of this repository).', ['provider' => $this->label()]).($detail ? " ({$detail})" : ''),
            default => __(':provider refused the request: :reason', ['provider' => $this->label(), 'reason' => $detail ?: "HTTP {$status}"]),
        }, $status);
    }

    private function errorDetail(Response $response): string
    {
        $json = $response->json();
        $message = match (true) {
            ! is_array($json) => null,
            is_string($json['message'] ?? null) => $json['message'],
            is_string($json['error_description'] ?? null) => $json['error_description'],
            is_string($json['error']['message'] ?? null) => $json['error']['message'],
            is_array($json['message'] ?? null) => json_encode($json['message']),
            is_string($json['error'] ?? null) => $json['error'],
            default => null,
        };
        if (isset($json['errors'][0]['message']) && is_string($json['errors'][0]['message'])) {
            $message .= ': '.$json['errors'][0]['message'];
        }

        return mb_strimwidth((string) $message, 0, 200, '…');
    }

    /**
     * @param  array<mixed>  $json
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int}
     */
    protected function tokens(array $json): array
    {
        if (! is_string($json['access_token'] ?? null) || $json['access_token'] === '') {
            $reason = is_string($json['error_description'] ?? null) ? $json['error_description'] : (is_string($json['error'] ?? null) ? $json['error'] : 'no token');

            throw new GitProviderException(__(':provider did not complete the sign-in: :reason', ['provider' => $this->label(), 'reason' => $reason]));
        }

        return [
            'access_token' => $json['access_token'],
            'refresh_token' => is_string($json['refresh_token'] ?? null) ? $json['refresh_token'] : null,
            'expires_in' => is_numeric($json['expires_in'] ?? null) ? (int) $json['expires_in'] : null,
        ];
    }
}
