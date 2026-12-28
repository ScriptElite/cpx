<?php

namespace App\Livewire\Account;

use App\Livewire\Attributes\ForEveryAccount;
use App\Models\ApiKey;
use App\Models\CliLogin;
use App\Services\Cli\CliLogins;
use App\Support\Impersonation;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /cli/approve：此人在其登录的浏览器中批准一次 `cpx login`。
 * 页面显示命令行打印的代码、计算机名称以及它发起的来源；
 * 批准后会生成一个以该人身份操作的密钥（若其选择，则为只读）。
 */
#[Layout('components.layouts.app')]
#[Title('Command line sign-in · Cpx')]
#[ForEveryAccount]
class CliApprove extends Component
{
    #[Url(as: 'code')]
    public string $code = '';

    /** 当链接不含代码时手动输入的代码。 */
    public string $typed = '';

    public string $scope = 'write';

    /** 完成后的结果是 approved 或 denied。 */
    #[Locked]
    public ?string $done = null;

    public function mount(): void
    {
        if (auth()->user()->isReadOnly()) {
            $this->scope = 'read';
        }
    }

    public function lookup(CliLogins $logins): void
    {
        $login = $logins->find($this->typed);
        if ($login === null || ! $login->isPending()) {
            $this->addError('typed', __('No sign-in is waiting with this code. Type the code as the command line shows it; if it expired, start again with cpx login.'));

            return;
        }
        $this->code = $login->code;
    }

    public function approve(CliLogins $logins): void
    {
        $login = $this->login($logins);
        if ($login === null || ! $login->isPending()) {
            return;
        }
        $this->validate(['scope' => ['required', 'in:'.implode(',', array_keys(ApiKey::SCOPES))]]);
        if (Impersonation::active()) {
            $this->addError('scope', __('A command line sign-in cannot be approved while viewing as a customer; the customer has to approve it.'));

            return;
        }
        $logins->approve($login, auth()->user(), $this->scope);
        $this->done = 'approved';
    }

    public function deny(CliLogins $logins): void
    {
        $login = $this->login($logins);
        if ($login === null || ! $login->isPending()) {
            return;
        }
        $logins->deny($login, auth()->user());
        $this->done = 'denied';
    }

    private function login(CliLogins $logins): ?CliLogin
    {
        return $this->code === '' ? null : $logins->find($this->code);
    }

    public function render(CliLogins $logins): View
    {
        return view('livewire.account.cli-approve', [
            'login' => $this->login($logins),
            'user' => auth()->user(),
        ]);
    }
}
