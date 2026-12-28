<?php

namespace App\Services\Tuning;

use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * 此服务器上服务优化的运行方式（服务 →
 * 优化）：级别、维护窗口、各项服务可占用的内存比例，
 * 以及用户锁定的设置。
 */
class TuningSettings
{
    /** 不进行任何测量或建议。 */
    public const OFF = 'off';

    /** 仅展示建议；在用户应用之前不做任何修改。 */
    public const SUGGEST = 'suggest';

    /** 用户应用的变更会等待维护窗口。 */
    public const WINDOW = 'window';

    /**
     * 小幅变更（数值任一方向变化不超过 AUTO_BAND，且在
     * 内存预算内）会自动应用，每个服务每天一条；
     * 需要重载服务的变更则等待维护窗口。
     */
    public const AUTO = 'auto';

    public const LEVELS = [self::OFF, self::SUGGEST, self::WINDOW, self::AUTO];

    /** 自动级别的区间：当前值的一半。 */
    public const AUTO_BAND = 0.5;

    public const MEMORY_MIN = 50;

    public const MEMORY_MAX = 90;

    public function level(): string
    {
        $level = (string) Setting::get('tuning.level', self::SUGGEST);

        return in_array($level, self::LEVELS, true) ? $level : self::SUGGEST;
    }

    public function enabled(): bool
    {
        return $this->level() !== self::OFF;
    }

    /**
     * 服务器时间下的维护窗口，格式为 "HH:MM"。
     *
     * @return array{0: string, 1: string}
     */
    public function window(): array
    {
        return [(string) Setting::get('tuning.window_start', '03:00'), (string) Setting::get('tuning.window_end', '05:00')];
    }

    /**
     * 各项服务可以共同占用的机器内存比例，以百分比计；
     * 其余部分留给操作系统的文件缓存。
     */
    public function memoryPercent(): int
    {
        return max(self::MEMORY_MIN, min(self::MEMORY_MAX, (int) Setting::get('tuning.memory_percent', 80)));
    }

    public function save(string $level, string $start, string $end, int $memoryPercent): void
    {
        Setting::put('tuning.level', $level);
        Setting::put('tuning.window_start', $start);
        Setting::put('tuning.window_end', $end);
        Setting::put('tuning.memory_percent', $memoryPercent);
    }

    /**
     * $at 是否落在维护窗口内（窗口可能跨越午夜）。
     */
    public function inWindow(CarbonInterface $at): bool
    {
        [$start, $end] = $this->window();
        $time = CarbonImmutable::instance($at)->setTimezone(config('cpx.timezone'))->format('H:i');

        return $start <= $end ? $time >= $start && $time < $end : $time >= $start || $time < $end;
    }

    /**
     * $at 之后的下一个维护窗口开始时间（若 $at 正处于其中，则为 $at 本身）。
     */
    public function nextWindow(CarbonInterface $at): CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->setTimezone(config('cpx.timezone'));
        if ($this->inWindow($at)) {
            return $local->utc();
        }
        [$h, $m] = array_map('intval', explode(':', $this->window()[0]));
        $start = $local->setTime($h, $m);
        if ($start <= $local) {
            $start = $start->addDay();
        }

        return $start->utc();
    }

    /**
     * 用户锁定的建议键：键 => [锁定者, 锁定时间（ISO 8601）]。
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function locked(string $unit): array
    {
        return (array) (Setting::get('tuning.locked', [])[$unit] ?? []);
    }

    public function isLocked(string $unit, string $key): bool
    {
        return isset($this->locked($unit)[$key]);
    }

    public function lock(string $unit, string $key, ?User $user): void
    {
        $all = (array) Setting::get('tuning.locked', []);
        $all[$unit][$key] = [$user->name ?? 'Cpx', now()->toIso8601String()];
        Setting::put('tuning.locked', $all);
    }

    public function unlock(string $unit, string $key): void
    {
        $all = (array) Setting::get('tuning.locked', []);
        unset($all[$unit][$key]);
        Setting::put('tuning.locked', $all);
    }
}
