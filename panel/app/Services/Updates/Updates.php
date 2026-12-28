<?php

namespace App\Services\Updates;

use App\Jobs\RunPanelUpdate;
use App\Models\Backup;
use App\Models\BackupRestore;
use App\Models\ComponentOperation;
use App\Models\PanelUpdate;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Backups\Backups;
use App\Services\Queue\RunningJobs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * 更新：Cpx 自身的版本。agent 会在 GitHub 上查找比当前运行版本更新的发行版
 * （稳定或测试通道），在切换期间让面板进入维护状态来安装，并在新版本未通过
 * 健康检查时自动回到上一版本。面板会先做一次面板备份，然后启动 agent 的运行
 * 并记录结果；它自身从不安装任何东西。
 *
 * 任何内容都不会自动更新：每日检查（04:30）只查找发行版，由管理员开始更新。
 */
class Updates
{
    public const CHANNELS = ['stable' => 'Stable', 'beta' => 'Beta'];

    public const STATUS_KEY = 'cpx.updates.status';

    /** 页面复用 agent 状态的秒数。 */
    public const STATUS_TTL = 300;

    /**
     * 上次检查发现的最新发行版，保留到下次检查，使菜单和仪表盘绝不调用 agent。
     */
    public const KNOWN_KEY = 'cpx.updates.known';

