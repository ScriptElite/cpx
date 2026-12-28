<?php

namespace App\Services\Security;

use App\Models\Customer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Settings\Notifications;
use App\Services\Settings\OutgoingMail;
use App\Support\Locales;
use App\Support\ReadOnlyGuard;
use App\Support\When;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 账户信息 → 电子邮件：用户更换自己的登录地址。
 *
 * 该地址用于接收密码重置链接和面板通知，因此新地址只有在打开寄往它的链接后
 * 才会生效：这样即使输入有误也不会把用户锁在门外。当面板完全无法发送邮件时，
 * 链接和重置邮件都无法送达；此时由于已校验当前密码，地址会立即更改。
 *
 * 凡是旧地址在此用户名下出现的地方都会随之更改：客户登录对应的客户记录、
 * 通知收件人以及 Let's Encrypt 联系人。
 */
class EmailChange
{
    /** 链接有效期。 */
    public const HOURS = 24;

    /** 一个账户每小时可发送的链接数量。 */
    private const PER_HOUR = 5;

    public function __construct(private readonly OutgoingMail $mail) {}

    /**
     * $email 是否可供 $user 使用：没有其他账户用它登录。
     */
    public function available(User $user, string $email): bool
    {
        return ! User::whereRaw('lower(email) = ?', [Str::lower($email)])->whereKeyNot($user->id)->exists();
    }

    /**
     * 开始将 $user 迁移到 $email。当链接已发往新地址时返回 'sent'，
     * 当面板无法发送邮件而立即完成更改时返回 'changed'。
     *
     * @return 'sent'|'changed'
     *
     * @throws RuntimeException 当邮件无法发送时
     */
    public function start(User $user, string $email, ?string $ip): string
    {
        $email = Str::lower(trim($email));
        if ($this->mail->problem() !== null) {
            // 页面上的提示消息会在日志中说明这一点。
            $this->apply($user, $email, $ip, verified: false);

            return 'changed';
        }
        $this->send($user, $email, $ip);

        return 'sent';
    }

    /**
     * 向待确认地址发送新链接；之前的链接随即失效。
     *
     * @throws RuntimeException
     */
    public function resend(User $user, ?string $ip): void
    {
        if ($user->pending_email === null) {
            return;
        }
        $this->send($user, $user->pending_email, $ip);
    }

    /**
     * 距离 $user 可以再次请求链接的秒数，当前可以请求时返回 0。
     */
    public function wait(User $user): int
    {
        if ($user->pending_email_at !== null && $user->pending_email_at->gt(now()->subMinute())) {
            return max(1, (int) ceil(now()->diffInSeconds($user->pending_email_at->copy()->addMinute())));
        }

        return RateLimiter::tooManyAttempts($this->limiterKey($user), self::PER_HOUR) ? RateLimiter::availableIn($this->limiterKey($user)) : 0;
    }

    /**
     * 遗忘待确认地址；其链接随即失效。
     */
    public function cancel(User $user): void
    {
        $user->forceFill(['pending_email' => null, 'pending_email_token' => null, 'pending_email_at' => null])->save();
    }

    /**
     * 链接有效期内，链接所属的账户。
     */
    public function account(string $token): ?User
    {
        if (! preg_match('/^[A-Za-z0-9]{40,100}$/', $token)) {
            return null;
        }

        return User::where('pending_email_token', hash('sha256', $token))
            ->whereNotNull('pending_email')
            ->where('pending_email_at', '>', now()->subHours(self::HOURS))
            ->whereNull('removed_at')
            ->first();
    }

    /**
     * 打开链接：待确认地址成为登录地址。
     *
     * @throws RuntimeException 当期间有另一账户占用了该地址时
     */
    public function confirm(User $user, ?string $ip): void
    {
        $email = (string) $user->pending_email;
        if (! $this->available($user, $email)) {
            $this->cancel($user);

            throw new RuntimeException(__('Another panel account uses this address now.'));
        }
        $this->apply($user, $email, $ip, verified: true);
    }

