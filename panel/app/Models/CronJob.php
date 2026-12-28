<?php

namespace App\Models;

use Cron\CronExpression;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * 站点的计划任务：由服务器 cron 以站点用户身份按 cron 计划运行的
 * 命令。已移入回收站的任务在撤销时限内等待，此时已从服务器移除。
 */
#[Fillable(['site_id', 'type', 'schedule', 'command', 'note', 'enabled', 'timeout', 'last_run_at', 'last_status', 'failed_runs'])]
class CronJob extends Model
{
    use SoftDeletes;

    /** 任务类型：键 => 名称。 */
    public const TYPES = [
        'shell' => 'Shell script',
        'url_get' => 'Access URL (GET)',
        'url_post' => 'Access URL (POST)',
    ];

    /** 预设计划：cron 表达式 => 名称。 */
    public const PRESETS = [
        '* * * * *' => 'Every minute',
        '*/2 * * * *' => 'Every 2 minutes',
        '*/5 * * * *' => 'Every 5 minutes',
        '*/10 * * * *' => 'Every 10 minutes',
        '*/15 * * * *' => 'Every 15 minutes',
        '*/30 * * * *' => 'Every 30 minutes',
        '0 * * * *' => 'Every hour',
        '30 * * * *' => 'Every hour at :30',
        '0 0 * * *' => 'Every day at midnight',
        '0 1 * * *' => 'Every day at 01:00',
        '0 3 * * *' => 'Every day at 03:00',
        '0 4 * * *' => 'Every day at 04:00',
        '0 6 * * *' => 'Every day at 06:00',
        '0 8 * * *' => 'Every day at 08:00',
        '30 1 * * *' => 'Every day at 01:30',
        '30 3 * * *' => 'Every day at 03:30',
        '30 5 * * *' => 'Every day at 05:30',
        '0 4 * * 1' => 'Every Monday 04:00',
        '0 4 * * 5' => 'Every Friday 04:00',
        '0 5 * * 1-5' => 'Weekdays at 05:00',
        '0 5 1 * *' => 'On the 1st of every month at 05:00',
    ];

    protected $attributes = [
        'enabled' => true,
        'timeout' => 3600,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'timeout' => 'integer',
            'last_run_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 账户可见站点上的任务。
     *
     * @param  Builder<CronJob>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereHas('site', fn (Builder $q) => $q->visibleTo($user));
    }

    /**
     * 预设计划用它的名称，其他能识别的表达式给出一句说明，其余显示表达式。
     */
    public function scheduleLabel(): string
    {
        return self::PRESETS[$this->schedule] ?? self::describeSchedule($this->schedule) ?? $this->schedule;
    }

    /**
     * 表达式是否有可直接展示的文字说明；否则按原始表达式显示。
     */
    public function scheduleIsHuman(): bool
    {
        return isset(self::PRESETS[$this->schedule]) || self::describeSchedule($this->schedule) !== null;
    }

    /**
     * 把引导选择器能生成的 cron 表达式翻译成一句预览；不能识别时返回 null。
     */
    public static function describeSchedule(string $s): ?string
    {
        $time = fn (int $h, int $m) => sprintf('%02d:%02d', $h, $m);
        $weekday = fn (int $w) => [__('Sunday'), __('Monday'), __('Tuesday'), __('Wednesday'), __('Thursday'), __('Friday'), __('Saturday')][$w] ?? __('Monday');

        return match (true) {
            (bool) preg_match('/^\* \* \* \* \*$/', $s) => __('Starting at minute 0, runs every :n minutes.', ['n' => 1]),
            (bool) preg_match('/^\*\/(\d+) \* \* \* \*$/', $s, $m) => __('Starting at minute 0, runs every :n minutes.', ['n' => (int) $m[1]]),
            (bool) preg_match('/^(\d+) \* \* \* \*$/', $s, $m) => __('Runs at minute :minute of every hour.', ['minute' => (int) $m[1]]),
            (bool) preg_match('/^(\d+) \*\/(\d+) \* \* \*$/', $s, $m) => __('Starting at 00:00, runs every :n hours at minute :minute.', ['n' => (int) $m[2], 'minute' => (int) $m[1]]),
            (bool) preg_match('/^(\d+) (\d+) \* \* \*$/', $s, $m) => __('Runs daily at :time.', ['time' => $time((int) $m[2], (int) $m[1])]),
            (bool) preg_match('/^(\d+) (\d+) \*\/(\d+) \* \*$/', $s, $m) => __('Runs every :n days at :time.', ['n' => (int) $m[3], 'time' => $time((int) $m[2], (int) $m[1])]),
            (bool) preg_match('/^(\d+) (\d+) \* \* (\d)$/', $s, $m) => __('Runs every :weekday at :time.', ['weekday' => $weekday((int) $m[3]), 'time' => $time((int) $m[2], (int) $m[1])]),
            (bool) preg_match('/^(\d+) (\d+) (\d+) \* \*$/', $s, $m) => __('Runs on day :day of every month at :time.', ['day' => (int) $m[3], 'time' => $time((int) $m[2], (int) $m[1])]),
            default => null,
        };
    }

    /**
     * cron 下次运行它的时间（面板时区），任务暂停时为 null。
     */
    public function nextRun(): ?Carbon
    {
        if (! $this->enabled || ! CronExpression::isValidExpression($this->schedule)) {
            return null;
        }

        return Carbon::instance((new CronExpression($this->schedule))->getNextRunDate(now(config('cpx.timezone'))));
    }
}
