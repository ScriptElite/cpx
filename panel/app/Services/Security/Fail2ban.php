<?php

namespace App\Services\Security;

use App\Models\IpBlock;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\AuditLog;
use App\Services\Components\Components;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * 将 Fail2ban 的封禁显示为 IP 封禁：Fail2ban 会自动封禁地址
 * （SSH、邮件、webmail 和面板登录）；面板将其封禁复制到与 Live Monitor
 * 封禁相同的列表中（source 为 "fail2ban"，kind 为 jail），
 * 在那里可以解除并撤销解除操作。
 *
 * jail 跟随服务器变化：邮件相关 jail 随邮件服务器一同出现，面板的 jail
 * 跟随面板端口，前提是安装了 Fail2ban。邮件服务器配置完成后 agent 会立即
 * 重写这些规则；其余的由每分钟同步捕获。
 */
class Fail2ban
{
    /** 各 jail 及其保护的对象。 */
    public const JAILS = [
        'sshd' => 'SSH sign-in',
        'cpx-panel' => 'Panel sign-in',
        'dovecot' => 'Email sign-in (IMAP/POP3)',
        'postfix-sasl' => 'Email sending sign-in',
        'cpx-webmail' => 'Webmail sign-in',
        'recidive' => 'Repeat attacker',
    ];

    /** jail 重写失败后，在此时间后重试。 */
    private const RETRY_CACHE = 'fail2ban.refresh-failed';

    /** 另一项软件操作运行期间 agent 返回的应答。 */
    private const BUSY = -32005;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Components $components,
    ) {}

    public static function jailLabel(?string $jail): string
    {
        return __(self::JAILS[$jail] ?? (string) $jail);
    }

    /**
     * fail2ban.status：是否安装、是否运行，以及各 jail 的封禁情况。
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function status(): array
    {
        return (array) $this->agent->call('fail2ban.status', [], 30);
    }

    /**
     * 将 Fail2ban 当前的封禁复制到 IP 封禁列表：新增的封禁会被添加，
     * Fail2ban 已解除的封禁会被关闭。
     *
     * @throws AgentException
     */
    public function sync(): int
    {
        if (! $this->components->isInstalled('fail2ban') && ! IpBlock::active()->where('source', 'fail2ban')->exists()) {
            return 0;
        }
        $status = $this->status();
        $this->keepJailsCurrent($status);
        $seen = [];
        foreach (($status['running'] ?? false) ? $status['jails'] ?? [] : [] as $jail) {
            foreach ($jail['banned'] ?? [] as $ban) {
                $address = (string) $ban['address'];
                $seen[] = $jail['name'].'|'.$address;
                $until = isset($ban['until']) ? Carbon::parse($ban['until']) : null;
                $block = IpBlock::active()->where('source', 'fail2ban')->where('kind', $jail['name'])->where('address', $address)->first();
                if ($block === null) {
                    IpBlock::create([
                        'address' => $address, 'source' => 'fail2ban', 'kind' => $jail['name'],
                        'reason' => __('Fail2ban: too many failed attempts for :name', ['name' => self::jailLabel($jail['name'])]),
                        'expires_at' => $until,
                    ]);
                } elseif ($until !== null && ! $until->equalTo($block->expires_at)) {
                    $block->update(['expires_at' => $until]);
                }
            }
        }
        $gone = 0;
        foreach (IpBlock::active()->where('source', 'fail2ban')->get() as $block) {
            if (! in_array($block->kind.'|'.$block->address, $seen, true)) {
                // 提前结束：Fail2ban 或在其命令行操作的人解除了它。
                $block->update(['removed_at' => now(), 'ended' => 'sync']);
                $gone++;
            }
        }

        return count($seen);
    }

    /**
     * 当服务器发生变化导致 Cpx 的 jail 过期时（agent 报告其非最新）重写它们，
     * 并在活动日志中记录。
     *
     * @param  array<string, mixed>  $status
     */
    private function keepJailsCurrent(array $status): void
    {
        if (! ($status['installed'] ?? false) || ($status['current'] ?? true) || Cache::has(self::RETRY_CACHE)) {
            return;
        }
        try {
            $changed = (bool) ($this->agent->call('fail2ban.refresh', [], 60)['changed'] ?? false);
        } catch (AgentException $e) {
            if ($e->getCode() !== self::BUSY) {
                Cache::put(self::RETRY_CACHE, true, now()->addHour());
                report($e);
            }

            return;
        }
        if ($changed) {
            AuditLog::record(__('Fail2ban rules were updated to match a change on the server.'), null, 'system', ['section' => __('Security'), 'url' => route('security.index', [], false)]);
        }
    }
}
