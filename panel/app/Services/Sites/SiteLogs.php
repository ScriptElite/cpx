<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * 通过 agent 的 site.logs 读取站点日志：Nginx 的访问和错误日志
 * （子域名与已重定向的域名也会写入）、Apache 后站点的 Apache
 * 错误日志，以及 PHP 的错误日志。
 */
class SiteLogs
{
    /** 查看器最多从文件末尾读取的字节数。 */
    public const VIEW_BYTES = 512 * 1024;

    /** 下载时按此大小分片读取。 */
    public const CHUNK_BYTES = 1024 * 1024;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 站点拥有的日志：键 => [名称, 文件名]。
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function kinds(Site $site): array
    {
        $kinds = [
            'access' => [__('Access'), 'access.log'],
            'error' => [__('Web server errors'), 'error.log'],
            'php' => [__('PHP errors'), 'php-error.log'],
        ];
        if ($site->web_server === Site::APACHE) {
            $kinds['apache'] = [__('Apache errors'), 'apache-error.log'];
        }

        return $kinds;
    }

    /**
     * @return array{kind: string, exists: bool, size: int, content: string, truncated: bool}
     *
     * @throws AgentException
     */
    public function read(Site $site, string $kind, int $bytes = self::VIEW_BYTES, ?int $offset = null): array
    {
        $site->loadMissing('systemUser');

        return $this->agent->call('site.logs', array_filter([
            'domain' => $site->domain,
            'user' => $site->systemUser->name,
            'kind' => $kind,
            'bytes' => $bytes,
            'offset' => $offset,
        ], fn ($v) => $v !== null));
    }

    /**
     * 最后 $count 行中包含 $filter（不区分大小写）的内容，且使用
     * $problems 时仅保留失败的请求或错误行。
     *
     * @return list<array{text: string, tone: string|null}>
     */
    public static function lines(string $content, bool $truncated, string $kind, string $filter, bool $problems, int $count): array
    {
        $lines = preg_split('/\r?\n/', rtrim($content, "\n")) ?: [];
        if ($truncated && $lines !== []) {
            array_shift($lines); // 从行中间开始
        }
        $filter = mb_strtolower(trim($filter));
        $out = [];
        foreach ($lines as $line) {
            if ($line === '' || ($filter !== '' && ! str_contains(mb_strtolower($line), $filter))) {
                continue;
            }
            $tone = self::tone($kind, $line);
            if ($problems && $tone === null) {
                continue;
            }
            $out[] = ['text' => $line, 'tone' => $tone];
        }

        return array_slice($out, -$count);
    }

    /**
     * 服务器错误返回 crit，客户端错误和警告返回 warn，
     * 其余返回 null。
     */
    public static function tone(string $kind, string $line): ?string
    {
        if ($kind === 'access') {
            if (preg_match('/" (\d{3}) /', $line, $m)) {
                return match (true) {
                    $m[1] >= 500 => 'crit',
                    $m[1] >= 400 => 'warn',
                    default => null,
                };
            }

            return null;
        }
        if (preg_match('/\[(error|crit|alert|emerg)\]|PHP (Fatal|Parse) error|:error\]|:crit\]/i', $line)) {
            return 'crit';
        }
        if (preg_match('/\[warn\]|PHP Warning|:warn\]/i', $line)) {
            return 'warn';
        }

        return null;
    }
}
