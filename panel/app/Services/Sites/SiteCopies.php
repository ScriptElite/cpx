<?php

namespace App\Services\Sites;

use App\Enums\SiteStatus;
use App\Jobs\CopySite;
use App\Jobs\DeleteSite;
use App\Jobs\ProvisionSite;
use App\Models\BackupRestore;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteCopy;
use App\Models\User;
use App\Models\WordPressInstall;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\Backups;
use App\Services\Backups\Restores;
use App\Services\Customers\Quotas;
use App\Services\Databases\Databases;
use App\Services\Dns\Zones;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 复制站点：在独立名称（staging.<domain>）上创建站点的暂存副本，使用
 * 相同的账户、PHP 版本和 Web 服务器，并复制其数据库（<name>_copy，
 * 相同的数据库用户拥有相同的权限）。副本可以从正式站点更新，
 * 也可以发布回正式站点：发布前会先备份正式站点，且可在
 * Backups::SAFETY_DAYS 天内从该备份撤销；发布失败会立即撤销。
 *
 * 邮件、计划任务、FTP 账户和 Laravel 的队列 worker 不会被
 * 复制。在另行告知之前，副本会请求搜索引擎远离。在另行告知之前，
 * 副本的 WordPress 不发送邮件，也不运行 WP-Cron（agent 的暂存
 * 插件，发布时移除）。
 */
class SiteCopies
{
    /** 建议名称的第一个标签：staging.example.com。 */
    public const LABEL = 'staging';

    /** 追加到被复制数据库名称之后的后缀。 */
    public const DATABASE_SUFFIX = '_copy';

    public function __construct(
        private readonly AgentClient $agent,
        private readonly SiteDomains $domains,
        private readonly Zones $zones,
        private readonly Quotas $quotas,
        private readonly Databases $databases,
        private readonly Backups $backups,
        private readonly Restores $restores,
        private readonly SiteCache $cache,
        private readonly WordPressSites $wordpress,
    ) {}

    /**
     * $site 副本可用的空闲名称：staging.example.com，然后是
     * staging2.example.com…
     */
    public function suggestedDomain(Site $site): string
    {
        $base = str_starts_with($site->domain, 'www.') ? substr($site->domain, 4) : $site->domain;
        for ($i = 1; ; $i++) {
            $name = self::LABEL.($i > 1 ? $i : '').'.'.$base;
            if ($this->domains->taken($name) === null || $i >= 50) {
                return $name;
            }
        }
    }

    /**
     * $user 不能为 $site 创建副本的原因；可以时为 null。
     */
    public function createRefusal(User $user, Site $site): ?string
    {
        if ($site->copy_of_id !== null) {
            return __('This site is already a copy; make a new copy of its source instead.');
        }
        if ($site->preview !== null) {
            return __('Preview environments cannot be copied.');
        }
        if ($refusal = $this->siteRefusal($site)) {
            return $refusal;
        }
        if ($user->isCustomer() && ! $user->canSeeSite($site)) {
            return __('This site is not yours.');
        }

        return $this->quotaRefusal($site, $this->sourceDatabases($site)->count());
    }

    /**
     * 副本此刻无法从其正式站点刷新或发布到正式站点的原因；
     * 可以时为 null。
     */
    public function runRefusal(Site $copy, string $kind): ?string
    {
        $source = $copy->copyOf;
        if ($source === null) {
            return __('The source site no longer exists.');
        }
        foreach ([$copy, $source] as $site) {
            if ($refusal = $this->siteRefusal($site)) {
                return $refusal;
            }
        }
        if ($kind === SiteCopy::PUBLISH && $source->laravelApp !== null) {
            return __('Laravel applications go live through Git deploys or preview environments; a copy is not published over them.');
        }
        if ($kind === SiteCopy::REFRESH) {
            $missing = $this->sourceDatabases($source)->filter(fn (Database $d) => $this->copyOf($copy, $d) === null)->count();

            return $this->quotaRefusal($copy, $missing, sites: false);
        }

        return null;
    }

