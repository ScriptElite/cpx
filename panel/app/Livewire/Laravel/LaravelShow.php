<?php

namespace App\Livewire\Laravel;

use App\Enums\LaravelAppStatus;
use App\Models\LaravelApp;
use App\Models\LaravelPreview;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\Previews;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Crypt;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Laravel 应用的页面：左侧的分区菜单、部署窗口，
 * 以及安装期间的安装日志。
 */
#[Layout('components.layouts.app')]
class LaravelShow extends Component
{
    use GuardsAppCalls;
    use ReadsRunLogs;

    /**
     * 菜单：分组 => [键 => [标签, 组件, 打开所需的权限]]。
     */
    public const SECTIONS = [
        'Application' => [
            'overview' => ['Overview', 'laravel.sections.overview', 'view'],
            'deployments' => ['Deployments', 'laravel.sections.deployments', 'view'],
            'previews' => ['Previews', 'laravel.sections.previews', 'view'],
            'environment' => ['Environment (.env)', 'laravel.sections.environment', 'operate'],
        ],
        'Runtime' => [
            'commands' => ['Commands', 'laravel.sections.commands', 'view'],
            'queues' => ['Queues', 'laravel.sections.queues', 'view'],
            'scheduler' => ['Scheduler', 'laravel.sections.scheduler', 'view'],
            'processes' => ['Processes', 'laravel.sections.processes', 'view'],
        ],
        'Maintenance' => [
            'logs' => ['Logs', 'laravel.sections.logs', 'view'],
            'maintenance' => ['Maintenance mode', 'laravel.sections.maintenance', 'view'],
            'backups' => ['Backups', 'laravel.sections.backups', 'operate'],
            'access' => ['Access & API', 'laravel.sections.access', 'view'],
        ],
    ];

    /** 预览环境没有的分区。 */
    public const NOT_IN_PREVIEWS = ['previews', 'backups', 'access'];

    protected const VIEW_METHODS = ['show', 'refreshStatus', 'dismissAdmin'];

    protected const MANAGE_METHODS = ['openRemove', 'remove'];

    #[Locked]
    public int $appId;

    #[Url(as: 'section', except: 'overview')]
    public string $section = 'overview';

    public bool $deploying = false;

    public string $ref = '';

    public bool $migrate = true;

    public bool $frontend = true;

    public bool $removing = false;

    public bool $removeFiles = true;

    public string $confirmDomain = '';

    /**
     * 应用模板创建的第一个管理员，在安装开始后显示一次：
     * 姓名、邮箱、密码、模板。
     *
     * @var array{name: string, email: string, password: string, template: string}|null
     */
    public ?array $adminShown = null;

    /**
     * 接收 id 而非绑定的模型，与 SiteShow 类似：这样被移除的应用
     * 会把浏览器送回列表，而不是 404。
     */
    public function mount(int $app): void
    {
        $model = LaravelApp::findOrFail($app);
        abort_unless(auth()->user()->canOnApp($model, 'view'), 403);
        $this->appId = $model->id;
        if ($this->component($this->section) === null) {
            $this->section = 'overview';
        }
        $admin = session('template_admin');
        if (is_string($admin)) {
            try {
                $admin = Crypt::decrypt($admin);
            } catch (DecryptException) {
                $admin = null;
            }
            if (is_array($admin) && ($admin['app'] ?? null) === $model->id) {
                $this->adminShown = array_intersect_key($admin, array_flip(['name', 'email', 'password', 'template']));
            }
        }
    }

    public function dismissAdmin(): void
    {
        $this->adminShown = null;
    }

    #[On('show-section')]
    public function show(string $section): void
    {
        if ($this->component($section) !== null) {
            $this->section = $section;
        }
    }

    /**
     * 在应用安装或移除期间进行轮询。
     */
    public function refreshStatus(): void
    {
        if ($this->app() === null) {
            session()->flash('toast', __('Laravel application removed.'));
            $this->redirectRoute('laravel.index', navigate: true);
        }
    }

