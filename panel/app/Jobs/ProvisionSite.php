<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\DiskQuotas;
use App\Services\Ssl\Certificates;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 请求 agent 创建或更新站点（有证书时启用 HTTPS），然后记录结果。
 */
class ProvisionSite implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public Site $site) {}

    public function uniqueId(): string
    {
        return (string) $this->site->id;
    }

    public function handle(AgentClient $agent, Certificates $certificates): void
    {
        $site = $this->site->fresh(['systemUser', 'certificate']);
        // 重命名任务会自行以新名称写入站点。
        if ($site === null || $site->status === SiteStatus::Deleting || $site->status === SiteStatus::Renaming) {
            return;
        }

        try {
            $result = $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->update(['status' => SiteStatus::Failed, 'last_error' => $e->getMessage()]);

            return;
        }

        $firstTime = $site->provisioned_at === null;
        $site->systemUser->update(['uid' => $result['uid'] ?? null, 'home' => $result['home'] ?? null]);
        $site->update([
            'status' => SiteStatus::Active,
            'document_root' => $result['document_root'] ?? null,
            'last_error' => null,
            'provisioned_at' => $site->provisioned_at ?? now(),
        ]);

        // 计划任务跟随站点的 PHP 版本及其所有者的暂停状态。
        if ($site->cronJobs()->exists()) {
            SyncCronJobs::dispatch($site->id);
        }

        // 客户的新账户会立即获得其磁盘限制，而不是等到下一次
        // cpx:disk-quota。
        $customer = $site->systemUser->customer;
        if ($firstTime && $customer !== null) {
            try {
                app(DiskQuotas::class)->sync($customer);
            } catch (AgentException) {
                // cpx:disk-quota 会在五分钟内再次尝试。
            }
        }

        if ($firstTime) {
            // 类似 AutoSSL：每个新站点在 DNS 指向此处后都会获得证书。
            $certificates->autoIssue($site);
        }
    }

    /**
     * agent 始终没有应答（出错，或 worker 被面板更新停止）：站点会显示
     * 失败，并提供“重试”。
     */
    public function failed(?Throwable $e): void
    {
        $site = Site::find($this->site->id);
        if ($site !== null && $site->status === SiteStatus::Provisioning) {
            $site->update(['status' => SiteStatus::Failed, 'last_error' => $e?->getMessage() ?: __('unknown error')]);
        }
    }
}
