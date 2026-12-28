<?php

namespace App\Services\Security;

/**
 * 将面板登录失败写入系统日志，Fail2ban 的 cpx-panel jail 会统计这些记录：
 * 同一地址在 15 分钟内失败十次，就会对其关闭面板端口一小时。
 */
class LoginLog
{
    /** jail 匹配的日志标识符（SYSLOG_IDENTIFIER）。 */
    public const IDENT = 'cpx-panel';

    public static function failed(?string $ip, string $email, string $what = 'password'): void
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false || app()->runningUnitTests()) {
            return;
        }
        $email = preg_replace('/[^\w.@+-]/u', '?', mb_substr($email, 0, 100));
        if (openlog(self::IDENT, LOG_PID, LOG_AUTH)) {
            syslog(LOG_WARNING, "Failed panel login from {$ip} for {$email} ({$what})");
            closelog();
        }
    }
}
