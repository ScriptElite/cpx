<?php

namespace App\Services\Git;

use App\Models\GitAccount;
use App\Models\GitRepository;
use App\Models\LaravelApp;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 已连接的 Git 账户：使用 OAuth 登录、保持令牌有效、为选择器列出
 * 仓库与分支，以及在所选仓库上添加（及日后移除）Cpx 的部署密钥
 * 和 Webhook。
 */
class GitAccounts
{
    /** 仓库列表在重新读取前保留的分钟数。 */
    public const LIST_MINUTES = 5;

    public function __construct(private readonly GitProviders $providers) {}

    /**
     * 用户允许访问、主机完成登录后保存该账户。
     */
    public function connect(User $user, GitProvider $provider, string $code): GitAccount
    {
        $tokens = $provider->exchange($this->providers->callbackUrl($provider->key()), $code);
        $remote = $provider->user($tokens['access_token']);
        $account = GitAccount::updateOrCreate(['user_id' => $user->id, 'provider' => $provider->key()], [
            'remote_id' => $remote['id'],
            'username' => $remote['username'] ?: $remote['id'],
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_at' => $tokens['expires_in'] ? now()->addSeconds($tokens['expires_in']) : null,
        ]);
        Cache::forget($this->listKey($account));

        return $account;
    }

    /**
     * 该账户对应的服务商；管理员此后关闭它时为 null。
     */
    public function provider(GitAccount $account): ?GitProvider
    {
        return $this->providers->get($account->provider);
    }

    /**
     * 访问令牌，即将过期时会先刷新。
     *
     * @throws GitProviderException
     */
    public function token(GitAccount $account): string
    {
        if ($account->expiresSoon()) {
            $provider = $this->required($account);
            if ($account->refresh_token === null) {
                throw new GitProviderException(__('The :provider sign-in has expired or its access was revoked; connect the account again.', ['provider' => $provider->label()]), 401, true);
            }
            try {
                $tokens = $provider->refresh($this->providers->callbackUrl($provider->key()), $account->refresh_token);
            } catch (GitProviderException $e) {
                throw new GitProviderException(__('The :provider sign-in has expired or its access was revoked; connect the account again.', ['provider' => $provider->label()]), $e->status, true);
            }
            $account->update([
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? $account->refresh_token,
                'expires_at' => $tokens['expires_in'] ? now()->addSeconds($tokens['expires_in']) : null,
            ]);
        }

        return $account->access_token;
    }

    /**
     * 该账户的仓库，缓存数分钟。
     *
     * @return list<array{name: string, ssh_url: string, private: bool, default_branch: ?string, admin: bool}>
     *
     * @throws GitProviderException
     */
    public function repositories(GitAccount $account, bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget($this->listKey($account));
        }

