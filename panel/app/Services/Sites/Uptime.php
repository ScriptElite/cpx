<?php

namespace App\Services\Sites;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\SiteOutage;
use App\Services\Settings\Notifications;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * 站点 → 可用性监控：cpx:uptime 每分钟以访客使用的地址访问每个站点
 * 一次（位于 Cloudflare 之后时经由 Cloudflare），并在某个站点
 * 停止响应时通知管理员。
 *
 * 故障指连接失败、超时或 HTTP 5xx（包括 Cloudflare 的 52x）；
 * 4xx 视为有响应。失败的检查会从服务器本身再次尝试，以区分问题
 * 出在服务器上，还是 DNS、Cloudflare 或网络。连续两次检查失败即
 * 开启一次故障；从未响应过的站点（DNS 尚未指向此处）、被暂停的
 * 站点以及处于维护模式的 Laravel 应用不会被检查。
 */
class Uptime
{
    public const TIMEOUT = 10;

    /** 连续失败达到此次数即判定站点故障。 */
    public const FAILURES = 2;

    public const BUCKET_MINUTES = 15;

    public const KEEP_DAYS = 90;

    private const CLOUDFLARE = [
        520 => 'Cloudflare 520: the server returned an unexpected response',
        521 => 'Cloudflare 521: cannot connect to the server',
        522 => 'Cloudflare 522: connection to the server timed out',
        523 => 'Cloudflare 523: the server is unreachable',
        524 => 'Cloudflare 524: the server did not answer in time',
        525 => 'Cloudflare 525: TLS handshake with the server failed',
        526 => 'Cloudflare 526: the server\'s certificate is invalid',
    ];

    /**
     * 所检查的地址：站点有证书时使用首选名称的 HTTPS，以及站点的
     * 路径（Laravel 健康检查路径，或 "/"）。
     */
    public function url(Site $site): string
    {
        return ($site->hasHttps() ? 'https' : 'http').'://'.$site->primaryHost().$this->path($site);
    }

    public function path(Site $site): string
    {
        $path = $site->uptime_path ?: ($site->laravelApp?->health_path ?: '/');

        return str_starts_with($path, '/') ? $path : '/'.$path;
    }

    /**
     * 站点此刻不被检查的原因；检查时为 null。
     */
    public function skipped(Site $site): ?string
    {
        return match (true) {
            ! $site->uptime_enabled => __('Monitoring off'),
            $site->status !== SiteStatus::Active => __('Site not ready'),
            $site->customerSuspended() => __('Customer suspended'),
            $site->suspendedBySite() => __('Site suspended'),
            (bool) $site->laravelApp?->maintenance_on => __('Application in maintenance mode'),
            default => null,
        };
    }

    /**
     * cpx:uptime 的一次运行。返回检查了多少个站点，以及有多少个
     * 变为故障或恢复。
     *
     * @return array{checked: int, down: int, up: int}
     */
    public function check(): array
    {
        $sites = Site::with(['laravelApp', 'certificate', 'systemUser.customer'])->where('status', SiteStatus::Active)->where('uptime_enabled', true)->get()
            ->filter(fn (Site $s) => $this->skipped($s) === null)->values();
        $out = ['checked' => 0, 'down' => 0, 'up' => 0];
        foreach ($sites->chunk(25) as $chunk) {
            foreach ($this->probe($chunk) as $id => $result) {
                $changed = $this->record($chunk->firstWhere('id', $id), $result);
                $out['checked']++;
                if ($changed !== null) {
                    $out[$changed]++;
                }
            }
        }
        if ($out['down'] > 0 || $out['up'] > 0) {
            app(Notifications::class)->check();
        }

        return $out;
    }

    /**
     * 同时访问每个站点的地址：id => {ok, ms, error}。
     *
     * @param  Collection<int, Site>  $sites
     * @return array<int, array{ok: bool, ms: ?int, error: ?string, status: ?int}>
     */
    private function probe(Collection $sites): array
    {
        $responses = Http::pool(fn (Pool $pool) => $sites->map(fn (Site $s) => $this->request($pool->as((string) $s->id))->get($this->url($s)))->all());
        $out = [];
        foreach ($sites as $site) {
            $out[$site->id] = $this->result($responses[(string) $site->id] ?? null);
        }

        return $out;
    }

