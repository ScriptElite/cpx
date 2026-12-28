<?php

namespace App\Services\Files;

use App\Jobs\PurgeFtpAccount;
use App\Models\FtpAccount;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Databases\Databases;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 站点的 SFTP 账号。由服务器的 OpenSSH 提供服务，仅限 SFTP，
 * 每个账号被限制在其站点的一个文件夹内，并以站点自身的
 * 用户身份写入。名称带有账号前缀，与数据库用户类似
 * （"coffee_deploy"）。密码从不存储：面板只展示一次新密码
 * 并将其传给服务器。
 *
 * 已暂停客户的账号会保留但无法登录。删除账号会立即锁定它，
 * 并在 UNDO_SECONDS 后从服务器移除，因此撤销会连同其密码一起
 * 将其恢复。
 */
class FtpAccounts
{
    public const UNDO_SECONDS = 600;

    public const MAX_NAME = 32;

    /** 前缀之后的名称。 */
    public const NAME_PATTERN = '/^[a-z0-9_]+$/';

    /** 站点内的文件夹："public_html"、"public_html/uploads"。 */
    public const DIR_PATTERN = '#^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*$#';

    public function __construct(private readonly AgentClient $agent) {}

    public static function prefix(SystemUser $account): string
    {
        return Databases::prefix($account);
    }

    public static function password(): string
    {
        return Str::password(20, symbols: false);
    }

    /**
     * 拥有 $account 的客户不能再添加账号的原因，或
     * 允许时为 null。
     */
    public function refusal(SystemUser $account): ?string
    {
        return app(Quotas::class)->refusal($account->customer, 'ftp_accounts');
    }

    /**
     * 校验完整名称和文件夹；按字段返回错误。
     *
     * @return array<string, string>
     */
    public function problems(Site $site, string $name, string $directory, ?int $ignore = null): array
    {
        $out = [];
        $prefix = self::prefix($site->systemUser);
        $suffix = Str::after($name, $prefix);
        if (! str_starts_with($name, $prefix) || $suffix === '' || ! preg_match(self::NAME_PATTERN, $suffix)) {
            $out['name'] = __('The name may contain only lowercase letters, digits and underscores.');
        } elseif (strlen($name) > self::MAX_NAME) {
            $out['name'] = __('The name can be :max_name characters at most (prefix included).', ['max_name' => self::MAX_NAME]);
        } elseif (FtpAccount::withTrashed()->where('name', $name)->whereKeyNot($ignore ?? 0)->exists() || SystemUser::where('name', $name)->exists()) {
            $out['name'] = __('This name is taken.');
        }
        if ($directory !== '' && (! preg_match(self::DIR_PATTERN, $directory) || strlen($directory) > 200 || in_array('..', explode('/', $directory), true))) {
            $out['directory'] = __('The folder must be a path inside the site folder (for example public_html).');
        }

        return $out;
    }

    /**
     * 创建一个账号。服务器拒绝时抛出 AgentException；
     * 此时不会保留任何内容。
     */
    public function create(Site $site, string $name, string $directory, string $password, ?string $note = null): FtpAccount
    {
        $this->ensureFolder($site, $directory);
        $account = FtpAccount::create([
            'site_id' => $site->id,
            'system_user_id' => $site->system_user_id,
            'name' => $name,
            'directory' => $directory,
            'note' => $note,
            'password_changed_at' => now(),
        ]);
        try {
            $this->apply($account, $password);
        } catch (AgentException $e) {
            $account->forceDelete();
            throw $e;
        }
        Quotas::forget();

        return $account;
    }

    /**
     * 更改文件夹、备注，或（提供 $password 时）密码。
     */
    public function update(FtpAccount $account, string $directory, ?string $note, ?string $password = null): void
    {
        if ($directory !== $account->directory) {
            $this->ensureFolder($account->site, $directory);
        }
        $before = $account->only('directory', 'note', 'password_changed_at');
        $account->update(['directory' => $directory, 'note' => $note] + ($password !== null ? ['password_changed_at' => now()] : []));
        try {
            $this->apply($account, $password);
        } catch (AgentException $e) {
            $account->update($before);
            throw $e;
        }
    }

    /**
     * 当账号的文件夹缺失时，以站点用户的身份创建它，
     * 使新的 "public_html/ajans" 立即可用。
     */
    private function ensureFolder(Site $site, string $directory): void
    {
        $parent = '';
        foreach ($directory === '' ? [] : explode('/', $directory) as $part) {
            try {
                app(FileManager::class)->call($site, 'mkdir', ['path' => $parent, 'name' => $part]);
            } catch (AgentException $e) {
                if (! str_starts_with($e->reason, 'exists:')) {
                    throw $e;
                }
            }
            $parent = ltrim($parent.'/'.$part, '/');
        }
    }

    /**
     * 按面板中的状态把账号发送到服务器：当其客户被暂停
     * 或等待删除时处于锁定状态。
     */
    public function apply(FtpAccount $account, ?string $password = null): void
    {
        $account->loadMissing('site', 'systemUser.customer');
        $params = [
            'name' => $account->name,
            'user' => $account->systemUser->name,
            'domain' => $account->site->domain,
            'dir' => $account->directory,
            'locked' => $account->trashed() || (bool) $account->systemUser->customer?->isSuspended(),
        ];
        if ($password !== null) {
            $params['password'] = $password;
        }
        $this->agent->call('ftp.account.apply', $params, config('cpx.agent.job_timeout'));
    }

    /**
     * 立即锁定账号，并在撤销窗口后移除它。
     */
    public function delete(FtpAccount $account): void
    {
        $account->delete();
        try {
            $this->apply($account);
        } catch (AgentException $e) {
            $account->restore();
            throw $e;
        }
        Quotas::forget();
        PurgeFtpAccount::dispatch($account->id)->delay(now()->addSeconds(self::UNDO_SECONDS));
    }

    public function restore(FtpAccount $account): bool
    {
        if (! $account->trashed()) {
            return false;
        }
        $account->restore();
        $this->apply($account);
        Quotas::forget();

        return true;
    }

    /**
     * 从服务器上彻底移除已删除的账号。
     */
    public function purge(FtpAccount $account): void
    {
        $this->agent->call('ftp.account.delete', ['name' => $account->name], config('cpx.agent.job_timeout'));
        $account->forceDelete();
    }

    /**
     * 重新应用某个 Linux 账号的所有账号（暂停时）。
     */
    public function applyAccount(SystemUser $account): void
    {
        foreach (FtpAccount::where('system_user_id', $account->id)->get() as $ftp) {
            $this->apply($ftp);
        }
    }

    /**
     * 从服务器和面板中移除某个站点的账号（该站点
     * 正在被删除）。
     */
    public function deleteForSite(Site $site): void
    {
        foreach (FtpAccount::withTrashed()->where('site_id', $site->id)->get() as $account) {
            $this->purge($account);
        }
        Quotas::forget();
    }

    /**
     * OpenSSH 的端口，按 agent 最近一次报告。
     */
    public function port(): int
    {
        return (int) Cache::remember('cpx.ftp.port', 600, function () {
            try {
                return (int) ($this->agent->call('ftp.status')['port'] ?? 22);
            } catch (AgentException) {
                return 22;
            }
        });
    }
}
