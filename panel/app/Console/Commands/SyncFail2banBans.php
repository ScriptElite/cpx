<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentException;
use App\Services\Security\Fail2ban;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每分钟运行：将 Fail2ban 的封禁复制到面板的 IP 封锁列表
 * （实时监控 → 攻击）。
 */
#[Signature('cpx:fail2ban-sync')]
#[Description('Copy Fail2ban bans into the IP block list')]
class SyncFail2banBans extends Command
{
    public function handle(Fail2ban $fail2ban): int
    {
        try {
            $n = $fail2ban->sync();
        } catch (AgentException $e) {
            $this->warn($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$n} Fail2ban bans.");

        return self::SUCCESS;
    }
}
