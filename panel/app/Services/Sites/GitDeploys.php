<?php

namespace App\Services\Sites;

use App\Enums\GitDeploymentStatus;
use App\Jobs\DeploySiteFromGit;
use App\Models\GitDeployment;
use App\Models\GitRepository;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Str;

/**
 * 非 Laravel 应用的站点的 Git 部署：将分支部署到站点目录、回退到
 * 较早的提交，以及首次部署的撤销，均在后台运行
 * （DeploySiteFromGit）；其输出从 agent 处实时读取。
 */
class GitDeploys
{
    /** 仓库地址：https://host/owner/name(.git) 或 git@host:owner/name.git。 */
    public const REPOSITORY_PATTERN = '#^(https://[A-Za-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._~/-]+|ssh://[A-Za-z0-9._-]+@[A-Za-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._~/-]+|[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:[A-Za-z0-9._~/-]+)$#';

    public const BRANCH_PATTERN = '~^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}$~';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 部署仓库分支的最新提交。
     */
    public function deploy(GitRepository $repo, ?User $user = null, ?string $triggeredBy = null): GitDeployment
    {
        return $this->start($repo, 'deploy', $user, $triggeredBy, ['branch' => $repo->branch]);
    }

    /**
     * 将较早一次部署的文件恢复回来。
     */
    public function rollback(GitRepository $repo, GitDeployment $to, ?User $user = null): GitDeployment
    {
        return $this->start($repo, 'rollback', $user, null, ['branch' => $to->branch, 'commit' => $to->commit, 'message' => $to->message, 'author' => $to->author]);
    }

    /**
     * 移除首次部署的文件，并恢复它原先覆盖的内容。
     */
    public function undoFirst(GitRepository $repo, ?User $user = null): GitDeployment
    {
        return $this->start($repo, 'undo', $user, null, []);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function start(GitRepository $repo, string $kind, ?User $user, ?string $triggeredBy, array $fields): GitDeployment
    {
        $deployment = GitDeployment::create($fields + [
            'git_repository_id' => $repo->id,
            'number' => $repo->nextNumber(),
            'kind' => $kind,
            'status' => GitDeploymentStatus::Queued,
            'triggered_by' => $triggeredBy ?? $user?->name,
            'run' => 'git-'.Str::lower(Str::random(12)),
        ]);
        DeploySiteFromGit::dispatch($deployment);

        return $deployment;
    }

    /**
     * 首次把文件放入该目录的部署（在其撤销仍可行时）：目录中保存着
     * 一次部署，且此后未发生撤销。其撤销会移除已部署的文件，
     * 并恢复它原先覆盖的内容。
     */
    public function firstDeploy(GitRepository $repo): ?GitDeployment
    {
        if ($repo->live_commit === null) {
            return null;
        }

        return $repo->deployments()->where('kind', 'deploy')->whereNull('previous_commit')
            ->whereIn('status', [GitDeploymentStatus::Succeeded, GitDeploymentStatus::CommandsFailed])->first();
    }

    /**
     * 站点的部署密钥（公钥部分），首次使用时生成。
     */
    public function key(GitRepository $repo): string
    {
        $key = (string) ($this->agent->call('site.git.key', $repo->target())['public_key'] ?? '');
        $repo->update(['deploy_key' => $key]);

        return $key;
    }

    /**
     * 忘记该仓库：其克隆、密钥和历史都会被移除，已部署的文件
     * 保留在目录中。
     *
     * @throws AgentException
     */
    public function disconnect(GitRepository $repo): void
    {
        $this->agent->call('site.git.remove', $repo->target());
        $repo->delete();
    }

    /**
     * $run 从 $offset 开始的日志；该运行不属于 $repo 时为 null。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    public function read(GitRepository $repo, string $run, int $offset = 0): ?array
    {
        $deployment = $repo->deployments()->where('run', $run)->first();
        if ($deployment === null) {
            return null;
        }
        try {
            $chunk = $this->agent->call('site.git.read', ['domain' => $repo->site->domain, 'run' => $run, 'offset' => max(0, $offset)]);
        } catch (AgentException) {
            return ['data' => '', 'offset' => $offset, 'more' => false, 'done' => false, 'error' => __('The server agent cannot be reached.')];
        }
        $next = (int) ($chunk['offset'] ?? 0);

        return [
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $next < (int) ($chunk['size'] ?? 0),
            'done' => ! $deployment->status->isBusy(),
        ];
    }
}