    /**
     * 该名称不能用于 $site 副本的原因；可以时为 null。
     */
    public function domainRefusal(Site $site, string $name, User $user): ?string
    {
        return $this->domains->nameRefusal($site, $name, $user);
    }

    /**
     * 创建副本站点，并将复制任务加入队列。
     */
    public function create(Site $source, string $domain, bool $databases, bool $noindex, ?User $user, bool $blockMail = true, bool $blockCron = true): SiteCopy
    {
        $copy = DB::transaction(function () use ($source, $domain, $noindex, $blockMail, $blockCron) {
            return $source->systemUser->sites()->create([
                'domain' => $domain,
                'aliases' => [],
                'copy_of_id' => $source->id,
                'php_version' => $source->php_version,
                'web_server' => $source->web_server,
                'web_root' => $source->web_root,
                'php_settings' => $source->php_settings,
                'denied_paths' => $source->denied_paths,
                'error_pages' => $source->error_pages,
                'nginx_directives' => $source->nginx_directives,
                'apache_directives' => $source->apache_directives,
                'waf_mode' => $source->waf_mode,
                'node_version' => $source->node_version,
                'preferred_host' => Site::PREFER_NONE,
                'noindex' => $noindex,
                'copy_blocks_mail' => $blockMail,
                'copy_blocks_cron' => $blockCron,
                'status' => SiteStatus::Provisioning,
            ]);
        });
        // 仅限本服务器托管区域中的标签；DNS 位于别处的域名
        // 需要在那边添加 A 记录。
        if ($this->zones->parentZone($domain) !== null) {
            $this->zones->forSite($copy);
        }

        return $this->queue($source, $copy, SiteCopy::CREATE, $databases ? SiteCopy::PARTS : ['files'], $user);
    }

    /**
     * 将副本从正式站点更新，或将其发布到正式站点的任务加入队列。
     *
     * @param  list<string>  $parts
     */
    public function start(Site $copy, string $kind, array $parts, ?User $user): SiteCopy
    {
        return $this->queue($copy->copyOf, $copy, $kind, $parts, $user);
    }

    /**
     * @param  list<string>  $parts
     */
    private function queue(Site $source, Site $copy, string $kind, array $parts, ?User $user): SiteCopy
    {
        $run = SiteCopy::create([
            'source_id' => $source->id,
            'site_id' => $copy->id,
            'domain' => $copy->domain,
            'kind' => $kind,
            'parts' => array_values(array_intersect(SiteCopy::PARTS, $parts)),
            'run' => 'copy-'.Str::lower(Str::random(12)),
            'status' => 'queued',
            'user_id' => $user?->id,
        ]);
        CopySite::dispatch($run);

        return $run;
    }

    /**
     * 撤销一次发布：正式站点的文件和数据库从发布前所做的备份
     * 恢复。不能撤销时返回原因文本。
     */
    public function undo(SiteCopy $run, ?User $user): SiteCopy|string
    {
        if ($run->kind !== SiteCopy::PUBLISH || $run->status !== 'succeeded' || ! $this->undoable($run)) {
            return __('This publish can no longer be undone.');
        }
        $item = $run->backup->items()->where('site_id', $run->source_id)->where('status', 'succeeded')->first();
        if ($item === null) {
            return __('The backup taken before the publish was not found.');
        }
        $restore = $this->restores->start($item, $this->restoreParts($run->parts), false, $user);
        if (is_string($restore)) {
            return $restore;
        }
        $run->update(['status' => 'undone', 'restore_id' => $restore->id]);

        return $run;
    }

    /**
     * 发布前所做的备份是否仍然存在。
     */
    public function undoable(SiteCopy $run): bool
    {
        $backup = $run->backup;

        return $backup !== null && $backup->isUsable()
            && ($this->backups->expiresAt($backup) === null || $this->backups->expiresAt($backup)->isFuture());
    }

