<?php

namespace App\Services\Cloudflare;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cloudflare 的 v4 API，即面板使用单个 API 令牌发起的调用：
 * 区域、DNS 记录、SSL 模式、DNSSEC 以及缓存清除。
 *
 * 失败时会抛出 CloudflareException，其中带有 Cloudflare 自身的消息，
 * 并原样展示给用户（例如 "Authentication error (10000)"）。
 */
class CloudflareApi
{
    public const BASE = 'https://api.cloudflare.com/client/v4';

    /** Cloudflare 的 API，开发时可替换为其他地址（CPX_CLOUDFLARE_API）。 */
    private readonly string $base;

    public function __construct(private readonly string $token)
    {
        $this->base = rtrim((string) (config('cpx.cloudflare.api') ?: self::BASE), '/');
    }

    public static function for(string $token): self
    {
        return new self($token);
    }

    /**
     * 令牌的状态（"active"、"disabled"、"expired"）。
     *
     * @throws CloudflareException
     */
    public function verify(): string
    {
        return (string) ($this->get('/user/tokens/verify')['status'] ?? '');
    }

    /**
     * 该令牌可见的账户。
     *
     * @return list<array{id: string, name: string}>
     *
     * @throws CloudflareException
     */
    public function accounts(): array
    {
        return array_map(fn ($a) => ['id' => (string) $a['id'], 'name' => (string) $a['name']], $this->all('/accounts'));
    }

    /**
     * 该令牌可见的区域，可仅限 $name。
     *
     * @return list<array<string, mixed>>
     *
     * @throws CloudflareException
     */
    public function zones(?string $name = null): array
    {
        return $this->all('/zones', array_filter(['name' => $name]));
    }

    /**
     * 该令牌可见多少个区域。
     *
     * @throws CloudflareException
     */
    public function zoneCount(): int
    {
        $res = $this->send(fn () => $this->http()->get($this->base.'/zones', ['per_page' => 5, 'page' => 1]));

        return (int) ($res['result_info']['total_count'] ?? count($res['result'] ?? []));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    public function zone(string $id): array
    {
        return $this->get('/zones/'.$id);
    }

    /**
     * 向账户添加一个区域（需要 Zone → Zone → Edit 权限）。
     *
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    public function createZone(string $accountId, string $name): array
    {
        return $this->result(fn () => $this->http()->post($this->base.'/zones', [
            'name' => $name,
            'account' => ['id' => $accountId],
            'type' => 'full',
        ]));
    }

    /**
     * 请 Cloudflare 再次检查注册商的名称服务器。
     *
     * @throws CloudflareException
     */
    public function activationCheck(string $zoneId): void
    {
        $this->result(fn () => $this->http()->put($this->base.'/zones/'.$zoneId.'/activation_check'));
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws CloudflareException
     */
    public function records(string $zoneId): array
    {
        return $this->all('/zones/'.$zoneId.'/dns_records');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    public function createRecord(string $zoneId, array $record): array
    {
        return $this->result(fn () => $this->http()->post($this->base.'/zones/'.$zoneId.'/dns_records', $record));
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    public function updateRecord(string $zoneId, string $id, array $record): array
    {
        return $this->result(fn () => $this->http()->put($this->base.'/zones/'.$zoneId.'/dns_records/'.$id, $record));
    }

    /**
     * @throws CloudflareException
     */
    public function deleteRecord(string $zoneId, string $id): void
    {
        try {
            $this->result(fn () => $this->http()->delete($this->base.'/zones/'.$zoneId.'/dns_records/'.$id));
        } catch (CloudflareException $e) {
            // 已经不在了，正是想要的结果。
            if ($e->status !== 404 && $e->getCode() !== 81044) {
                throw $e;
            }
        }
    }

    /**
     * 该区域的 SSL/TLS 模式：off、flexible、full 或 strict。
     *
     * @throws CloudflareException
     */
    public function sslMode(string $zoneId): string
    {
        return (string) ($this->get('/zones/'.$zoneId.'/settings/ssl')['value'] ?? '');
    }

    /**
     * @throws CloudflareException
     */
    public function setSslMode(string $zoneId, string $mode): void
    {
        $this->result(fn () => $this->http()->patch($this->base.'/zones/'.$zoneId.'/settings/ssl', ['value' => $mode]));
    }

    /**
     * @return array<string, mixed> status（active、pending、disabled 等）、ds、digest 等
     *
     * @throws CloudflareException
     */
    public function dnssec(string $zoneId): array
    {
        return $this->get('/zones/'.$zoneId.'/dnssec');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    public function setDnssec(string $zoneId, bool $on): array
    {
        return $this->result(fn () => $this->http()->patch($this->base.'/zones/'.$zoneId.'/dnssec', ['status' => $on ? 'active' : 'disabled']));
    }

    /**
     * 清除该区域的缓存：全部，或仅清除 $hosts 的页面。
     *
     * @param  list<string>  $hosts
     *
     * @throws CloudflareException
     */
    public function purge(string $zoneId, array $hosts = []): void
    {
        $body = $hosts === [] ? ['purge_everything' => true] : ['hosts' => array_values($hosts)];
        $this->result(fn () => $this->http()->post($this->base.'/zones/'.$zoneId.'/purge_cache', $body));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    private function get(string $path, array $query = []): array
    {
        return $this->result(fn () => $this->http()->get($this->base.$path, $query));
    }

    /**
     * 列表的所有分页。
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     *
     * @throws CloudflareException
     */
    private function all(string $path, array $query = []): array
    {
        $out = [];
        for ($page = 1; $page <= 50; $page++) {
            $res = $this->send(fn () => $this->http()->get($this->base.$path, [...$query, 'per_page' => $path === '/accounts' ? 50 : 500, 'page' => $page]));
            foreach ($res['result'] ?? [] as $row) {
                $out[] = $row;
            }
            $pages = (int) ($res['result_info']['total_pages'] ?? 1);
            if ($page >= $pages || ($res['result'] ?? []) === []) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  callable(): Response  $call
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    private function result(callable $call): array
    {
        $result = $this->send($call)['result'] ?? [];

        return is_array($result) ? $result : [];
    }

    /**
     * @param  callable(): Response  $call
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    private function send(callable $call): array
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new CloudflareException(__('Cloudflare could not be reached: :reason', ['reason' => $e->getMessage()]), 0, 0);
        }
        $body = $response->json();
        if (! is_array($body) || ! ($body['success'] ?? false)) {
            $error = $body['errors'][0] ?? null;
            $message = $error !== null
                ? trim(($error['message'] ?? '').' ('.($error['code'] ?? 0).')')
                : 'HTTP '.$response->status();

            throw new CloudflareException('Cloudflare: '.$message, (int) ($error['code'] ?? 0), $response->status());
        }

        return $body;
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->token)->acceptJson()->asJson()->timeout(20)->connectTimeout(8);
    }
}
