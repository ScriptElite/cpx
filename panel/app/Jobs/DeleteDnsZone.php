<?php

namespace App\Jobs;

use App\Enums\ZoneStatus;
use App\Models\DnsZone;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * 先从 PowerDNS 删除区域，再从面板删除。
 */
class DeleteDnsZone implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public function __construct(public DnsZone $zone) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('dns-zone-'.$this->zone->id))->releaseAfter(2)->expireAfter(300)];
    }

    public function handle(AgentClient $agent): void
    {
        $zone = DnsZone::find($this->zone->id);
        // 已经不在了，或者删除操作已被撤销。
        if ($zone === null || $zone->status !== ZoneStatus::Deleting) {
            return;
        }

        // Cloudflare 上的区域只需在此处遗忘：Cpx 从不在那里删除任何
        // 东西，而本服务器的 DNS 早已不再提供该区域。
        if ($zone->atCloudflare() && ! empty($zone->cloudflare_info['local_removed'])) {
            $zone->delete();

            return;
        }

        try {
            $agent->call('dns.zone.delete', ['zone' => $zone->name], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            // 未配置 DNS 服务器时，那边没有需要移除的东西。
            if ($e->getCode() !== SyncDnsZone::NOT_SET_UP) {
                $zone->update(['status' => ZoneStatus::Failed, 'last_error' => $e->reason]);

                return;
            }
        }

        $zone->delete();
    }
}
