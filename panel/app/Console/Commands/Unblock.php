<?php

namespace App\Console\Commands;

use App\Models\IpBlock;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\AuditLog;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\MonitorException;
use App\Services\Security\Fail2ban;
use App\Support\Locales;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;

/**
 * 从服务器控制台重新放行某个地址：`sudo cpx
 * firewall unblock <地址>`，供被防火墙挡在面板之外的管理员使用。解除
 * 所有限制该地址的规则：其自身的封锁、周边的封锁范围和 Fail2ban 的封禁。
 */
#[Signature('cpx:unblock {address : The IP address or range to let in again} {--json : Print the result as JSON (cpx firewall unblock)}')]
#[Description('Lift every block that keeps an address out')]
class Unblock extends Command
{
    public function handle(IpBlocks $blocks, Fail2ban $fail2ban, AgentClient $agent): int
    {
        try {
            $address = IpBlocks::normalize((string) $this->argument('address'));
        } catch (MonitorException $e) {
            return $this->refuse($e->getMessage());
        }

        try {
            // 面板每分钟读取一次 Fail2ban 的封禁：刚刚产生的封禁尚未出现在
            // 其列表中。
            $fail2ban->sync();
        } catch (AgentException) {
            // 面板已知的封锁仍会在下方解除。
        }
        $held = IpBlock::active()->get()->filter(fn (IpBlock $b) => IpBlocks::covers($b->address, $address))->values();
        $name = fn (IpBlock $b) => $b->source === 'fail2ban' ? $b->address.' (Fail2ban: '.Locales::label(Fail2ban::jailLabel($b->kind)).')' : $b->address;
        try {
            $ids = $held->isEmpty() ? [] : $blocks->unblockMany($held, null, 'console');
            $lifted = $held->whereIn('id', $ids)->map($name)->values()->all();
            // 防火墙可能持有面板没有对应记录的封锁（其数据库是从备份恢复的）。
            if (! $held->where('source', '!=', 'fail2ban')->contains('address', $address)) {
                $found = (array) $agent->call('firewall.unblock.many', ['addresses' => [$address]], config('cpx.agent.job_timeout'));
                if ((int) ($found['removed'] ?? 0) > 0) {
                    $lifted[] = $address;
                }
            }
        } catch (AgentException $e) {
            return $this->refuse(__('The block could not be removed: :reason', ['reason' => $e->forPeople()]));
        }

        if ($lifted !== []) {
            AuditLog::record(__('The block on :address was lifted from the server console.', ['address' => $address]), null, 'system',
                ['actor' => __('Server console'), 'section' => __('Security'), 'url' => Route::has('security.blocks') ? route('security.blocks', ['tab' => 'history'], false) : null]);
        }
        $left = $held->whereNotIn('id', $ids);
        if ($left->isNotEmpty()) {
            return $this->refuse(__(':address is still blocked; could not lift: :blocks.', ['address' => $address, 'blocks' => $left->map($name)->implode(', ')]));
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['address' => $address, 'removed' => count($lifted), 'lifted' => $lifted], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if ($lifted === []) {
            $this->components->info(__(':address is not blocked.', ['address' => $address]));

            return self::SUCCESS;
        }
        $this->components->info(__(':address was unblocked.', ['address' => $address]));
        foreach ($lifted as $line) {
            $this->line('  '.$line);
        }

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->components->error($message);
        }

        return self::FAILURE;
    }
}