    /**
     * 执行一个已排队的复制任务（由 CopySite 调用）。
     */
    public function run(SiteCopy $run): void
    {
        $run->update(['status' => 'running', 'started_at' => now()]);
        $copy = $run->site()->with('systemUser')->first();
        $source = $run->source()->with('systemUser')->first();
        if ($copy === null || $source === null) {
            $this->finish($run, __('The site no longer exists.'));

            return;
        }
        try {
            match ($run->kind) {
                SiteCopy::CREATE => $this->runCreate($run, $source, $copy),
                SiteCopy::REFRESH => $this->runRefresh($run, $source, $copy),
                default => $this->runPublish($run, $source, $copy),
            };
        } catch (AgentException $e) {
            $this->failed($run, $source, $copy, $e->forPeople());
        } catch (RuntimeException $e) {
            $this->failed($run, $source, $copy, $e->getMessage());
        }
    }

    private function runCreate(SiteCopy $run, Site $source, Site $copy): void
    {
        ProvisionSite::dispatchSync($copy);
        $copy->refresh()->load('systemUser');
        if ($copy->status !== SiteStatus::Active) {
            throw new RuntimeException(__('The copy site could not be created: :last_error', ['last_error' => $copy->last_error]));
        }
        $pairs = in_array('databases', $run->parts, true) ? $this->copyDatabases($source, $copy) : [];
        $result = $this->copy($run, $source, $copy, true, $pairs, $this->hostsInto($source, $copy), $copy->noindex ? '0' : '', self::staging($copy));
        // 副本的 WordPress 与其来源采用同样的管理方式。
        $install = $source->wordpress;
        if ($install !== null && $install->status === WordPressInstall::ACTIVE) {
            $this->wordpress->adopt($copy, $install->path);
        }
        $this->finish($run, null, $result);
    }

    private function runRefresh(SiteCopy $run, Site $source, Site $copy): void
    {
        $pairs = in_array('databases', $run->parts, true) ? $this->copyDatabases($source, $copy) : [];
        $result = $this->copy($run, $source, $copy, in_array('files', $run->parts, true), $pairs, $this->hostsInto($source, $copy), $copy->noindex ? '0' : '', self::staging($copy));
        $this->cache->purgeQuietly($copy);
        $this->finish($run, null, $result);
    }

    private function runPublish(SiteCopy $run, Site $source, Site $copy): void
    {
        $backup = $this->backups->takeSafety($source, $run->user);
        $run->update(['backup_id' => $backup->id]);
        if ($backup->status !== 'succeeded') {
            $error = $backup->error ?: $backup->items()->where('status', 'failed')->value('error') ?: __('The backup could not be completed.');
            $this->backups->purge($backup);
            $run->update(['backup_id' => null]);
            $this->finish($run, __('The live site could not be backed up, nothing was published: :error', ['error' => $error]));

            return;
        }
        $pairs = [];
        if (in_array('databases', $run->parts, true)) {
            foreach (Database::where('site_id', $copy->id)->whereNotNull('copy_of_id')->orderBy('id')->get() as $database) {
                $live = Database::where('id', $database->copy_of_id)->where('site_id', $source->id)->first();
                if ($live !== null && $live->server === $database->server) {
                    $pairs[] = ['server' => $database->server, 'from' => $database->name, 'to' => $live->name];
                }
            }
        }
        // 正式站点保留其对搜索引擎所做的声明，并发送
        // 邮件（不使用暂存插件）。
        $result = $this->copy($run, $copy, $source, in_array('files', $run->parts, true), $pairs, $this->hostsBack($copy, $source), 'keep', null);
        $this->cache->purgeQuietly($source);
        $this->finish($run, null, $result);
    }

