<?php

namespace App\Livewire\Sites;

use App\Enums\LaravelAppStatus;
use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Components\Components;
use App\Services\Laravel\PhpConstraint;
use App\Services\Laravel\Processes;
use App\Services\Php\PhpVersions;
use App\Services\Tuning\Optimization;
use App\Services\Tuning\TuningSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * PHP 与 Web 服务器：站点的 PHP 版本，是由 Nginx 单独服务（PHP-FPM）
 * 还是在 Apache 之前服务以便使用 .htaccess 文件，以及站点自己的 php.ini
 * 值和 PHP-FPM 池。客户只有在其套餐允许时才能更改 PHP 设置，并受套餐的
 * 内存限制约束。更改会立即生效；服务器不接受时站点会保留原有设置。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SitePhp extends Component
{
    public int $siteId;

    public string $phpVersion = '';

    public string $webServer = Site::NGINX;

    /** @var list<string> 站点可以使用的 PHP 版本 */
    public array $versions = [];

    public bool $apacheInstalled = false;

    /** @var array<string, string> 站点自己的 php.ini 值；为空表示使用服务器的值 */
    public array $ini = [];

    public string $custom = '';

    public string $pm = 'ondemand';

    public string $maxChildren = '';

    public string $maxRequests = '';

    public string $requestTimeout = '';

    /** 仅客户站点：运行时不受服务器禁用函数的限制。 */
    public bool $allowFunctions = false;

    /** @var array<string, string> 该版本的服务器级值，用作占位提示 */
    public array $serverValues = [];

    public ?string $agentError = null;

    public function mount(int $site, AgentClient $agent, Components $components): void
    {
        $model = Site::visibleTo(auth()->user())->findOrFail($site);
        $this->siteId = $model->id;
        $this->phpVersion = $model->php_version;
        $this->webServer = $model->web_server;

        try {
            $installed = array_values($agent->call('php.versions') ?? []);
        } catch (AgentException $e) {
            $installed = [$model->php_version];
            $this->agentError = self::agentMessage($e);
        }
        $package = $model->customer()?->package;
        $this->versions = $package ? $package->phpVersionsFrom($installed) : $installed;
        if (! in_array($model->php_version, $this->versions, true)) {
            $this->versions[] = $model->php_version;
        }
        usort($this->versions, fn ($a, $b) => version_compare($b, $a));
        $components->statuses();
        $this->apacheInstalled = $components->isInstalled('apache');
        $this->fillPhp($model->php_settings ?? []);
        $this->readServerValues();
    }

    public function updatedPhpVersion(): void
    {
        $this->readServerValues();
    }

    public function save(AgentClient $agent, Processes $processes, PhpVersions $php): void
    {
        $site = $this->site();
        if ($site === null || $site->status->isBusy()) {
            return;
        }
        $this->resetErrorBag();
        $stacks = $this->apacheInstalled || $site->web_server === Site::APACHE ? array_keys(Site::STACKS) : [Site::NGINX];
        $this->validate([
            'phpVersion' => ['required', Rule::in($this->versions)],
            'webServer' => ['required', Rule::in($stacks)],
        ], [
            'webServer.in' => __('Apache is not installed.'),
        ], ['phpVersion' => __('PHP version'), 'webServer' => __('web server')]);

        $app = $site->laravelApp;
        if ($app?->php_requirement && ! PhpConstraint::allows($app->php_requirement, $this->phpVersion)) {
            $this->addError('phpVersion', __('The Laravel application needs PHP :php_requirement; PHP :php_version does not fit.', ['php_requirement' => $app->php_requirement, 'php_version' => $this->phpVersion]));

            return;
        }
        $settings = $this->canEditPhp($site) ? $this->phpSettings($site) : ($site->php_settings ?? []);
        if ($settings === null) {
            return;
        }
        $before = [$site->php_version, $site->web_server, $site->php_settings ?? []];
        if ($this->phpVersion === $before[0] && $this->webServer === $before[1] && $settings == $before[2]) {
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        if (! $this->apply($site, $this->phpVersion, $this->webServer, $settings, $agent, $processes)) {
            return;
        }
        // 手动设置的 Worker 不会被优化功能改动。
        foreach (['pm' => 'fpm_pm:', 'max_children' => 'fpm_children:'] as $field => $key) {
            if (($settings[$field] ?? null) != ($before[2][$field] ?? null)) {
                app(TuningSettings::class)->lock(Optimization::SITE_LOCKS, $key.$site->id, auth()->user());
            }
        }
        $this->dispatch('toast',
            message: __(':domain now runs with PHP :php_version and :stack_label.', ['domain' => $site->domain, 'php_version' => $site->php_version, 'stack_label' => $site->stackLabel()]),
            source: $this->getId(),
            undo: ['method' => 'undo', 'args' => $before],
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function undo(string $php, string $web, array $settings, AgentClient $agent, Processes $processes): void
    {
        $site = $this->site();
        if ($site === null || $site->status->isBusy() || ! array_key_exists($web, Site::STACKS) || ! in_array($php, $this->versions, true)) {
            return;
        }
        if (! $this->canEditPhp($site)) {
            $settings = $site->php_settings ?? [];
        }
        if ($this->apply($site, $php, $web, $settings, $agent, $processes)) {
            $this->phpVersion = $php;
            $this->webServer = $web;
            $this->fillPhp($settings);
            $this->readServerValues();
            $this->dispatch('toast', message: __('The previous settings were restored.'));
        }
    }

    /**
     * 停止站点的 PHP Worker；下一次请求会启动新的 Worker。
     */
    public function restartFpm(AgentClient $agent): void
    {
        $site = $this->site();
        if ($site === null || $site->status->isBusy()) {
            return;
        }
        try {
            $agent->call('php.restart', ['domain' => $site->domain], 60);
        } catch (AgentException $e) {
            $this->agentError = __('PHP-FPM could not be restarted: :value', ['value' => self::agentMessage($e)]);

            return;
        }
        $this->dispatch('toast', message: __('PHP-FPM restarted for :domain.', ['domain' => $site->domain]));
    }

    public function render(): View
    {
        $site = $this->site();
        if ($site === null) {
            return view('livewire.sites.gone');
        }

        return view('livewire.sites.php', [
            'site' => $site,
            'octane' => $site->laravelApp?->processes()->where('kind', 'octane')->where('enabled', true)->exists() ?? false,
            'canEdit' => $this->canEditPhp($site),
            'customerSite' => $site->customer() !== null,
            'memoryCap' => $site->customer()?->package?->max_php_memory_mb,
            'maxChildrenCap' => auth()->user()->is_admin ? 1000 : PhpVersions::CUSTOMER_MAX_CHILDREN,
        ])->title(__('PHP & Web Server · :domain · Cpx', ['domain' => $site->domain]));
    }

    /**
     * 使用新设置写入站点的配置；若服务器拒绝，站点保留（面板也显示）
     * 旧设置。
     */
    /**
     * @param  array<string, mixed>  $settings
     */
    private function apply(Site $site, string $php, string $web, array $settings, AgentClient $agent, Processes $processes): bool
    {
        $before = ['php_version' => $site->php_version, 'web_server' => $site->web_server, 'php_settings' => $site->php_settings];
        $site->fill(['php_version' => $php, 'web_server' => $web, 'php_settings' => $settings === [] ? null : $settings]);
        try {
            $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->fill($before);
            $this->phpVersion = $before['php_version'];
            $this->webServer = $before['web_server'];
            $this->fillPhp($before['php_settings'] ?? []);
            $this->agentError = __('The change could not be applied; the site is running with its previous settings: :value', ['value' => self::agentMessage($e)]);

            return false;
        }
        $site->save();
        $this->agentError = null;
        if ($before['php_version'] !== $php && $site->laravelApp?->status === LaravelAppStatus::Active) {
            // 队列 Worker、调度器和进程也使用这个 PHP 版本运行。
            try {
                $processes->apply($site->laravelApp);
            } catch (AgentException $e) {
                $this->agentError = __('The site is running with the new PHP but the Laravel processes could not be updated: :value', ['value' => self::agentMessage($e)]);
            }
        }

        return true;
    }

    private function canEditPhp(Site $site): bool
    {
        $user = auth()->user();

        return $user->is_admin || ($user->allows('php') && (bool) $site->customer()?->package?->allows('php'));
    }

    /**
     * 将表单转换为 php_settings，或在报告错误后返回 null。
     *
     * @return array<string, mixed>|null
     */
    private function phpSettings(Site $site): ?array
    {
        $admin = auth()->user()->is_admin;
        $customer = $site->customer();
        $cap = $customer?->package?->max_php_memory_mb;
        $childCap = $admin ? 1000 : PhpVersions::CUSTOMER_MAX_CHILDREN;
        $ini = [];
        foreach (PhpVersions::SITE_INI as $key => [$label, $type]) {
            $value = trim((string) ($this->ini[$key] ?? ''));
            if ($value === '') {
                continue;
            }
            $error = match ($type) {
                'size' => preg_match(PhpVersions::SIZE_PATTERN, $value) ? null : __('Enter a value like 128M, 1G or -1.'),
                'onoff' => in_array($value, ['On', 'Off'], true) ? null : __('Choose On or Off.'),
                default => preg_match('/^\d{1,7}$/', $value) ? null : __('Enter a number.'),
            };
            if ($error === null && $key === 'memory_limit' && $cap !== null) {
                $mb = PhpVersions::megabytes($value);
                if ($mb === null || $mb > $cap) {
                    $error = __('Your plan allows :capM at most.', ['cap' => $cap]);
                }
            }
            if ($error !== null) {
                $this->addError('ini.'.$key, $error);

                continue;
            }
            $ini[$key] = $type === 'size' ? strtoupper($value) : $value;
        }
        $post = PhpVersions::megabytes($ini['post_max_size'] ?? $this->serverValues['post_max_size'] ?? null);
        $upload = PhpVersions::megabytes($ini['upload_max_filesize'] ?? $this->serverValues['upload_max_filesize'] ?? null);
        if ($post !== null && $upload !== null && $upload > $post && ! $this->getErrorBag()->has('ini.post_max_size')) {
            $this->addError('ini.post_max_size', __('The form submission limit cannot be smaller than the file upload limit.'));
        }
        $custom = trim($this->custom);
        if ($custom !== '' && is_string($parsed = PhpVersions::parseCustom($custom, ! $admin && $customer !== null))) {
            $this->addError('custom', $parsed);
        }
        if (! array_key_exists($this->pm, PhpVersions::PM)) {
            $this->addError('pm', __('Invalid choice.'));
        }
        foreach (['maxChildren' => [1, $childCap], 'maxRequests' => [0, 1000000], 'requestTimeout' => [0, 86400]] as $field => [$min, $max]) {
            $v = trim($this->{$field});
            if ($v !== '' && (! preg_match('/^\d{1,7}$/', $v) || (int) $v < $min || (int) $v > $max)) {
                $this->addError($field, __('Enter a number between :min and :max.', ['min' => $min, 'max' => $max]));
            }
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return null;
        }
        $old = $site->php_settings ?? [];
        $out = array_filter([
            'ini' => $ini,
            'custom' => $custom,
            'pm' => $this->pm === 'ondemand' ? null : $this->pm,
            'max_children' => $this->maxChildren === '' ? null : (int) $this->maxChildren,
            'max_requests' => $this->maxRequests === '' ? null : (int) $this->maxRequests,
            'request_timeout' => $this->requestTimeout === '' ? null : (int) $this->requestTimeout,
            // 只有管理员才能为客户站点启用这些函数。
            'allow_functions' => $customer !== null && ($admin ? $this->allowFunctions : (bool) ($old['allow_functions'] ?? false)),
        ], fn ($v) => $v !== null && $v !== '' && $v !== [] && $v !== false);
        ksort($out);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $s
     */
    private function fillPhp(array $s): void
    {
        $this->ini = [];
        foreach (PhpVersions::SITE_INI as $key => $_) {
            $this->ini[$key] = (string) ($s['ini'][$key] ?? '');
        }
        $this->custom = (string) ($s['custom'] ?? '');
        $this->pm = (string) ($s['pm'] ?? 'ondemand');
        $this->maxChildren = isset($s['max_children']) ? (string) $s['max_children'] : '';
        $this->maxRequests = isset($s['max_requests']) ? (string) $s['max_requests'] : '';
        $this->requestTimeout = isset($s['request_timeout']) ? (string) $s['request_timeout'] : '';
        $this->allowFunctions = (bool) ($s['allow_functions'] ?? false);
    }

    /**
     * 所选版本的服务器级值，显示在站点保留这些值的位置。
     */
    private function readServerValues(): void
    {
        if (! preg_match('/^\d\.\d$/', $this->phpVersion)) {
            return;
        }
        try {
            $info = app(PhpVersions::class)->info($this->phpVersion);
        } catch (AgentException) {
            $this->serverValues = [];

            return;
        }
        app(PhpVersions::class)->remember($info);
        $this->serverValues = array_map('strval', array_intersect_key((array) ($info['values'] ?? []), PhpVersions::SITE_INI));
    }

    private function site(): ?Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'certificate', 'laravelApp')->find($this->siteId);
    }

    private static function agentMessage(AgentException $e): string
    {
        return $e instanceof AgentUnavailableException
            ? __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')
            : $e->reason;
    }
}
