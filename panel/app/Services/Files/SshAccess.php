<?php

namespace App\Services\Files;

use App\Models\Site;
use App\Models\SshKey;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Str;

/**
 * 站点自身 Linux 账号（拥有其文件的账号）的 SSH 访问。
 * 默认关闭。SFTP 将账号锁定在其主目录中（它只能看到
 * /home/<user>，别的都看不到）；shell 只能由管理员授予，
 * 以该账号身份登录真实的服务器。
 *
 * 使用此处保存的公钥登录，或使用面板只展示一次且从不存储的
 * 密码登录。已暂停的客户保留一切但无法登录。访问权限属于账号，
 * 因此可及该账号拥有的每个站点。
 */
class SshAccess
{
    public const OFF = 'off';

    public const SFTP = 'sftp';

    public const SHELL = 'shell';

    /** 按访问级别划分的标签。 */
    public const LABELS = [self::OFF => 'Off', self::SFTP => 'SFTP only', self::SHELL => 'SFTP and shell'];

    public const MAX_KEYS = 20;

    /** 已删除的密钥可在此时间内恢复。 */
    public const UNDO_SECONDS = 600;

    /** OpenSSH 和 agent 所接受的密钥类型。 */
    private const TYPES = ['ssh-ed25519', 'ssh-rsa', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521',
        'sk-ssh-ed25519@openssh.com', 'sk-ecdsa-sha2-nistp256@openssh.com'];

    public function __construct(private readonly AgentClient $agent) {}

    public static function password(): string
    {
        return FtpAccounts::password();
    }

    /**
     * $user 不能更改 $account 的 SSH 访问的原因，或 null。
     */
    public function refusal(User $user, SystemUser $account): ?string
    {
        if ($user->is_admin) {
            return null;
        }
        $package = $account->customer?->package;

        return $package !== null && ! $package->allows('ssh') ? __('Not in your plan') : null;
    }