    /**
     * @param  Pool|PendingRequest  $request
     */
    private function request($request)
    {
        return $request->timeout(self::TIMEOUT)->connectTimeout(5)->withoutVerifying()
            ->withUserAgent('Cpx-Uptime/'.config('cpx.version'))->withOptions(['allow_redirects' => ['max' => 5]]);
    }

    /**
     * @return array{ok: bool, ms: ?int, error: ?string, status: ?int}
     */
    private function result(mixed $response): array
    {
        if ($response instanceof Response) {
            $status = $response->status();
            $seconds = $response->transferStats?->getTransferTime();
            $ms = $seconds !== null ? (int) round($seconds * 1000) : null;
            if ($status < 500) {
                return ['ok' => true, 'ms' => $ms, 'error' => null, 'status' => $status];
            }

            return ['ok' => false, 'ms' => $ms, 'error' => isset(self::CLOUDFLARE[$status]) ? __(self::CLOUDFLARE[$status]) : 'HTTP '.$status, 'status' => $status];
        }

        return ['ok' => false, 'ms' => null, 'error' => $this->connectionError($response), 'status' => null];
    }

    private function connectionError(mixed $e): string
    {
        $message = $e instanceof Throwable ? $e->getMessage() : '';

        return match (true) {
            str_contains($message, 'error 28') || stripos($message, 'timed out') !== false => __('Timeout (no answer within :seconds s)', ['seconds' => self::TIMEOUT]),
            str_contains($message, 'error 6:') || stripos($message, 'resolve host') !== false => __('The domain name did not resolve (DNS)'),
            str_contains($message, 'error 7:') || stripos($message, 'refused') !== false => __('Connection refused'),
            str_contains($message, 'error 35') || str_contains($message, 'SSL') => __('TLS connection failed'),
            $message !== '' => Str::limit($message, 200),
            default => __('Could not connect'),
        };
    }

    /**
     * 从服务器本身访问同一地址（名称解析到 127.0.0.1），
     * 以定位问题所在。
     *
     * @param  array{ok: bool, ms: ?int, error: ?string, status: ?int}  $outside
     */
    public function cause(Site $site, array $outside): string
    {
        $url = $this->url($site);
        $host = $site->primaryHost();
        try {
            $response = $this->request(Http::withOptions(['curl' => [CURLOPT_RESOLVE => [$host.':443:127.0.0.1', $host.':80:127.0.0.1']]]))->get($url);
        } catch (Throwable $e) {
            $response = $e;
        }
        $local = $this->result($response);
        if ($local['ok']) {
            return in_array($outside['status'], [521, 522, 523], true)
                ? __('The site works when tried from the server: Cloudflare cannot connect to it; Cloudflare\'s addresses may be blocked in the firewall.')
                : __('The site works when tried from the server: the problem is in DNS, Cloudflare or the network.');
        }
        $hint = match ($local['status']) {
            502, 504 => ' '.__('PHP-FPM may not be responding.'),
            500 => ' '.__('The application is failing; check the site\'s logs.'),
            default => $local['status'] === null ? ' '.__('The web server may not be responding.') : '',
        };

        return __('Also failing when tried from the server: :error.', ['error' => $local['error']]).$hint;
    }

    /**
     * 保存一次检查：站点的状态、其 15 分钟分桶
     * 及其故障。状态发生变化时返回 "down" 或 "up"。
     *
     * @param  array{ok: bool, ms: ?int, error: ?string, status: ?int}  $result
     */
    public function record(Site $site, array $result): ?string
    {
        $now = now();
        $this->bucket($site, $now, $result);
        $changed = null;
        if ($result['ok']) {
            if ($site->uptime_state === 'down') {
                $site->outages()->whereNull('ended_at')->update(['ended_at' => $now]);
                $changed = 'up';
            }
            $site->forceFill([
                'uptime_state' => 'up', 'uptime_failures' => 0, 'uptime_ms' => $result['ms'], 'uptime_error' => null, 'uptime_cause' => null,
                'uptime_since' => $site->uptime_state === 'up' ? $site->uptime_since : $now,
            ]);
        } else {
            $failures = $site->uptime_failures + 1;
            $cause = $site->uptime_state === null ? null : $this->cause($site, $result);
            if ($site->uptime_state === 'up' && $failures >= self::FAILURES) {
                // 故障始于第一次失败的检查。
                $started = $failures === 2 && $site->uptime_checked_at ? $site->uptime_checked_at : $now->copy()->subMinutes($failures - 1);
                $site->outages()->create(['started_at' => $started, 'error' => Str::limit((string) $result['error'], 300, ''), 'cause' => $cause ? Str::limit($cause, 300, '') : null]);
                $site->uptime_state = 'down';
                $site->uptime_since = $started;
                $changed = 'down';
            }
            $site->forceFill(['uptime_failures' => min($failures, 60000), 'uptime_error' => Str::limit((string) $result['error'], 300, ''), 'uptime_cause' => $cause ? Str::limit($cause, 300, '') : null]);
        }
        $site->uptime_checked_at = $now;
        $site->saveQuietly();

        return $changed;
    }

