<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * 按面板时区和读者语言显示的时间。
 * 列表使用 short()：英文下如 “Today 11:38 PM”、“Yesterday 5:02 PM”、
 * “Oct 14”、“Oct 14, 2025”。其他场景使用 date()、time()、dateTime()。
 */
final class When
{
    /** 各语言的格式：时间、带秒的时间、日期、日与月。 */
    private const FORMATS = [
        'en' => ['time' => 'g:i A', 'seconds' => 'g:i:s A', 'date' => 'M j, Y', 'day' => 'M j'],
        'zh' => ['time' => 'H:i', 'seconds' => 'H:i:s', 'date' => 'Y-m-d', 'day' => 'n月j日'],
    ];

    public static function short(?CarbonInterface $at): string
    {
        if ($at === null) {
            return '—';
        }
        $at = self::local($at);
        $now = now(config('cpx.timezone'));

        return match (true) {
            $at->isSameDay($now) => __('Today :time', ['time' => self::time($at)]),
            $at->isSameDay($now->copy()->subDay()) => __('Yesterday :time', ['time' => self::time($at)]),
            $at->year === $now->year => self::dayMonth($at),
            default => $at->format('M j, Y'),
        };
    }

    /**
     * 类似 short()，但其他日期也会带上时间：“Oct 14 22:30”。
     */
    public static function withTime(?CarbonInterface $at): string
    {
        if ($at === null) {
            return '—';
        }
        $short = self::short($at);

        return str_contains($short, ':') ? $short : $short.' '.self::time($at);
    }

    /**
     * 用于句子中间的 withTime()：“today 23:38”、“yesterday 17:02”，
     * 月份名称保持原样（“14 Oct 22:30”、“Oct 14 10:30 PM”）。
     */
    public static function inSentence(?CarbonInterface $at): string
    {
        if ($at === null) {
            return '—';
        }
        $text = self::withTime($at);
        $day = self::local($at);
        $now = now(config('cpx.timezone'));

        return $day->isSameDay($now) || $day->isSameDay($now->copy()->subDay())
            ? mb_strtolower(mb_substr($text, 0, 1)).mb_substr($text, 1)
            : $text;
    }

    /**
     * 14:05 / 2:05 PM.
     */
    public static function time(?CarbonInterface $at, bool $seconds = false): string
    {
        return $at === null ? '—' : self::local($at)->format(self::formats()[$seconds ? 'seconds' : 'time']);
    }

    /**
     * 2026-10-20 / Oct 20, 2026.
     */
    public static function date(?CarbonInterface $at): string
    {
        return $at === null ? '—' : self::local($at)->format(self::formats()['date']);
    }
    /**
     * 2026-10-20 14:05 / Oct 20, 2026 2:05 PM.
     */
    public static function dateTime(?CarbonInterface $at, bool $seconds = false): string
    {
        return $at === null ? '—' : self::date($at).' '.self::time($at, $seconds);
    }

    /**
     * 10月20日 / Oct 20，用于图表标签。
     */
    public static function day(?CarbonInterface $at): string
    {
        return $at === null ? '—' : self::local($at)->format(self::formats()['day']);
    }

    /**
     * 14 Oct / Oct 14.
     */
    public static function dayMonth(CarbonInterface $at): string
    {
        $at = self::local($at);

        return match (app()->getLocale()) {
            'zh' => $at->format('n月j日'),
            default => $at->format('M j'),
        };
    }

    private static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->timezone(config('cpx.timezone'));
    }

    /**
     * @return array{time: string, seconds: string, date: string, day: string}
     */
    private static function formats(): array
    {
        return self::FORMATS[app()->getLocale()] ?? self::FORMATS['en'];
    }
}
