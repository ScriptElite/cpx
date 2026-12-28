<?php

namespace App\Services\Tuning;

use App\Models\TuningSample;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * 优化所关注的各项服务的测量数据（数据库服务器、PHP-FPM 版本），
 * 每小时采集一次（以及“立即测量”时）。计数器从服务启动时开始累计，
 * 因此某个周期内发生的情况就是同一次运行中两次测量之差。
 */
class Samples
{
    /** 测量数据的保留时长。 */
    public const KEEP_DAYS = 8;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 立即测量服务器并保存结果。
     *
     * @throws AgentException
     */
    public function record(string $unit): TuningSample
    {
        $data = (array) $this->agent->call('service.measure', ['unit' => $unit], 60);

        return TuningSample::create(['unit' => $unit, 'data' => $data, 'created_at' => now()]);
    }

    public function latest(string $unit): ?TuningSample
    {
        return TuningSample::where('unit', $unit)->latest('created_at')->latest('id')->first();
    }

    /**
     * 最近一次运行中最早的测量，其时间至少早一小时且不超过 $days 天：
     * 即建议所考察周期的起点。尚不存在时返回 null。
     */
    public function since(TuningSample $latest, int $days = 7): ?TuningSample
    {
        $runStart = self::runStart($latest);
        $from = max($runStart, $latest->created_at->copy()->subDays($days));

        return TuningSample::where('unit', $latest->unit)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<=', $latest->created_at->copy()->subHour())
            ->oldest('created_at')->first();
    }

    /**
     * 被测量的运行何时开始：数据库服务器的启动时间、
     * PHP-FPM（OPcache）的上次启动时间，或服务自身的 start_time
     * （PostgreSQL、Memcached）。
     */
    public static function runStart(TuningSample $sample): CarbonInterface
    {
        $data = $sample->data;
        if (isset($data['status']['Uptime'])) {
            return $sample->created_at->copy()->subSeconds((int) $data['status']['Uptime']);
        }
        $start = (int) ($data['opcache']['start_time'] ?? ($data['start_time'] ?? 0));

        return $start > 0 ? Carbon::createFromTimestamp($start) : $sample->created_at->copy()->subDays(30);
    }

    /**
     * $days 天内所有测量中出现过的最高 PHP-FPM 内存：即 PHP 在最繁忙时占用的
     * 内存，内存预算会为其留出空间。
     */
    public function peak(string $unit, string $group, int $days = 7): int
    {
        $max = 0;
        TuningSample::where('created_at', '>=', now()->subDays($days))
            ->select(['id', 'data'])->lazyById(200)
            ->each(function (TuningSample $s) use (&$max, $group) {
                $max = max($max, (int) ($s->data['processes_mb'][$group] ?? 0));
            });

        return $max;
    }

    public function prune(): int
    {
        return TuningSample::where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }
}
