<?php

namespace App\Services\Backups;

use App\Enums\SiteStatus;
use App\Jobs\PurgeBackup;
use App\Jobs\RunBackup;
use App\Models\Backup;
use App\Models\BackupItem;
use App\Models\BackupRestore;
use App\Models\BackupTarget;
use App\Models\Database;
use App\Models\MailDomain;
use App\Models\PanelUpdate;
use App\Models\Site;
use App\Models\SiteMigration;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Customers\Quotas;
use App\Support\Bytes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * 备份：由 agent 执行的整机备份和站点备份，位于本服务器磁盘和
 * 远程目标上，按计划（完整与增量，带保留策略）或按需执行；删除
 * 后可撤销。
 *
 * 整机备份由每个站点一个归档加面板一个归档组成。
 * 计划备份形成链：增量归档保存自上一次计划备份中同一站点归档以来
 * 发生的变化，一直追溯到完整备份，还原时会解包整条链。
 */
class Backups
{
    /** 已删除的备份仍可恢复的分钟数。 */
    public const UNDO_MINUTES = 10;

    /** 还原前所做备份的保留天数。 */
    public const SAFETY_DAYS = 7;

    /** 仅存于远程的备份被取到本服务器后，在此保留的小时数。 */
    public const CACHE_HOURS = 24;

    /** 失败的备份仍保留在列表中的天数。 */
    public const FAILED_DAYS = 30;

    public const BUSY = 'Another backup or restore is running. Try again when it finishes.';

    public const UPDATING = 'Cpx is updating. Try again when it finishes.';

    /** 更新前所做面板备份的保留天数。 */
    public const UPDATE_DAYS = 30;

    /**
     * 面板为自己执行的站点备份，用于还原前和删除前：仅在本服务器上，
     * 不经过队列和套餐。
     */
    public const LOCAL_TRIGGERS = ['safety', 'delete'];