    /**
     * @param  array{ok: bool, ms: ?int, error: ?string, status: ?int}  $result
     */
    private function bucket(Site $site, CarbonInterface $at, array $result): void
    {
        DB::statement(
            'insert into site_uptime (site_id, bucket_at, checks, failures, ms_total) values (?, ?, 1, ?, ?)
             on conflict (site_id, bucket_at) do update set checks = site_uptime.checks + 1, failures = site_uptime.failures + excluded.failures, ms_total = site_uptime.ms_total + excluded.ms_total',
            [$site->id, self::bucketStart($at), $result['ok'] ? 0 : 1, $result['ok'] ? (int) $result['ms'] : 0]
        );
    }

    public static function bucketStart(CarbonInterface $at): CarbonInterface
    {
        $at = $at->copy()->startOfMinute();

        return $at->setTime($at->hour, intdiv($at->minute, self::BUCKET_MINUTES) * self::BUCKET_MINUTES);
    }

    /**
     * 站点 → 概览 所展示的内容：过去 24 小时的 96 个分桶、24 小时
     * 与 30 天内良好检查的占比、响应时间
     * 以及最近的故障。
     *
     * @return array<string, mixed>
     */
    public function summary(Site $site): array
    {
        $now = now();
        $from = self::bucketStart($now->copy()->subHours(24))->addMinutes(self::BUCKET_MINUTES);
        $rows = DB::table('site_uptime')->where('site_id', $site->id)->where('bucket_at', '>=', $now->copy()->subDays(30))->get(['bucket_at', 'checks', 'failures', 'ms_total']);
        $byBucket = $rows->keyBy(fn ($r) => (string) strtotime((string) $r->bucket_at));
        $bars = [];
        for ($at = $from->copy(); $at <= $now; $at->addMinutes(self::BUCKET_MINUTES)) {
            $r = $byBucket->get((string) $at->getTimestamp());
            $bars[] = [
                'at' => $at->copy(),
                'tone' => match (true) {
                    $r === null || $r->checks === 0 => 'none',
                    $r->failures === 0 => 'ok',
                    $r->failures >= $r->checks => 'crit',
                    default => 'warn',
                },
                'failures' => $r?->failures ?? 0,
                'checks' => $r?->checks ?? 0,
            ];
        }
        $day = $rows->filter(fn ($r) => strtotime((string) $r->bucket_at) >= $now->copy()->subDay()->getTimestamp());
        $share = fn (Collection $rs) => $rs->sum('checks') > 0 ? 1 - $rs->sum('failures') / $rs->sum('checks') : null;
        $good = $day->sum('checks') - $day->sum('failures');
        $outages = $site->outages()->where('started_at', '>=', $now->copy()->subDays(30))->latest('started_at')->get();

        return [
            'bars' => $bars,
            'day' => $share($day),
            'month' => $share($rows),
            'ms' => $good > 0 ? (int) round($day->sum('ms_total') / $good) : null,
            'day_minutes' => $outages->filter(fn (SiteOutage $o) => ($o->ended_at ?? $now) >= $now->copy()->subDay())->sum(fn (SiteOutage $o) => $o->minutes()),
            'month_minutes' => $outages->sum(fn (SiteOutage $o) => $o->minutes()),
            'month_count' => $outages->count(),
            'outages' => $outages->take(5),
            'url' => $this->url($site),
            'skipped' => $this->skipped($site),
        ];
    }

    /**
     * 删除早于 KEEP_DAYS 的分桶和故障记录。
     */
    public function prune(): int
    {
        $before = now()->subDays(self::KEEP_DAYS);

        return DB::table('site_uptime')->where('bucket_at', '<', $before)->delete()
            + SiteOutage::whereNotNull('ended_at')->where('ended_at', '<', $before)->delete();
    }
}
