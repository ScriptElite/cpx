<?php

namespace App\Http\Controllers\Api;

use App\Enums\DeploymentStatus;
use App\Http\Controllers\Controller;
use App\Models\LaravelApp;
use App\Models\LaravelDeployment;
use App\Models\LaravelPreview;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\Previews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * 供 CI 和命令行使用的部署 API：部署、跟踪部署、回退到较早的版本，
 * 以及创建或删除预览环境。每个路由都作用于 AuthenticateAppAccess
 * 找到的应用：令牌所属的应用，或用户密钥所指定的应用。
 */
class DeployApiController extends Controller
{
    /** @var array<int, int|null> 应用 ID => 在线部署编号 */
    private array $live = [];

    private const REF = ['nullable', 'string', 'max:200', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~', 'not_regex:~\.\.~'];

    public function show(Request $request): JsonResponse
    {
        $app = $this->app($request);

        return response()->json([
            'domain' => $app->site->domain,
            'status' => $app->status->value,
            'preview_of' => $app->previewOf?->site?->domain,
            'repository' => $app->repositoryName(),
            'branch' => $app->branch,
            'release' => $app->current_release,
            'laravel' => $app->laravel_version,
            'php' => $app->site->php_version,
            'latest_deployment' => $app->latestDeployment ? $this->deployment($app, $app->latestDeployment) : null,
        ]);
    }

    public function deploy(Request $request, LaravelApps $apps): JsonResponse
    {
        $app = $this->app($request);
        $data = $request->validate([
            'ref' => self::REF,
            'migrate' => ['nullable', 'boolean'],
            'frontend' => ['nullable', 'boolean'],
        ]);
        if ($app->repository === null || $app->status->isBusy()) {
            return response()->json(['message' => $app->repository === null
                ? __('This application is not connected to a repository; it cannot be deployed.')
                : __('The application cannot be deployed now; wait for the running job to finish.')], 409);
        }
        if ($app->hasRunningDeployment()) {
            return response()->json(['message' => __('A deploy is already running.')], 409);
        }
        $deployment = $apps->deploy($app, $data['ref'] ?? null, $request->user(), migrate: $data['migrate'] ?? null, frontend: $data['frontend'] ?? null, triggeredBy: $this->actor($request));

        return response()->json(['message' => __('Deploy queued.')] + $this->deployment($app, $deployment), 202);
    }

    /**
     * GET /api/v1/apps/{domain}/deployments[?limit=<n>]：按时间倒序。
     */
    public function deployments(Request $request): JsonResponse
    {
        $app = $this->app($request);
        $list = $app->deployments()->latest('number')->limit(min(100, max(1, (int) $request->query('limit', 20))))->get();

        return response()->json(['data' => $list->map(fn (LaravelDeployment $d) => $this->deployment($app, $d))->values()]);
    }

    /**
     * POST /api/v1/apps/{domain}/rollback {to?}：重新上线较早的版本：
     * 指定部署编号 to，否则取当前版本之前的那个。
     */
    public function rollback(Request $request, LaravelApps $apps, AgentClient $agent): JsonResponse
    {
        $app = $this->app($request);
        $to = $request->validate(['to' => ['nullable', 'integer', 'min:1']])['to'] ?? null;
        if ($app->status->isBusy() || $app->hasRunningDeployment()) {
            return response()->json(['message' => __('The application cannot be deployed now; wait for the running job to finish.')], 409);
        }
        // 与页面一致：磁盘上仍存在、但当前不在线的某个已部署版本。
        try {
            $onDisk = collect($agent->call('laravel.status', $app->agentApp(), config('cpx.agent.job_timeout'))['releases'] ?? [])->pluck('name')->all();
        } catch (AgentException $e) {
            return response()->json(['message' => __('The server agent could not be reached: :reason', ['reason' => $e->reason])], 503);
        }
        $target = $app->deployments()->latest('number')->get()->first(fn (LaravelDeployment $d) => ($to === null || $d->number === $to)
            && $d->status->isLive() && $d->kind !== 'rollback' && $d->release !== null
            && $d->release !== $app->current_release && in_array($d->release, $onDisk, true));
        if ($target === null) {
            return response()->json(['message' => $to !== null
                ? __('Cannot go back to deployment :to: it did not succeed, it is live, or it is no longer on the server.', ['to' => $to])
                : __('There is no earlier release to go back to.')], 409);
        }
        $deployment = $apps->rollback($app, $target, $request->user());
        $deployment->update(['triggered_by' => $this->actor($request)]);

        return response()->json(['message' => __('Rollback queued.')] + $this->deployment($app, $deployment), 202);
    }

    public function showDeployment(Request $request, string $domain, int $number): JsonResponse
    {
        $app = $this->app($request);
        $deployment = $app->deployments()->where('number', $number)->first();
        if ($deployment === null) {
            return response()->json(['message' => __('There is no deployment number :number.', ['number' => $number])], 404);
        }

        return response()->json($this->deployment($app, $deployment));
    }

    public function createPreview(Request $request, Previews $previews): JsonResponse
    {
        $app = $this->app($request);
        $data = $request->validate(['branch' => ['required', ...array_slice(self::REF, 1)]]);
        try {
            $preview = $previews->create($app, $data['branch'], $request->user(), source: 'api', by: $this->actor($request));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => __('Preview environment queued.'), 'preview' => $preview->name, 'url' => 'https://'.$preview->domain()], 202);
    }

    public function deletePreview(Request $request, string $domain, string $name, Previews $previews): JsonResponse
    {
        $preview = $this->app($request)->previews()->where('name', $name)->first();
        if (! $preview instanceof LaravelPreview) {
            return response()->json(['message' => __('There is no preview environment :name.', ['name' => $name])], 404);
        }
        $previews->delete($preview);

        return response()->json(['message' => __('Removing the preview environment.')], 202);
    }

    /**
     * @return array<string, mixed>
     */
    private function deployment(LaravelApp $app, LaravelDeployment $deployment): array
    {
        return [
            'deployment' => $deployment->number,
            'kind' => $deployment->kind,
            'status' => $deployment->status->value,
            'ref' => $deployment->ref,
            'commit' => $deployment->commit,
            'message' => $deployment->message,
            'error' => $deployment->error,
            'started_at' => $deployment->started_at?->toIso8601String(),
            'finished_at' => $deployment->finished_at?->toIso8601String(),
            'triggered_by' => $deployment->triggered_by,
            'run' => $deployment->run,
            'live' => $deployment->number === $this->liveNumber($app),
            'done' => ! $deployment->status->isBusy(),
            'url' => route('laravel.show', ['app' => $app->id, 'section' => 'deployments']),
        ];
    }

    /**
     * 使当前版本上线的最近一次部署（回滚与其回退到的部署共用
     * 同一个版本）。
     */
    private function liveNumber(LaravelApp $app): ?int
    {
        if ($app->current_release === null) {
            return null;
        }

        return $this->live[$app->id] ??= $app->deployments()
            ->where('release', $app->current_release)
            ->where('status', DeploymentStatus::Succeeded)
            ->max('number');
    }

    private function app(Request $request): LaravelApp
    {
        return $request->attributes->get('laravel_app')->loadMissing('site', 'latestDeployment');
    }

    /**
     * 部署历史中记录的操作者："API: <token>" 或具体用户。
     */
    private function actor(Request $request): string
    {
        return (string) $request->attributes->get('actor');
    }
}
