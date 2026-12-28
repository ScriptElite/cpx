<?php

namespace App\Console\Commands;

use App\Enums\CertificateStatus;
use App\Jobs\IssueMailCertificate;
use App\Jobs\IssuePanelCertificate;
use App\Models\Certificate;
use App\Models\Site;
use App\Services\Sites\SiteDomains;
use App\Services\Ssl\Certificates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * 由调度器每小时运行：续订将在 cpx.ssl.renew_days 内到期的 Let's Encrypt
 * 证书，重试等待 DNS 的证书，每天重试一次失败的申请（在无法连接
 * Let's Encrypt 时则按小时重试），并在站点缺少的域名现在指向此处时
 * 重新签发站点证书。
 */
#[Signature('cpx:ssl-renew')]
#[Description("Renew Let's Encrypt certificates and retry pending ones")]
class RenewCertificates extends Command
{
    public function handle(Certificates $certificates, SiteDomains $domains): int
    {
        $due = Certificate::query()
            ->where('source', Certificate::LETS_ENCRYPT)
            ->where('status', '!=', CertificateStatus::Issuing)
            ->where(fn (Builder $q) => $q
                // 等待 DNS：每小时。
                ->where(fn (Builder $q) => $q->where('status', CertificateStatus::WaitingDns)
                    ->where(fn (Builder $q) => $q->whereNull('attempted_at')->orWhere('attempted_at', '<=', now()->subMinutes(55))))
                // 失败的申请：每天一次，或者设置为提前重试时
                // （未能连接 Let's Encrypt）。
                ->orWhere(fn (Builder $q) => $q->where('status', CertificateStatus::Failed)
                    ->where(fn (Builder $q) => $q->where('attempted_at', '<=', now()->subDay()->addMinutes(5))
                        ->orWhere('retry_at', '<=', now())))
                // 即将到期：到期时处理，续订失败期间每天两次。
                ->orWhere(fn (Builder $q) => $q->where('status', CertificateStatus::Active)
                    ->where('auto_renew', true)
                    ->where('not_after', '<=', now()->addDays((int) config('cpx.ssl.renew_days')))
                    ->where(fn (Builder $q) => $q->whereNull('attempted_at')->orWhere('attempted_at', '<=', now()->subHours(12)))))
            ->with('site', 'users')
            ->get();

        $count = 0;
        foreach ($due as $certificate) {
            if ($certificate->kind === 'panel') {
                $certificate->update(['status' => CertificateStatus::Issuing]);
                IssuePanelCertificate::dispatch($certificate);
            } elseif ($certificate->kind === 'mail') {
                $certificate->update(['status' => CertificateStatus::Issuing]);
                IssueMailCertificate::dispatch($certificate);
            } elseif ($certificate->site !== null && ($certificate->users->isNotEmpty() || ! $certificate->isInstalled())) {
                $certificates->reissue($certificate, auto: true);
            } else {
                continue;
            }
            $count++;
        }
        // 添加到站点（别名、子域名、重定向域名）且 DNS 现在指向此处的
        // 名称会并入其证书。
        $sites = Site::whereHas('certificate', fn (Builder $q) => $q
            ->where('source', Certificate::LETS_ENCRYPT)
            ->where('status', CertificateStatus::Active)
            ->where('auto_renew', true)
            ->where(fn (Builder $q) => $q->whereNull('attempted_at')->orWhere('attempted_at', '<=', now()->subMinutes(55))))
            ->with('certificate', 'certificates', 'subdomains', 'redirects')
            ->get();
        foreach ($sites as $site) {
            if ($site->certificate->renew_error !== null && $site->certificate->attempted_at?->gt(now()->subDay())) {
                continue;
            }
            if ($domains->extendCertificate($site)) {
                $count++;
            }
        }
        $this->info(__(':count certificate queued.|:count certificates queued.', ['count' => $count]));

        return self::SUCCESS;
    }
}
