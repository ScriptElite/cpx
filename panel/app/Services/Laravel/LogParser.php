<?php

namespace App\Services\Laravel;

/**
 * 将 Laravel 日志拆分为条目："[date] env.LEVEL: message" 行，
 * 每条附带其后的堆栈跟踪行。
 */
final class LogParser
{
    /** Monolog 级别，最严重的排在前面。 */
    public const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    private const HEAD = '/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:[+-]\d{2}:?\d{2})?\]\s+([\w-]+)\.([A-Z]+):\s?(.*)$/';

    /**
     * 最新的条目排在前面。若日志不是以条目开头（在跟踪中途被截断），
     * 会丢弃开头残缺的几行。
     *
     * @return list<array{at: string, environment: string, level: string, message: string, detail: string}>
     */
    public static function parse(string $content): array
    {
        $entries = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $content) as $line) {
            if (preg_match(self::HEAD, $line, $m)) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = ['at' => str_replace('T', ' ', $m[1]), 'environment' => $m[2], 'level' => strtolower($m[3]), 'message' => $m[4], 'detail' => ''];

                continue;
            }
            if ($current !== null && $line !== '') {
                $current['detail'] .= ($current['detail'] === '' ? '' : "\n").$line;
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        return array_reverse($entries);
    }

    /**
     * 日志中一次发送失败在本服务器上的含义，用通俗的说法说明；
     * 若该条目不属于此类则返回 null。Postfix 自身的回应简短而
     * 晦涩（例如 sendmail 被拒绝时的 "451 4.3.0 Error: internal error 512"）。
     */
    public static function mailHint(string $message, string $detail = ''): ?string
    {
        $text = $message."\n".substr($detail, 0, 4000);

        return match (true) {
            str_contains($text, 'not authorized to use sender'),
            str_contains($text, '451 4.3.0 Error: internal error') => __('Mail refused: sending with sendmail (PHP mail()) is off on this server. Send by logging in with a mailbox on port 587.'),
            str_contains($text, 'Mail from this server may use'),
            str_contains($text, 'Relay access denied') => __('Mail refused: the app sends over SMTP without logging in. Send by logging in with a mailbox on port 587.'),
            (bool) preg_match('/535[ -]5\.7\.8|Authentication failed/i', $text) => __('Mail not sent: the mailbox\'s username or password is wrong.'),
            str_contains($text, 'not owned by user') => __('Mail refused: the sender address does not belong to the mailbox that logged in. MAIL_FROM_ADDRESS must be the mailbox\'s address.'),
            (bool) preg_match('/Connection could not be established with host "?(127\.0\.0\.1|localhost|\[?::1\]?|mailpit|mailhog)[:"]|expected name `(127\.0\.0\.1|localhost)\'/', $text) => __('Mail not sent: the SMTP settings do not fit this server. Connect to the mail server\'s name on port 587 and log in with a mailbox.'),
            default => null,
        };
    }

    /**
     * $level 是否达到 $minimum 或更严重。
     */
    public static function atLeast(string $level, string $minimum): bool
    {
        $rank = array_flip(self::LEVELS);

        return ($rank[$level] ?? 99) <= ($rank[$minimum] ?? 99);
    }

    /**
     * 某个级别的状态颜色。
     */
    public static function tone(string $level): string
    {
        return match (true) {
            self::atLeast($level, 'error') => 'crit',
            $level === 'warning' || $level === 'notice' => 'warn',
            $level === 'info' => 'info',
            default => 'muted',
        };
    }
}
