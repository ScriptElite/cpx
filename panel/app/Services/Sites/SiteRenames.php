<?php

namespace App\Services\Sites;

use App\Enums\MailDomainStatus;
use App\Enums\SiteStatus;
use App\Jobs\DeleteCertificate;
use App\Jobs\RenameSite;
use App\Models\Certificate;
use App\Models\CronJob;
use App\Models\DnsZone;
use App\Models\FtpAccount;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteRedirect;
use App\Models\SiteRename;
use App\Models\Subdomain;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\Backups;
use App\Services\Dns\Zones;
use App\Services\Files\FtpAccounts;
use App\Services\Laravel\Processes;
use App\Services\Mail\MailDomains;
use App\Services\Ssl\Certificates;
use App\Services\Ssl\DnsCheck;
use App\Support\Hostnames;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * 更改域名：站点迁移到另一个域名，并保留其账户、文件、数据库、
 * 设置和历史。
 *
 * 顺序如下：
 *
 *  1. 若选择备份，会先备份站点（备份页面，保留
 *     Backups::SAFETY_DAYS 天）；备份失败则不做任何更改。
 *  2. 证书：当前证书覆盖新名称时直接使用；否则在新名称的 DNS
 *     已指向此处时，于切换前为新名称获取 Let's Encrypt 证书，
 *     使 HTTPS 不中断。若尚未指向此处，站点在切换后以新名称
 *     通过 HTTP 响应（旧证书继续服务一个保留的旧名称），
 *     待 DNS 指向此处后再获取证书。
 *  3. agent（site.rename）在一个重载中移动目录及所有以域名命名的
 *     内容，适配设置文件（.env 的 APP_URL、wp-config.php、
 *     WordPress 数据库）并切换 Web 服务器。失败则全部还原；
 *     站点保留旧名称。
 *  4. 面板采用新名称：别名（www.）、旧名称下的子域、旧名称作为
 *     重定向、附加域名或移除、计划任务中的路径。
 *  5. 队列 worker、调度器、Redis、计划任务和 SFTP 账户以新名称
 *     重新启动；新名称获得 DNS 记录（其自有区域，或包含它的本机
 *     区域中的记录）；未使用的邮件域迁移到新名称，有邮箱的
 *     则保留在旧名称上。
 *
 * 系统账户始终不变：它是内部账户，数据库、SSH 密钥和配额都
 * 归属于它。重命名可在 SiteRename::UNDO_DAYS 天内撤销：站点会以
 * 同样的方式迁回旧名称。
 */
