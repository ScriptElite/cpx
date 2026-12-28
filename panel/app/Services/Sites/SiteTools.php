<?php

namespace App\Services\Sites;

use App\Jobs\RunSiteCommand;
use App\Models\Site;
use App\Models\SiteCommand;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Laravel\LaravelApps;
use Illuminate\Support\Str;

/**
 * Composer 与 Node.js：与 Laravel 应用命令相同的工具，可在任意站点的
 * 任意目录中以站点账户身份运行。站点命令（以及其 Laravel 应用的
 * 构建）所使用的 Node.js 版本线可以固定；留空则使用服务器默认值。
 */
class SiteTools
{
    /** Node.js 版本线，按 agent 中的命名（"22"）。 */
    public const NODE_LINE = '/^[1-9][0-9]?$/';

    /** 站点上同时运行的最大命令数。 */
    public const MAX_RUNNING = 3;

    /** 作为一键命令提供。 */
    public const QUICK = [
        'composer' => ['install --no-dev --optimize-autoloader', 'update --no-dev', 'dump-autoload -o', 'outdated --direct'],
        'node' => ['install', 'ci', 'run build', 'audit'],
    ];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 站点上找到的项目及已安装的版本；无法访问 agent 时
     * 为 null。
     *
     * @return array{composer: string, node: array<string, string>, default_node: string, projects: list<array<string, mixed>>}|null
     */
    public function scan(Site $site): ?array
    {
        try {
            $tools = $this->agent->call('site.tool.scan', $site->toolTarget(), config('cpx.agent.job_timeout'));
        } catch (AgentException) {
            return null;
        }

        return [
            'composer' => (string) ($tools['composer'] ?? ''),
            'node' => (array) ($tools['node'] ?? []),
            'default_node' => (string) ($tools['default_node'] ?? ''),
            'projects' => array_values((array) ($tools['projects'] ?? [])),
        ];
    }

    /**
     * 将命令加入队列；$tool 为 composer 或某个包管理器。
     */
    public function run(Site $site, string $tool, string $path, string $command, ?User $user): SiteCommand
    {
        $command = $site->commands()->create([
            'user_id' => $user?->id,
            'tool' => $tool,
            'path' => $path,
            'command' => $command,
            'run' => 'site-'.Str::lower(Str::random(12)),
            'status' => 'queued',
        ]);
        RunSiteCommand::dispatch($command);

        return $command;
    }

    public static function isPackageManager(string $tool): bool
    {
        return in_array($tool, LaravelApps::PACKAGE_MANAGERS, true);
    }
}
