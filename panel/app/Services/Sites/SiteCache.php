<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * 缓存与速度：Nginx 保留并再次发送而不运行 PHP 的页面（页面缓存）、
 * 浏览器保留图片、样式、脚本和字体的时长（浏览器缓存），以及压缩。
 * 在站点开启之前，一切都处于关闭状态。页面缓存从不保留设置了 cookie
 * 或应用标记为私有的响应，也不保留登录、购物车或管理页面（agent 的
 * 清单），因此已登录的访客总能获得最新的页面。
 */
class SiteCache
{
    /** 缓存页面再次发送的间隔分钟数及其标签。 */
    public const PAGE_MINUTES = [1 => '1 minute', 5 => '5 minutes', 10 => '10 minutes', 30 => '30 minutes', 60 => '1 hour', 360 => '6 hours', 1440 => '1 day'];

    /** 浏览器保留静态文件的天数。 */
    public const BROWSER_DAYS = [1 => '1 day', 7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year'];

    public const DEFAULT_MINUTES = 10;

    public const DEFAULT_DAYS = 30;

    public const MAX_EXCLUDE = 30;

    /** agent 可接受的排除路径规则。 */
    public const EXCLUDE_PATTERN = '~^/[A-Za-z0-9._\~!$&\'()*+,;=:@%/-]{0,199}$~';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 表单中展示的站点设置，已填入默认值。
     *
     * @return array{page: bool, page_minutes: int, exclude: list<string>, browser: bool, browser_days: int, gzip: bool}
     */
    public static function settings(Site $site): array
    {
        $cache = $site->cache ?? [];

        return [
            'page' => (bool) ($cache['page'] ?? false),
            'page_minutes' => (int) ($cache['page_minutes'] ?? self::DEFAULT_MINUTES),
            'exclude' => array_values($cache['exclude'] ?? []),
            'browser' => (bool) ($cache['browser'] ?? false),
            'browser_days' => (int) ($cache['browser_days'] ?? self::DEFAULT_DAYS),
            'gzip' => (bool) ($cache['gzip'] ?? false),
        ];
    }

    /**
     * agent 的 site.apply 规格中与缓存有关的部分；未开启任何缓存时
     * 为 null。
     *
     * @return array<string, mixed>|null
     */
    public static function spec(Site $site): ?array
    {
        $s = self::settings($site);
        if (! $s['page'] && ! $s['browser'] && ! $s['gzip']) {
            return null;
        }

        return $s;
    }

    /**
     * 页面缓存能否在该站点上工作：Octane 应用通过代理应答，
     * 页面缓存并不覆盖这种情况。
     */
    public static function pageCacheBlocked(Site $site): ?string
    {
        $app = $site->laravelApp;
        if ($app !== null && $app->processes->where('enabled', true)->where('kind', 'octane')->isNotEmpty()) {
            return __('Applications running on Octane do not use the page cache; Octane is fast already.');
        }

        return null;
    }

    /**
     * 当前保留的页面：文件数与字节数；agent 无法告知时为 null。
     *
     * @return array{files: int, bytes: int}|null
     */
    public function usage(Site $site): ?array
    {
        try {
            $usage = $this->agent->call('site.cache.status', ['domain' => $site->domain]);
        } catch (AgentException) {
            return null;
        }

        return ['files' => (int) ($usage['files'] ?? 0), 'bytes' => (int) ($usage['bytes'] ?? 0)];
    }

    /**
     * 清空站点的页面缓存；返回被删除的文件。站点没有页面缓存时
     * 静默地不做任何事。
     *
     * @throws AgentException
     */
    public function purge(Site $site): int
    {
        if (! self::settings($site)['page']) {
            return 0;
        }
        $before = $this->agent->call('site.cache.purge', ['domain' => $site->domain], config('cpx.agent.job_timeout'));

        return (int) ($before['files'] ?? 0);
    }

    /**
     * 供文件或数据库变更后调用的 purge()：只报告失败，
     * 页面会自行过期。
     */
    public function purgeQuietly(Site $site): void
    {
        try {
            $this->purge($site);
        } catch (AgentException $e) {
            report($e);
        }
    }
}