    /** 备份磁盘上除归档本身之外保留的空闲空间。 */
    public const DELETE_MARGIN = 1 << 30;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly BackupSettings $settings,
        private readonly SiteSnapshot $snapshot,
        private readonly PanelDump $panel,
    ) {}

    /**
     * 当备份、还原或从另一面板迁移仍在排队或运行时为 true；
     * agent 一次只执行一个。
     */
    public function busy(): bool
    {
        return Backup::whereIn('status', ['queued', 'running'])->exists()
            || BackupRestore::whereIn('status', ['queued', 'running'])->exists()
            || SiteMigration::whereIn('status', SiteMigration::RUNNING)->exists();
    }

    /**
     * 需要关注的事项，最新的在前，用于菜单和仪表盘：最近一次整机备份
     * 失败或只完成一半、计划卡住、目标测试失败。
     *
     * @return list<array{text: string, level: string}>
     */
    public function problems(): array
    {
        $out = [];
        $last = Backup::with('items')->where('scope', 'server')->whereIn('status', ['succeeded', 'partial', 'failed'])->latest('id')->first();
        if ($last?->status === 'failed') {
            $out[] = ['text' => __('The last server backup failed: :error', ['error' => Str::limit((string) $last->error, 120)]), 'level' => 'crit'];
        } elseif ($last?->status === 'partial') {
            $failed = $last->items->where('status', 'failed');
            $out[] = ['text' => $failed->isNotEmpty()
                ? __(':count archive could not be taken in the last server backup: :join|:count archives could not be taken in the last server backup: :join', ['count' => $failed->count(), 'join' => $failed->pluck('name')->take(3)->join(', ')])
                : Str::limit((string) $last->error, 140), 'level' => 'warn'];
        }
        $s = $this->settings->schedule();
        $slot = $this->settings->lastSlot(now());
        if ($s['enabled'] && $slot !== null && $slot->lt(now()->subHours(3))) {
            $taken = Backup::where('scope', 'server')->where('trigger', 'scheduled')->where('created_at', '>=', $slot->copy()->subMinutes(5))->exists();
            if (! $taken && Site::where('created_at', '<', $slot)->exists()) {
                $out[] = ['text' => __('The :format scheduled backup did not start; are the panel\'s scheduler and the "backups" queue running?', ['format' => $slot->copy()->timezone(config('cpx.timezone'))->format('d.m H:i')]), 'level' => 'warn'];
            }
        }
        if (($queued = Backup::where('status', 'queued')->oldest('id')->first()) !== null && $queued->created_at->lt(now()->subMinutes(10))) {
            $out[] = ['text' => __('A backup has been waiting in the queue for 10 minutes; is "php artisan queue:work backups --queue=backups" running?'), 'level' => 'warn'];
        }
        foreach (BackupTarget::where('status', 'failed')->get() as $t) {
            $out[] = ['text' => __('The :name destination cannot be reached: :last_error', ['name' => $t->name, 'last_error' => Str::limit((string) $t->last_error, 100)]), 'level' => 'warn'];
        }

        return $out;
    }

    /**
     * 排队执行整机备份。无法启动时以文本返回原因。
     */
    public function startServer(?User $user, string $trigger = 'manual'): Backup|string
    {
        if ($this->busy()) {
            return __(self::BUSY);
        }
        if (PanelUpdate::running()->exists()) {
            return __(self::UPDATING);
        }
        $type = 'full';
        $base = null;
        if ($trigger === 'scheduled') {
            [$type, $base] = $this->scheduledType(now());
        }
        $backup = $this->record('server', $trigger, $user, null, $type, $base, $this->settings->target());
        foreach ($this->serverSites() as $site) {
            $backup->items()->create(['name' => $site->domain, 'site_id' => $site->id, 'customer_id' => $site->systemUser->customer_id, 'status' => 'pending']);
        }
        $backup->items()->create(['name' => 'panel', 'status' => 'pending']);
        RunBackup::dispatch($backup);

        return $backup;
    }

    /**
     * 排队执行单个站点的备份。客户在其套餐范围内备份；面板自己的
     * 备份（还原前或删除前）留在本服务器，由调用方执行。
     */
    public function startSite(Site $site, ?User $user, string $trigger = 'manual'): Backup|string
    {
        $local = in_array($trigger, self::LOCAL_TRIGGERS, true);
        if (! $local) {
            if ($this->busy()) {
                return __(self::BUSY);
            }
            if (PanelUpdate::running()->exists()) {
                return __(self::UPDATING);
            }
            if (($refusal = $this->refusal($user, $site)) !== null) {
                return $refusal;
            }
        }
        $site->loadMissing('systemUser.customer');
        $customer = $user?->isCustomer() ? $user->customer : null;
        $backup = $this->record('site', $trigger, $user, $customer, 'full', null, $local ? null : $this->settings->target());
        $backup->items()->create(['name' => $site->domain, 'site_id' => $site->id, 'customer_id' => $site->systemUser->customer_id, 'status' => 'pending']);
        if (! $local) {
            RunBackup::dispatch($backup);
        }
        Quotas::forget();

        return $backup;
    }

    /**
     * $user 现在不能备份 $site 的原因，或 null。
     */
    public function refusal(?User $user, Site $site): ?string
    {
        if ($site->status === SiteStatus::Deleting || $site->provisioned_at === null) {
            return __('The site is not ready yet.');
        }
        if ($user === null || $user->is_admin) {
            return null;
        }
        if (! $user->allows('backups')) {
            return __('Your plan does not include backups.');
        }

        return app(Quotas::class)->refusal($user->customer, 'backups');
    }

    /**
     * 整机备份所包含的站点：所有在服务中、其客户套餐包含备份
     * 且未被排除的站点。
     *
     * @return Collection<int, Site>
     */
    public function serverSites(): Collection
    {
        $skip = $this->settings->schedule()['skip_sites'];

        return Site::with('systemUser.customer.package')
            ->whereNotNull('provisioned_at')
            ->where('status', '!=', SiteStatus::Deleting)
            ->whereDoesntHave('preview')
            ->whereNotIn('domain', $skip)
            ->orderBy('domain')
            ->get()
            ->filter(fn (Site $s) => $s->customer()?->package === null || $s->customer()->package->allows('backups'))
            ->values();
    }

    /**
     * 立即执行备份并记录结果（由 RunBackup 调用）。
     */
    public function take(Backup $backup): void
    {
        $backup->update(['status' => 'running', 'started_at' => now()]);
        $items = $backup->items()->with('site.systemUser')->get();
        $warnings = [];
        $specs = [];
        $homes = [];
        foreach ($items as $item) {
            if ($item->isPanel()) {
                $panel = $this->panel->upload();
                $warnings['panel'] = $panel['warnings'];
                $specs[] = ['name' => 'panel', 'uploads' => (object) $panel['uploads']];

                continue;
            }
            $site = $item->site;
            if ($site === null || $site->systemUser === null) {
                $item->update(['status' => 'failed', 'error' => __('The site was deleted before the backup was taken.')]);

                continue;
            }
            // 该账号的其他文件只随其第一个站点备份一次。
            $home = ! isset($homes[$site->system_user_id]) && ($backup->scope === 'server' || $site->systemUser->sites()->orderBy('domain')->value('id') === $site->id);
            $homes[$site->system_user_id] = true;
            $spec = $this->snapshot->item($site, $home);
            $item->update(['meta' => $spec['meta']]);
            $specs[] = $spec;
        }
        if ($specs === []) {
            $this->fail($backup, __('Nothing is left to back up.'));

            return;
        }
        $target = $backup->target;
        $call = [
            'key' => $backup->key,
            'run' => $backup->run,
            // 对 agent 而言，面板备份就是只包含面板的整机备份。
            'scope' => $backup->scope === 'panel' ? 'server' : $backup->scope,
            'server' => BackupTarget::serverName(),
            'incremental' => $backup->type === 'incremental',
            'chain' => $this->chained($backup),
            'base' => (string) $backup->base?->key,
            'items' => $specs,
            'keep_local' => $target === null || (bool) $this->settings->schedule()['keep_local'],
            'exclude' => array_values($this->settings->schedule()['exclude']),
        ];
        if ($target !== null) {
            $call['target'] = $target->agentSpec($backup->remote_prefix);
            if ($backup->encrypted) {
                $call['passphrase'] = $backup->passphrase;
            }
        }
        try {
            $result = $this->agent->call('backup.create', $call, $backup->scope === 'server' ? config('cpx.agent.server_backup_timeout') : config('cpx.agent.backup_timeout'));
        } catch (AgentException $e) {
            $this->fail($backup, $e instanceof AgentUnavailableException ? __('The server agent could not be reached.') : ($e->reason ?: $e->getMessage()));

            return;
        }
        $failed = 0;
        foreach ((array) ($result['items'] ?? []) as $r) {
            $item = $items->firstWhere('name', $r['name'] ?? '');
            if ($item === null) {
                continue;
            }
            $error = ($r['error'] ?? '') ?: null;
            $failed += $error !== null ? 1 : 0;
            $item->update([
                'status' => $error === null ? 'succeeded' : 'failed',
                'error' => $error,
                'size' => (int) ($r['size'] ?? 0),
                'parts' => (array) ($r['parts'] ?? []),
                'incremental' => array_values((array) ($r['incremental'] ?? [])),
                'skipped' => (array) ($r['skipped'] ?? []),
                'warnings' => array_values(array_merge((array) ($r['warnings'] ?? []), $warnings[$item->name] ?? [])),
            ]);
        }
        $backup->items()->where('status', 'pending')->update(['status' => 'failed', 'error' => __('The agent did not take this archive.')]);
        $remoteError = ($result['remote_error'] ?? '') ?: null;
        $backup->update([
            'status' => ($failed > 0 || $remoteError !== null || $backup->items()->where('status', 'failed')->exists()) ? 'partial' : 'succeeded',
            'size' => (int) ($result['size'] ?? 0),
            'seconds' => (int) ($result['seconds'] ?? 0),
            'local' => (bool) ($result['local'] ?? true),
            'remote' => (bool) ($result['remote'] ?? false),
            'encrypted' => (bool) ($result['encrypted'] ?? false),
            'error' => $remoteError !== null ? __('Could not send to the remote destination; the backup was kept on this server: :remote_error', ['remote_error' => $remoteError]) : null,
            'finished_at' => now(),
        ]);
        if ($backup->trigger === 'scheduled') {
            $this->prune();
        }
        Quotas::forget();
    }

    /**
     * 把任务中途停止（失败，或其 worker 被停止）的备份记录为
     * 失败。
     */
    public function abandon(Backup $backup, ?string $error = null): void
    {
        $backup->items()->where('status', 'pending')->update(['status' => 'failed', 'error' => __('The backup was interrupted.')]);
        $backup->update(['status' => 'failed', 'error' => $error ?? __('The backup was interrupted.'), 'finished_at' => now()]);
    }

    /**
     * 立即在本服务器上仅备份面板（其数据库、设置和 agent 的状态），
     * 用于 Cpx 自我更新之前；返回该备份。
     */
    public function takePanel(?User $user): Backup
    {
        $backup = $this->record('panel', 'update', $user, null, 'full', null, null);
        $backup->items()->create(['name' => 'panel', 'status' => 'pending']);
        $this->take($backup);

        return $backup->refresh();
    }

    /**
     * 立即执行一次站点备份，供还原的撤销使用；返回该备份。
     */
    public function takeSafety(Site $site, ?User $user): Backup
    {
        $backup = $this->startSite($site, $user, 'safety');
        $this->take($backup);

        return $backup->refresh();
    }

    /**
     * 在站点被删除之前立即执行一次站点备份，以便可从备份页面
     * 撤销删除；返回该备份。
     */
    public function takeBeforeDelete(Site $site, ?User $user): Backup
    {
        $backup = $this->startSite($site, $user, 'delete');
        $this->take($backup);

        return $backup->refresh();
    }

    /**
     * 删除 $site 前的备份在本服务器磁盘上放不下的原因，或 null。
     * 站点的文件、数据库和邮件会不时测量；归档是压缩的，因此这里
     * 偏保守。agent 无法判断时也返回 null。
     */
    public function noRoomBeforeDelete(Site $site): ?string
    {
        $free = $this->status()['free'] ?? null;
        if ($free === null) {
            return null;
        }
        $need = $this->siteBytes($site);
        if ($free >= $need + self::DELETE_MARGIN) {
            return null;
        }

        return __('There is not enough free space on the server for the backup (about :need needed, :free free).', [
            'need' => Bytes::format($need + self::DELETE_MARGIN),
            'free' => Bytes::format((int) $free),
        ]);
    }

    /**
     * 当站点的系统账号已不在本服务器上时为 true（迁移中途停止，
     * 或在账号消失后删除被中断）：此时其备份包含除文件之外的所有内容。
     * agent 无法判断时为 false。
     */
    public function accountGone(Site $site): bool
    {
        try {
            return ($this->agent->call('site.account.status', ['user' => $site->systemUser->name])['exists'] ?? true) === false;
        } catch (AgentException) {
            return false;
        }
    }

    /**
     * 站点文件、数据库和邮件的已测量大小。
     */
    public function siteBytes(Site $site): int
    {
        $mail = MailDomain::where('name', $site->domain)->first();

        return (int) $site->disk_bytes
            + (int) Database::where('site_id', $site->id)->sum('size_bytes')
            + ($mail ? (int) $mail->mailboxes()->sum('usage_bytes') : 0);
    }

    /**
     * 删除前所做备份的过期时间，其他备份为 null。
     */
    public function expiresAt(Backup $backup): ?Carbon
    {
        if ($backup->trigger !== 'delete') {
            return null;
        }

        return $backup->created_at->copy()->addDays(max(1, (int) $this->settings->schedule()['delete_days']));
    }

    /**
     * 当该备份会推进增量链时为 true：仅限计划的整机备份，
     * 这样手动备份永远不会破坏该链。
     */
    public function chained(Backup $backup): bool
    {
        return $backup->scope === 'server' && $backup->trigger === 'scheduled';
    }

    /**
     * $now 时的计划备份是完整还是增量，以及增量所延续的
     * 备份。
     *
     * @return array{0: string, 1: ?Backup}
     */
    public function scheduledType(Carbon $now): array
    {
        $previous = Backup::where('scope', 'server')->where('trigger', 'scheduled')->usable()->latest('id')->first();
        $slot = $this->settings->lastSlot($now) ?? $now;
        if ($previous === null || $this->settings->fullOn($slot)) {
            return ['full', null];
        }

        return ['incremental', $previous];
    }

    /**
     * 当计划备份在 $now 到期时为 true（且尚未针对该时间
     * 执行过备份）。
     */
    public function due(Carbon $now): bool
    {
        if (! $this->settings->schedule()['enabled']) {
            return false;
        }
        $slot = $this->settings->lastSlot($now);
        if ($slot === null) {
            return false;
        }

        return Backup::where('scope', 'server')->where('trigger', 'scheduled')->where('created_at', '>=', $slot)->doesntExist();
    }

    /**
     * 还原 $item 所要解包的归档，最旧的在前：追溯到增量所延续的
     * 同站点完整归档。链的某部分缺失时以文本返回原因。
     *
     * @return list<BackupItem>|string
     */
    public function chain(BackupItem $item): array|string
    {
        $chain = [$item];
        $current = $item;
        $item->loadMissing('backup');
        while ($current->isIncremental()) {
            $previous = BackupItem::with('backup')
                ->where('name', $item->name)
                ->where('status', 'succeeded')
                ->where('backup_id', '<', $current->backup_id)
                // 自身的计划备份，或从同一台其他服务器
                // 引入的备份。
                ->whereHas('backup', fn ($q) => $q->where('scope', 'server')->whereIn('status', ['succeeded', 'partial', 'deleted'])
                    ->when($item->backup->trigger === 'import',
                        fn ($q) => $q->where('trigger', 'import')->where('source_host', $item->backup->source_host)->where('remote_prefix', $item->backup->remote_prefix),
                        fn ($q) => $q->where('trigger', 'scheduled')))
                ->orderByDesc('backup_id')
                ->first();
            if ($previous === null || ! in_array($previous->backup->status, ['succeeded', 'partial'], true)) {
                return __('The previous backup this incremental backup depends on no longer exists; it cannot be restored.');
            }
            array_unshift($chain, $previous);
            $current = $previous;
            if (count($chain) > 400) {
                return __('The backup chain is too long.');
            }
        }

        return $chain;
    }

    /**
     * 以 agent 的还原和获取操作所采用的形式表示的归档。
     *
     * @return array<string, mixed>
     */
    public function chainRef(BackupItem $item): array
    {
        $backup = $item->backup;
        $ref = ['key' => $backup->key, 'name' => $item->name];
        if ($backup->remote && $backup->target !== null) {
            $ref['target'] = $backup->target->agentSpec($backup->remote_prefix);
        }

        return $ref;
    }

    /**
     * 从 $backup 延续并随之一起处理的备份：那些归档需要它的
     * 后续计划备份。
     *
     * @return Collection<int, Backup>
     */
    public function dependents(Backup $backup): Collection
    {
        if (! $this->chained($backup)) {
            return collect();
        }
        $later = Backup::with('items')->where('scope', 'server')->where('trigger', 'scheduled')->usable()
            ->where('id', '>', $backup->id)->orderBy('id')->limit(400)->get();

        return $later->filter(function (Backup $b) use ($backup) {
            foreach ($b->items as $item) {
                if (! $item->isIncremental()) {
                    continue;
                }
                $chain = $this->chain($item);
                if (is_array($chain) && collect($chain)->contains(fn (BackupItem $i) => $i->backup_id === $backup->id)) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    /**
     * 隐藏一个备份（以及从它延续的那些），并在撤销过期后从
     * 服务器和目标上移除它们。返回被隐藏的 id。
     *
     * @return list<int>
     */
    public function delete(Backup $backup): array
    {
        $all = collect([$backup])->merge($this->dependents($backup));
        foreach ($all as $b) {
            $b->update(['status' => 'deleted']);
            PurgeBackup::dispatch($b)->delay(now()->addMinutes(self::UNDO_MINUTES));
        }
        Quotas::forget();

        return $all->pluck('id')->all();
    }

    /**
     * @param  list<int>  $ids
     */
    public function undoDelete(array $ids): int
    {
        $n = 0;
        foreach (Backup::whereIn('id', $ids)->where('status', 'deleted')->get() as $b) {
            $failed = $b->items()->where('status', 'failed')->exists();
            $b->update(['status' => ($failed || $b->error) ? 'partial' : 'succeeded']);
            $n++;
        }
        Quotas::forget();

        return $n;
    }

    /**
     * 立即从服务器、目标和面板中移除一个备份。
     */
    public function purge(Backup $backup): void
    {
        $spec = ['key' => $backup->key, 'local' => true];
        if ($backup->remote && $backup->target !== null) {
            $spec['target'] = $backup->target->agentSpec($backup->remote_prefix);
        }
        try {
            $this->agent->call('backup.delete', $spec, config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            // 保留并标记为失败，而不是留下无人看到的文件。
            $backup->update(['status' => 'failed', 'error' => 'Could not delete: '.($e->reason ?: $e->getMessage())]);

            return;
        }
        $backup->delete();
        Quotas::forget();
    }

    /**
     * 保留策略：最近 keep_daily 天、keep_weekly 周和 keep_monthly 个月中
     * 各自最新的计划备份会保留，连同它们所延续的归档；更旧的会被移除。
     * 还原前所做的备份在 SAFETY_DAYS 后移除，站点删除前所做的在
     * 计划中设定的天数后移除，失败的在 FAILED_DAYS 后移除。
     * 手动备份会一直保留直到被删除。
     */
    public function prune(): void
    {
        $s = $this->settings->schedule();
        $scheduled = Backup::with('items')->where('scope', 'server')->where('trigger', 'scheduled')->usable()->orderByDesc('created_at')->get();
        $keep = [];
        $seen = ['d' => [], 'w' => [], 'm' => []];
        foreach ($scheduled as $b) {
            foreach (['d' => ['Y-m-d', 'keep_daily'], 'w' => ['o-W', 'keep_weekly'], 'm' => ['Y-m', 'keep_monthly']] as $k => [$format, $setting]) {
                $period = $b->created_at->format($format);
                if (! in_array($period, $seen[$k], true) && count($seen[$k]) < max(0, (int) $s[$setting])) {
                    $seen[$k][] = $period;
                    $keep[$b->id] = true;
                }
            }
        }
        // 最新的一个始终保留。
        if ($scheduled->isNotEmpty()) {
            $keep[$scheduled->first()->id] = true;
        }
        // 以及所保留的那些备份所延续的全部内容。
        foreach ($scheduled->whereIn('id', array_keys($keep)) as $b) {
            foreach ($b->items as $item) {
                if ($item->isIncremental() && is_array($chain = $this->chain($item))) {
                    foreach ($chain as $link) {
                        $keep[$link->backup_id] = true;
                    }
                }
            }
        }
        foreach ($scheduled->reject(fn (Backup $b) => isset($keep[$b->id])) as $b) {
            $this->purge($b);
        }
        foreach (Backup::where('trigger', 'safety')->where('created_at', '<', now()->subDays(self::SAFETY_DAYS))->whereNot('status', 'running')->get() as $b) {
            $this->purge($b);
        }
        foreach (Backup::where('trigger', 'update')->where('created_at', '<', now()->subDays(self::UPDATE_DAYS))->whereNot('status', 'running')->get() as $b) {
            $this->purge($b);
        }
        foreach (Backup::where('trigger', 'delete')->where('created_at', '<', now()->subDays(max(1, (int) $s['delete_days'])))->whereNot('status', 'running')->get() as $b) {
            $this->purge($b);
        }
        foreach (Backup::where('status', 'failed')->where('created_at', '<', now()->subDays(self::FAILED_DAYS))->get() as $b) {
            $this->purge($b);
        }
        // 使用远程目标且开启“在此保留最新副本”时，移除更旧的本地
        // 副本。
        if ($s['target_id'] !== null && $s['keep_local']) {
            $newest = $scheduled->first(fn (Backup $b) => $b->local && $b->remote);
            foreach (Backup::where('local', true)->where('remote', true)->where('trigger', 'scheduled')->when($newest, fn ($q) => $q->whereKeyNot($newest->id))->get() as $b) {
                $this->dropLocal($b);
            }
        }
    }

    /**
     * 把仅存于远程的备份归档复制到本服务器，供下载。失败时
     * 以文本返回原因。
     */
    public function fetch(Backup $backup, ?string $name = null): ?string
    {
        if ($backup->onServer()) {
            return null;
        }
        if ($backup->target === null) {
            return __('The backup\'s destination no longer exists.');
        }
        $names = $name !== null ? [$name] : $backup->items()->where('status', 'succeeded')->pluck('name')->all();
        try {
            $this->agent->call('backup.fetch', [
                'key' => $backup->key,
                'names' => $names,
                'target' => $backup->target->agentSpec($backup->remote_prefix),
                'passphrase' => $backup->encrypted ? (string) $backup->passphrase : '',
            ], config('cpx.agent.backup_timeout'));
        } catch (AgentException $e) {
            return $e->getCode() === -32006 ? __(self::BUSY) : __('Could not fetch from the destination: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);
        }
        $backup->update(['cached_at' => now()]);

        return null;
    }

    /**
     * 超过 CACHE_HOURS 后移除从目标取回的副本。
     */
    public function dropCaches(): void
    {
        foreach (Backup::whereNotNull('cached_at')->where('local', false)->where('cached_at', '<', now()->subHours(self::CACHE_HOURS))->get() as $b) {
            $this->dropLocal($b);
        }
    }

    /**
     * 移除位于目标上的备份在本服务器上的副本。
     */
    private function dropLocal(Backup $backup): void
    {
        try {
            $this->agent->call('backup.delete', ['key' => $backup->key, 'local' => true], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            report($e);

            return;
        }
        $backup->update(['local' => false, 'cached_at' => null]);
    }

    /**
     * 测试一个目标：连接、写入、读回、删除。SFTP 服务器的主机密钥
     * 在首次测试时学习，此后再进行校验。
     * 返回失败原因，或 null。
     */
    public function test(BackupTarget $target): ?string
    {
        try {
            $result = $this->agent->call('backup.target.test', $target->agentSpec(), 180);
        } catch (AgentException $e) {
            $why = $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : ($e->reason ?: $e->getMessage());
            $target->update(['status' => 'failed', 'last_error' => $why, 'tested_at' => now()]);

            return $why;
        }
        if ($target->type === 'sftp' && ($result['host_key'] ?? '') !== '') {
            $target->config = [...$target->config, 'host_key' => $result['host_key'], 'fingerprint' => $result['fingerprint'] ?? null];
        }
        $target->fill(['status' => 'ok', 'last_error' => null, 'tested_at' => now()])->save();

        return null;
    }

    /**
     * agent 视角的备份情况：磁盘使用、空闲空间及其 SSH 密钥。
     *
     * @return array<string, mixed>|null
     */
    public function status(): ?array
    {
        try {
            return (array) $this->agent->call('backup.status');
        } catch (AgentException) {
            return null;
        }
    }

    /**
     * 记录一个备份；当计划要求时，远程副本会被加密，
     * 并随附当时的加密口令。
     */
    private function record(string $scope, string $trigger, ?User $user, mixed $customer, string $type, ?Backup $base, ?BackupTarget $target): Backup
    {
        $random = Str::lower(Str::random(10));
        $encrypt = $target !== null && (bool) $this->settings->schedule()['encrypt'];

        return Backup::create([
            'key' => now()->format('Ymd-His').'-'.$random,
            'scope' => $scope,
            'type' => $type,
            'trigger' => $trigger,
            'base_id' => $base?->id,
            'target_id' => $target?->id,
            'remote_prefix' => $target?->prefix(),
            'encrypted' => $encrypt,
            'passphrase' => $encrypt ? $this->settings->passphrase() : null,
            'local' => true,
            'status' => 'queued',
            'run' => 'backup-'.$random,
            'user_id' => $user?->id,
            'customer_id' => $customer?->id,
        ]);
    }

    private function fail(Backup $backup, string $why): void
    {
        $backup->items()->where('status', 'pending')->update(['status' => 'failed', 'error' => $why]);
        $backup->update(['status' => 'failed', 'error' => $why, 'local' => false, 'finished_at' => now()]);
    }
}
