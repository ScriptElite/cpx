<?php

namespace App\Services\Backups;

use App\Models\BackupTarget;
use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * 服务器范围的备份计划，以及远程副本加密所用的口令
 * （以面板的应用密钥加密存储）。
 */
class BackupSettings
{
    public const FREQUENCIES = ['daily' => 'Every day', 'weekly' => 'Once a week', 'monthly' => 'Once a month'];

    public const WEEKDAYS = [0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday'];

    public const DEFAULTS = [
        'enabled' => true,
        'frequency' => 'daily',
        'time' => '03:00',
        // 每天：完整备份所在的那一天（其余天为增量备份）。
        // 每周：运行的那一天。
        'weekday' => 0,
        'incremental' => true,
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 3,
        // null：使用服务器自身的磁盘。
        'target_id' => null,
        // 使用远程目标时，也在本服务器保留最新的一份副本。
        'keep_local' => false,
        'encrypt' => true,
        // 从站点文件中排除的 tar 模式，例如 */cache/*。
        'exclude' => ['*/storage/framework/cache/*', '*/node_modules/*'],
        // 不纳入服务器备份的域名。
        'skip_sites' => [],
        // 站点删除前所做备份的保留天数。
        'delete_days' => 30,
    ];

    /**
     * @return array<string, mixed>
     */
    public function schedule(): array
    {
        $saved = Setting::get('backups.schedule');

        return array_replace(self::DEFAULTS, is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : []);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        Setting::put('backups.schedule', array_replace($this->schedule(), array_intersect_key($values, self::DEFAULTS)));
    }

    public function target(): ?BackupTarget
    {
        $id = $this->schedule()['target_id'];

        return $id ? BackupTarget::find($id) : null;
    }

    /**
     * 远程副本加密所用的口令，首次使用时生成。
     */
    public function passphrase(): string
    {
        $stored = Setting::get('backups.passphrase');
        if (is_string($stored) && $stored !== '') {
            try {
                return Crypt::decryptString($stored);
            } catch (DecryptException) {
                // 用另一个应用密钥还原的面板：为新备份生成新口令；
                // 旧备份需要旧口令。
            }
        }
        $passphrase = implode('-', str_split(Str::lower(Str::password(32, symbols: false, spaces: false)), 8));
        $this->setPassphrase($passphrase);

        return $passphrase;
    }

    public function setPassphrase(string $passphrase): void
    {
        Setting::put('backups.passphrase', Crypt::encryptString($passphrase));
    }

    /**
     * 下一次计划备份的运行时间，计划关闭时为 null。
     */
    public function next(Carbon $now): ?Carbon
    {
        $s = $this->schedule();
        if (! $s['enabled']) {
            return null;
        }
        [$h, $m] = $this->time($s['time']);
        // 该时间是面板的时间（Settings → General）。
        $local = $now->copy()->timezone(config('cpx.timezone'));
        for ($i = 0; $i < 62; $i++) {
            $at = $local->copy()->addDays($i)->setTime($h, $m);
            if ($at->gt($now) && $this->runsOn($at, $s)) {
                return $at->utc();
            }
        }

        return null;
    }

    /**
     * 最近一次备份本应在 $now 或之前运行的计划时间。
     */
    public function lastSlot(Carbon $now): ?Carbon
    {
        $s = $this->schedule();
        [$h, $m] = $this->time($s['time']);
        $local = $now->copy()->timezone(config('cpx.timezone'));
        for ($i = 0; $i < 62; $i++) {
            $at = $local->copy()->subDays($i)->setTime($h, $m);
            if ($at->lte($now) && $this->runsOn($at, $s)) {
                return $at->utc();
            }
        }

        return null;
    }

    /**
     * $at 时的备份是否为完整备份（否则为增量备份）。
     */
    public function fullOn(Carbon $at): bool
    {
        $s = $this->schedule();
        $at = $at->copy()->timezone(config('cpx.timezone'));

        return match (true) {
            ! $s['incremental'], $s['frequency'] === 'monthly' => true,
            $s['frequency'] === 'daily' => $at->dayOfWeek === (int) $s['weekday'],
            // 每周：当月第一次备份为完整备份。
            default => $at->day <= 7,
        };
    }

    /**
     * @param  array<string, mixed>  $s
     */
    private function runsOn(Carbon $at, array $s): bool
    {
        return match ($s['frequency']) {
            'weekly' => $at->dayOfWeek === (int) $s['weekday'],
            'monthly' => $at->day === 1,
            default => true,
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function time(string $time): array
    {
        [$h, $m] = array_map('intval', explode(':', $time) + [1 => 0]);

        return [min(23, max(0, $h)), min(59, max(0, $m))];
    }

    /**
     * "每天 03:00（周日为完整备份，其他日为增量备份）"。
     */
    public function summary(): string
    {
        $s = $this->schedule();
        if (! $s['enabled']) {
            return __('Automatic backup is off');
        }
        $day = mb_strtolower(__(self::WEEKDAYS[(int) $s['weekday']] ?? __('Sunday')));

        return match ($s['frequency']) {
            'weekly' => $s['incremental'] ? __('Every :day at :time (full on the first of the month, incremental otherwise)', ['day' => $day, 'time' => $s['time']]) : __('Every :day at :time, full', ['day' => $day, 'time' => $s['time']]),
            'monthly' => __('On the 1st of every month at :time, full', ['time' => $s['time']]),
            default => $s['incremental'] ? __('Every day at :time (full on :day, incremental on other days)', ['day' => $day, 'time' => $s['time']]) : __('Every day at :time, full', ['time' => $s['time']]),
        };
    }
}
