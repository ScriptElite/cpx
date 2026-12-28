<?php

namespace App\Services\Ai;

/**
 * AI 提供的 Claude 模型及其按每百万 token 计算的牌价（美元），
 * 用于估算助手的开销。
 */
final class Models
{
    public const DEFAULT = 'claude-opus-5-5';

    /** id => [名称, 说明, 输入, 输出, 缓存读取, 缓存写入] */
    public const ALL = [
        'claude-opus-5-5' => ['Claude Opus 5.5', 'The most capable; recommended for hard problems', 4.00, 20.00, 0.20, 5.00],
        'claude-sonnet-5-5' => ['Claude Sonnet 5.5', 'Fast and cheaper', 2.00, 10.00, 0.20, 2.50],
        'claude-haiku-5-5' => ['Claude Haiku 5.5', 'The fastest and cheapest; for simple questions', 0.10, 0.50, 0.01, 0.125],
    ];

    public static function exists(string $id): bool
    {
        return isset(self::ALL[$id]);
    }

    public static function label(string $id): string
    {
        return self::ALL[$id][0] ?? $id;
    }

    /**
     * 当 Claude 的安全机制拒绝该模型上的请求时，是否可以回退到另一个
     * 模型（API 的 "default" 回退机制）。
     */
    public static function hasFallbacks(string $id): bool
    {
        return in_array($id, ['claude-opus-5-5', 'claude-sonnet-5-5'], true);
    }

    /**
     * 预估的一次请求费用（美元）。
     */
    public static function cost(string $id, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0): float
    {
        [, , $in, $out, $read, $write] = self::ALL[$id] ?? self::ALL[self::DEFAULT];

        return ($input * $in + $output * $out + $cacheRead * $read + $cacheWrite * $write) / 1_000_000;
    }
}