    #[On('open-deploy')]
    public function openDeploy(): void
    {
        $app = $this->app();
        if ($app === null || ! $app->canDeploy()) {
            return;
        }
        $this->ref = (string) $app->branch;
        $this->migrate = $app->migrate;
        $this->frontend = $app->frontend;
        $this->resetValidation();
        $this->deploying = true;
    }

    public function deploy(LaravelApps $apps): void
    {
        $app = $this->app();
        if ($app === null || ! $app->canDeploy()) {
            $this->deploying = false;

            return;
        }
        $this->ref = trim($this->ref);
        $this->validate([
            'ref' => ['nullable', 'max:200', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~', 'not_regex:~\.\.~'],
        ], ['ref.regex' => __('The branch or tag name is not valid.'), 'ref.not_regex' => __('The branch or tag name is not valid.')]);
        $deployment = $apps->deploy($app, $this->ref, auth()->user(), $this->migrate, $this->frontend);
        $this->deploying = false;
        $this->section = 'deployments';
        $this->dispatch('show-deploy-log', id: $deployment->id);
    }

    public function retryInstall(LaravelApps $apps): void
    {
        $app = $this->app();
        if ($app !== null && $app->status === LaravelAppStatus::Failed && $app->current_release === null && $app->deployments()->where('kind', 'install')->exists()) {
            $apps->retryInstall($app, auth()->user());
        }
    }

    public function openRemove(): void
    {
        $this->reset('confirmDomain', 'removeFiles');
        $this->resetValidation();
        $this->removing = true;
    }

    public function remove(LaravelApps $apps): void
    {
        $app = $this->app();
        if ($app === null || $app->status->isBusy()) {
            return;
        }
        if ($this->confirmDomain !== $app->site->domain) {
            $this->addError('confirmDomain', __('Type the domain exactly.'));

            return;
        }
        $preview = LaravelPreview::where('preview_app_id', $app->id)->first();
        if ($preview !== null) {
            app(Previews::class)->delete($preview);
            session()->flash('toast', __('Deleting :domain.', ['domain' => $app->site->domain]));
            $this->redirectRoute('laravel.show', ['app' => $app->preview_of_id, 'section' => 'previews'], navigate: true);

            return;
        }
        $apps->remove($app, $this->removeFiles);
        $this->removing = false;
    }

    public function render(): View
    {
        $app = $this->app();
        if ($app === null) {
            return view('livewire.sites.gone');
        }
        if ($this->component($this->section) === null) {
            $this->section = 'overview';
        }
        $install = $app->status === LaravelAppStatus::Active ? null : $app->deployments()->where('kind', 'install')->first();

        return view('livewire.laravel.show', [
            'app' => $app,
            'sections' => $this->sections($app),
            'site' => $app->site,
            'install' => $install,
            'component' => $this->component($this->section),
            'running' => $app->deployments()->whereIn('status', ['queued', 'running'])->first(),
        ])->title($app->site->domain.' · Laravel · Cpx');
    }

    protected function app(): ?LaravelApp
    {
        $app = LaravelApp::with('site.systemUser', 'site.certificate', 'previewOf.site', 'template')->find($this->appId);
        abort_unless($app === null || auth()->user()->canOnApp($app, 'view'), 403);

        return $app;
    }

    /**
     * 当前账户为 $app 看到的菜单。
     *
     * @return array<string, array<string, array{0: string, 1: string, 2: string}>>
     */
    private function sections(LaravelApp $app): array
    {
        $user = auth()->user();
        $menu = [];
        foreach (self::SECTIONS as $group => $items) {
            foreach ($items as $key => $item) {
                if ($user->canOnApp($app, $item[2]) && ! ($app->isPreview() && in_array($key, self::NOT_IN_PREVIEWS, true))
                    && ! ($key === 'commands' && ! $user->mayUseOnApp($app, 'shell'))) {
                    $menu[$group][$key] = $item;
                }
            }
        }

        return $menu;
    }

    /**
     * $section 对应的组件，前提是当前账户可以打开它。
     */
    private function component(string $section): ?string
    {
        $app = LaravelApp::find($this->appId);
        if ($app === null) {
            return null;
        }
        foreach ($this->sections($app) as $items) {
            if (isset($items[$section])) {
                return $items[$section][1];
            }
        }

        return null;
    }
}