class SiteRenames
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly SiteDomains $domains,
        private readonly Zones $zones,
        private readonly Certificates $certificates,
        private readonly DnsCheck $dns,
        private readonly Backups $backups,
    ) {}

    /**
     * $user 此刻不能重命名 $site 的原因；可以时为 null。
     */
    public function refusal(User $user, Site $site): ?string
    {
        if ($user->isCustomer() && ! $user->canSeeSite($site)) {
            return __('This site is not yours.');
        }
        if ($site->status === SiteStatus::Failed) {
            return __('The site has an unfinished operation; retry it first.');
        }
        if ($site->status !== SiteStatus::Active || $site->provisioned_at === null) {
            return __('The site is changing right now; try again a little later.');
        }
        if ($site->preview()->exists()) {
            return __('Preview environments cannot be renamed.');
        }
        if ($site->isSuspended()) {
            return __('A suspended site cannot be renamed.');
        }
        if ($site->activeLimit() !== null) {
            return __('The site has a temporary resource limit; try again when it is lifted.');
        }
        $app = $site->laravelApp;
        if ($app !== null && ($app->status->isBusy() || $app->hasRunningDeployment())) {
            return __('The Laravel application has an operation running; try again when it finishes.');
        }
        if (SiteRename::where('site_id', $site->id)->whereIn('status', ['queued', 'running'])->exists()) {
            return __('The site is already being renamed.');
        }

        return null;
    }

    /**
     * $site 无法改用 $name 的原因；可以时为 null。站点本身以附加域名
     * 或重定向域名响应的名称可以被采用：它将成为
     * 站点的名称。
     */
    public function nameRefusal(Site $site, string $name, User $user): ?string
    {
        if ($name === $site->domain) {
            return __('The site already opens under this name.');
        }
        if (! Hostnames::isValidDomain($name)) {
            return __('Enter a valid domain, for example example.com.');
        }
        if (in_array($name, $site->aliases ?? [], true) || $this->ownRedirect($site, $name) !== null) {
            return null;
        }
        if (Subdomain::where('site_id', $site->id)->where('name', $name)->exists()) {
            return __(':name is a subdomain of this site; remove it on the Domains page first.', ['name' => $name]);
        }

        return $this->domains->nameRefusal($site, $name, $user);
    }

    /**
     * 旧名称为何不能以该方式保留；可以时为 null：附加域名
     * 会计入客户的套餐。
     */
    public function oldRefusal(Site $site, string $old): ?string
    {
        if ($old === SiteRename::OLD_ALIAS) {
            return $this->domains->limitRefusal($site, 'aliases');
        }

        return null;
    }

    /**
     * 将 $site 重命名为 $name 会做什么，供对话框展示。
     *
     * @return array<string, mixed>
     */
    public function plan(Site $site, string $name, bool $www, string $old): array
    {
        $home = rtrim((string) ($site->systemUser->home ?: '/home/'.$site->systemUser->name), '/');
        $own = DnsZone::where('name', $name)->first();
        $parent = $own === null ? $this->zones->parentZone($name) : null;
        $pointing = Cache::remember('cpx.dns-points:'.$name, 300, fn () => $this->dns->check($name));
        $certificate = $site->certificate;
        $mail = MailDomain::withCount('mailboxes', 'forwarders')->where('name', $site->domain)->where('status', '!=', MailDomainStatus::Deleting)->first();
        $app = $site->laravelApp;

        return [
            'from' => $site->domain,
            'to' => $name,
            'folder_from' => '~/web/'.$site->domain,
            'folder_to' => '~/web/'.$name,
            'home' => $home,
            'account' => $site->systemUser->name,
            'dns' => match (true) {
                $own !== null => ['kind' => 'own', 'zone' => $own->name],
                $parent !== null => ['kind' => 'parent', 'zone' => $parent->name, 'label' => substr($name, 0, -strlen('.'.$parent->name))],
                default => ['kind' => 'create', 'zone' => $name],
            },
            'pointing' => $pointing,
            'addresses' => $this->dns->serverAddresses(),
            'certificate' => match (true) {
                $certificate !== null && $certificate->isInstalled() && SiteDomains::covers($certificate->domains ?? [], $name) => 'keep',
                $pointing['ok'] && ($certificate !== null || Setting::get('ssl.auto', true)) => 'issue',
                $certificate !== null || Setting::get('ssl.auto', true) => 'later',
                default => 'none',
            },
            'mail' => $mail === null ? null : ['mailboxes' => $mail->mailboxes_count, 'forwarders' => $mail->forwarders_count, 'moves' => $mail->mailboxes_count === 0 && $mail->forwarders_count === 0],
            'laravel' => $app !== null,
            'workers' => $app === null ? 0 : $app->workers()->count() + $app->processes()->where('enabled', true)->count() + ($app->scheduler ? 1 : 0),
            'redis' => $app?->redis_port !== null || $site->redis_port !== null,
            'wordpress' => $site->wordpress !== null,
            'cron' => CronJob::where('site_id', $site->id)->count(),
            'ftp' => FtpAccount::where('site_id', $site->id)->count(),
            'subdomains' => $site->subdomains()->where('name', 'like', '%.'.$site->domain)->pluck('name')->map(fn ($n) => substr($n, 0, -strlen($site->domain)).$name)->all(),
            'www' => $www && ! str_starts_with($name, 'www.'),
            'old' => $old,
            'had_www' => $site->wwwPair() !== null,
        ];
    }

    /**
     * 是否应默认勾选 www.<name>：站点当前拥有 www. 名称，
     * 且新名称不是本机托管的子域。
     */
    public function suggestWww(Site $site, string $name): bool
    {
        return $site->wwwPair() !== null && ! str_starts_with($name, 'www.')
            && DnsZone::where('name', $name)->doesntExist() && $this->zones->parentZone($name) === null;
    }

    /**
     * 将重命名加入队列。
     */
    public function start(Site $site, string $name, bool $www, string $old, bool $backup, ?User $user, ?SiteRename $undoOf = null): SiteRename
    {
        $rename = DB::transaction(function () use ($site, $name, $www, $old, $backup, $user, $undoOf) {
            $site->update(['status' => SiteStatus::Renaming, 'last_error' => null]);

            return SiteRename::create([
                'site_id' => $site->id,
                'from_domain' => $site->domain,
                'to_domain' => $name,
                'options' => ['www' => $www && ! str_starts_with($name, 'www.'), 'old' => $old, 'backup' => $backup],
                'run' => 'rename-'.Str::lower(Str::random(12)),
                'status' => 'queued',
                'undo_of_id' => $undoOf?->id,
                'user_id' => $user?->id,
            ]);
        });
        RenameSite::dispatch($rename, $backup);

        return $rename;
    }

    /**
     * 站点最近一次重命名（若有）。
     */
    public function latest(Site $site): ?SiteRename
    {
        return SiteRename::where('site_id', $site->id)->latest('id')->first();
    }

    /**
     * $rename 此刻不能撤销的原因；可以时为 null。
     */
    public function undoRefusal(SiteRename $rename, User $user): ?string
    {
        $site = $rename->site;
        if ($site === null || $rename->undoUntil() === null || $rename->undoUntil()->isPast()) {
            return __('This change can no longer be undone.');
        }
        if ($this->latest($site)?->id !== $rename->id || $site->domain !== $rename->to_domain) {
            return __('The site has changed again since then.');
        }
        if ($why = $this->refusal($user, $site)) {
            return $why;
        }
        $redirect = $this->ownRedirect($site, $rename->from_domain);
        if (! in_array($rename->from_domain, $site->aliases ?? [], true) && $redirect === null && ($taken = $this->domains->taken($rename->from_domain))) {
            return __('The old name is now used elsewhere: :taken', ['taken' => $taken]);
        }

        return null;
    }

    /**
     * 按重命名时的方式将站点迁回旧名称。
     */
    public function undo(SiteRename $rename, User $user): SiteRename|string
    {
        if ($why = $this->undoRefusal($rename, $user)) {
            return $why;
        }
        $before = $rename->before ?? [];

        return $this->start($rename->site, $rename->from_domain, (bool) ($before['had_www'] ?? false), SiteRename::OLD_NONE, false, $user, $rename);
    }

    /**
     * 执行一个已排队的重命名（由 RenameSite 调用）。
     */
    public function run(SiteRename $rename): void
    {
        $rename->update(['status' => 'running', 'started_at' => now()]);
        $site = $rename->site()->with('systemUser.customer', 'certificate', 'subdomains', 'redirects', 'wordpress', 'laravelApp')->first();
        if ($site === null || $site->domain !== $rename->from_domain) {
            $this->finish($rename, $site, __('The site no longer exists or its name changed.'));

            return;
        }
        try {
            $this->runFor($rename, $site);
        } catch (Throwable $e) {
            report($e);
            $this->finish($rename, $site->fresh(), $e instanceof AgentException ? $e->forPeople() : $e->getMessage());
        }
    }

    private function runFor(SiteRename $rename, Site $site): void
    {
        $from = $site->domain;
        $to = $rename->to_domain;
        $options = $rename->options;
        $old = $options['old'] ?? SiteRename::OLD_REDIRECT;
        $user = $rename->user ?? User::where('is_admin', true)->orderBy('id')->first();
        $notes = [];

        if ($options['backup'] ?? false) {
            $backup = $this->backups->takeSafety($site, $rename->user);
            $rename->update(['backup_id' => $backup->id]);
            if ($backup->status !== 'succeeded') {
                $error = $backup->error ?: $backup->items()->where('status', 'failed')->value('error') ?: __('The backup could not be completed.');
                $this->backups->purge($backup);
                $rename->update(['backup_id' => null]);
                $this->finish($rename, $site, __('The site could not be backed up, nothing changed: :error', ['error' => $error]));

                return;
            }
            $site->refresh()->load('systemUser.customer', 'certificate', 'subdomains', 'redirects', 'wordpress', 'laravelApp');
        }
        if ($user !== null && ($why = $this->nameRefusal($site, $to, $user))) {
            $this->finish($rename, $site, $why);

            return;
        }

        // 处于新名称下的站点，在服务器接受之前仅存在于内存中。
        $hadWww = $site->wwwPair();
        $before = [
            'domain' => $from,
            'aliases' => $site->aliases ?? [],
            'preferred_host' => $site->preferred_host,
            'certificate_id' => $site->certificate_id,
            'had_www' => $hadWww !== null,
        ];
        $aliases = array_values(array_filter($site->aliases ?? [], fn ($a) => $a !== $to && $a !== $hadWww && $a !== 'www.'.$to));
        $wwwTaker = ($options['www'] ?? false) ? $this->domains->siteFor('www.'.$to) : null;
        if ($wwwTaker !== null && $wwwTaker->id !== $site->id) {
            $notes[] = ['code' => 'www_taken', 'subject' => (string) $this->domains->taken('www.'.$to)];
        } elseif ($options['www'] ?? false) {
            $aliases[] = 'www.'.$to;
        }
        if ($old === SiteRename::OLD_ALIAS) {
            $aliases = [...$aliases, $from, ...($hadWww !== null ? [$hadWww] : [])];
        }
        $aliases = array_values(array_unique($aliases));
        $subdomains = $site->subdomains->map(function (Subdomain $s) use ($from, $to) {
            if (str_ends_with($s->name, '.'.$from)) {
                $s->name = substr($s->name, 0, -strlen($from)).$to;
            }

            return $s;
        });
        $dropRedirect = $this->ownRedirect($site, $to);
        $redirects = $site->redirects->reject(fn (SiteRedirect $r) => $r->id === $dropRedirect?->id)->values();
        $newRedirect = null;
        if ($old === SiteRename::OLD_REDIRECT) {
            $newRedirect = new SiteRedirect([
                'site_id' => $site->id,
                'kind' => SiteRedirect::DOMAIN,
                'source' => $from,
                'with_www' => $hadWww !== null && $hadWww === 'www.'.$from,
                'target' => 'https://'.$to,
                'code' => 301,
                'keep_path' => true,
            ]);
            $redirects->push($newRedirect);
        }
        $site->domain = $to;
        $site->aliases = $aliases;
        $site->setRelation('subdomains', $subdomains);
        $site->setRelation('redirects', $redirects);

        // 在任何切换之前，为新名称准备证书。
        [$certificate, $how] = $this->certificateFor($site, $from, $old, $notes);
        $site->certificate_id = $certificate?->id;
        $site->setRelation('certificate', $certificate);
        if ($newRedirect !== null && ($certificate === null || ! SiteDomains::covers($certificate->domains ?? [], $site->primaryHost()))) {
            // 新名称尚无 HTTPS 时，重定向指向 http；
            // 等到可以时，站点再将访客引导到 https。
            $newRedirect->target = 'http://'.$site->primaryHost();
        } elseif ($newRedirect !== null) {
            $newRedirect->target = 'https://'.$site->primaryHost();
        }

        try {
            $result = (array) $this->agent->call('site.rename', [
                'run' => $rename->run,
                'from' => $from,
                'site' => $site->agentSpec(),
                'hosts' => $this->hostPairs($from, $hadWww, $to, $options['www'] ?? false),
                'wordpress' => (string) ($site->wordpress?->path ?? ''),
            ], config('cpx.agent.backup_timeout'));
        } catch (AgentException $e) {
        // 服务器上什么都还没改：此前停止的服务会以旧名称
        // 重新启动，为新名称签发的证书
        // 会被丢弃。
            $fresh = Site::with('systemUser.customer', 'laravelApp')->find($site->id);
            $this->restart($fresh, $notes);
            if ($how === 'issued' && $certificate !== null) {
                DeleteCertificate::dispatch($certificate);
            }
            $rename->update(['notes' => $notes]);
            $this->finish($rename, $fresh, $e->forPeople());

            return;
        }

        // 面板采用新名称。
        DB::transaction(function () use ($site, $from, $to, $result, $subdomains, $dropRedirect, $newRedirect) {
            $site->fill([
                'status' => SiteStatus::Active,
                'last_error' => null,
                'document_root' => $result['document_root'] ?? $site->document_root,
            ])->save();
            foreach ($subdomains as $sub) {
                if ($sub->isDirty('name')) {
                    $sub->save();
                }
            }
            $dropRedirect?->delete();
            $newRedirect?->save();
            // 计划任务中指向旧目录的路径（它们通过留下的符号
            // 链接同样可以工作）。
            foreach (CronJob::withTrashed()->where('site_id', $site->id)->get() as $task) {
                $command = preg_replace('#(/web/)'.preg_quote($from, '#').'(?![A-Za-z0-9.-])#', '${1}'.$to, $task->command);
                if ($command !== $task->command) {
                    $task->update(['command' => $command]);
                }
            }
        });
        $site = Site::with('systemUser.customer', 'certificate', 'certificates', 'subdomains', 'redirects', 'laravelApp')->find($site->id);
        foreach ((array) ($result['notes'] ?? []) as $note) {
            $notes[] = ['code' => (string) ($note['code'] ?? ''), 'subject' => (string) ($note['subject'] ?? '')];
        }

        // 在该名称下运行的内容重新启动；DNS、邮件、证书。
        $this->restart($site, $notes);
        $this->dnsFor($site, $from, $old, $subdomains->pluck('name')->all(), $before['aliases'], $notes, create: $rename->undo_of_id === null);
        $this->mailFor($site, $from, $notes);
        if ($site->copy_of_id !== null) {
            // 暂存副本的 WordPress 在新名称下同样自行保留其邮件
            // 和 WP-Cron。
            try {
                app(SiteCopies::class)->applyStaging($site);
            } catch (AgentException) {
                $notes[] = ['code' => 'staging_failed', 'subject' => $to];
            }
        }
        if ($before['certificate_id'] !== null && $before['certificate_id'] !== $site->certificate_id) {
            // 旧名称的证书会保留一段时间，以防
            // 很快撤销重命名。
            $replaced = Certificate::find($before['certificate_id']);
            if ($replaced !== null) {
                DeleteCertificate::dispatch($replaced)->delay(now()->addSeconds(Certificates::UNDO_SECONDS));
            }
        }
        if ($how !== 'kept' && $how !== 'issued' && ($before['certificate_id'] !== null || Setting::get('ssl.auto', true))) {
            // 新名称的 DNS 指向此处后即获得其证书
            // （cpx:ssl-renew 每小时尝试一次）。
            $this->certificates->letsEncrypt($site, auto: true, separate: $site->certificate !== null);
            $notes[] = ['code' => 'certificate_later', 'subject' => $to];
        }

        $rename->update(['before' => $before, 'notes' => $notes]);
        $this->finish($rename, $site, null);
    }

    /**
     * 站点在新名称下使用的证书，以及它的获取方式：
     * kept（当前证书覆盖它）、reused（站点另一张证书）、
     * issued（现时获取）、kept_old（新名称尚未指向此处；当前证书
     * 继续服务保留的旧名称）或 none。
     *
     * @param  list<array{code: string, subject: string}>  $notes
     * @return array{0: Certificate|null, 1: string}
     */
    private function certificateFor(Site $site, string $from, string $old, array &$notes): array
    {
        $to = $site->domain;
        $current = $site->certificate;
        $usable = fn (?Certificate $c) => $c !== null && $c->isInstalled() && ! $c->isExpired();
        if ($usable($current) && SiteDomains::covers($current->domains ?? [], $to)) {
            return [$current, 'kept'];
        }
        $other = $site->certificates()->get()->first(fn (Certificate $c) => $c->id !== $current?->id && $usable($c) && SiteDomains::covers($c->domains ?? [], $to));
        if ($other !== null) {
            return [$other, 'reused'];
        }
        $wanted = $current !== null || Setting::get('ssl.auto', true);
        $pointing = array_values(array_filter($site->hostnames(), fn ($n) => $this->dns->check($n)['ok']));
        if ($wanted && in_array($to, $pointing, true)) {
            try {
                $issued = $this->certificates->issueNow($site, $to, $pointing);
                $notes[] = ['code' => 'certificate_issued', 'subject' => implode(', ', $pointing)];

                return [$issued, 'issued'];
            } catch (AgentException $e) {
                $notes[] = ['code' => 'certificate_failed', 'subject' => Certificates::failure($e)[0]];
            }
        }
        if ($usable($current) && $old !== SiteRename::OLD_NONE && SiteDomains::covers($current->domains ?? [], $from)) {
            return [$current, 'kept_old'];
        }

        return [null, 'none'];
    }

    /**
     * 旧主机名及其新主机名，www. 排在前面，供设置文件和
     * WordPress 使用。
     *
     * @return list<array{0: string, 1: string}>
     */
    private function hostPairs(string $from, ?string $hadWww, string $to, bool $www): array
    {
        $pairs = [];
        if ($hadWww !== null) {
            $pairs[] = [$hadWww, $www ? (str_starts_with($hadWww, 'www.') ? 'www.'.$to : $to) : $to];
        }
        $pairs[] = [$from, $to];
        usort($pairs, fn ($a, $b) => strlen($b[0]) <=> strlen($a[0]));

        return $pairs;
    }

    /**
     * 以站点名称启动队列 worker、调度器、Redis、计划任务和 SFTP
     * 账户。失败之处会被记录；站点本身仍可正常工作。
     *
     * @param  list<array{code: string, subject: string}>  $notes
     */
    private function restart(?Site $site, array &$notes): void
    {
        if ($site === null) {
            return;
        }
        $app = $site->laravelApp;
        // 以相同端口和密码在新域名下重启站点级 Redis 实例
        // （同时覆盖原来"Laravel 应用自有实例"的分支）。
        if ($site->redis_port !== null) {
            try {
                app(SiteRedis::class)->restart($site);
            } catch (AgentException $e) {
                $notes[] = ['code' => 'redis_failed', 'subject' => $e->forPeople()];
            }
        }
        if ($app !== null) {
            $app->setRelation('site', $site);
            try {
                app(Processes::class)->apply($app->load('workers', 'processes'));
                $app->update(['processes_state' => 'ok', 'processes_error' => null]);
            } catch (AgentException $e) {
                $app->update(['processes_state' => 'failed', 'processes_error' => $e->forPeople()]);
                $notes[] = ['code' => 'workers_failed', 'subject' => $e->forPeople()];
            }
        }
        if (CronJob::withTrashed()->where('site_id', $site->id)->exists()) {
            try {
                app(CronJobs::class)->apply($site);
            } catch (AgentException $e) {
                $notes[] = ['code' => 'cron_failed', 'subject' => $e->forPeople()];
            }
        }
        foreach (FtpAccount::withTrashed()->where('site_id', $site->id)->with('site', 'systemUser.customer')->get() as $account) {
            try {
                app(FtpAccounts::class)->apply($account);
            } catch (AgentException $e) {
                $notes[] = ['code' => 'ftp_failed', 'subject' => $account->name.': '.$e->forPeople()];
            }
        }
    }

    /**
     * 新名称的 DNS：其自有区域，或包含它的本机区域中的记录，
     * 与新站点相同；也包括 www. 名称和迁移过来的子域。
     * 旧名称被移除时，Cpx 在父区域中为它写入的记录也会移除；
     * 其自有区域则保留（可能存有邮件）。
     *
     * @param  list<string>  $subdomains
     * @param  list<string>  $oldAliases
     * @param  list<array{code: string, subject: string}>  $notes
     */
    private function dnsFor(Site $site, string $from, string $old, array $subdomains, array $oldAliases, array &$notes, bool $create = true): void
    {
        $zone = DnsZone::where('name', $site->domain)->first();
        $parent = $zone === null ? $this->zones->parentZone($site->domain) : null;
        $created = $zone === null && $parent === null;
        // 撤销不会在本机凭空创建旧名称从未拥有过的区域。
        if ($create || ! $created) {
            $this->zones->forSite($site);
        }
        foreach ($subdomains as $name) {
            if (str_ends_with($name, '.'.$site->domain)) {
                $this->zones->addHost($name, $site);
            }
        }
        if ($create || ! $created) {
            $notes[] = ['code' => $created ? 'dns_zone_created' : 'dns_records', 'subject' => $created ? $site->domain : ($zone ?? $parent)->name];
        }
        if ($old === SiteRename::OLD_NONE) {
            $gone = [$from, ...array_filter($oldAliases, fn ($a) => $a === 'www.'.$from)];
            foreach ($gone as $name) {
                if (! in_array($name, $site->hostnames(), true)) {
                    $this->zones->removeHost($name);
                }
            }
        }
    }

    /**
     * 邮件：未使用的邮件域（无邮箱、无转发器）迁移到新名称；
     * 正在使用的则保留在旧名称上，使地址继续
     * 收信。
     *
     * @param  list<array{code: string, subject: string}>  $notes
     */
    private function mailFor(Site $site, string $from, array &$notes): void
    {
        $mail = MailDomain::withCount('mailboxes', 'forwarders')->where('name', $from)->where('status', '!=', MailDomainStatus::Deleting)->first();
        if ($mail === null) {
            return;
        }
        if ($mail->mailboxes_count > 0 || $mail->forwarders_count > 0) {
            $notes[] = ['code' => 'mail_stays', 'subject' => $from];

            return;
        }
        $service = app(MailDomains::class);
        try {
            $service->disable($mail, purgeNow: true);
            $service->forSite($site);
            $notes[] = ['code' => 'mail_moved', 'subject' => $site->domain];
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 重命名的说明，以文字呈现，以及是否需要关注。
     *
     * @param  array{code: string, subject: string}  $note
     * @return array{0: string, 1: bool}
     */
    public static function noteText(array $note): array
    {
        $s = ['subject' => $note['subject'] ?? ''];

        return match ($note['code'] ?? '') {
            'configs' => [__('Address and folder path updated in settings files: :subject', $s), false],
            'config_cache' => [__('The Laravel configuration cache was rebuilt with the new address (:subject).', $s), false],
            'config_cache_removed' => [__('The Laravel configuration cache could not be built and was removed; the application reads .env directly (:subject).', $s), true],
            'links' => [__(':subject link now points into the new folder (e.g. the storage link).', $s), false],
            'wordpress' => [__('Addresses in the WordPress database were changed to the new name.'), false],
            'certificate_issued' => [__('A Let\'s Encrypt certificate for the new name was issued before the change: :subject', $s), false],
            'certificate_failed' => [__('A certificate for the new name could not be issued: :subject', $s), true],
            'certificate_later' => [__('Once :subject points to this server the certificate is issued automatically; until then the new name opens over http.', $s), true],
            'redis_failed' => [__('Redis could not be restarted: :subject', $s), true],
            'workers_failed' => [__('Queue workers could not be restarted: :subject', $s), true],
            'cron_failed' => [__('Scheduled tasks could not be written: :subject', $s), true],
            'ftp_failed' => [__('The SFTP account could not be updated: :subject', $s), true],
            'dns_zone_created' => [__('A DNS zone was created on this server for :subject. If the domain\'s DNS is hosted elsewhere, point its A record to this server.', $s), false],
            'dns_records' => [__('Address records were written to the :subject zone.', $s), false],
            'mail_stays' => [__('Mailboxes stayed on :subject; those addresses keep receiving mail.', $s), false],
            'mail_moved' => [__('Mail (no mailboxes) moved to the new name: :subject', $s), false],
            'www_taken' => [__('The www. name was not added: :subject', $s), true],
            'staging_failed' => [__('The staging copy\'s e-mail and WP-Cron limits could not be written for the new name; save them again on the Copy site page.'), true],
            default => [(string) ($note['subject'] ?? ''), false],
        };
    }

    /**
     * 站点自有域名中源为 $name 的重定向（若有）。
     */
    private function ownRedirect(Site $site, string $name): ?SiteRedirect
    {
        return SiteRedirect::where('site_id', $site->id)->where('kind', SiteRedirect::DOMAIN)->where('source', $name)->first();
    }

    /**
     * 记录结果；未实际执行的重命名会让站点保持原样，
     * 仍使用旧名称。
     */
    private function finish(SiteRename $rename, ?Site $site, ?string $error): void
    {
        if ($error !== null && $site !== null && $site->status === SiteStatus::Renaming) {
            $site->update(['status' => SiteStatus::Active]);
        }
        $rename->update([
            'status' => $error === null ? 'succeeded' : 'failed',
            'error' => $error,
            'finished_at' => now(),
        ]);
        if ($error === null && $rename->undo_of_id !== null) {
            SiteRename::whereKey($rename->undo_of_id)->update(['status' => 'undone']);
        }
    }
}
