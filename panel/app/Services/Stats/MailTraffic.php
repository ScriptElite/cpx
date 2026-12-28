<?php

namespace App\Services\Stats;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 某个邮件域的每日消息量：发往其他服务器、在其邮箱中接收、在接收途中被拒
 * 以及退信的数量。
 */
class MailTraffic
{
    public const COUNTS = ['received' => 'Incoming', 'sent' => 'Outgoing', 'rejected' => 'Rejected', 'bounced' => 'Undeliverable'];

    /**
     * 最近 $days 天（最新的在前，无空缺）及其总计。
     *
     * @param  list<string>  $domains
     * @return array{days: list<array{day: CarbonImmutable, received: int, sent: int, rejected: int, bounced: int}>, totals: array<string, int>}
     */
    public function days(array $domains, int $days = 30): array
    {
        $today = CarbonImmutable::now(config('cpx.timezone'))->startOfDay();
        $from = $today->subDays($days - 1);
        $rows = DB::table('mail_stats_daily')->whereIn('domain', $domains)->whereBetween('day', [$from->toDateString(), $today->toDateString()])
            ->groupBy('day')->selectRaw('day::text as day, sum(received) as received, sum(sent) as sent, sum(rejected) as rejected, sum(bounced) as bounced')
            ->get()->keyBy('day');
        $out = [];
        $totals = array_fill_keys(array_keys(self::COUNTS), 0);
        for ($d = $today; $d->gte($from); $d = $d->subDay()) {
            $r = $rows[$d->toDateString()] ?? null;
            $row = ['day' => $d];
            foreach (array_keys(self::COUNTS) as $c) {
                $row[$c] = (int) ($r->{$c} ?? 0);
                $totals[$c] += $row[$c];
            }
            $out[] = $row;
        }

        return ['days' => $out, 'totals' => $totals];
    }
}
