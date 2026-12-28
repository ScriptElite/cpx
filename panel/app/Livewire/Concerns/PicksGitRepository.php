<?php

namespace App\Livewire\Concerns;

use App\Models\GitAccount;
use App\Services\Git\GitAccounts;
use App\Services\Git\GitProviderException;
use App\Services\Git\GitProviders;

/**
 * Git 部署和 Laravel 表单的仓库选择器：连接 GitHub、GitLab 或
 * Bitbucket 账户后，可从列表中选择仓库和分支，而无需手动输入。
 * 组件通过 pickingFrom() 声明从哪个主机选择，通过
 * pickerReturnPath() 声明 OAuth 登录后返回何处；它有一个 $branch 属性。
 */
trait PicksGitRepository
{
    /** 从列表中所选仓库的完整名称。 */
    public string $pickedRepo = '';

    /** @var list<string> 所选仓库的分支 */
    public array $pickedBranches = [];

    /** 无法读取分支的原因。 */
    public ?string $branchError = null;

    /** 正在从中选择的主机；手动输入地址时为 null。 */
    abstract protected function pickingFrom(): ?string;

    /** OAuth 登录后返回的位置，以便表单再次打开。 */
    abstract protected function pickerReturnPath(string $provider): string;

    /**
     * 当前登录用户在 $provider 上的账户。
     */
    protected function gitAccount(string $provider): ?GitAccount
    {
        return GitAccount::where('user_id', auth()->id())->where('provider', $provider)->first();
    }

    /**
     * 管理员已设置的主机，键 => 标签。
     *
     * @return array<string, string>
     */
    protected function gitHosts(): array
    {
        return array_intersect_key(GitProviders::LABELS, app(GitProviders::class)->configured());
    }

    public function updatedPickedRepo(): void
    {
        $this->pickedBranches = [];
        $this->branchError = null;
        $provider = $this->pickingFrom();
        $account = $provider ? $this->gitAccount($provider) : null;
        if ($account === null || $this->pickedRepo === '') {
            return;
        }
        $accounts = app(GitAccounts::class);
        try {
            $repo = $accounts->repository($account, $this->pickedRepo);
            if ($repo === null) {
                $this->pickedRepo = '';

                return;
            }
            $this->pickedBranches = $accounts->branches($account, $repo['name']);
            $default = $repo['default_branch'];
            $this->branch = $default !== null && in_array($default, $this->pickedBranches, true) ? $default : ($this->pickedBranches[0] ?? $default ?? 'main');
        } catch (GitProviderException $e) {
            $this->branchError = $e->getMessage();
        }
    }

    /**
     * 重新读取该账户的仓库（一分钟前创建的仓库可能还不在保留的列表中）。
     */
    public function refreshRepositories(): void
    {
        $provider = $this->pickingFrom();
        $account = $provider ? $this->gitAccount($provider) : null;
        if ($account === null) {
            return;
        }
        try {
            app(GitAccounts::class)->repositories($account, fresh: true);
        } catch (GitProviderException) {
            // 由 render() 显示。
        }
    }

    protected function resetPicker(): void
    {
        $this->pickedRepo = '';
        $this->pickedBranches = [];
        $this->branchError = null;
    }

    /**
     * 所选仓库及其账户；当没有选择（有效的）内容时，返回 null
     * 并在字段上显示错误。
     *
     * @return array{account: GitAccount, repo: array{name: string, ssh_url: string, private: bool, default_branch: ?string, admin: bool}}|null
     */
    protected function pickedRepository(string $field = 'pickedRepo'): ?array
    {
        $provider = $this->pickingFrom();
        $account = $provider ? $this->gitAccount($provider) : null;
        if ($account === null) {
            $this->addError($field, __('Connect your :provider account or type the repository address.', ['provider' => GitProviders::LABELS[$provider] ?? 'Git']));

            return null;
        }
        try {
            $repo = $this->pickedRepo === '' ? null : app(GitAccounts::class)->repository($account, $this->pickedRepo);
        } catch (GitProviderException $e) {
            $this->addError($field, $e->getMessage());

            return null;
        }
        if ($repo === null) {
            $this->addError($field, __('Choose a repository from the list.'));

            return null;
        }

        return ['account' => $account, 'repo' => $repo];
    }

    /**
     * 选择器局部视图所显示的内容：账户、其仓库，或无法读取它们的原因。
     *
     * @return array{provider: string, label: string, account: ?GitAccount, repos: list<array<string, mixed>>, error: ?string, expired: bool, connect: string}|null
     */
    protected function picker(): ?array
    {
        $provider = $this->pickingFrom();
        if ($provider === null) {
            return null;
        }
        $account = $this->gitAccount($provider);
        $repos = [];
        $error = null;
        $expired = false;
        if ($account !== null) {
            try {
                $repos = app(GitAccounts::class)->repositories($account);
            } catch (GitProviderException $e) {
                $error = $e->getMessage();
                $expired = $e->expired;
            }
        }

        return [
            'provider' => $provider,
            'label' => GitProviders::LABELS[$provider],
            'account' => $account,
            'repos' => $repos,
            'error' => $error,
            'expired' => $expired,
            'connect' => route('git.connect', [$provider, 'return' => $this->pickerReturnPath($provider)]),
        ];
    }
}
