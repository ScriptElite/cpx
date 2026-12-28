<?php

namespace App\Services\Monitor;

use App\Support\Badge;

/**
 * 将站点的各项数值转换为状态徽章，最严重的排在前面。阈值刻意设置得
 * 很简单；越过阈值的站点值得关注，但未必就处于故障状态。
 */
final class Health
{
    /** 单个 CPU 核心的百分比。 */
    public const CPU_WARN = 80;

    public const MEMORY_WARN = 2 * 1024 * 1024 * 1024;

    /** 每秒 5xx 响应数。 */
    public const ERRORS_WARN = 1;

    /** 数据库查询已运行的秒数。 */
    public const SLOW_QUERY = 30;

    public const MAIL_WARN = 300;

    /**
     * 站点的徽章及用于排序的等级（0 为最严重）。
     *
     * @param  array<string, mixed>  $u  来自 monitor.live 的站点数据
     * @return array{0: list<Badge>, 1: int}
     */
    public static function site(array $u, int $attackers, bool $limited): array
    {
        $badges = [];
        $rank = 9;
        $add = function (string $label, string $tone, int $r) use (&$badges, &$rank) {
            $badges[] = new Badge($label, $tone);
            $rank = min($rank, $r);
        };
        if ($attackers > 0) {
            $add(__('Attack'), 'crit', 0);
        }
        if (($u['php']['max_reached'] ?? false) || ($u['php']['queue'] ?? 0) > 0) {
            $add(__('PHP pool full'), 'crit', 1);
        }
        if (($u['server_errors'] ?? 0) >= self::ERRORS_WARN) {
            $add(__('5xx errors'), 'crit', 1);
        }
        if (($u['cpu'] ?? 0) >= self::CPU_WARN) {
            $add(__('High CPU'), 'warn', 2);
        }
        if (($u['memory'] ?? 0) >= self::MEMORY_WARN) {
            $add(__('High memory'), 'warn', 2);
        }
        if (($u['db']['longest'] ?? 0) >= self::SLOW_QUERY) {
            $add(__('Slow query'), 'warn', 2);
        }
        if (($u['mail_per_hour'] ?? 0) >= self::MAIL_WARN) {
            $add(__('Heavy mail'), 'warn', 2);
        }
        // 只保留最严重的问题和限制状态，使该列保持简短。
        $badges = array_slice($badges, 0, 1);
        if ($limited) {
            $badges[] = new Badge(__('Limited'), 'info');
            $rank = min($rank, 3);
        }
        if ($badges === []) {
            $badges[] = new Badge(__('Normal'), 'ok');
        }

        return [$badges, $rank];
    }
}
