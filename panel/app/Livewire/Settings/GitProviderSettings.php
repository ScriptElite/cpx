<?php

namespace App\Livewire\Settings;

use App\Models\GitAccount;
use App\Models\Setting;
use App\Services\Git\GitProviders;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * 工具与设置 → Git 提供方：让人们连接其 GitHub、GitLab 和 Bitbucket
 * 账户并从列表中选择仓库的 OAuth 应用。每个主机都需要在那里
 * 注册一个应用，并使用此面板的回调地址。
 */
#[Layout('components.layouts.app')]
#[Title('Git providers · Cpx')]
class GitProviderSettings extends Component
{
    /** @var array<string, array{client_id: string, client_secret: string, url: string}> */
    public array $form = [];

    /** 当前打开表单的主机，或 null。 */
    public ?string $editing = null;

    public ?string $turningOff = null;

    public function mount(GitProviders $providers): void
    {
        $this->loadForm($providers);
    }

    private function loadForm(GitProviders $providers): void
    {
        foreach ($providers->settings() as $key => $s) {
            $this->form[$key] = ['client_id' => $s['client_id'], 'client_secret' => '', 'url' => $s['url']];
        }
    }

    public function edit(string $key, GitProviders $providers): void
    {
        if (! isset(GitProviders::CLASSES[$key])) {
            return;
        }
        $this->resetValidation();
        $this->loadForm($providers);
        $this->editing = $key;
    }

    public function save(GitProviders $providers): void
    {
        $key = $this->editing;
        if ($key === null || ! isset(GitProviders::CLASSES[$key])) {
            return;
        }
        $saved = $providers->settings()[$key];
        $this->form[$key] = array_map(fn ($v) => trim((string) $v), $this->form[$key]);
        $this->validate([
            "form.{$key}.client_id" => ['required', 'max:200', 'regex:~^\S+$~'],
            "form.{$key}.client_secret" => [$saved['client_secret'] === null ? 'required' : 'nullable', 'max:500', 'regex:~^\S*$~'],
            "form.{$key}.url" => $key === 'gitlab' ? ['required', 'max:200', 'url:https', 'regex:~^https://[A-Za-z0-9.-]+(:[0-9]+)?/?$~'] : ['nullable'],
        ], [
            "form.{$key}.url.regex" => __('Enter only the server\'s address, for example https://gitlab.example.com.'),
        ], [
            "form.{$key}.client_id" => __('application ID'),
            "form.{$key}.client_secret" => __('secret key'),
            "form.{$key}.url" => __('server address'),
        ]);
        $providers->save($key, [
            'client_id' => $this->form[$key]['client_id'],
            'client_secret' => $this->form[$key]['client_secret'] !== '' ? $this->form[$key]['client_secret'] : null,
            'url' => $this->form[$key]['url'],
        ]);
        $this->editing = null;
        $this->form[$key]['client_secret'] = '';
        $this->dispatch('toast',
            message: __(':provider connection saved; people can now connect their accounts.', ['provider' => GitProviders::LABELS[$key]]),
            source: $this->getId(),
            undo: ['method' => 'restore', 'args' => [$key, $saved]],
        );
    }

    /**
     * 关闭某个主机：其保存的应用会被遗忘。已连接的
     * 账户仍然保留，在再次开启之前不会使用。
     */
    public function turnOff(GitProviders $providers): void
    {
        $key = $this->turningOff;
        $this->turningOff = null;
        if ($key === null || ! isset(GitProviders::CLASSES[$key])) {
            return;
        }
        $saved = $providers->settings()[$key];
        $providers->restore($key, ['client_id' => '', 'client_secret' => null, 'url' => $saved['url']]);
        $this->loadForm($providers);
        $this->dispatch('toast',
            message: __(':provider connection turned off.', ['provider' => GitProviders::LABELS[$key]]),
            source: $this->getId(),
            undo: ['method' => 'restore', 'args' => [$key, $saved]],
        );
    }

    /**
     * 撤销：恢复该主机之前的设置。
     *
     * @param  array{client_id: string, client_secret: ?string, url: string}  $settings
     */
    public function restore(string $key, array $settings, GitProviders $providers): void
    {
        if (! isset(GitProviders::CLASSES[$key])) {
            return;
        }
        $providers->restore($key, $settings);
        $this->loadForm($providers);
        $this->dispatch('toast', message: __('The change to the :provider connection was undone.', ['provider' => GitProviders::LABELS[$key]]));
    }

    public function render(GitProviders $providers): View
    {
        $settings = $providers->settings();
        $accounts = GitAccount::query()->selectRaw('provider, count(*) as total')->groupBy('provider')->pluck('total', 'provider');

        return view('livewire.settings.git-providers', [
            'rows' => collect(GitProviders::CLASSES)->map(function ($class, $key) use ($providers, $settings, $accounts) {
                $on = $providers->isConfigured($key);

                return [
                    'label' => GitProviders::LABELS[$key],
                    'on' => $on,
                    'client_id' => $settings[$key]['client_id'],
                    'has_secret' => $settings[$key]['client_secret'] !== null,
                    'url' => $settings[$key]['url'],
                    'callback' => $providers->callbackUrl($key),
                    'register' => $providers->make($key, ['client_id' => '', 'client_secret' => '', 'url' => $settings[$key]['url']])->registerUrl(),
                    'accounts' => (int) ($accounts[$key] ?? 0),
                ];
            }),
            'panelBase' => $providers->panelBase(),
            'named' => (bool) Setting::get('panel.hostname'),
        ]);
    }
}
