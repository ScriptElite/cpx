<?php

namespace App\Support;

use App\Models\User;

/**
 * 管理员以某个客户的身份查看面板。管理员的 id 会保存在会话中，
 * 直到其返回为止。
 */
final class Impersonation
{
    public const KEY = 'cpx.impersonator';

    public const SUSPENDED = 'Your account was suspended. Contact your hosting provider.';

    public static function active(): bool
    {
        return session()->has(self::KEY);
    }

    /**
     * 当前会话背后的管理员（如果有）。
     */
    public static function administrator(): ?User
    {
        $id = session(self::KEY);
        $user = $id ? User::find($id) : null;

        return $user?->is_admin ? $user : null;
    }
}
