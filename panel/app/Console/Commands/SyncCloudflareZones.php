<?php

namespace App\Console\Commands;

use App\Enums\ZoneStatus;
use App\Jobs\SyncDnsZone;
use App\Models\DnsZone;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每五分钟运行：同步所有 DNS 托管在 Cloudflare 的区域，使在
 * Cloudflare 控制台所做的改动能同步到面板，并保持 Cloudflare 的状态
 * （名称服务器、SSL 模式）为最新。
 */
#[Signature('cpx:cloudflare-sync')]
#[Description('Sync the zones whose DNS is at Cloudflare')]
class SyncCloudflareZones extends Command
{
    public function handle(): int
    {
        $zones = DnsZone::whereNotNull('cloudflare_account_id')->whereNotNull('cloudflare_zone_id')
            ->where('status', '!=', ZoneStatus::Deleting)->get();
        foreach ($zones as $zone) {
            SyncDnsZone::dispatch($zone);
        }
        $this->info($zones->count().' Cloudflare zones queued.');

        return self::SUCCESS;
    }
}
