<?php

namespace App\Services\Sites;

use App\Enums\DeploymentStatus;
use App\Enums\GitDeploymentStatus;
use App\Models\CronJob;
use App\Models\GitDeployment;
use App\Models\LaravelApp;
use App\Models\Site;
use App\Services\Laravel\BackgroundWatch;
use Illuminate\Support\Str;

/**
 * 当前站点存在的问题，用于"概览"和通知：无响应的站点、失败或已回退
 * 的部署、持续失败的计划任务、持续崩溃的队列 worker 或进程。
 */
class SiteProblems
{
    /** 失败的部署在多久内仍被视为问题（除非重新部署）。 */
    public const DEPLOY_HOURS = 24;

    /**
     * 键 => {kind, tone, title, text, url, action}；url 为路径。
     *
     * @return array<string, array{kind: string, tone: string, title: string, text: ?string, url: string, action: string}>
     */
    public function all(): array
    {
        $out = [];
        foreach (Site::where('uptime_state', 'down')->where('uptime_enabled', true)->orderBy('uptime_since')->get() as $site) {
            $out['site:'.$site->id] = [
                'kind' => 'site', 'tone' => 'crit',
                'title' => __(':domain is not responding', ['domain' => $site->primaryHost()]),
                'text' => trim($site->uptime_error.($site->uptime_cause ? ' · '.$site->uptime_cause : '')),
                'url' => route('sites.show', $site, false), 'action' => __('Go to the site'),
            ];
        }

        $since = now()->subHours(self::DEPLOY_HOURS);
        $apps = LaravelApp::with(['site', 'latestDeployment'])
            ->whereHas('latestDeployment', fn ($d) => $d->whereIn('status', [DeploymentStatus::Failed, DeploymentStatus::RolledBack])->where('finished_at', '>=', $since))->get();
        foreach ($apps as $app) {
            $d = $app->latestDeployment;
            $domain = $app->site?->domain ?? '';
            $out['deploy:laravel:'.$d->id] = [
                'kind' => 'deploy', 'tone' => 'crit',
                'title' => $d->status === DeploymentStatus::RolledBack ? __(':domain: deployment rolled back', ['domain' => $domain]) : __(':domain: deployment failed', ['domain' => $domain]),
                'text' => $d->status === DeploymentStatus::RolledBack
                    ? __('Deployment #:number failed the health check; the previous release is live.', ['number' => $d->number]).($d->error ? ' '.Str::limit($d->error, 200) : '')
                    : __('Deployment #:number:', ['number' => $d->number]).' '.Str::limit((string) ($d->error ?: __('details are in the deployment\'s log')), 200),
                'url' => route('laravel.show', ['app' => $app->id, 'section' => 'deployments'], false), 'action' => __('View deployment'),
            ];
        }

        $latest = GitDeployment::selectRaw('max(id)')->groupBy('git_repository_id');
        $git = GitDeployment::with('repository.site')->whereIn('id', $latest)
            ->whereIn('status', [GitDeploymentStatus::Failed, GitDeploymentStatus::CommandsFailed])->where('finished_at', '>=', $since)->get();
        foreach ($git as $d) {
            $site = $d->repository?->site;
            if ($site === null) {
                continue;
            }
            $out['deploy:git:'.$d->id] = [
                'kind' => 'deploy', 'tone' => 'crit',
                'title' => __(':domain: Git deployment failed', ['domain' => $site->domain]),
                'text' => Str::limit((string) ($d->error ?: __('details are in the deployment\'s log')), 200),
                'url' => route('sites.git', $site, false), 'action' => __('View deployment'),
            ];
        }

        $jobs = CronJob::with('site')->where('enabled', true)->where('failed_runs', '>=', CronJobs::FAILURES)->get();
        foreach ($jobs as $job) {
            if ($job->site === null) {
                continue;
            }
            $out['cron:'.$job->id] = [
                'kind' => 'cron', 'tone' => 'warn',
                'title' => __(':domain: a scheduled task failed :count times in a row', ['domain' => $job->site->domain, 'count' => $job->failed_runs]),
                'text' => Str::limit($job->note ?: $job->command, 200),
                'url' => route('sites.cron', $job->site, false), 'action' => __('Go to task'),
            ];
        }

        foreach (LaravelApp::with('site')->whereNotNull('watch')->get() as $app) {
            if ($app->site === null) {
                continue;
            }
            $domain = $app->site->domain;
            foreach (BackgroundWatch::failingTasks($app) as $t) {
                $out['cron:laravel:'.$app->id.':'.substr(sha1($t['command']), 0, 12)] = [
                    'kind' => 'cron', 'tone' => 'warn',
                    'title' => __(':domain: a scheduler task failed :count times in a row', ['domain' => $domain, 'count' => $t['failures']]),
                    'text' => Str::limit($t['command'], 200),
                    'url' => route('laravel.show', ['app' => $app->id, 'section' => 'scheduler'], false), 'action' => __('Go to scheduler'),
                ];
            }
            foreach (BackgroundWatch::crashing($app) as $u) {
                $worker = $u['kind'] === 'worker';
                $out['queue:'.$app->id.':'.$u['kind'].':'.$u['name']] = [
                    'kind' => 'queue', 'tone' => $u['state'] === 'failed' ? 'crit' : 'warn',
                    'title' => match (true) {
                        $u['state'] === 'failed' && $worker => __(':domain: a queue worker stopped', ['domain' => $domain]),
                        $u['state'] === 'failed' => __(':domain: the :name process stopped', ['domain' => $domain, 'name' => $u['name']]),
                        $worker => __(':domain: a queue worker keeps crashing', ['domain' => $domain]),
                        default => __(':domain: the :name process keeps crashing', ['domain' => $domain, 'name' => $u['name']]),
                    },
                    'text' => ($worker ? __(':name worker', ['name' => $u['name']]).' · ' : '').($u['state'] === 'failed'
                        ? __('The system stopped restarting it because it crashed too often; check its log and restart it.')
                        : __('Crashed and restarted :count times in the last :minutes minutes; check its log.', ['minutes' => BackgroundWatch::WINDOW, 'count' => $u['crashes']])),
                    'url' => route('laravel.show', ['app' => $app->id, 'section' => $worker ? 'queues' : 'processes'], false), 'action' => $worker ? __('Go to queue') : __('Go to process'),
                ];
            }
        }

        return $out;
    }
}
