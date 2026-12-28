<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Components\Components;
use App\Services\Laravel\EnvFile;
use App\Services\Laravel\Environments;
use App\Services\Laravel\Redis as RedisValues;
use App\Services\Sites\SiteRedis as SiteRedisService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 站点级 Redis：所有站点（含 Laravel 应用）都在这里启停实例。
 * 启停后若站点上有 Laravel 应用，会自动把参数写入其 .env
 * （保留用户已手动配置的其他键）。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteRedis extends Component
{
    public int $siteId;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'laravelApp', 'wordpress')->findOrFail($this->siteId);
    }

    public function enable(SiteRedisService $redis, Components $components): void
    {
        $this->resetErrorBag();
        $site = $this->site();
        if (! $components->isInstalled('redis')) {
            $this->addError('redis', __('Redis is not installed on this server.'));

            return;
        }
        try {
            $cred = $redis->enable($site);
        } catch (AgentException $e) {
            $this->addError('redis', $e->forPeople());

            return;
        }
        // 把参数写入 Laravel .env（若无 Laravel 应用则跳过）。
        $this->writeToLaravelEnv($site, $cred);
        $this->dispatch('toast', message: __('Redis started for :domain.', ['domain' => $site->domain]));
    }

    public function disable(SiteRedisService $redis): void
    {
        $this->resetErrorBag();
        $site = $this->site();
        try {
            $redis->disable($site);
        } catch (AgentException $e) {
            $this->addError('redis', $e->forPeople());

            return;
        }
        // 同步清理 Laravel .env 中的 redis/cache/session/queue。
        $site->loadMissing('laravelApp');
        $app = $site->laravelApp;
        if ($app !== null) {
            try {
                $currentContent = (string) $this->currentEnvContent($site);
                // 从 .env 移除 7 个键：REDIS_* + drivers 三个。
                $keys = array_keys(RedisValues::env(0, ''));
                $existing = EnvFile::values($currentContent);
                $trimmed = array_diff_key($existing, array_flip($keys));
                // 仅当 env 里确实有这些键时才保存。
                foreach ($keys as $k) {
                    if (isset($existing[$k])) {
                        app(Environments::class)->save(
                            $app,
                            $currentContent,
                            EnvFile::apply($currentContent, $trimmed),
                            auth()->user()?->name,
                        );

                        break;
                    }
                }
            } catch (\Throwable) {
                // .env 清理失败不回滚实例删除。
            }
        }
        $this->dispatch('toast', message: __('The Redis instance and its data were deleted.'));
    }

    /**
     * 把站点 Redis 参数写入 Laravel 应用的 .env（只在站点刚启停后调用）。
     */
    private function writeToLaravelEnv(Site $site, array $cred): void
    {
        $site->loadMissing('laravelApp');
        $app = $site->laravelApp;
        if ($app === null) {
            return;
        }
        $values = RedisValues::env($cred['port'], $cred['password']);
        try {
            $current = (string) $this->currentEnvContent($site);
        } catch (AgentException) {
            return;
        }
        $existing = EnvFile::values($current);
        // 用户已手动配置外部 Redis → 不覆盖，让 .env 保持现状。
        if (($existing['REDIS_HOST'] ?? '') !== '' && $existing['REDIS_HOST'] !== SiteRedisService::HOST) {
            return;
        }
        // 已完全一致 → 跳过保存（避免产生一条历史版本）。
        $matches = true;
        foreach ($values as $k => $v) {
            if (($existing[$k] ?? null) !== $v) {
                $matches = false;

                break;
            }
        }
        if ($matches) {
            return;
        }
        try {
            app(Environments::class)->save(
                $app,
                $current,
                EnvFile::apply($current, $values),
                auth()->user()?->name,
            );
        } catch (\Throwable) {
            // .env 写入失败不回滚实例。
        }
    }

    /**
     * 通过 agent 读当前 Laravel 应用的 .env 内容。
     */
    private function currentEnvContent(Site $site): mixed
    {
        static $client = null;
        if ($client === null) {
            $client = app(\App\Services\Agent\AgentClient::class);
        }

        return $client->call('laravel.env.get', $site->laravelApp->agentApp());
    }

    public function render(Components $components): View
    {
        $site = $this->site();

        return view('livewire.sites.redis', [
            'site' => $site,
            'installed' => $components->isInstalled('redis'),
            'app' => $site->laravelApp,
            'credentials' => app(SiteRedisService::class)->credentials($site),
        ])->title(__('Redis · :domain · Cpx', ['domain' => $site->domain]));
    }
}
