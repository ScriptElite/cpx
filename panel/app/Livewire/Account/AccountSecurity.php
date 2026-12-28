<?php

namespace App\Livewire\Account;

use App\Livewire\Attributes\ForEveryAccount;
use App\Models\ApiKey;
use App\Services\Security\PasswordReset;
use App\Services\Security\RememberedBrowsers;
use App\Services\Security\Sessions;
use App\Services\Security\TwoFactor;
use App\Services\Settings\ApiKeys;
use App\Services\Settings\OutgoingMail;
use App\Support\Impersonation;
use App\Support\Locales;
use App\Support\When;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * 账户安全：当前登录账户自己的密码、两步登录、
 * 已登录的浏览器以及命令行（cpx login）。
 * 每个账户都有此页面，管理员、客户和 Laravel 团队成员都一样。
 * 姓名、电子邮箱和语言在账户信息页面。
 */
#[Layout('components.layouts.app')]
#[Title('Account security · Cpx')]
#[ForEveryAccount]
class AccountSecurity extends Component
{
    public bool $settingUp = false;

    public bool $changingPassword = false;

    public string $currentPassword = '';

    public string $newPassword = '';

    public string $newPassword_confirmation = '';

    public function openPassword(): void
    {
        $this->currentPassword = $this->newPassword = $this->newPassword_confirmation = '';
        $this->resetValidation();
        $this->changingPassword = true;
    }

    /**
     * 设置新密码并关闭该账户的其他浏览器会话，同时忘记其他被记住的浏览器；
     * 当前会话保持登录，若原本被记住则继续保持。此人会收到邮件通知。
     */
    public function changePassword(PasswordReset $resets, Sessions $sessions, RememberedBrowsers $browsers, OutgoingMail $mail): void
    {
        $user = auth()->user();
        $this->resetValidation();
        if (Impersonation::active()) {
            $this->addError('currentPassword', __('The password can\'t be changed while working as a customer.'));

            return;
        }
        if (! Hash::check($this->currentPassword, $user->password)) {
            $this->addError('currentPassword', __('Wrong password.'));

            return;
        }
        $this->validate([
            'newPassword' => ['required', 'string', 'confirmed', 'max:128', Password::min($resets->minLength($user)), 'different:currentPassword'],
        ], ['newPassword.different' => __('The new password must differ from the current one.')], ['newPassword' => __('new password')]);

        $user->forceFill(['password' => $this->newPassword, 'remember_token' => Str::random(60)])->save();
        $closed = $sessions->revokeOthers($user, session()->getId(), $browsers->currentId());
        $browsers->keepThroughPasswordChange($user);
        $this->changingPassword = false;
        $this->currentPassword = $this->newPassword = $this->newPassword_confirmation = '';
        if ($mail->problem() === null) {
            $ip = request()->ip();
            Locales::using($user->preferredLocale(), fn () => $mail->send([$user->email], __('Your Cpx password was changed'), implode("\n", [
                __('Hello :name,', ['name' => $user->name]),
                '',
                __('The password of your :email account was changed on the Account security page on :when (:ip). Your other sessions were signed out.', ['email' => $user->email, 'when' => When::dateTime(now()), 'ip' => $ip ?? '-']),
                '',
                __('If this was not you, tell your server administrator at once.'),
                '',
            ])));
        }
        $this->dispatch('toast', message: $closed
            ? trans_choice('Your password was changed; :count other session was signed out.|Your password was changed; :count other sessions were signed out.', $closed)
            : __('Your password was changed.'));
    }

    /** 设置过程中的新密钥；仅在确认后才会保存。 */
    #[Locked]
    public ?string $secret = null;

    public string $code = '';

    /** @var list<string>|null 恢复代码，仅显示一次 */
    public ?array $recoveryCodes = null;

    public bool $disabling = false;

    public string $password = '';

    public function startSetup(TwoFactor $twoFactor): void
    {
        if (auth()->user()->hasTwoFactor()) {
            return;
        }
        $this->secret = $twoFactor->newSecret();
        $this->code = '';
        $this->resetValidation();
        $this->settingUp = true;
    }