    /**
     * 请求 agent 将 $from 复制到 $to。
     *
     * @param  list<array{server: string, from: string, to: string}>  $databases
     * @param  list<array{0: string, 1: string}>  $hosts
     * @param  array{mail: bool, cron: bool}|null  $staging
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    private function copy(SiteCopy $run, Site $from, Site $to, bool $files, array $databases, array $hosts, string $public, ?array $staging): array
    {
        if (! $files && $databases === []) {
            throw new RuntimeException(__('Nothing to copy: the copy has no databases matching its source\'s.'));
        }
        $wordpress = ($from->wordpress ?? $to->wordpress)?->path;

        return (array) $this->agent->call('site.copy', [
            'run' => $run->run,
            'from' => ['domain' => $from->domain, 'user' => $from->systemUser->name, 'php_version' => $from->php_version],
            'to' => ['domain' => $to->domain, 'user' => $to->systemUser->name, 'php_version' => $to->php_version],
            'files' => $files,
            'databases' => $databases,
            'hosts' => $hosts,
            'wordpress' => (string) $wordpress,
            'public' => $public,
            'staging' => $staging,
        ], config('cpx.agent.backup_timeout'));
    }

    /**
     * 副本的 WordPress 自行保留的设置，即 agent 所采用的那部分。
     *
     * @return array{mail: bool, cron: bool}
     */
    public static function staging(Site $copy): array
    {
        return ['mail' => (bool) ($copy->copy_blocks_mail ?? true), 'cron' => (bool) ($copy->copy_blocks_cron ?? true)];
    }

    /**
     * 开启或关闭副本 WordPress 的邮件与 WP-Cron；
     * 暂存插件会立即随之更新。
     *
     * @throws AgentException 设置会保持原样
     */
    public function setStaging(Site $copy, bool $blockMail, bool $blockCron): void
    {
        $before = $copy->only('copy_blocks_mail', 'copy_blocks_cron');
        $copy->update(['copy_blocks_mail' => $blockMail, 'copy_blocks_cron' => $blockCron]);
        try {
            $this->applyStaging($copy);
        } catch (AgentException $e) {
            $copy->update($before);

            throw $e;
        }
    }

    /**
     * 使副本的暂存插件与其设置保持一致（在设置变更或
     * 更名之后）。
     *
     * @throws AgentException
     */
    public function applyStaging(Site $copy): void
    {
        $install = $copy->wordpress()->first();
        if ($copy->copy_of_id === null || $install === null || $install->status !== WordPressInstall::ACTIVE) {
            return;
        }
        $this->agent->call('wordpress.staging', $install->target() + ['staging' => self::staging($copy)]);
    }

    /**
     * 为正式站点的每个数据库在副本中创建对应数据库（尚不存在的）；
     * 返回需要加载的数据库对。
     *
     * @return list<array{server: string, from: string, to: string}>
     *
     * @throws AgentException
     */
    private function copyDatabases(Site $source, Site $copy): array
    {
        $pairs = [];
        foreach ($this->sourceDatabases($source) as $database) {
            $counterpart = $this->copyOf($copy, $database);
            if ($counterpart === null) {
                $grants = $database->users->mapWithKeys(fn ($u) => [$u->id => $u->pivot->access])->all();
                $counterpart = $this->databases->create($copy, $database->server, $this->databaseName($database), null, null, 'all', $grants);
                $counterpart->update(['copy_of_id' => $database->id]);
            }
            $pairs[] = ['server' => $database->server, 'from' => $database->name, 'to' => $counterpart->name];
        }

        return $pairs;
    }

    /**
     * @return Collection<int, Database>
     */
    private function sourceDatabases(Site $source)
    {
        return Database::where('site_id', $source->id)->with('users')->orderBy('id')->get();
    }

    private function copyOf(Site $copy, Database $database): ?Database
    {
        return Database::where('site_id', $copy->id)->where('copy_of_id', $database->id)->first();
    }

    /**
     * $database 副本可用的空闲名称：shop_wp_copy、shop_wp_copy2…
     */
    public function databaseName(Database $database): string
    {
        for ($i = 1; ; $i++) {
            $suffix = self::DATABASE_SUFFIX.($i > 1 ? $i : '');
            $name = substr($database->name, 0, Databases::MAX_DATABASE - strlen($suffix)).$suffix;
            if (Database::withTrashed()->where('server', $database->server)->where('name', $name)->doesntExist()) {
                return $name;
            }
        }
    }

