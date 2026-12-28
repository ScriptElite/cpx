<?php

namespace App\Services\Files;

use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\Cache;

/**
 * SSH 终端：站点的用户在浏览器中的 shell。
 *
 * agent 以站点自身的 Linux 用户（绝不以 root，也绝不经过 sshd）
 * 在伪终端上启动 shell，并将其桥接到 cpx-web 的 /terminal/socket 上的 WebSocket。
 * 面板只分发票据：一个随机令牌，仅可使用一次，有效一分钟，
 * 且只能由请求时的地址使用。
 *
 * 仅完整管理员可以打开它，且仅限拥有 shell 的账号
 * （SSH 访问为 "SFTP and shell"），并且绝不在客户被暂停时
 * 打开。命令无法撤销，页面会说明这点，打开是一次刻意的点击；
 * 打开与结束会记入审计日志，输入的内容则不会。
 */
final class WebTerminal
{
    /** 无输入超过此时间后会话结束。 */
    public const IDLE_MINUTES = 15;

    /** 会话的最长持续时间。 */
    public const MAX_MINUTES = 120;

    /** 服务器上同时打开的会话数（agent 的限制）。 */
    public const MAX_SESSIONS = 5;

    /** 已打开的会话达到 MAX_SESSIONS 时 agent 的错误码。 */
    public const LIMIT_CODE = -32013;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * $user 不能为 $site 打开终端的原因，或允许时为 null。
     */
    public function refusal(User $user, Site $site): ?string
    {
        $account = $site->systemUser;

        return match (true) {
            ! $user->isFullAdmin() => __('Only full administrators can open the SSH terminal.'),
            $account === null => __('The site has no system user.'),
            (bool) $account->customer?->isSuspended() => __('The customer is suspended: the terminal cannot be opened until the suspension ends.'),
            $account->ssh_access !== SshAccess::SHELL => __('This site\'s user has no shell access. Choose "SFTP and shell" on the SSH access page to use the terminal.'),
            $site->status->isBusy() => __('Something is being done to the site; try again when it is finished.'),
            default => null,
        };
    }

    /**
     * 向 agent 请求一个会话，并记录是谁打开的。返回
     * 票据，或没有票据的原因。
     *
     * @return array{id: string, token: string, path: string, expires: string, idle_seconds: int, max_seconds: int}|string
     */
    public function open(User $user, Site $site, ?string $ip): array|string
    {
        if (($refusal = $this->refusal($user, $site)) !== null) {
            return $refusal;
        }
        /** @var SystemUser $account */
        $account = $site->systemUser;
        try {
            $ticket = $this->agent->call('terminal.open', [
                'user' => $account->name,
                'dir' => $site->document_root ?: $account->home,
                'site' => $site->domain,
                'actor' => $user->name,
                'ip' => $ip ?? '',
                'idle_minutes' => self::IDLE_MINUTES,
                'max_minutes' => self::MAX_MINUTES,
            ]);
        } catch (AgentException $e) {
            if ($e->getCode() === self::LIMIT_CODE) {
                return __('At most :max terminals can be open on the server at once. Close one of the open ones.', ['max' => self::MAX_SESSIONS]);
            }

            return $e->forPeople();
        }
        Cache::put($this->key($ticket['id']), ['site' => $site->id, 'user' => $user->id], now()->addMinutes(self::MAX_MINUTES + 30));
        AuditLog::record(__('SSH terminal opened: user :user (:domain).', ['user' => $account->name, 'domain' => $site->domain]), $user, extra: [
            'section' => 'Sites',
            'url' => route('sites.terminal', $site, false),
        ]);

        return $ticket;
    }

    /**
     * 该账号的会话，最新的在前，按 agent 保存的形式。
     *
     * @return list<array<string, mixed>>
     */
    public function sessions(SystemUser $account): array
    {
        try {
            $all = $this->agent->call('terminal.list');
        } catch (AgentException) {
            return [];
        }

        return array_values(array_filter((array) $all, fn ($s) => ($s['user'] ?? null) === $account->name));
    }

    /**
     * 结束该账号的一个会话。
     */
    public function close(SystemUser $account, string $id): void
    {
        foreach ($this->sessions($account) as $session) {
            if ($session['id'] === $id) {
                $this->agent->call('terminal.close', ['id' => $id]);

                return;
            }
        }
    }

    /**
     * 记录本面板所打开会话的结束，仅一次；页面在连接关闭时
     * 调用它。返回结束原因，供页面使用。
     */
    public function ended(Site $site, string $id): ?string
    {
        $opened = Cache::get($this->key($id));
        if (! is_array($opened) || $opened['site'] !== $site->id) {
            return null;
        }
        // 浏览器可能在 agent 看到页面离开之前的一瞬间
        // 就得知了关闭。
        for ($try = 0; ; $try++) {
            try {
                $session = $this->agent->call('terminal.get', ['id' => $id]);
            } catch (AgentException) {
                return null;
            }
            if (($session['state'] ?? null) === 'ended') {
                break;
            }
            if ($try >= 5) {
                return null;
            }
            usleep(200_000);
        }
        $reason = self::reason((string) ($session['reason'] ?? ''));
        if (Cache::pull($this->key($id)) !== null) {
            $started = isset($session['started']) ? strtotime($session['started']) : null;
            $ended = isset($session['ended']) ? strtotime($session['ended']) : null;
            $minutes = $started && $ended ? max(1, (int) round(($ended - $started) / 60)) : null;
            AuditLog::record(__('SSH terminal closed: user :user (:domain), :minutes min. :reason.', [
                'user' => $session['user'] ?? '', 'domain' => $site->domain, 'minutes' => $minutes ?? 0, 'reason' => $reason,
            ]), User::find($opened['user']), extra: ['section' => 'Sites', 'url' => route('sites.terminal', $site, false)]);
        }

        return $reason;
    }

    /**
     * 记录本面板所打开、但页面未记录的每个已结束会话的结束
     * （由调度器每分钟执行）。返回记录的数量。
     */
    public function sweep(): int
    {
        try {
            $all = (array) $this->agent->call('terminal.list');
        } catch (AgentException) {
            return 0;
        }
        $logged = 0;
        foreach ($all as $session) {
            if (($session['state'] ?? null) !== 'ended') {
                continue;
            }
            $opened = Cache::get($this->key((string) $session['id']));
            $site = is_array($opened) ? Site::find($opened['site']) : null;
            if ($site !== null && $this->ended($site, (string) $session['id']) !== null) {
                $logged++;
            }
        }

        return $logged;
    }

    /**
     * 会话结束的原因，供人查看。
     */
    public static function reason(string $code): string
    {
        return match ($code) {
            'left' => __('The page was closed'),
            'idle' => __('No activity for :minutes minutes', ['minutes' => self::IDLE_MINUTES]),
            'limit' => __('The :minutes-minute session limit was reached', ['minutes' => self::MAX_MINUTES]),
            'exited' => __('The shell exited'),
            'expired', 'failed' => __('Could not connect'),
            'stopped' => __('The Cpx agent restarted'),
            default => __('Session closed'),
        };
    }

    private function key(string $id): string
    {
        return 'terminal:'.$id;
    }
}