    /** 更新等待备份队列中的任务完成的最长时间。 */
    public const DRAIN_SECONDS = 900;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Backups $backups,
        private readonly RunningJobs $jobs,
    ) {}

    /**
     * agent 的更新状态（update.status）；无法读取时返回 null，并设置 $error。
     * $fresh 会跳过菜单使用的短时缓存。
     *
     * @return array<string, mixed>|null
     */
    public function status(bool $fresh = false, ?string &$error = null): ?array
    {
        if (! $fresh && is_array($cached = Cache::get(self::STATUS_KEY))) {
            return $cached;
        }
        try {
            $status = (array) $this->agent->call('update.status');
        } catch (AgentException $e) {
            $error = $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : $e->reason;

            return null;
        }
        $this->remember($status);

        return $status;
    }

    public function forget(): void
    {
        Cache::forget(self::STATUS_KEY);
        Cache::forget(self::KNOWN_KEY);
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function remember(array $status): void
    {
        Cache::put(self::STATUS_KEY, $status, self::STATUS_TTL);
        Cache::forever(self::KNOWN_KEY, $this->available($status));
    }

    public function channel(): string
    {
        $channel = (string) Setting::get('updates.channel', 'stable');

        return array_key_exists($channel, self::CHANNELS) ? $channel : 'stable';
    }

    public function setChannel(string $channel): void
    {
        if (array_key_exists($channel, self::CHANNELS)) {
            Setting::put('updates.channel', $channel);
        }
    }

    /**
     * 向 agent 查询所选通道上的新发行版。返回状态，或检查失败的原因（文本）。
     *
     * @return array<string, mixed>|string
     */
    public function check(): array|string
    {
        try {
            $status = (array) $this->agent->call('update.check', ['channel' => $this->channel()], 60);
        } catch (AgentException $e) {
            $this->forget();

            return $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('Versions could not be checked: :reason', ['reason' => $e->reason]);
        }
        $this->remember($status);

        return $status;
    }

    /**
     * 上次检查发现的最新发行版，或 null。
     *
     * @param  array<string, mixed>|null  $status
     * @return array<string, mixed>|null
     */
    public function available(?array $status): ?array
    {
        if (! ($status['installed'] ?? false)) {
            return null;
        }

        return ((array) ($status['releases'] ?? []))[0] ?? null;
    }

    /**
     * 当前无法开始更新或回滚的原因，或 null。
     *
     * @param  array<string, mixed>|null  $status
     */
    public function refusal(?array $status, ?string $error = null): ?string
    {
        if ($status === null) {
            return $error ?: __('The server agent cannot be reached.');
        }
        if (! ($status['installed'] ?? false)) {
            return __('This server was not installed with the install script (a development install); Cpx updates itself only on servers installed with install.sh.');
        }
        if (PanelUpdate::running()->exists() || ($status['running'] ?? '') !== '') {
            return __('An update is running. Try again when it finishes.');
        }
        if (Backup::whereIn('status', ['queued', 'running'])->exists() || BackupRestore::whereIn('status', ['queued', 'running'])->exists()) {
            return __('A backup or restore is running; the update stops the panel\'s job queues. Try again when it finishes.');
        }
        if (ComponentOperation::running()->exists()) {
            return __('An operation is running in Software. Try again when it finishes.');
        }
        if ($this->jobs->busy('backups')) {
            return __('A long job is running in the background (a site deletion, migration, copy or scan); an update stops the panel\'s job queues. Try again when it has finished.');
        }

        return null;
    }

    /**
     * 开始更新到已发现的最新发行版：先做面板备份，再启动 agent 的运行。
     * 无法开始时以文本返回原因。
     */
    public function start(?User $user, ?string $version = null): PanelUpdate|string
    {
        $status = $this->status(true, $error);
        if (($refusal = $this->refusal($status, $error)) !== null) {
            return $refusal;
        }
        $release = $this->available($status);
        if ($version !== null) {
            $release = collect((array) $status['releases'])->firstWhere('version', $version);
        }
        if ($release === null) {
            return __('There is no new version to install. Look for new versions with "Check now" first.');
        }

        return $this->queue('upgrade', (string) $status['version'], (string) $release['version'], $user);
    }

    /**
     * 开始回到上一发行版。
     */
    public function rollback(?User $user): PanelUpdate|string
    {
        $status = $this->status(true, $error);
        if (($refusal = $this->refusal($status, $error)) !== null) {
            return $refusal;
        }
        if (($status['previous'] ?? '') === '') {
            return __('There is no previous version on this server to return to.');
        }

        return $this->queue('rollback', (string) $status['version'], (string) $status['previous'], $user);
    }

    private function queue(string $kind, string $from, string $to, ?User $user): PanelUpdate
    {
        $update = PanelUpdate::create([
            'kind' => $kind,
            'from_version' => $from,
            'to_version' => $to,
            'run' => 'upd-'.Str::lower(Str::random(20)),
            'user_id' => $user?->id,
        ]);
        RunPanelUpdate::dispatch($update);

        return $update;
    }

    /**
     * 执行面板备份并启动 agent 的运行（由 RunPanelUpdate 调用）。该运行会在
     * 面板之外继续，并重启面板；reconcile() 会记录其结束结果。
     */
    public function begin(PanelUpdate $update): void
    {
        $update->update(['status' => 'backing_up', 'started_at' => now()]);
        // agent 会停止面板的工作进程：从提出更新请求起在备份队列上启动的
        // 长任务会先完成，而不是被中途打断。
        for ($waited = 0; $this->jobs->busy('backups'); $waited += 5) {
            if ($waited >= self::DRAIN_SECONDS) {
                $this->fail($update, __('The background job did not finish within :minutes minutes; the update was not started. Try again when it has finished.', ['minutes' => intdiv(self::DRAIN_SECONDS, 60)]));

                return;
            }
            Sleep::for(5)->seconds();
        }
        $backup = $this->backups->takePanel($update->user);
        $update->update(['backup_id' => $backup->id]);
        $item = $backup->items()->first();
        if ($backup->status !== 'succeeded' || ($item?->warnings ?? []) !== []) {
            $why = $backup->error ?: $item?->error ?: ($item?->warnings[0] ?? null) ?: __('unknown error');
            $this->fail($update, __('The panel backup failed; nothing was changed: :why', ['why' => $why]));

            return;
        }
        $update->update(['status' => 'running']);
        try {
            $this->agent->call(
                $update->kind === 'rollback' ? 'update.rollback' : 'update.start',
                $update->kind === 'rollback' ? ['run' => $update->run] : ['version' => $update->to_version, 'run' => $update->run],
                30,
            );
        } catch (AgentException $e) {
            $this->fail($update, $e instanceof AgentUnavailableException ? __('The server agent could not be reached.') : $e->reason);
        }
        $this->forget();
    }

    /**
     * 根据 update.status 记录 agent 已完成运行的结束结果。
     */
    public function reconcile(?array $status = null): void
    {
        $running = PanelUpdate::where('status', 'running')->get();
        if ($running->isEmpty()) {
            return;
        }
        $status ??= $this->status(true);
        if ($status === null) {
            return;
        }
        $last = (array) ($status['last'] ?? []);
        foreach ($running as $update) {
            if (($status['running'] ?? '') === $update->run) {
                continue;
            }
            if (($last['run'] ?? '') === $update->run) {
                $update->update([
                    'status' => in_array($last['status'] ?? '', ['succeeded', 'failed', 'rolled_back'], true) ? $last['status'] : 'failed',
                    'error' => ($last['error'] ?? '') ?: null,
                    'finished_at' => now(),
                ]);
                $this->forget();
            } elseif ($update->started_at?->lt(now()->subHours(2))) {
                $this->fail($update, __('The update was interrupted; the server agent has no record of it.'));
            }
        }
    }

    /**
     * 菜单和仪表盘指向的内容：先列失败的更新，再列可安装的发行版。只读取
     * 数据库和上次检查记住的发行版；仅在更新运行期间才询问 agent。
     *
     * @return list<array{text: string, level: string}>
     */
    public function notices(): array
    {
        if (PanelUpdate::where('status', 'running')->exists()) {
            $this->reconcile();
        }
        $out = [];
        $last = PanelUpdate::whereNotIn('status', PanelUpdate::RUNNING)->latest('id')->first();
        if ($last !== null && in_array($last->status, ['failed', 'rolled_back'], true) && $last->created_at->gt(now()->subDays(7))) {
            $out[] = ['level' => 'warn', 'text' => $last->status === 'rolled_back'
                ? __('Cpx :to_version could not be installed; returned to :from_version', ['to_version' => $last->to_version, 'from_version' => $last->from_version])
                : ($last->kind === 'rollback' ? __('Could not return to the previous version') : __('The Cpx :to_version update failed', ['to_version' => $last->to_version]))];
        }
        $release = Cache::get(self::KNOWN_KEY);
        if (is_array($release) && ($release['version'] ?? null) !== config('cpx.version') && ($out === [] || $release['version'] !== $last?->to_version)) {
            $out[] = ['level' => 'info', 'text' => __('Cpx :version is ready', ['version' => $release['version']])];
        }

        return $out;
    }

    private function fail(PanelUpdate $update, string $why): void
    {
        $update->update(['status' => 'failed', 'error' => $why, 'finished_at' => now()]);
    }
}
