<?php

namespace App\Livewire\Laravel\Sections;

use App\Livewire\Laravel\GuardsAppCalls;
use App\Models\LaravelApp;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Laravel 应用页面左侧菜单下方的一个分区。
 */
abstract class Section extends Component
{
    use GuardsAppCalls;

    /** 账户在应用上打开该分区所需的权限。 */
    protected const ABILITY = 'view';

    protected const VIEW_METHODS = [];

    protected const MANAGE_METHODS = [];

    /** 由 mount 设置一次：页面不得切换到另一个应用。 */
    #[Locked]
    public int $appId;

    /** 代理无法使用时显示在分区顶部。 */
    public ?string $agentError = null;

    public function mount(int $appId): void
    {
        $app = LaravelApp::findOrFail($appId);
        abort_unless(auth()->user()->canOnApp($app, static::ABILITY), 403);
        abort_unless(! defined(static::class.'::FEATURE') || auth()->user()->mayUseOnApp($app, static::FEATURE), 403);
        $this->appId = $appId;
    }

    /**
     * 当前账户可以在该应用上执行 $ability 时为 true。
     */
    protected function can(string $ability): bool
    {
        $app = LaravelApp::find($this->appId);

        return $app !== null && auth()->user()->canOnApp($app, $ability);
    }

    protected function app(): ?LaravelApp
    {
        $app = LaravelApp::with('site.systemUser', 'site.certificate')->find($this->appId);
        // 渲染不是调用：这里也要检查角色（见 Access）。
        abort_unless($app === null || auth()->user()->canOnApp($app, static::ABILITY), 403);
        abort_unless($app === null || ! defined(static::class.'::FEATURE') || auth()->user()->mayUseOnApp($app, static::FEATURE), 403);

        return $app;
    }

    /**
     * 调用代理；失败时记录原因并返回 $default。
     *
     * @param  array<string, mixed>  $params
     */
    protected function agent(string $method, array $params, mixed $default = null, ?float $timeout = null): mixed
    {
        try {
            return app(AgentClient::class)->call($method, $params, $timeout ?? config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $this->agentError = self::agentMessage($e);

            return $default;
        }
    }

    public static function agentMessage(AgentException $e): string
    {
        return $e instanceof AgentUnavailableException
            ? __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')
            : $e->reason;
    }

    public function placeholder(): string
    {
        $loading = e(__('Loading…'));

        return <<<HTML
            <div class="flex items-center gap-2 px-5 py-6 text-[13.5px] text-muted"><svg class="size-4 animate-spin" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>{$loading}</div>
            HTML;
    }
}
