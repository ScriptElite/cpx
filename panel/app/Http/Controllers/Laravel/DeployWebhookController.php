<?php

namespace App\Http\Controllers\Laravel;

use App\Http\Controllers\Controller;
use App\Models\GitRepository;
use App\Models\LaravelApp;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\Previews;
use App\Services\Sites\GitDeploys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * 当仓库发出通知时部署 Laravel 应用：来自 GitHub、GitLab 或 Bitbucket
 * 的推送 webhook，或来自 CI 的普通 POST。地址中的 secret token 用于
 * 标识应用。
 *
 * 拉取请求（合并请求）事件在启用时会创建、更新和移除预览环境。来自
 * fork 的拉取请求会被忽略：其代码不属于仓库所有者。
 *
 * 同一地址也用于部署已配置 Git 部署的站点（GitRepository）；
 * token 决定作用于哪一个。
 *
 * token 同时也是 webhook 的 secret：GitHub 和 Bitbucket 用它签名请求体，
 * GitLab 则将其原样回传。签名错误会被拒绝，拉取请求事件仅在已签名时
 * 才处理，否则任何得知该地址的人都能为任意分支创建预览。
 */
class DeployWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, LaravelApps $apps, Previews $previews, GitDeploys $sites): JsonResponse
    {
        $app = strlen($token) < 32 ? null : LaravelApp::with('site')->where('webhook_token', $token)->first();
        $repo = $app !== null || strlen($token) < 32 ? null : GitRepository::with('site')->where('webhook_token', $token)->first();
        if ($app === null && $repo === null) {
            return response()->json(['message' => 'Unknown deploy hook.'], 404);
        }
        $signed = $this->signed($request, $token);
        if ($signed === false) {
            return response()->json(['message' => 'The webhook signature does not match; its secret must be the token in this address.'], 403);
        }
        if ($repo !== null) {
            return $this->site($request, $repo, $sites);
        }
        if ($request->header('X-GitHub-Event') === 'ping') {
            return response()->json(['message' => 'pong']);
        }
        $pr = $this->pullRequest($request);
        if ($pr !== null && $signed !== true) {
            return response()->json(['message' => 'Pull request events are used only when signed: set the webhook secret to the token in this address.'], 202);
        }
        if ($pr !== null) {
            return $this->preview($app, $pr, $previews);
        }

        $pushed = $this->pushedBranch($request);
        // 推送 webhook 仅在开启自动部署时才会部署，且只针对应用
        // 的分支；普通的 POST（来自 CI）总是会部署，分支由 ?ref=
        // 指定，否则使用默认分支。
        if ($pushed !== null) {
            if (! $app->auto_deploy) {
                return response()->json(['message' => 'Automatic deploys are off for this application.'], 202);
            }
            if ($app->branch !== null && $pushed !== $app->branch) {
                return response()->json(['message' => "Push to {$pushed} ignored; the application deploys {$app->branch}."], 202);
            }
        }
        if ($app->repository === null || $app->status->isBusy()) {
            return response()->json(['message' => 'This application cannot be deployed now.'], 409);
        }
        if ($app->hasRunningDeployment()) {
            return response()->json(['message' => 'A deploy is already running.'], 409);
        }

        $ref = $pushed ?? (is_string($request->query('ref')) && $request->query('ref') !== '' ? $request->query('ref') : null);
        $deployment = $apps->deploy($app, $ref, triggeredBy: $this->trigger($request));

        return response()->json(['message' => 'Deploy queued.', 'deployment' => $deployment->number], 202);
    }

    /**
     * 推送到站点的分支（开启自动部署时），或普通的 POST，会把该分支
     * 部署到站点目录。
     */
    private function site(Request $request, GitRepository $repo, GitDeploys $sites): JsonResponse
    {
        if ($request->header('X-GitHub-Event') === 'ping') {
            return response()->json(['message' => 'pong']);
        }
        if ($this->pullRequest($request) !== null) {
            return response()->json(['message' => 'Nothing to do for pull request events.'], 202);
        }
        $pushed = $this->pushedBranch($request);
        if ($pushed !== null) {
            if (! $repo->auto_deploy) {
                return response()->json(['message' => 'Automatic deploys are off for this site.'], 202);
            }
            if ($pushed !== $repo->branch) {
                return response()->json(['message' => "Push to {$pushed} ignored; the site deploys {$repo->branch}."], 202);
            }
        }
        if ($repo->site->status->isBusy() || $repo->site->isSuspended()) {
            return response()->json(['message' => 'This site cannot be deployed now.'], 409);
        }
        if ($repo->hasRunningDeployment()) {
            return response()->json(['message' => 'A deploy is already running.'], 409);
        }
        $deployment = $sites->deploy($repo, triggeredBy: $this->trigger($request));

        return response()->json(['message' => 'Deploy queued.', 'deployment' => $deployment->number], 202);
    }

    /**
     * @param  array{provider: string, action: string, number: int, title: string, url: ?string, branch: string, fork: bool}  $pr
     */
    private function preview(LaravelApp $app, array $pr, Previews $previews): JsonResponse
    {
        if ($pr['action'] === 'ignore') {
            return response()->json(['message' => 'Nothing to do for this pull request event.'], 202);
        }
        if (! $app->previews_enabled) {
            return response()->json(['message' => 'Preview environments are off for this application.'], 202);
        }
        if ($pr['fork']) {
            return response()->json(['message' => 'Pull requests from forks get no preview environment.'], 202);
        }
        $preview = $app->previews()->where('pr_number', $pr['number'])->first();
        if ($pr['action'] === 'close') {
            if ($preview === null) {
                return response()->json(['message' => 'No preview environment for this pull request.'], 202);
            }
            $previews->delete($preview);

            return response()->json(['message' => 'Preview environment removed.', 'preview' => $preview->name], 202);
        }
        if ($pr['action'] === 'update' && $preview === null) {
            $pr['action'] = 'open';
        }
        try {
            $preview = $previews->create($app, $pr['branch'], pr: $pr['number'], title: $pr['title'], url: $pr['url'], source: $pr['provider']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Preview environment queued.', 'preview' => $preview->name, 'url' => 'https://'.$preview->domain()], 202);
    }

    /**
     * 当请求能证明其知道 $secret 时返回 true（GitHub 和 Bitbucket 对
     * 请求体的 HMAC，GitLab 的 token），尝试了但不匹配时返回 false，
     * 未携带任何证明时返回 null（来自 CI 的普通 POST，或手工添加且
     * 没有 secret 的 webhook）。
     */
    private function signed(Request $request, string $secret): ?bool
    {
        $signature = $request->header('X-Hub-Signature-256') ?? $request->header('X-Hub-Signature');
        if (is_string($signature) && $signature !== '') {
            // 旧的 GitHub 服务器只发送 SHA-1 形式。
            $algo = str_starts_with($signature, 'sha1=') ? 'sha1' : 'sha256';

            return hash_equals($algo.'='.hash_hmac($algo, $request->getContent(), $secret), $signature);
        }
        $token = $request->header('X-Gitlab-Token');
        if (is_string($token) && $token !== '') {
            return hash_equals($secret, $token);
        }

        return null;
    }

    /**
     * 请求中的拉取请求（合并请求）事件（如果有）：
     * action 为 open、update 或 close。
     *
     * @return array{provider: string, action: string, number: int, title: string, url: ?string, branch: string, fork: bool}|null
     */
    private function pullRequest(Request $request): ?array
    {
        $event = null;
        if ($request->header('X-GitHub-Event') === 'pull_request') {
            $action = match ((string) $request->json('action')) {
                'opened', 'reopened', 'ready_for_review' => 'open',
                'synchronize', 'edited' => 'update',
                'closed' => 'close',
                default => null,
            };
            $event = ['provider' => 'github', 'action' => $action, 'number' => $request->json('pull_request.number'), 'title' => $request->json('pull_request.title'),
                'url' => $request->json('pull_request.html_url'), 'branch' => $request->json('pull_request.head.ref'),
                'fork' => $request->json('pull_request.head.repo.full_name') !== $request->json('pull_request.base.repo.full_name')];
        } elseif ($request->header('X-Gitlab-Event') === 'Merge Request Hook') {
            $action = match ((string) $request->json('object_attributes.action')) {
                'open', 'reopen' => 'open',
                'update' => 'update',
                'close', 'merge' => 'close',
                default => null,
            };
            $event = ['provider' => 'gitlab', 'action' => $action, 'number' => $request->json('object_attributes.iid'), 'title' => $request->json('object_attributes.title'),
                'url' => $request->json('object_attributes.url'), 'branch' => $request->json('object_attributes.source_branch'),
                'fork' => $request->json('object_attributes.source_project_id') !== $request->json('object_attributes.target_project_id')];
        } elseif (str_starts_with((string) $request->header('X-Event-Key'), 'pullrequest:')) {
            $action = match (substr((string) $request->header('X-Event-Key'), 12)) {
                'created' => 'open',
                'updated' => 'update',
                'fulfilled', 'rejected' => 'close',
                default => null,
            };
            $event = ['provider' => 'bitbucket', 'action' => $action, 'number' => $request->json('pullrequest.id'), 'title' => $request->json('pullrequest.title'),
                'url' => $request->json('pullrequest.links.html.href'), 'branch' => $request->json('pullrequest.source.branch.name'),
                'fork' => $request->json('pullrequest.source.repository.full_name') !== $request->json('pullrequest.destination.repository.full_name')];
        }
        if ($event === null) {
            return null;
        }
        if ($event['action'] === null || ! is_int($event['number']) || ! is_string($event['branch'])
            || ! preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}$~', $event['branch']) || str_contains($event['branch'], '..')) {
            // 无需我们处理的拉取请求事件。
            return ['provider' => $event['provider'], 'action' => 'ignore', 'number' => 0, 'title' => '', 'url' => null, 'branch' => '', 'fork' => false];
        }
        $event['title'] = is_string($event['title']) ? $event['title'] : '';
        $event['url'] = is_string($event['url']) && str_starts_with($event['url'], 'https://') ? $event['url'] : null;

        return $event;
    }

    /**
     * 推送 webhook 所属的分支；普通请求则返回 null。
     */
    private function pushedBranch(Request $request): ?string
    {
        // GitHub 和 GitLab："ref": "refs/heads/main"。
        $ref = $request->json('ref');
        if (is_string($ref) && str_starts_with($ref, 'refs/heads/')) {
            return substr($ref, 11);
        }
        // Bitbucket：push.changes[].new.name。
        $name = $request->json('push.changes.0.new.name');

        return is_string($name) ? $name : null;
    }

    private function trigger(Request $request): string
    {
        return match (true) {
            $request->hasHeader('X-GitHub-Event') => 'GitHub webhook',
            $request->hasHeader('X-Gitlab-Event') => 'GitLab webhook',
            $request->hasHeader('X-Event-Key') => 'Bitbucket webhook',
            default => 'Webhook',
        };
    }
}
