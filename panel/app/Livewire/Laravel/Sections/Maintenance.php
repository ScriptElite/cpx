<?php

namespace App\Livewire\Laravel\Sections;

use App\Models\LaravelApp;
use App\Services\Laravel\Maintenance as MaintenanceMode;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Lazy;

/**
 * 维护模式。默认情况下，Nginx 会向除所列地址和持有绕过链接者之外的
 * 所有人显示 Cpx 的页面（或客户自己的 HTML），应用继续运行；
 * 也可以使用应用自身的 php artisan down。
 */
#[Lazy]
class Maintenance extends Section
{
    public const MAX_ALLOW = 64;

    public string $mode = 'cpx';

    public string $secret = '';

    public int $retry = 60;

    public string $allow = '';

    public string $html = '';

    public function mount(int $appId): void
    {
        parent::mount($appId);
        $app = $this->app();
        $this->mode = $app->maintenance_mode;
        $this->secret = $app->maintenance_secret ?? self::newSecret();
        $this->retry = $app->maintenance_retry;
        $this->allow = implode("\n", $app->maintenanceAllowList());
        $this->html = (string) $app->maintenance_html;
    }

    /**
     * 添加面板所看到的此浏览器来源地址。
     */
    public function addMine(): void
    {
        $ip = (string) request()->ip();
        if (self::validAddress($ip) && ! in_array($ip, preg_split('/\s+/', $this->allow), true)) {
            $this->allow = trim($this->allow."\n".$ip);
        }
    }

    public function regenerate(): void
    {
        $this->secret = self::newSecret();
    }

    public function down(MaintenanceMode $maintenance): void
    {
        $this->validateForm();
        $this->agentError = $maintenance->down($this->app(), $this->mode, $this->settings());
        if ($this->agentError === null) {
            $this->toast(true);
        }
    }

    public function up(MaintenanceMode $maintenance): void
    {
        $this->agentError = $maintenance->up($this->app());
        if ($this->agentError === null) {
            $this->toast(false);
        }
    }

    /**
     * 在 Nginx 显示页面时保存地址列表、页面和链接。
     */
    public function save(MaintenanceMode $maintenance): void
    {
        $app = $this->app();
        if (! $app->nginxMaintenance()) {
            return;
        }
        $this->validateForm();
        $this->agentError = $maintenance->web($app, ['maintenance_mode' => $this->mode === 'app' ? $app->maintenance_mode : $this->mode] + $this->settings());
        if ($this->agentError === null) {
            $this->dispatch('toast', message: __('Maintenance settings applied.'));
        }
    }

    private function validateForm(): void
    {
        $this->allow = implode("\n", array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $this->allow) ?: [])))));
        $this->validate([
            'mode' => ['required', Rule::in(array_keys(LaravelApp::MAINTENANCE_MODES))],
            'secret' => ['required', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'retry' => ['required', 'integer', 'between:0,86400'],
            'allow' => ['nullable', function ($attr, $value, $fail) {
                $lines = array_filter(explode("\n", (string) $value));
                if (count($lines) > self::MAX_ALLOW) {
                    $fail(__('At most :max_allow addresses can be written.', ['max_allow' => self::MAX_ALLOW]));
                }
                foreach ($lines as $line) {
                    if (! self::validAddress($line)) {
                        $fail(__(':line is not an IP address or network (for example 10.0.0.0/24).', ['line' => $line]));

                        return;
                    }
                }
            }],
            'html' => [Rule::requiredIf($this->mode === 'custom'), 'nullable', 'string', 'max:200000'],
        ], [
            'secret.regex' => __('Use only letters, digits, - and _.'),
            'html.required' => __('Write the HTML to show visitors.'),
        ], ['secret' => __('secret key'), 'retry' => __('retry time'), 'html' => 'sayfa']);
    }

    public static function validAddress(string $value): bool
    {
        if (str_contains($value, '/')) {
            [$ip, $bits] = explode('/', $value, 2);
            $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;

            return filter_var($ip, FILTER_VALIDATE_IP) !== false && ctype_digit($bits) && (int) $bits <= $max;
        }

        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return [
            'maintenance_secret' => $this->secret,
            'maintenance_retry' => $this->retry,
            'maintenance_allow' => $this->allow === '' ? null : $this->allow,
            'maintenance_html' => $this->html === '' ? null : $this->html,
        ];
    }

    private function toast(bool $down): void
    {
        $this->dispatch('toast',
            message: $down ? __('The application is in maintenance mode.') : __('The application is open again.'),
            source: $this->getId(),
            undo: ['method' => $down ? 'up' : 'down', 'args' => []],
        );
    }

    public function render(): View
    {
        $app = $this->app();
        $status = $this->agent('laravel.status', $app->agentApp(), []);
        $site = $app->site;
        $artisanDown = $status['maintenance'] ?? null;
        $down = $app->nginxMaintenance() || $artisanDown !== null;
        // 使用 artisan 进入维护时，链接就是当时设置的链接。
        $secret = $app->nginxMaintenance() ? (string) $app->maintenance_secret : ($artisanDown['secret'] ?? $this->secret);

        return view('livewire.laravel.sections.maintenance', [
            'app' => $app,
            'down' => $down,
            'nginx' => $app->nginxMaintenance(),
            'operate' => auth()->user()->canOnApp($app, 'operate'),
            'link' => $secret === '' ? null : ($site->hasHttps() ? 'https://' : 'http://').$site->domain.'/'.$secret,
            'visitor' => request()->ip(),
        ]);
    }

    private static function newSecret(): string
    {
        return Str::lower(Str::random(24));
    }
}