    /**
     * 开启两步登录。此前被记住的其他浏览器会被忘记，因为它们从未提供过验证码。
     */
    public function confirmSetup(TwoFactor $twoFactor, RememberedBrowsers $browsers): void
    {
        $user = auth()->user();
        if ($this->secret === null || $user->hasTwoFactor()) {
            return;
        }
        $this->resetValidation();
        $codes = $twoFactor->enable($user, $this->secret, $this->code);
        if ($codes === null) {
            $this->addError('code', __('The code is wrong. Enter the current 6-digit code from the app; the phone\'s clock must be correct.'));

            return;
        }
        $this->settingUp = false;
        $this->secret = null;
        $this->code = '';
        $this->recoveryCodes = array_map([TwoFactor::class, 'format'], $codes);
        $browsers->forgetOthers($user, $browsers->currentId());
        session()->forget('two_factor_required');
    }

    public function regenerate(TwoFactor $twoFactor): void
    {
        if (auth()->user()->hasTwoFactor()) {
            $this->recoveryCodes = array_map([TwoFactor::class, 'format'], $twoFactor->regenerate(auth()->user()));
        }
    }

    public function openDisable(): void
    {
        $this->password = '';
        $this->resetValidation();
        $this->disabling = true;
    }

    public function disable(TwoFactor $twoFactor): void
    {
        $user = auth()->user();
        $this->resetValidation();
        if ($twoFactor->isRequiredFor($user)) {
            $this->addError('password', __('The server administrator requires two-step verification for this account.'));

            return;
        }
        if (! Hash::check($this->password, $user->password)) {
            $this->addError('password', __('Wrong password.'));

            return;
        }
        $twoFactor->disable($user);
        $this->disabling = false;
        $this->password = '';
        $this->dispatch('toast', message: __('Two-step verification turned off.'));
    }

    public function revoke(string $id, Sessions $sessions): void
    {
        if ($id === session()->getId()) {
            return;
        }
        $sessions->revoke(auth()->user(), $id);
        $this->dispatch('toast', message: __('Session signed out.'));
    }

    /**
     * 将某个命令行注销：其密钥会立即失效。
     */
    public function closeCli(int $id, ApiKeys $keys): void
    {
        $key = $this->cliKeys()->find($id);
        if ($key === null) {
            return;
        }
        $keys->revoke($key);
        $this->dispatch('toast',
            message: __('Command line session on :client signed out.', ['client' => $key->client]),
            source: $this->getId(),
            undo: ['method' => 'reopenCli', 'args' => [$key->id]],
        );
    }

    public function reopenCli(int $id, ApiKeys $keys): void
    {
        $key = ApiKey::where('user_id', auth()->id())->where('kind', ApiKey::CLI)->find($id);
        if ($key !== null && $keys->restore($key)) {
            $this->dispatch('toast', message: __('Command line session restored.'));
        }
    }

    /**
     * @return Builder<ApiKey>
     */
    private function cliKeys(): Builder
    {
        return ApiKey::where('user_id', auth()->id())->where('kind', ApiKey::CLI)->usable();
    }

    public function revokeOthers(Sessions $sessions, RememberedBrowsers $browsers): void
    {
        $n = $sessions->revokeOthers(auth()->user(), session()->getId(), $browsers->currentId());
        $this->dispatch('toast', message: $n ? __(':n session signed out.|:n sessions signed out.', ['n' => $n]) : __('There are no other sessions.'));
    }

    public function render(TwoFactor $twoFactor, Sessions $sessions, PasswordReset $resets): View
    {
        $user = auth()->user();

        return view('livewire.account.security', [
            'user' => $user,
            'required' => $twoFactor->mustSetUp($user) || session('two_factor_required'),
            'qr' => $this->secret ? $twoFactor->qrSvg($user, $this->secret) : null,
            'codesLeft' => $twoFactor->recoveryCodesLeft($user),
            'sessions' => $sessions->of($user, session()->getId()),
            'sessionsAvailable' => $sessions->available(),
            'cliKeys' => $this->cliKeys()->latest('id')->get(),
            'minLength' => $resets->minLength($user),
        ]);
    }
}
