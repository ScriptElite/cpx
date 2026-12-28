<?php

namespace App\Jobs;

use App\Enums\ZoneStatus;
use App\Models\DnsZone;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 通过 agent 安装并启动 PowerDNS，然后发布所有在没有它时无法发布的区域。
 *
 * 进度保存在 "dns.server" 设置中：状态为 installing、ready 或 failed，
 * 并附带错误信息或 PowerDNS 版本。
 */
class SetupDnsServer implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** 在较慢的镜像源上安装软件包可能耗时较久。 */
    public int $timeout = 900;

    public function handle(AgentClient $agent): void
    {
        Setting::put('dns.server', ['state' => 'installing', 'at' => now()->toIso8601String()]);

        try {
            $result = $agent->call('dns.setup', [], 600);
        } catch (AgentException $e) {
            Setting::put('dns.server', ['state' => 'failed', 'error' => $e->reason, 'at' => now()->toIso8601String()]);

            return;
        }

        Setting::put('dns.server', ['state' => 'ready', 'version' => $result['version'] ?? null, 'at' => now()->toIso8601String()]);
        // 若防火墙先于 DNS 启用，则开放 53 端口。
        ReapplyFirewall::dispatch();

        DnsZone::whereIn('status', [ZoneStatus::Failed, ZoneStatus::Syncing])->each(function (DnsZone $zone) {
            if ($zone->status === ZoneStatus::Failed) {
                $zone->update(['status' => ZoneStatus::Syncing, 'last_error' => null]);
            }
            SyncDnsZone::dispatch($zone);
        });
    }
}