    /**
     * 读取一行公钥。返回 [存储的密钥、其 SHA256
     * 指纹、其备注]，或一条错误消息。
     *
     * @return array{0: string, 1: string, 2: string}|string
     */
    public static function parseKey(string $line): array|string
    {
        $line = trim(preg_replace('/\s+/', ' ', $line) ?? '');
        $parts = explode(' ', $line, 3);
        if (count($parts) < 2 || ! in_array($parts[0], self::TYPES, true)) {
            return __('This is not an SSH public key. Paste the contents of the .pub file that starts with ssh-ed25519 or ssh-rsa; never share the private key (BEGIN OPENSSH PRIVATE KEY).');
        }
        $blob = base64_decode($parts[1], true);
        $inner = $blob === false ? null : self::sshString($blob, 0);
        if ($inner === null || $inner[0] !== $parts[0]) {
            return __('The key looks damaged; paste the whole file as a single line.');
        }
        if ($parts[0] === 'ssh-rsa') {
            $e = self::sshString($blob, $inner[1]);
            $n = $e ? self::sshString($blob, $e[1]) : null;
            $bits = $n ? (strlen(ltrim($n[0], "\0")) * 8) : 0;
            if ($bits < 2048) {
                return __('RSA keys need at least 2048 bits; a new ED25519 key is recommended.');
            }
        }

        return [$parts[0].' '.$parts[1], 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '='), $parts[2] ?? ''];
    }

    /**
     * SSH 密钥 blob 中位于 $offset 的带长度前缀的字符串，
     * 以及其后的偏移量。
     *
     * @return array{0: string, 1: int}|null
     */
    private static function sshString(string $blob, int $offset): ?array
    {
        if (strlen($blob) < $offset + 4) {
            return null;
        }
        $len = unpack('N', substr($blob, $offset, 4))[1];
        if ($len > strlen($blob) - $offset - 4) {
            return null;
        }

        return [substr($blob, $offset + 4, $len), $offset + 4 + $len];
    }

    /**
     * 添加一个密钥。无法使用时改为返回一条错误消息。
     */
    public function addKey(SystemUser $account, string $name, string $line): SshKey|string
    {
        $parsed = self::parseKey($line);
        if (is_string($parsed)) {
            return $parsed;
        }
        [$key, $fingerprint, $comment] = $parsed;
        if ($account->sshKeys()->where('fingerprint', $fingerprint)->exists()) {
            return __('This key is already added.');
        }
        if ($account->sshKeys()->count() >= self::MAX_KEYS) {
            return __('At most :max keys can be added.', ['max' => self::MAX_KEYS]);
        }
        $name = trim($name) !== '' ? trim($name) : (trim($comment) !== '' ? Str::limit(trim($comment), 100, '') : __('Key'));
        $ssh = $account->sshKeys()->create(['name' => Str::limit($name, 100, ''), 'public_key' => $key, 'fingerprint' => $fingerprint]);
        try {
            $this->apply($account);
        } catch (AgentException $e) {
            $ssh->forceDelete();
            throw $e;
        }

        return $ssh;
    }

    public function deleteKey(SshKey $key): void
    {
        $key->delete();
        try {
            $this->apply($key->systemUser);
        } catch (AgentException $e) {
            $key->restore();
            throw $e;
        }
    }

    public function restoreKey(SshKey $key): void
    {
        if (SshKey::where('system_user_id', $key->system_user_id)->where('fingerprint', $key->fingerprint)->exists()) {
            return;
        }
        $key->restore();
        $this->apply($key->systemUser);
    }

    /**
     * 更改访问级别。关闭时会保留密钥和密码，
     * 以备下次使用。
     */
    public function setAccess(SystemUser $account, string $access): void
    {
        $before = $account->ssh_access;
        $account->update(['ssh_access' => $access]);
        try {
            $this->apply($account);
        } catch (AgentException $e) {
            $account->update(['ssh_access' => $before]);
            throw $e;
        }
    }

    /**
     * 设置新密码并开启密码登录；返回只展示一次的
     * 密码。
     */
    public function setPassword(SystemUser $account): string
    {
        $password = self::password();
        $before = $account->ssh_password_at;
        $account->update(['ssh_password_at' => now()]);
        try {
            $this->apply($account, $password);
        } catch (AgentException $e) {
            $account->update(['ssh_password_at' => $before]);
            throw $e;
        }

        return $password;
    }

    /**
     * 关闭密码登录（$at 为 null），或用 $at 时设置的密码
     * 重新开启（撤销）。
     */
    public function setPasswordLogin(SystemUser $account, ?string $at): void
    {
        $before = $account->ssh_password_at;
        $account->update(['ssh_password_at' => $at]);
        try {
            $this->apply($account);
        } catch (AgentException $e) {
            $account->update(['ssh_password_at' => $before]);
            throw $e;
        }
    }

    /**
     * 按面板中的状态把账号的访问权限发送到服务器：当其
     * 客户被暂停时处于锁定状态。
     */
    public function apply(SystemUser $account, ?string $password = null): void
    {
        $account->loadMissing('customer');
        // 撤销窗口已过的密钥会被彻底删除。
        $account->sshKeys()->onlyTrashed()->where('deleted_at', '<', now()->subSeconds(self::UNDO_SECONDS))->forceDelete();
        $params = [
            'user' => $account->name,
            'access' => $account->ssh_access,
            'keys' => $account->sshKeys()->orderBy('id')->pluck('public_key')->all(),
            'password_login' => $account->ssh_password_at !== null,
            'locked' => (bool) $account->customer?->isSuspended(),
        ];
        if ($password !== null) {
            $params['password'] = $password;
        }
        $this->agent->call('ssh.user.apply', $params, config('cpx.agent.job_timeout'));
    }

    /**
     * 在账号本身被移除之前，先在服务器上收回访问权限。
     */
    public function removeForAccount(SystemUser $account): void
    {
        if ($account->ssh_access === self::OFF) {
            return;
        }
        $this->agent->call('ssh.user.apply', ['user' => $account->name, 'access' => self::OFF, 'keys' => [], 'password_login' => false, 'locked' => true],
            config('cpx.agent.job_timeout'));
        $account->update(['ssh_access' => self::OFF]);
    }

    /**
     * 连接卡片上要输入的连接方式。
     *
     * @return array{host: string, port: int, user: string, sftp: string, ssh: string|null}
     */
    public function connection(Site $site, SystemUser $account): array
    {
        $port = app(FtpAccounts::class)->port();
        $target = $account->name.'@'.$site->domain;

        return [
            'host' => $site->domain,
            'port' => $port,
            'user' => $account->name,
            'sftp' => 'sftp '.($port !== 22 ? '-P '.$port.' ' : '').$target,
            'ssh' => $account->ssh_access === self::SHELL ? 'ssh '.($port !== 22 ? '-p '.$port.' ' : '').$target : null,
        ];
    }
}
