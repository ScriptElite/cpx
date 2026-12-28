<?php

namespace App\Livewire\Account;

use App\Livewire\Attributes\ForEveryAccount;
use App\Models\GitAccount;
use App\Services\Git\GitAccounts;
use App\Services\Git\GitProviders;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Git 账户：当前登录账户连接的 GitHub、GitLab 和 Bitbucket 账户，
 * 用于在 Git 部署和 Laravel 安装时从列表中选择仓库。
 * 每个账户连接自己的账户。
 */
#[Layout('components.layouts.app')]
#[Title('Git accounts · Cpx')]
#[ForEveryAccount]
class AccountGit extends Component
{
    public ?int $disconnectingId = null;

    public function disconnect(GitAccounts $accounts): void
    {
        $account = GitAccount::where('user_id', auth()->id())->find($this->disconnectingId);
        $this->disconnectingId = null;
        if ($account === null) {
            return;
        }
        $accounts->disconnect($account);
        $this->dispatch('toast', message: __(':provider account disconnected: :name', ['provider' => GitProviders::LABELS[$account->provider] ?? $account->provider, 'name' => $account->username]));
    }

    public function render(GitProviders $providers): View
    {
        $accounts = GitAccount::where('user_id', auth()->id())->withCount(['gitRepositories', 'laravelApps'])->get()->keyBy('provider');
        $configured = $providers->configured();

        return view('livewire.account.git', [
            'rows' => collect(GitProviders::LABELS)
                ->filter(fn ($label, $key) => isset($configured[$key]) || $accounts->has($key))
                ->map(fn ($label, $key) => ['label' => $label, 'account' => $accounts->get($key), 'enabled' => isset($configured[$key])]),
            'disconnecting' => $this->disconnectingId ? $accounts->firstWhere('id', $this->disconnectingId) : null,
        ]);
    }
}
