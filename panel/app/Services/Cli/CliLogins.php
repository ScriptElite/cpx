<?php

namespace App\Services\Cli;

use App\Models\ApiKey;
use App\Models\CliLogin;
use App\Models\User;
use App\Services\Settings\ApiKeys;
use Illuminate\Support\Str;

/**
 * 通过浏览器为 cpx 命令行登录：
 *
 *   1. `cpx login` 发起登录请求（start），并显示其代码和指向
 *      /cli/approve 的链接。
 *   2. 用户登录面板后核对代码，并批准（approve）或拒绝（deny）。
 *   3. 命令行以自己的密钥每隔几秒轮询，一次性领取新的密钥
 *      （collect）。
 *
 * 该密钥是该用户的 cli API 密钥：它能执行该用户在面板中可执行的
 * 操作，若用户选择只读则为只读，并会在 Account security 下
 * 列出（且可被关闭）。
 */
class CliLogins
{
    /** 一次登录等待批准的时间。 */
    public const MINUTES = 10;

    /** 命令行允许轮询的频率，单位为秒。 */
    public const INTERVAL = 2;

    /** 命令行密钥的有效期。 */
    public const KEY_DAYS = 365;

    /** 不含 0/O 或 1/I，确保口头念出的代码能被正确输入。 */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly ApiKeys $keys) {}

    /**
     * @return array{0: CliLogin, 1: string} 登录请求以及命令行用于轮询的密钥
     */
    public function start(string $client, ?string $ip): array
    {
        CliLogin::where('expires_at', '<', now()->subDay())->delete();
        $device = Str::random(48);
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $code = substr($code, 0, 4).'-'.substr($code, 4);
        } while (CliLogin::where('code', $code)->exists());

        $login = CliLogin::create([
            'code' => $code,
            'device_hash' => hash('sha256', $device),
            'client' => Str::limit(trim($client) ?: 'cpx', 120, ''),
            'ip' => $ip,
            'expires_at' => now()->addMinutes(self::MINUTES),
        ]);

        return [$login, $device];
    }

    /**
     * 所输入代码对应的登录请求，不区分大小写，带不带
     * 连字符均可。
     */
    public function find(string $code): ?CliLogin
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        if (strlen($code) !== 8) {
            return null;
        }

        return CliLogin::where('code', substr($code, 0, 4).'-'.substr($code, 4))->first();
    }

    /**
     * 为 $user 创建密钥。只读管理员的密钥始终
     * 为只读。
     */
    public function approve(CliLogin $login, User $user, string $scope): ApiKey
    {
        if ($user->isReadOnly()) {
            $scope = 'read';
        }
        [$key, $plain] = $this->keys->create(
            $user,
            Str::limit(__('Command line: :client', ['client' => $login->client]), 80, ''),
            $scope,
            [],
            now()->addDays(self::KEY_DAYS),
            ApiKey::CLI,
            $login->client,
        );
        $login->update(['status' => 'approved', 'user_id' => $user->id, 'api_key_id' => $key->id, 'secret' => $plain]);

        return $key;
    }

    public function deny(CliLogin $login, User $user): void
    {
        $login->update(['status' => 'denied', 'user_id' => $user->id]);
    }

    /**
     * 命令行使用 $device 轮询时得到的结果：pending、
     * approved（附带密钥，仅一次）、denied 或 expired；密钥未知时为
     * null。
     *
     * @return array{status: string, key?: string, user?: User}|null
     */
    public function collect(string $device): ?array
    {
        $login = CliLogin::with('user')->where('device_hash', hash('sha256', $device))->first();
        if ($login === null) {
            return null;
        }
        if ($login->status === 'approved' && $login->secret !== null) {
            $plain = $login->secret;
            $login->update(['status' => 'collected', 'secret' => null]);

            return ['status' => 'approved', 'key' => $plain, 'user' => $login->user];
        }

        return match (true) {
            $login->status === 'denied' => ['status' => 'denied'],
            $login->status === 'collected', $login->isExpired() => ['status' => 'expired'],
            default => ['status' => 'pending'],
        };
    }
}
