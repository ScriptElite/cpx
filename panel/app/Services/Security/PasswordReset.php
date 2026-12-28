<?php

namespace App\Services\Security;

use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Settings\Notifications;
use App\Services\Settings\OutgoingMail;
use App\Support\Locales;
use App\Support\When;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * “忘记密码？”：一个一次性的链接，通过面板自身的邮件设置以用户的语言发送；
 * 当面板无法发送邮件时，可由 `sudo cpx reset-password` 在服务器上打印。
 * 链接有效期为 1 小时，只有最新的一个有效，且只存储其哈希。
 * 设置新密码后会在所有位置登出该账户；若启用了两步登录，
 * 下次登录时仍需进行。
 */
class PasswordReset
{
    /** 链接有效期。config/auth.php 对 broker 也作相同声明。 */
    public const MINUTES = 60;

    /** 一个地址每小时可发送的链接数量。 */
    private const PER_HOUR = 5;

    public function __construct(private readonly OutgoingMail $mail) {}

    /**
     * 重置所针对的账户：已注册且未移除。待接受的邀请则使用其邀请链接。
     */
    public function account(string $email): ?User
    {
        return User::whereRaw('lower(email) = ?', [Str::lower(trim($email))])
            ->whereNull('removed_at')->whereNull('invite_token')->first();
    }

    /**
     * 面板当前无法发送链接的原因；可以发送时为 null。
     */
    public function mailProblem(): ?string
    {
        return $this->mail->problem();
    }

    /**
     * 若存在 $email 对应的账户，则向其发送一个链接。无论是否存在该账户
     * 都不作说明：页面在两种情况下给出相同的回答。
     */
    public function request(string $email, ?string $ip): void
    {
        $user = $this->account($email);
        $key = 'password-reset|'.Str::lower(trim($email));
        if ($user === null || RateLimiter::tooManyAttempts($key, self::PER_HOUR) || $this->broker()->getRepository()->recentlyCreatedToken($user)) {
            return;
        }
        RateLimiter::hit($key, 3600);
        $url = $this->link($user, app(Notifications::class)->panelUrl());
        $error = Locales::using($user->preferredLocale(), fn () => $this->mail->send([$user->email], __('Reset your Cpx password'), implode("\n", [
            __('Hello :name,', ['name' => $user->name]),
            '',
            __('A password reset was requested for your account :email (:ip).', ['email' => $user->email, 'ip' => $ip ?? '-']),
            __('Open this link to set a new password. It works for :minutes minutes and only once:', ['minutes' => self::MINUTES]),
            '',
            $url,
            '',
            __('If you did not ask for this, ignore this email; your password stays the same.'),
            '',
        ])));
        AuditLog::record($error === null
            ? __('A password reset link was sent by email.')
            : __('The password reset email could not be sent: :error', ['error' => $error]), $user, extra: $this->where());
        if ($error !== null) {
            $this->broker()->deleteToken($user);
        }
    }

    /**
     * 为 $user 在 $base（https://host:port）上生成新的一次性链接；
     * 之前的链接随即失效。
     */
    public function link(User $user, string $base): string
    {
        $token = $this->broker()->createToken($user);

        return rtrim($base, '/').route('password.reset', ['token' => $token, 'email' => $user->email], false);
    }

    /**
     * `cpx reset-password` 打印的链接，每个面板响应的地址各一个。
     *
     * @param  list<string>  $bases
     * @return array{urls: list<string>, expires_at: Carbon}
     */
    public function linksForServer(User $user, array $bases): array
    {
        $token = $this->broker()->createToken($user);
        $path = route('password.reset', ['token' => $token, 'email' => $user->email], false);
        AuditLog::record(__('A password reset link was made on the server from the command line.'), $user, 'system', ['actor' => 'root'] + $this->where());

        return [
            'urls' => array_map(fn (string $base) => rtrim($base, '/').$path, $bases),
            'expires_at' => now()->addMinutes(self::MINUTES),
        ];
    }

    public function valid(?User $user, string $token): bool
    {
        return $user !== null && $this->broker()->tokenExists($user, $token);
    }

    /**
     * 设置新密码、使链接失效、在所有位置登出该账户，并通过邮件通知用户。
     */
    public function reset(User $user, string $password, ?string $ip): void
    {
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        $this->broker()->deleteToken($user);
        app(Sessions::class)->revokeOthers($user, null);
        AuditLog::record(__('Changed the password with a reset link.'), $user, extra: $this->where());
        if ($this->mail->problem() === null) {
            Locales::using($user->preferredLocale(), fn () => $this->mail->send([$user->email], __('Your Cpx password was changed'), implode("\n", [
                __('Hello :name,', ['name' => $user->name]),
                '',
                __('The password of your account :email was changed with a reset link on :when (:ip). Your open sessions were signed out.', ['email' => $user->email, 'when' => When::dateTime(now()), 'ip' => $ip ?? '-']),
                '',
                __('If this was not you, tell your server administrator at once.'),
                '',
            ])));
        }
    }

    /**
     * 管理员至少 12 个字符，与初始化时一致；其他账户 10 个字符，
     * 与接受邀请时一致。
     */
    public function minLength(User $user): int
    {
        return $user->is_admin ? 12 : 10;
    }

    private function broker(): PasswordBroker
    {
        /** @var PasswordBroker */
        return Password::broker();
    }

    /** @return array{section: string} */
    private function where(): array
    {
        return ['section' => __('Account security')];
    }
}
