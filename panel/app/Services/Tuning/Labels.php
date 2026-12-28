<?php

namespace App\Services\Tuning;

use App\Support\Bytes;
use App\Support\Num;

/**
 * 优化项变更后的值以各种语言都能读取的形式存储
 * （"mb:4096"、"num:2000"、"off"、"on"、"on:1"、"text:ondemand"），
 * 并按读者的语言展示。
 */
final class Labels
{
    public static function read(?string $raw): string
    {
        return match (true) {
            $raw === null => '',
            $raw === 'off' => __('off'),
            $raw === 'on' => __('on'),
            str_starts_with($raw, 'text:') => substr($raw, 5),
            (bool) preg_match('/^(mb|num|on):(\d+)$/', $raw, $m) => match ($m[1]) {
                'mb' => Bytes::format((int) $m[2] << 20),
                'num' => Num::format((int) $m[2]),
                default => __('on, :seconds s', ['seconds' => (int) $m[2]]),
            },
            default => $raw,
        };
    }
}
