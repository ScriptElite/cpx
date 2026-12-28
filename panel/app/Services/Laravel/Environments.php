<?php

namespace App\Services\Laravel;

use App\Models\LaravelApp;
use App\Models\LaravelEnvVersion;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * 应用的 .env：通过 agent 以站点账户的身份读取和写入。每次保存都会
 * 将原文件保留在历史中（最近 HISTORY 个版本），并重建配置缓存。
 */
class Environments
{
    /** 保留多少个较早的版本。 */
    public const HISTORY = 30;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * .env（不存在时为 null）以及 .env.example。
     *
     * @return array{env: string|null, example: string|null}
     *
     * @throws AgentException
     */
    public function read(LaravelApp $app): array
    {
        $files = $this->agent->call('laravel.env.get', $app->agentApp(), config('cpx.agent.job_timeout'));

        return ['env' => $files['env'] ?? null, 'example' => $files['example'] ?? null];
    }

    /**
     * 将原内容为 $before 的 .env 覆盖为 $content。返回 $before 的历史
     * 记录，以及配置缓存是否已重建。
     *
     * @return array{version: LaravelEnvVersion, cached: bool}
     *
     * @throws AgentException
     */
    public function save(LaravelApp $app, string $before, string $content, ?string $by): array
    {
        $result = $this->agent->call('laravel.env.set', $app->agentApp() + ['content' => $content], config('cpx.agent.job_timeout'));
        $version = $app->envVersions()->create([
            'content' => $before,
            'summary' => EnvFile::summary($before, $content),
            'user_name' => $by,
        ]);
        $app->envVersions()->whereNotIn('id', $app->envVersions()->limit(self::HISTORY)->pluck('id'))->delete();

        return ['version' => $version, 'cached' => (bool) ($result['cached'] ?? false)];
    }
}
