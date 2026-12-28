<?php

namespace App\Livewire\Account;

use App\Livewire\Attributes\ForEveryAccount;
use App\Models\Customer;
use App\Services\Security\EmailChange;
use App\Services\Settings\OutgoingMail;
use App\Support\Impersonation;
use App\Support\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;

/**
 * 账户信息：当前登录账户自己的姓名、电子邮箱地址、
 * 电话（客户的）和语言。每个账户都有此页面，管理员、
 * 客户和 Laravel 团队成员都一样。
 *
 * 更改新的电子邮箱地址需要输入当前密码，并且在打开寄送到该地址的
 * 链接后才生效（见 EmailChange）。
 */
#[Layout('components.layouts.app')]
#[Title('Account details · Cpx')]
#[ForEveryAccount]
class AccountProfile extends Component
{
    public string $name = '';

    public string $phone = '';

    /** 此人的语言；为空字符串时跟随服务器默认值。 */
    public string $locale = '';

    public bool $changingEmail = false;

    public string $newEmail = '';

    public string $password = '';

    public function mount(): void
    {
        $user = auth()->user();
        $this->name = $user->name;
        $this->phone = (string) ($user->isCustomer() ? $user->customer?->phone : '');
        $this->locale = (string) $user->locale;
    }

    public function saveName(): void
    {
        $this->name = trim(preg_replace('/\s+/u', ' ', $this->name) ?? '');
        $this->validate(['name' => ['required', 'string', 'max:100']], [], ['name' => __('full name')]);
        $this->rename($this->name, undo: true);
    }

    public function undoName(string $previous): void
    {
        $this->rename(Str::limit(trim($previous), 100, ''), undo: false);
        $this->name = auth()->user()->name;
    }

    private function rename(string $name, bool $undo): void
    {
        $user = auth()->user();
        $previous = $user->name;
        if ($name === '' || $name === $previous) {
            return;
        }
        $user->forceFill(['name' => $name])->save();
        if ($user->isCustomer()) {
            // 客户的登录账户和记录使用相同的姓名。
            Customer::whereKey($user->customer_id)->update(['name' => $name]);
        }
        $this->dispatch('toast',
            message: $undo ? __('Your name was saved as :name.', ['name' => $name]) : __('Name restored.'),
            source: $undo ? $this->getId() : null,
            undo: $undo ? ['method' => 'undoName', 'args' => [$previous]] : null,
        );
    }

    public function savePhone(): void
    {
        $user = auth()->user();
        if (! $user->isCustomer()) {
            return;
        }
        $this->phone = trim($this->phone);
        $this->validate(['phone' => ['nullable', 'max:40', 'regex:/^[0-9+() .-]+$/']], ['phone.regex' => __('The phone number is not valid.')], ['phone' => 'phone']);
        $previous = $user->customer?->phone;
        Customer::whereKey($user->customer_id)->update(['phone' => $this->phone ?: null]);
        $this->dispatch('toast', message: __('Phone saved.'), source: $this->getId(), undo: ['method' => 'undoPhone', 'args' => [$previous]]);
    }

    public function undoPhone(?string $previous): void
    {
        $user = auth()->user();
        if (! $user->isCustomer() || ($previous !== null && ! preg_match('/^[0-9+() .-]{1,40}$/', $previous))) {
            return;
        }
        Customer::whereKey($user->customer_id)->update(['phone' => $previous]);
        $this->phone = (string) $previous;
        $this->dispatch('toast', message: __('Phone restored.'));
    }

    public function saveLocale(): void
    {
        $this->validate(['locale' => ['nullable', 'in:'.implode(',', array_keys(Locales::all()))]], [], ['locale' => __('language')]);
        $this->switchLocale($this->locale ?: null);
    }

    public function undoLocale(?string $previous): void
    {
        $this->switchLocale(Locales::supports($previous) ? $previous : null, undo: false);
    }

    /**
     * 保存选择并以该语言重新加载页面；重新加载后的提示
     * 仍然提供“撤销”。
     */
    private function switchLocale(?string $locale, bool $undo = true): void
    {
        $user = auth()->user();
        $previous = $user->locale;
        $user->forceFill(['locale' => $locale])->save();
        Locales::apply(Locales::forUser($user));
        session()->flash('toast', [
            'message' => $undo ? __('Language saved.') : __('Language change undone.'),
            'undo' => $undo ? ['name' => $this->getName(), 'method' => 'undoLocale', 'args' => [$previous]] : null,
        ]);
        $this->redirect(route('account.profile'));
    }

    public function openEmail(): void
    {
        $this->newEmail = $this->password = '';
        $this->resetValidation();
        $this->changingEmail = true;
    }

    public function changeEmail(EmailChange $changes): void
    {
        $user = auth()->user();
        $this->resetValidation();
        if (Impersonation::active()) {
            $this->addError('newEmail', __('The e-mail address can\'t be changed while working as a customer. Change the customer\'s address on the Customers page.'));

            return;
        }
        $this->newEmail = Str::lower(trim($this->newEmail));
        $this->validate(['newEmail' => ['required', 'email', 'max:190']], [], ['newEmail' => __('new e-mail')]);
        if ($this->newEmail === Str::lower($user->email)) {
            $this->addError('newEmail', __('This is already your current address.'));

            return;
        }
        if (! $changes->available($user, $this->newEmail)) {
            $this->addError('newEmail', __('A panel account with this email address already exists.'));

            return;
        }
        if (! Hash::check($this->password, $user->password)) {
            $this->addError('password', __('Wrong password.'));

            return;
        }
        $old = $user->email;
        try {
            $result = $changes->start($user, $this->newEmail, request()->ip());
        } catch (RuntimeException $e) {
            $this->addError('newEmail', $e->getMessage());

            return;
        }
        $this->changingEmail = false;
        $this->password = '';
        $this->dispatch('toast', message: $result === 'sent'
            ? __('A confirmation link was sent to :email.', ['email' => $this->newEmail])
            : __('Your e-mail address changed from :old to :email. The new address was not confirmed because the panel can\'t send mail.', ['old' => $old, 'email' => $this->newEmail]));
    }

    public function resendEmail(EmailChange $changes): void
    {
        $user = auth()->user();
        if ($user->pending_email === null) {
            return;
        }
        try {
            $changes->resend($user, request()->ip());
        } catch (RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }
        $this->dispatch('toast', message: __('The confirmation link was sent to :email again.', ['email' => $user->pending_email]));
    }

    public function cancelEmail(EmailChange $changes): void
    {
        $user = auth()->user();
        if ($user->pending_email === null) {
            return;
        }
        $email = $user->pending_email;
        $changes->cancel($user);
        $this->dispatch('toast', message: __('The change to :email was cancelled.', ['email' => $email]));
    }

    public function render(): View
    {
        $user = auth()->user();

        return view('livewire.account.profile', [
            'user' => $user,
            'customer' => $user->isCustomer() ? $user->customer : null,
            'pendingExpired' => $user->pending_email !== null && $user->pending_email_at?->lte(now()->subHours(EmailChange::HOURS)),
            'impersonating' => Impersonation::active(),
            'mailWorks' => app(OutgoingMail::class)->problem() === null,
            'deliveryWarning' => $user->pending_email !== null && $user->isFullAdmin() ? app(OutgoingMail::class)->deliveryWarning() : null,
        ]);
    }
}
