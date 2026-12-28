<?php

namespace App\Services\Stats;

use Illuminate\Support\Facades\DB;

/**
 * 保持统计表精简：小时行保留一个月，每日行和邮件日数据保留两年，
 * 排行榜保留十三个月，且各站点每天在排行榜中只保留靠前部分。
 */
class StatsRetention
{
    public const HOURLY_DAYS = 35;

    public const DAILY_MONTHS = 25;

    public const ITEM_MONTHS = 13;

    /** 一天结束后，每个站点、每天、每类保留的取值数量。 */
    public const TOP = 100;

    /**
     * 将 $since 以来每个持有超过 $threshold 个值的（站点、天、类别）折叠为
     * 最大的 $keep 个，其余累加到 "" 行。页面和来源按请求数排序，国家按访客数
     * 排序，机器人按字节数排序。返回折叠的行数。
     */
    public function fold(string $since, int $keep, int $threshold): int
    {
        return (int) DB::selectOne(<<<'SQL'
            WITH ranked AS (
                SELECT id, count(*) OVER w AS n,
                    row_number() OVER (PARTITION BY site_id, day, kind
                        ORDER BY CASE kind WHEN 'country' THEN visitors WHEN 'bot' THEN bytes ELSE requests END DESC, requests DESC, value) AS rn
                FROM site_stats_items
                WHERE day >= ? AND value <> ''
                WINDOW w AS (PARTITION BY site_id, day, kind)
            ),
            moved AS (
                DELETE FROM site_stats_items i USING ranked r
                WHERE i.id = r.id AND r.n > ? AND r.rn > ?
                RETURNING i.site_id, i.day, i.kind, i.requests, i.bytes, i.visitors
            ),
            added AS (
                INSERT INTO site_stats_items (site_id, day, kind, value, requests, bytes, visitors)
                SELECT site_id, day, kind, '', sum(requests), sum(bytes), sum(visitors) FROM moved GROUP BY site_id, day, kind
                ON CONFLICT (site_id, day, kind, value) DO UPDATE SET
                    requests = site_stats_items.requests + excluded.requests,
                    bytes = site_stats_items.bytes + excluded.bytes,
                    visitors = site_stats_items.visitors + excluded.visitors
                RETURNING 1
            )
            SELECT (SELECT count(*) FROM moved) AS n
            SQL, [$since, $threshold, $keep])->n;
    }

    /**
     * 删除超过保留期的行，并将已结束的日期折叠为靠前的取值。
     * 返回删除或折叠的行数。
     */
    public function prune(): int
    {
        $tz = config('cpx.timezone');
        $today = now($tz)->startOfDay();
        $n = DB::table('site_stats_hourly')->where('hour', '<', now()->subDays(self::HOURLY_DAYS))->delete();
        $n += DB::table('site_stats_daily')->where('day', '<', $today->copy()->subMonthsNoOverflow(self::DAILY_MONTHS)->toDateString())->delete();
        $n += DB::table('mail_stats_daily')->where('day', '<', $today->copy()->subMonthsNoOverflow(self::DAILY_MONTHS)->toDateString())->delete();
        $n += DB::table('site_traffic')->where('month', '<', $today->copy()->subMonthsNoOverflow(self::DAILY_MONTHS)->startOfMonth()->toDateString())->delete();
        $n += DB::table('site_stats_items')->where('day', '<', $today->copy()->subMonthsNoOverflow(self::ITEM_MONTHS)->toDateString())->delete();
        // 昨天和前天已定稿（延迟的小时会归入其中）。
        $n += $this->fold($today->copy()->subDays(3)->toDateString(), self::TOP, self::TOP);

        return $n;
    }
}
