<?php

namespace App\Support;

/**
 * 按读者语言显示的数值：英文和中文下均为 1,234.5。
 */
final class Num
{
    public static function format(int|float $number, int $decimals = 0): string
    {
        return number_format($number, $decimals, '.', ',');
    }

    /**
     * 以百分比表示占比：按读者所在格式显示数值并附上百分号（85%、85.5%）。
     */
    public static function percent(int|float $share, int $decimals = 0): string
    {
        return self::format($share, $decimals).'%';
    }
}
