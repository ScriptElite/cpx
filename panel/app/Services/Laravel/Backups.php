<?php

namespace App\Services\Laravel;

use App\Enums\LaravelAppStatus;
use App\Jobs\BackupLaravelApp;
use App\Jobs\PurgeLaravelBackup;
use App\Jobs\RestoreLaravelApp;
use App\Models\LaravelApp;
use App\Models\LaravelBackup;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 单个 Laravel 应用的备份，由 agent 保存在
 * /var/lib/cpx/backups/laravel/<domain>/ 下，并在面板中列出。
 */
class Backups
{
    /** 部署前自动创建并保留的备份数量。 */
    public const KEEP_DEPLOY = 5;

    /** 已删除的备份仍可恢复的分钟数。 */
    public const UNDO_MINUTES = 10;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 记录一次备份并将其加入队列。
     *
     * @param  list<string>  $parts
     */
    public function create(LaravelApp $app, array $parts, string $kind = 'manual', ?User $user = null, ?string $note = null): LaravelBackup
    {
        $backup = $this->record($app, $parts, $kind, $user, $note);
        BackupLaravelApp::dispatch($backup);

        return $backup;
    }

    /**
     * 记录一次备份并立即执行。返回该备份；其状态说明
     * 是否成功。
     *
     * @param  list<string>  $parts
     */
    public function createNow(LaravelApp $app, array $parts, string $kind, ?User $user = null, ?string $note = null): LaravelBackup
    {
        $backup = $this->record($app, $parts, $kind, $user, $note);
        $this->take($backup);

        return $backup->refresh();
    }

    /**
     * 向 agent 请求执行备份并记录结果。
     */
    public function take(LaravelBackup $backup): void
    {
        $app = $backup->app->loadMissing('site.systemUser');
        try {
            $result = $this->agent->call('laravel.backup.create', $app->agentApp() + [
                'id' => $backup->key,
                'parts' => $backup->parts,
                'run' => $backup->run,
            ], config('cpx.agent.backup_timeout'));
        } catch (AgentException $e) {
            $backup->update(['status' => 'failed', 'error' => $e->reason ?: $e->getMessage(), 'finished_at' => now()]);

            return;
        }
        $sizes = (array) ($result['parts'] ?? []);
        $skipped = (array) ($result['skipped'] ?? []);
        $backup->update([
            'status' => 'succeeded',
            'parts' => array_values(array_intersect(array_keys(LaravelBackup::PARTS), array_keys($sizes))),
            'part_sizes' => $sizes,
            'size' => (int) ($result['size'] ?? 0),
            'release' => ($result['release'] ?? '') ?: null,
            'database_driver' => ($result['database'] ?? '') ?: null,
            'error' => $skipped === [] ? null : collect($skipped)->map(fn ($why, $part) => (LaravelBackup::PARTS[$part] ?? $part).': '.$why)->join('; '),
            'finished_at' => now(),
        ]);
        $this->prune($app);
    }

    /**
     * 将 $backup 中的 $parts 恢复加入队列。使用 $safety 时，会先备份
     * 这些部分当前的状态，以便撤销本次恢复。
     *
     * @param  list<string>  $parts
     */
    public function restore(LaravelBackup $backup, array $parts, bool $safety, ?User $user = null): void
    {
        $backup->update([
            'restore_run' => 'restore-'.Str::lower(Str::random(12)),
            'restore_status' => 'queued',
            'restore_error' => null,
            'restored_at' => null,
        ]);
        RestoreLaravelApp::dispatch($backup, $parts, $safety, $user?->name);
    }

    /**
     * 隐藏备份，并在数分钟后从服务器移除，
     * 除非在此之前将其恢复。
     */
    public function delete(LaravelBackup $backup): void
    {
        $backup->update(['status' => 'deleted']);
        PurgeLaravelBackup::dispatch($backup)->delay(now()->addMinutes(self::UNDO_MINUTES));
    }

    public function undoDelete(LaravelBackup $backup): bool
    {
        if ($backup->status !== 'deleted') {
            return false;
        }
        $backup->update(['status' => 'succeeded']);

        return true;
    }

    /**
     * 立即从服务器和面板中删除备份。
     */
    public function purge(LaravelBackup $backup): void
    {
        $backup->loadMissing('app.site');
        try {
            $this->agent->call('laravel.backup.delete', ['domain' => $backup->app->site->domain, 'id' => $backup->key], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            // agent 无法访问的备份会继续标记为失败，而不是
            // 留下一个无人知晓的文件。
            $backup->update(['status' => 'failed', 'error' => __('Could not delete from the server: :reason', ['reason' => ($e->reason ?: $e->getMessage())])]);

            return;
        }
        $backup->delete();
    }

    /**
     * 应用保留策略：最新的 backup_keep 个计划备份和 KEEP_DEPLOY 个
     * 部署前备份会保留；手动备份在删除前一直保留。
     */
    public function prune(LaravelApp $app): void
    {
        foreach (['scheduled' => max(1, $app->backup_keep), 'deploy' => self::KEEP_DEPLOY] as $kind => $keep) {
            $old = $app->backups()->where('kind', $kind)->where('status', 'succeeded')->skip($keep)->take(100)->get();
            foreach ($old as $backup) {
                $this->purge($backup);
            }
        }
    }

    /**
     * 该应用的计划备份在 $now 时是否已到期。
     */
    public function due(LaravelApp $app, Carbon $now): bool
    {
        if ($app->backup_schedule === 'off' || $app->status !== LaravelAppStatus::Active || $app->isPreview()) {
            return false;
        }
        [$h, $m] = array_map('intval', explode(':', $app->backup_time ?: '03:00') + [1 => 0]);
        // 时间采用面板的时区（设置 → 常规）。
        $at = $now->copy()->timezone(config('cpx.timezone'))->setTime($h, $m);
        if ($now->lt($at)) {
            $at->subDay();
        }
        $at->utc();
        $last = $app->backups()->where('kind', 'scheduled')->whereIn('status', ['running', 'succeeded', 'failed'])->max('created_at');
        if ($last === null) {
            return true;
        }
        $last = Carbon::parse($last);

        return $app->backup_schedule === 'weekly'
            ? $last->lt($at->copy()->subDays(6))
            : $last->lt($at);
    }

    /**
     * @param  list<string>  $parts
     */
    private function record(LaravelApp $app, array $parts, string $kind, ?User $user, ?string $note): LaravelBackup
    {
        $random = Str::lower(Str::random(16));

        return $app->backups()->create([
            'key' => now()->format('Ymd-His').'-'.$random,
            'kind' => $kind,
            'status' => 'running',
            'parts' => array_values(array_intersect(array_keys(LaravelBackup::PARTS), $parts)),
            'run' => 'backup-'.$random,
            'user_name' => $user?->name,
            'note' => $note,
        ]);
    }
}
