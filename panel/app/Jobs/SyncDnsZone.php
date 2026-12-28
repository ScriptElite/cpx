<?php

namespace App\Jobs;

use App\Enums\CertificateStatus;
use App\Enums\ZoneStatus;
use App\Models\Certificate;
use App\Models\DnsZone;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareSync;
use App\Services\Ssl\Certificates;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * 将区域的记录发送给 agent，使 PowerDNS 精确提供这些记录；对于位于
 * Cloudflare 的区域，则与 Cloudflare 双向同步。
 *
 * 该任务在运行时读取区域，因此多次快速编辑会合并为一次调用并带上最新状态。
 * 同步运行期间所做的更改会再排队一次；同一区域的两个同步绝不会同时运行。
 */
class SyncDnsZone implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** 因该区域另有同步在运行而释放的次数计入尝试次数。 */
    public int $tries = 20;

    /** agent 错误码：DNS 服务器尚未设置。 */
    public const NOT_SET_UP = -32001;

    public function __construct(public DnsZone $zone) {}

    public function uniqueId(): string
    {
        return (string) $this->zone->id;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('dns-zone-'.$this->zone->id))->releaseAfter(2)->expireAfter(300)];
    }

    public function handle(AgentClient $agent): void
    {
        $zone = DnsZone::with('records')->find($this->zone->id);
        if ($zone === null || $zone->status === ZoneStatus::Deleting) {
            return;
        }
        if ($zone->atCloudflare()) {
            $this->syncCloudflare($zone, $agent);

            return;
        }
        $updatedAt = $zone->updated_at;

        try {
            $result = $agent->call('dns.zone.apply', $zone->agentSpec(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $zone->update([
                'status' => ZoneStatus::Failed,
                'last_error' => $e->getCode() === self::NOT_SET_UP
                    ? __('The DNS server is not set up yet. Set it up on the Domains & DNS page; the zone is published automatically afterwards.')
                    : $e->reason,
            ]);

            return;
        }

        // PowerDNS 用于签名该区域的内容：要展示的 DS 记录，以及
        // agent 生成时保留、供后续应用使用的私钥。
        $signing = [];
        if (isset($result['dnssec'])) {
            $d = $result['dnssec'];
            $signing['dnssec_info'] = ($d['enabled'] ?? false)
                ? ['key_tag' => $d['key_tag'] ?? null, 'algorithm' => $d['algorithm'] ?? null, 'ds' => $d['ds'] ?? [], 'dnskey' => $d['dnskey'] ?? null]
                : null;
            if (($d['key'] ?? '') !== '') {
                $signing['dnssec_key'] = $d['key'];
            }
        }

        // 有更新的更改已将其自身的同步排队；把状态交给它处理。
        $fresh = DnsZone::find($zone->id);
        if ($fresh === null || ! $fresh->updated_at->eq($updatedAt)) {
            $fresh?->update(['serial' => $result['serial'] ?? $fresh->serial, ...$signing]);

            return;
        }
        $zone->update([
            'status' => ZoneStatus::Active,
            'serial' => $result['serial'] ?? null,
            'last_error' => null,
            'synced_at' => now(),
            ...$signing,
        ]);
    }

    /**
     * 与 Cloudflare 同步。首次同步时，本服务器的 PowerDNS 停止提供该区域：
     * 两台服务器不能对该区域给出不同的应答。
     */
    private function syncCloudflare(DnsZone $zone, AgentClient $agent): void
    {
        $info = $zone->cloudflare_info ?? [];
        $wasActive = ($info['status'] ?? null) === 'active';
        if (empty($info['local_removed'])) {
            try {
                $agent->call('dns.zone.delete', ['zone' => $zone->name], config('cpx.agent.job_timeout'));
                $info['local_removed'] = true;
            } catch (AgentException $e) {
                // 没有 DNS 服务器时，那里没有任何可移除的内容。
                $info['local_removed'] = $e->getCode() === self::NOT_SET_UP;
            }
            $zone->forceFill(['cloudflare_info' => $info])->saveQuietly();
        }
        try {
            $done = app(CloudflareSync::class)->sync($zone);
        } catch (CloudflareException $e) {
            $zone->forceFill(['status' => ZoneStatus::Failed, 'last_error' => $e->getMessage()])->saveQuietly();

            return;
        }
        // 本次同步的结果，在仍是新消息时显示在该区域页面上。
        $info = $zone->cloudflare_info ?? [];
        if (array_sum($done) > 0 || ! isset($info['last_change'])) {
            $info['last_change'] = $done + ['at' => now()->toIso8601String()];
        }
        $zone->forceFill(['status' => ZoneStatus::Active, 'last_error' => null, 'synced_at' => now(), 'cloudflare_info' => $info])->saveQuietly();

        // 注册商现在已列出 Cloudflare 的域名服务器：等待此事的证书
        // 会立即申请，而不是等到下次每小时重试。
        if (! $wasActive && ($info['status'] ?? null) === 'active') {
            $waiting = Certificate::with('site')->where('status', CertificateStatus::WaitingDns)
                ->whereHas('site', fn ($q) => $q->where('domain', $zone->name)->orWhere('domain', 'like', '%.'.$zone->name))->get();
            foreach ($waiting as $certificate) {
                app(Certificates::class)->reissue($certificate, auto: true);
            }
        }
    }
}