        return Cache::remember($this->listKey($account), now()->addMinutes(self::LIST_MINUTES),
            fn () => $this->required($account)->repositories($this->token($account)));
    }

    /**
     * 该账户列表中的一个仓库，按完整名称查找。
     *
     * @return array{name: string, ssh_url: string, private: bool, default_branch: ?string, admin: bool}|null
     *
     * @throws GitProviderException
     */
    public function repository(GitAccount $account, string $name): ?array
    {
        foreach ($this->repositories($account) as $repo) {
            if ($repo['name'] === $name) {
                return $repo;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     *
     * @throws GitProviderException
     */
    public function branches(GitAccount $account, string $repository): array
    {
        return $this->required($account)->branches($this->token($account), $repository);
    }

    /**
     * 将站点的部署密钥和面板的 Webhook 添加到所选仓库，并记录到
     * $model 上，以便日后移除。返回未能完成的事项；部署密钥被拒时，
     * 调用方会展示需要手动添加的密钥。
     *
     * @return array{key: bool, hook: bool, errors: list<string>}
     */
    public function link(GitRepository|LaravelApp $model, GitAccount $account, string $repository, string $publicKey, string $hookUrl, bool $pullRequests): array
    {
        $model->update(['git_account_id' => $account->id, 'remote_repository' => $repository, 'remote_key_id' => null, 'remote_hook_id' => null]);
        $errors = [];
        $key = false;
        try {
            $model->update(['remote_key_id' => $this->addDeployKey($account, $repository, $this->keyTitle($model->site->domain), $publicKey)]);
            $key = true;
        } catch (GitProviderException $e) {
            $errors[] = __('The deploy key could not be added: :reason', ['reason' => $e->getMessage()]);
        }
        $hook = $this->linkWebhook($model, $hookUrl, $pullRequests);
        if ($hook !== null) {
            $errors[] = $hook;
        }

        return ['key' => $key, 'hook' => $hook === null, 'errors' => $errors];
    }

    /**
     * 将面板的 Webhook 添加到 $model 所选来源的仓库；失败时返回
     * 原因，成功时返回 null。
     */
    public function linkWebhook(GitRepository|LaravelApp $model, string $hookUrl, bool $pullRequests): ?string
    {
        $account = $model->gitAccount()->first();
        if ($account === null || $model->remote_repository === null) {
            return null;
        }
        try {
            $model->update(['remote_hook_id' => $this->addWebhook($account, $model->remote_repository, $hookUrl, $model->webhook_token, $pullRequests)]);

            return null;
        } catch (GitProviderException $e) {
            return __('The webhook could not be added: :reason', ['reason' => $e->getMessage()]);
        }
    }

    /**
     * 添加只读部署密钥；返回其在主机上的 id。
     *
     * @throws GitProviderException
     */
    public function addDeployKey(GitAccount $account, string $repository, string $title, string $publicKey): string
    {
        return $this->required($account)->addDeployKey($this->token($account), $repository, $title, trim($publicKey));
    }

    /**
     * @throws GitProviderException
     */
    public function addWebhook(GitAccount $account, string $repository, string $url, string $secret, bool $pullRequests): string
    {
        return $this->required($account)->addWebhook($this->token($account), $repository, $url, $secret, $pullRequests, $this->providers->panelHasTrustedCertificate());
    }

    /**
     * 部署密钥在主机上的名称。
     */
    public function keyTitle(string $domain): string
    {
        return 'Cpx · '.$domain;
    }

    /**
     * 在主机允许的范围内移除 Cpx 添加的部署密钥和 Webhook；仓库
     * 本身始终不改动。不抛出异常：遗留内容不会造成损害（密钥的
     * 私钥部分已不存在）。
     */
    public function unlink(GitRepository|LaravelApp $model): void
    {
        $account = $model->gitAccount()->first();
        if ($account !== null && $model->remote_repository !== null && ($provider = $this->provider($account)) !== null) {
            try {
                $token = $this->token($account);
                if ($model->remote_key_id) {
                    $this->quietly(fn () => $provider->removeDeployKey($token, $model->remote_repository, $model->remote_key_id));
                }
                if ($model->remote_hook_id) {
                    $this->quietly(fn () => $provider->removeWebhook($token, $model->remote_repository, $model->remote_hook_id));
                }
            } catch (GitProviderException) {
                // 该账户已无法登录；保持原样。
            }
        }
        if ($model->exists) {
            $model->update(['git_account_id' => null, 'remote_repository' => null, 'remote_key_id' => null, 'remote_hook_id' => null]);
        }
    }

    /**
     * 忘掉该账户。用它选择的仓库会继续部署（使用其部署密钥），
     * 但 Cpx 无法再为你移除该密钥和 Webhook。
     */
    public function disconnect(GitAccount $account): void
    {
        Cache::forget($this->listKey($account));
        $account->delete();
    }

    private function required(GitAccount $account): GitProvider
    {
        return $this->provider($account) ?? throw new GitProviderException(__('The :provider connection has been turned off on this server.', ['provider' => GitProviders::LABELS[$account->provider] ?? $account->provider]));
    }

    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (Throwable) {
            // 已被移除，或已不再被允许。
        }
    }

    private function listKey(GitAccount $account): string
    {
        return 'cpx.git.repos.'.$account->id;
    }
}