    /**
     * 正式站点的名称与副本的名称，用于设置文件和 WordPress 中的地址：
     * www. 排在前面，以免其变成 www.staging。
     *
     * @return list<array{0: string, 1: string}>
     */
    private function hostsInto(Site $source, Site $copy): array
    {
        $names = array_filter([$source->wwwPair(), $source->domain]);
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));

        return array_map(fn ($name) => [$name, $copy->domain], $names);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function hostsBack(Site $copy, Site $source): array
    {
        return [[$copy->domain, $source->primaryHost()]];
    }

    /**
     * 一次失败的运行：正在创建的副本会连同其数据库一起移除；
     * 发布会从发布前所做的备份撤销。
     */
    private function failed(SiteCopy $run, Site $source, Site $copy, string $error): void
    {
        if ($run->kind === SiteCopy::CREATE) {
            $copy->update(['status' => SiteStatus::Deleting]);
            DeleteSite::dispatchSync($copy, false, false, true, true);
            $this->finish($run->fresh(), $error);

            return;
        }
        if ($run->kind === SiteCopy::PUBLISH && $run->fresh()->backup_id !== null) {
            $item = $run->backup->items()->where('site_id', $source->id)->where('status', 'succeeded')->first();
            $restore = $item !== null ? $this->restores->start($item, $this->restoreParts($run->parts), false, $run->user, queue: false) : __('The backup was not found.');
            if ($restore instanceof BackupRestore) {
                $this->restores->run($restore);
                $restore->refresh();
            }
            $undone = $restore instanceof BackupRestore && $restore->status === 'succeeded';
            $run->update(['restore_id' => $restore instanceof BackupRestore ? $restore->id : null]);
            $error = $undone
                ? __(':error The live site was put back as it was before the publish.', ['error' => $error])
                : __(':error The live site could not be put back; restore the backup taken before the publish from the Backups page.', ['error' => $error]);
        }
        $this->finish($run, $error);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function finish(SiteCopy $run, ?string $error, array $result = []): void
    {
        $run->update([
            'status' => $error === null ? 'succeeded' : 'failed',
            'error' => $error,
            'notes' => $result['notes'] ?? null,
            'finished_at' => now(),
        ]);
    }

    /**
     * 复制各部分的恢复部分。
     *
     * @param  list<string>  $parts
     * @return list<string>
     */
    private function restoreParts(array $parts): array
    {
        return array_values(array_intersect(['files', 'databases'], $parts));
    }

    private function siteRefusal(Site $site): ?string
    {
        if ($site->status !== SiteStatus::Active) {
            return __(':domain is not ready right now; try again in a moment.', ['domain' => $site->domain]);
        }
        if ($site->isSuspended()) {
            return $site->suspendedBySite() ? __('The site is suspended.') : __('The account is suspended.');
        }
        $busy = SiteCopy::where(fn ($q) => $q->where('source_id', $site->copy_of_id ?? $site->id)->orWhere('site_id', $site->id))
            ->whereIn('status', ['queued', 'running'])->exists();
        if ($busy) {
            return __('A copy is running for this site; wait for it to finish.');
        }

        return null;
    }

    /**
     * 所有者的套餐为何没有空间再容纳一个站点和 $databases 个数据库；
     * 有空间时为 null。
     */
    private function quotaRefusal(Site $site, int $databases, bool $sites = true): ?string
    {
        $customer = $site->customer();
        if ($customer === null) {
            return null;
        }
        if ($sites && ($refusal = $this->quotas->refusal($customer, 'sites')) !== null) {
            return $refusal;
        }
        if ($databases === 0) {
            return null;
        }
        if (($refusal = $this->quotas->refusal($customer, 'databases')) !== null) {
            return $refusal;
        }
        $report = $this->quotas->report($customer)['databases'];
        if ($report['limit'] !== null && $report['limit'] < $report['used'] + $databases) {
            return __('The copy needs :count more databases; the package\'s database limit does not allow it (:text).', ['count' => $databases, 'text' => $report['text']]);
        }

        return null;
    }
}