    /**
     * `sudo cpx change-email`：立即将 $user 迁移到 $email，用于链接无法送达
     * 的情况。能以 root 身份运行它的人本就掌控着面板，因此不要求密码或链接。
     *
     * @throws RuntimeException 当地址无效或已被占用时
     */
    public function changeOnServer(User $user, string $email): void
    {
        $email = Str::lower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            throw new RuntimeException(__(':email is not a valid e-mail address.', ['email' => $email]));
        }
        if ($email === Str::lower($user->email)) {
            throw new RuntimeException(__(':email is already this account\'s address.', ['email' => $email]));
        }
        if (! $this->available($user, $email)) {
            throw new RuntimeException(__('A panel account with this email address already exists.'));
        }
        $old = $user->email;
        $this->apply($user, $email, null, verified: false);
        AuditLog::record(__('The e-mail address was changed from :old to :new on the server\'s command line.', ['old' => $old, 'new' => $email]),
            $user, 'system', ['actor' => 'root', 'section' => __('Account details')]);
    }

    /**
     * @throws RuntimeException
     */
    private function send(User $user, string $email, ?string $ip): void
    {
        if ($this->wait($user) > 0) {
            throw new RuntimeException(__('A link was sent a moment ago. Try again shortly.'));
        }
        RateLimiter::hit($this->limiterKey($user), 3600);
        $token = Str::random(64);
        $user->forceFill(['pending_email' => $email, 'pending_email_token' => hash('sha256', $token), 'pending_email_at' => now()])->save();
        $url = rtrim(app(Notifications::class)->panelUrl(), '/').route('account.email.confirm', ['token' => $token], false);
        $error = Locales::using($user->preferredLocale(), fn () => $this->mail->send([$email], __('Confirm your Cpx e-mail address'), implode("\n", [
            __('Hello :name,', ['name' => $user->name]),
            '',
            __('You asked to change the e-mail address of your Cpx panel account to :email (:ip).', ['email' => $email, 'ip' => $ip ?? '-']),
            __('Open this link to confirm. It works for :hours hours; until you confirm, your old address :old stays in use:', ['hours' => self::HOURS, 'old' => $user->email]),
            '',
            $url,
            '',
            __('If you did not ask for this, ignore this e-mail; nothing changes.'),
            '',
        ])));
        if ($error !== null) {
            $this->cancel($user);

            throw new RuntimeException(__('The confirmation e-mail could not be sent: :error', ['error' => $error]));
        }
    }

    /**
     * 将 $user 及其名下所有引用旧地址的内容迁移到 $email，
     * 并通知旧地址。
     */
    private function apply(User $user, string $email, ?string $ip, bool $verified): void
    {
        $old = $user->email;
        DB::transaction(function () use ($user, $email, $old, $verified) {
            $user->forceFill([
                'email' => $email,
                'email_verified_at' => $verified ? now() : null,
                'pending_email' => null, 'pending_email_token' => null, 'pending_email_at' => null,
            ])->save();
            // 寄往旧地址的重置链接随即失效。
            DB::table('password_reset_tokens')->where('email', $old)->delete();
            ReadOnlyGuard::bookkeeping(function () use ($user, $email, $old) {
                if ($user->isCustomer()) {
                    // 客户的登录账户和客户记录携带同一地址。
                    Customer::whereKey($user->customer_id)->update(['email' => $email]);
                }
                $this->replaceInSettings($old, $email);
            });
        });
        if ($verified) {
            AuditLog::record(__('Changed their e-mail address from :old to :new; the new address was confirmed.', ['old' => $old, 'new' => $email]),
                $user, extra: ['section' => __('Account details')]);
            Locales::using($user->preferredLocale(), fn () => $this->mail->send([$old], __('Your Cpx e-mail address changed'), implode("\n", [
                __('Hello :name,', ['name' => $user->name]),
                '',
                __('The e-mail address of your Cpx panel account was changed to :email on :when (:ip). The panel will no longer send mail to this address.', ['email' => $email, 'when' => When::dateTime(now()), 'ip' => $ip ?? '-']),
                '',
                __('If this was not you, tell your server administrator at once.'),
                '',
            ])));
        }
    }

    /**
     * 通知收件人和 Let's Encrypt 联系人随该用户迁移到新地址。
     */
    private function replaceInSettings(string $old, string $new): void
    {
        $saved = Setting::get(Notifications::KEY);
        if (is_array($saved) && isset($saved['emails']) && is_array($saved['emails'])) {
            $emails = array_map(fn ($e) => is_string($e) && Str::lower($e) === Str::lower($old) ? $new : $e, $saved['emails']);
            if ($emails !== $saved['emails']) {
                Setting::put(Notifications::KEY, ['emails' => array_values(array_unique($emails))] + $saved);
            }
        }
        $contact = Setting::get('ssl.email');
        if (is_string($contact) && Str::lower($contact) === Str::lower($old)) {
            Setting::put('ssl.email', $new);
        }
    }

    private function limiterKey(User $user): string
    {
        return 'email-change|'.$user->id;
    }
}
