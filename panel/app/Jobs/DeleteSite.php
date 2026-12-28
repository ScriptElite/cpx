<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Backup;
use App\Models\DnsZone;
use App\Models\LaravelPreview;
use App\Models\MailDomain;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\Backups;
use App\Services\Databases\Databases;
use App\Services\Dns\Zones;
use App\Services\Files\FtpAccounts;
use App\Services\Files\SshAccess;
use App\Services\Mail\MailDomains;
use App\Services\Sites\CronJobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 从服务器（配置和文件）删除站点，然后再从面板删除。若要求删除
 * 系统账户且没有站点在使用它，则一并删除；若要求删除站点的 DNS
 * 区域则删除，否则该区域作为仅 DNS 的域名保留。若要求删除其邮件
 * （邮箱和已存储的邮件）则删除，否则该域名继续接收邮件但没有站点。
 * 若要求删除其数据库则删除（每个都先备份），否则它们随账户保留。
 * 其 SFTP 账户始终删除。
 *
 * 指定 $backup 时，会先在本服务器上备份整个站点（文件、数据库、
 * 邮件、DNS、证书），以便备份功能可以将其恢复；若无法完成该备份，
 * 则不会删除任何内容。这种删除运行在 "backups" 队列上，排在正在
 * 进行的备份或恢复之后。
 */
class DeleteSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43400;

    public function __construct(public Site $site, public bool $removeUser = true, public bool $removeZone = false, public bool $removeMail = false, public bool $removeDatabases = false, public bool $backup = false, public ?int $userId = null)
    {
        if ($backup) {
            $this->onConnection('backups')->onQueue('backups');
        }
    }

    public function handle(AgentClient $agent, Zones $zones): void
    {
        $site = $this->site->fresh(['systemUser']);
        if ($site === null) {
            return;
        }
        if ($this->backup && ($why = $this->backUp($site)) !== null) {
            $site->update(['status' => SiteStatus::Failed, 'failed_action' => Site::FAILED_DELETE, 'last_error' => __('The backup before deleting could not be taken, so the site was not deleted: :error', ['error' => $why])]);

            return;
        }
        // 站点应用的预览环境本身也是独立的站点；它们先删除。
        $app = $site->laravelApp;
        if ($app !== null) {
            foreach ($app->previews()->with('site', 'app.site')->get() as $preview) {
                $preview->update(['status' => 'deleting']);
                DeleteLaravelPreview::dispatchSync($preview);
            }
        }
        $user = $site->systemUser;
        $lastSite = $user->sites()->whereKeyNot($site->id)->doesntExist();

        try {
            // SFTP 账户挂载了站点的文件夹；它们先删除。
            app(FtpAccounts::class)->deleteForSite($site);
            // 账户自身的 SSH chroot 也是如此，当账户被删除时。
            if ($this->removeUser && $lastSite) {
                app(SshAccess::class)->removeForAccount($user);
            }
            // 计划任务以该账户身份在站点文件夹中运行。
            app(CronJobs::class)->removeForSite($site);
            // 队列 worker 和调度器以站点账户身份从其目录运行；
            // 它们会在站点删除之前停止。
            if ($site->laravelApp()->exists()) {
                $agent->call('laravel.remove', [
                    'domain' => $site->domain,
                    'user' => $user->name,
                    'php_version' => $site->php_version,
                    'remove_files' => false,
                ], config('cpx.agent.job_timeout'));
            }
            // 其 Redis 实例同样以站点账户身份运行。
            if ($site->redis_port !== null) {
                $agent->call('redis.remove', ['domain' => $site->domain], config('cpx.agent.job_timeout'));
            }
            $result = $agent->call('site.delete', [
                'domain' => $site->domain,
                'user' => $user->name,
                'remove_files' => true,
                'remove_user' => $this->removeUser && $lastSite,
            ], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->update(['status' => SiteStatus::Failed, 'failed_action' => Site::FAILED_DELETE, 'last_error' => $e->getMessage()]);

            return;
        }

        if ($this->removeDatabases) {
            try {
                app(Databases::class)->deleteForSite($site);
            } catch (AgentException $e) {
                // 站点已不存在；剩余内容会显示在列表中。
                report($e);
            }
        }

        // vhost 已不存在，因此站点的证书也可以删除。agent 拒绝删除的
        // 证书会留在磁盘上，仅 root 可读。
        foreach ($site->certificates()->pluck('name') as $name) {
            try {
                $agent->call('ssl.delete', ['name' => $name], config('cpx.agent.job_timeout'));
            } catch (AgentException) {
            }
        }

        // 站点的区域，以及为其附加域名创建的区域。
        $siteZones = DnsZone::where('site_id', $site->id)->get();
        $mailDomain = MailDomain::where('site_id', $site->id)->orWhere('name', $site->domain)->first();
        DB::transaction(function () use ($site, $user, $result) {
            // 从站点列表中删除的预览环境站点。
            LaravelPreview::where('site_id', $site->id)->where('status', '!=', 'deleting')->delete();
            $site->delete();
            if ($result['user_removed'] ?? false) {
                $user->delete();
            }
        });
        if ($mailDomain !== null && $this->removeMail) {
            app(MailDomains::class)->disable($mailDomain->fresh(), purgeNow: true);
        }
        if ($this->removeZone && $siteZones->isNotEmpty()) {
            $zones->delete(...$siteZones->map->fresh()->filter()->all());
        }
    }

    /**
     * 删除中途中断（出错，或其 worker 被面板更新停止）：站点会显示
     * 这一状态，以便可以再次删除，正在进行的备份也会停止。
     */
    public function failed(?Throwable $e): void
    {
        $site = Site::find($this->site->id);
        if ($site !== null && $site->status === SiteStatus::Deleting) {
            $site->update(['status' => SiteStatus::Failed, 'failed_action' => Site::FAILED_DELETE,
                'last_error' => __('The deletion was interrupted: :error', ['error' => $e?->getMessage() ?: __('unknown error')])]);
        }
        $backups = app(Backups::class);
        Backup::where('trigger', 'delete')->whereIn('status', ['queued', 'running'])
            ->whereHas('items', fn ($q) => $q->where('site_id', $this->site->id))
            ->get()->each(fn (Backup $backup) => $backups->abandon($backup));
    }

    /**
     * 在站点删除前进行备份。返回未能备份的原因，或 null。
     */
    private function backUp(Site $site): ?string
    {
        $backups = app(Backups::class);
        if (($why = $backups->noRoomBeforeDelete($site)) !== null) {
            return $why;
        }
        $backup = $backups->takeBeforeDelete($site, $this->userId ? User::find($this->userId) : null);
        if ($backup->status !== 'succeeded') {
            // 半途而废的备份无法用于恢复；它随失败一起清除。
            $error = $backup->error ?: $backup->items()->where('status', 'failed')->value('error') ?: __('The backup could not be completed.');
            $backups->purge($backup);

            return $error;
        }

        return null;
    }
}
