<?php

namespace App\Services\Settings;

use App\Http\Controllers\Auth\InvitationController;
use App\Jobs\PurgeAdministrator;
use App\Models\User;
use App\Services\Security\RememberedBrowsers;
use App\Support\Locales;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 设置 → 管理员：管理员账户及其角色。新管理员会收到邀请链接（有效期七天），
 * 以设置自己的密码。始终至少保留一名完整管理员，任何人都不能在这里修改或
 * 删除自己的账户。
 */
class Administrators
{
    /** 被移除的管理员可被恢复的时间（分钟）。 */
    public const UNDO_MINUTES = 10;

    public function __construct(private readonly OutgoingMail $mail) {}

    /**
     * $actor 不能将 $admin 的角色改为 $role（null 表示移除）的原因，或 null。
     */
    public function refusal(User $actor, User $admin, ?string $role): ?string
    {
        return match (true) {
            ! $admin->is_admin => __('This account is not an administrator.'),
            $admin->id === $actor->id => __('You cannot change your own account\'s role or remove your own account.'),
            $role !== null && ! isset(User::ROLES[$role]) => __('Invalid role.'),
            $admin->isFullAdmin() && $role !== 'full' && $this->fullCount() <= 1 => __('The panel must have at least one full administrator.'),
            default => null,
        };
    }

    /**
     * 以 $role 角色邀请 $email 成为管理员。返回账户和链接（仅显示一次），
     * 以及是否已同时发送邮件。
     *
     * @return array{0: User, 1: string, 2: bool}
     */
    public function invite(string $email, string $name, string $role, User $by): array
    {
        $token = Str::random(48);
        $user = DB::transaction(fn () => User::create([
            'name' => $name !== '' ? $name : Str::before($email, '@'),
            'email' => $email,
            'password' => Str::random(40),
            'is_admin' => true,
            'role' => $role,
            'invite_token' => hash('sha256', $token),
            'invited_at' => now(),
        ]));
        $link = route('invitation', $token);
        // 新用户尚未选择语言：使用服务器默认语言。
        $mailed = $this->mail->problem() === null && Locales::using(Locales::serverDefault(), fn () => $this->mail->send([$email], __('You were invited to the Cpx panel'),
            __(':by added you to the Cpx panel as :role.', ['by' => $by->name, 'role' => __(User::ROLES[$role][0])])."\n\n".__('Open this link to set your password (valid for :days days):', ['days' => InvitationController::DAYS])."\n{$link}\n")) === null;

        return [$user, $link, $mailed];
    }

    /**
     * 为尚未接受邀请的管理员生成新的邀请链接。
     */
    public function reinvite(User $admin): string
    {
        $token = Str::random(48);
        $admin->forceFill(['invite_token' => hash('sha256', $token), 'invited_at' => now()])->save();

        return route('invitation', $token);
    }

    public function changeRole(User $admin, string $role): void
    {
        $admin->forceFill(['role' => $role])->save();
    }

    /**
     * 在各地登出该管理员，并在撤销窗口内保留账户，随后删除
     * （PurgeAdministrator）。
     */
    public function remove(User $admin): void
    {
        $admin->forceFill(['removed_at' => now(), 'remember_token' => Str::random(60)])->save();
        DB::table('sessions')->where('user_id', $admin->id)->delete();
        app(RememberedBrowsers::class)->forgetOthers($admin, null);
        PurgeAdministrator::dispatch($admin->id)->delay(now()->addMinutes(self::UNDO_MINUTES));
    }

    public function restore(User $admin): void
    {
        $admin->forceFill(['removed_at' => null])->save();
    }

    /**
     * 关闭另一位管理员的两步验证（手机丢失时使用）。密钥会在撤销窗口内保留。
     */
    public function resetTwoFactor(User $admin): string
    {
        $token = Str::random(32);
        Cache::put('cpx.admin-2fa.'.$token, [
            'user' => $admin->id,
            'secret' => $admin->two_factor_secret,
            'codes' => $admin->two_factor_recovery_codes,
            'confirmed' => $admin->two_factor_confirmed_at?->toIso8601String(),
        ], now()->addMinutes(self::UNDO_MINUTES));
        $admin->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

        return $token;
    }

    public function undoResetTwoFactor(string $token): ?User
    {
        $saved = Cache::pull('cpx.admin-2fa.'.$token);
        $admin = $saved ? User::find($saved['user']) : null;
        if ($admin === null || $admin->hasTwoFactor()) {
            return null;
        }
        $admin->forceFill([
            'two_factor_secret' => $saved['secret'],
            'two_factor_recovery_codes' => $saved['codes'],
            'two_factor_confirmed_at' => $saved['confirmed'],
        ])->save();

        return $admin;
    }

    private function fullCount(): int
    {
        return User::where('is_admin', true)->whereNull('removed_at')->where(fn ($q) => $q->where('role', 'full')->orWhereNull('role'))->count();
    }
}
