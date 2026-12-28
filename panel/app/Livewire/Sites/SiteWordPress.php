<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Models\WordPressInstall;
use App\Models\WordPressOperation;
use App\Services\Agent\AgentException;
use App\Services\Laravel\MailEnv;
use App\Services\Sites\WordPressSites;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Json;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 站点的 WordPress 相关功能：将 WordPress 安装到网站根目录，或管理在那里
 * 找到的 WordPress；在还原点保护下更新它及其插件和主题；登录其管理后台；
 * 维护模式；安全加固。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteWordPress extends Component
{
    public int $siteId;

    #[Url(except: 'plugins')]
    public string $tab = 'plugins';

    /** @var list<array{path: string, version: string}>|null */
    public ?array $found = null;

    public ?string $agentError = null;

    /** 本次访问已从代理客户端读取安装信息后为 true。 */
    public bool $loaded = false;

    public bool $installing = false;

    public string $title = '';

    public string $adminUser = '';

    public string $adminEmail = '';

    public string $adminPassword = '';

    public string $locale = 'en_US';

    public bool $harden = true;

    /** @var array{core: bool, plugins: list<string>, themes: list<string>}|null */
    public ?array $pending = null;

    public ?int $logId = null;

    public ?int $restoreId = null;

    public bool $detaching = false;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
        if (! in_array($this->tab, ['plugins', 'themes', 'security', 'history'], true)) {
            $this->tab = 'plugins';
        }
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser', 'wordpress', 'laravelApp')->findOrFail($this->siteId);
    }

    private function wp(): ?WordPressInstall
    {
        $site = $this->site();

        return $site->wordpress?->setRelation('site', $site);
    }

    private function active(): ?WordPressInstall
    {
        $wp = $this->wp();

        return $wp !== null && $wp->isActive() && ! $wp->hasRunningOperation() ? $wp : null;
    }

    /**
     * 页面加载时运行：读取安装信息，或查找一个安装。
     */
    public function loadStatus(WordPressSites $wordpress): void
    {
        $this->loaded = true;
        $wp = $this->wp();
        if ($wp === null || $wp->status === WordPressInstall::FAILED) {
            $this->searchInstalls($wordpress);

            return;
        }
        if ($wp->isActive()) {
            $this->agentError = $wordpress->refresh($wp);
        }
    }

    public function refreshStatus(WordPressSites $wordpress): void
    {
        $wp = $this->wp();
        if ($wp?->isActive()) {
            $this->agentError = $wordpress->refresh($wp);
            if ($this->agentError === null) {
                $this->dispatch('toast', message: __('WordPress checked.'));
            }
        }
    }

    public function searchInstalls(WordPressSites $wordpress): void
    {
        try {
            $this->found = $wordpress->scan($this->site());
            $this->agentError = null;
        } catch (AgentException $e) {
            $this->found = [];
            $this->agentError = $e->reason ?: $e->getMessage();
        }
    }

    /**
     * 管理站点上找到的 WordPress。
     */
    public function adopt(int $index, WordPressSites $wordpress): void
    {
        $site = $this->site();
        $f = $this->found[$index] ?? null;
        if ($f === null || ($site->wordpress !== null && $site->wordpress->status !== WordPressInstall::FAILED)) {
            return;
        }
        $site->wordpress?->delete();
        $wordpress->adopt($site, $f['path']);
        $this->found = null;
        $this->dispatch('toast', message: __('The WordPress in :path is now managed by Cpx.', ['path' => $f['path']]),
            source: $this->getId(), undo: ['method' => 'detachQuietly', 'args' => []]);
    }

    public function openInstall(WordPressSites $wordpress): void
    {
        $site = $this->site();
        if (($refusal = $wordpress->installRefusal($site)) !== null) {
            $this->dispatch('toast', message: $refusal);

            return;
        }
        $this->resetValidation();
        $this->title = $site->domain;
        $this->adminUser = $site->systemUser->name;
        $this->adminEmail = (string) auth()->user()->email;
        $this->adminPassword = Str::password(20, symbols: false);
        $this->locale = app()->getLocale() === 'zh' ? 'zh_CN' : 'en_US';
        $this->harden = true;
        $this->installing = true;
    }

    public function newPassword(): void
    {
        $this->adminPassword = Str::password(20, symbols: false);
    }

    public function install(WordPressSites $wordpress): void
    {
        $site = $this->site();
        if (($site->wordpress !== null && $site->wordpress->status !== WordPressInstall::FAILED) || ($refusal = $wordpress->installRefusal($site)) !== null) {
            $this->installing = false;
            if (isset($refusal)) {
                $this->dispatch('toast', message: $refusal);
            }

            return;
        }
        $this->title = trim($this->title);
        $this->adminUser = trim($this->adminUser);
        $this->adminEmail = trim($this->adminEmail);
        $this->validate([
            'title' => ['required', 'max:200', 'not_regex:/[\r\n]/'],
            'adminUser' => ['required', 'max:60', 'regex:/^[A-Za-z0-9_.@-]+$/', 'not_in:admin,administrator,Admin,root'],
            'adminEmail' => ['required', 'email', 'max:100'],
            'adminPassword' => ['required', 'min:10', 'max:200', 'not_regex:/[\r\n]/'],
            'locale' => ['required', 'in:en_US,zh_CN'],
        ], [
            'adminUser.regex' => __('Use letters, digits and _ . @ -.'),
            'adminUser.not_in' => __('This is the first name attackers try; choose another.'),
        ], [
            'title' => __('site title'), 'adminUser' => __('username'), 'adminEmail' => __('email'), 'adminPassword' => __('password'),
        ]);
        try {
            $wordpress->install($site, [
                'title' => $this->title, 'admin_user' => $this->adminUser, 'admin_email' => $this->adminEmail,
                'admin_password' => $this->adminPassword, 'locale' => $this->locale, 'harden' => $this->harden,
            ], auth()->user());
        } catch (AgentException $e) {
            $this->addError('title', __('The database could not be created: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $this->installing = false;
        $this->reset('adminPassword');
        $this->dispatch('toast', message: __('Installing WordPress on :domain.', ['domain' => $site->domain]));
    }

    /**
     * 打开更新对话框：全部（所有可更新的项）、核心，
     * 或某个插件或主题。
     */
    public function confirmUpdate(string $what, string $name = ''): void
    {
        $wp = $this->active();
        if ($wp === null) {
            return;
        }
        $plugins = collect($wp->items('plugins'))->filter(fn ($i) => ($i['update'] ?? '') !== '');
        $themes = collect($wp->items('themes'))->filter(fn ($i) => ($i['update'] ?? '') !== '');
        $this->pending = match ($what) {
            'all' => ['core' => $wp->core_update !== null, 'plugins' => $plugins->pluck('name')->all(), 'themes' => $themes->pluck('name')->all()],
            'core' => ['core' => $wp->core_update !== null, 'plugins' => [], 'themes' => []],
            'plugins' => ['core' => false, 'plugins' => $plugins->pluck('name')->all(), 'themes' => []],
            'plugin' => ['core' => false, 'plugins' => $plugins->where('name', $name)->pluck('name')->all(), 'themes' => []],
            'theme' => ['core' => false, 'plugins' => [], 'themes' => $themes->where('name', $name)->pluck('name')->all()],
            default => null,
        };
        if ($this->pending !== null && ! $this->pending['core'] && $this->pending['plugins'] === [] && $this->pending['themes'] === []) {
            $this->pending = null;
        }
    }

    public function update(WordPressSites $wordpress): void
    {
        $wp = $this->active();
        $pending = $this->pending;
        $this->pending = null;
        if ($wp === null || $pending === null || $wp->site->isSuspended()) {
            return;
        }
        $operation = $wordpress->update($wp, (bool) $pending['core'], $pending['plugins'], $pending['themes'], auth()->user());
        $this->logId = $operation->id;
        $this->dispatch('toast', message: __('WordPress update started on :domain; a restore point is taken first.', ['domain' => $wp->site->domain]));
    }

    public function showLog(int $id): void
    {
        $this->logId = $this->wp()?->operations()->find($id)?->id;
    }

    public function closeLog(): void
    {
        $this->logId = null;
    }

    public function confirmRestore(int $id, WordPressSites $wordpress): void
    {
        $wp = $this->active();
        $this->restoreId = $wp !== null && $wordpress->restorable($wp)?->id === $id ? $id : null;
    }

    public function restore(WordPressSites $wordpress): void
    {
        $wp = $this->active();
        $id = $this->restoreId;
        $this->restoreId = null;
        $update = $wp !== null ? $wordpress->restorable($wp) : null;
        if ($update === null || $update->id !== $id) {
            return;
        }
        $operation = $wordpress->restore($wp, $update, auth()->user());
        $this->logId = $operation->id;
        $this->dispatch('toast', message: __('Returning WordPress on :domain to before the update.', ['domain' => $wp->site->domain]));
    }

    public function setMaintenance(bool $on, WordPressSites $wordpress): void
    {
        $wp = $this->active();
        if ($wp === null) {
            return;
        }
        try {
            $wordpress->maintenance($wp, $on);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not change maintenance mode: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $this->dispatch('toast', message: $on ? __('WordPress is in maintenance mode: visitors see the "briefly unavailable" page.') : __('WordPress left maintenance mode.'),
            source: $this->getId(), undo: ['method' => 'setMaintenance', 'args' => [! $on]]);
    }

    /**
     * 启用或停用某个插件，或启用某个主题。
     */
    public function switchItem(string $kind, string $name, string $action, WordPressSites $wordpress): void
    {
        $wp = $this->active();
        if ($wp === null || ! in_array($kind, ['plugin', 'theme'], true) || ! in_array($action, ['activate', 'deactivate'], true)) {
            return;
        }
        $before = collect($wp->items($kind.'s'))->firstWhere('name', $name);
        $previousTheme = $kind === 'theme' ? collect($wp->items('themes'))->firstWhere('status', 'active')['name'] ?? null : null;
        try {
            $item = $wordpress->item($wp, $kind, $name, $action);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not change it: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $label = $item['title'] ?? ($before['title'] ?? $name);
        $undo = match (true) {
            $kind === 'plugin' => ['method' => 'switchItem', 'args' => ['plugin', $name, $action === 'activate' ? 'deactivate' : 'activate']],
            $previousTheme !== null && $previousTheme !== $name => ['method' => 'switchItem', 'args' => ['theme', $previousTheme, 'activate']],
            default => null,
        };
        $message = match (true) {
            $kind === 'theme' => __('Theme :name activated.', ['name' => $label]),
            $action === 'activate' => __('Plugin :name activated.', ['name' => $label]),
            default => __('Plugin :name deactivated.', ['name' => $label]),
        };
        $this->dispatch('toast', message: $message, source: $this->getId(), undo: $undo);
    }

    public function setAutoUpdate(string $policy, WordPressSites $wordpress): void
    {
        $wp = $this->active();
        if ($wp === null || ! in_array($policy, WordPressSites::AUTO_UPDATES, true)) {
            return;
        }
        $before = (string) ($wp->state['auto_update_core'] ?? 'minor');
        try {
            $wordpress->autoUpdate($wp, $policy);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not change it: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $this->dispatch('toast', message: __('Automatic updates: :policy.', ['policy' => self::autoUpdateLabels()[$policy]]),
            source: $this->getId(), undo: ['method' => 'setAutoUpdate', 'args' => [$before]]);
    }

    /**
     * 打开或关闭某条加固规则。
     */
    public function setRule(string $rule, bool $on, WordPressSites $wordpress): void
    {
        $this->applyRules([$rule => $on], $wordpress);
    }

    public function hardenRecommended(WordPressSites $wordpress): void
    {
        $this->applyRules(array_fill_keys(WordPressSites::RECOMMENDED, true), $wordpress);
    }

    /**
     * 应用规则（名称 => 开启）；撤销会对同一批规则应用之前的状态。
     *
     * @param  array<string, bool>  $rules
     */
    public function applyRules(array $rules, WordPressSites $wordpress): void
    {
        $wp = $this->active();
        $rules = array_intersect_key(array_map(fn ($v) => (bool) $v, $rules), array_flip(WordPressSites::RULES));
        if ($wp === null || $rules === []) {
            return;
        }
        if ($wp->webPath() === null) {
            $rules = array_diff_key($rules, array_flip(WordPressSites::NGINX_RULES));
        }
        $now = (array) ($wp->state['hardening'] ?? []);
        $before = array_map(fn ($r) => (bool) ($now[$r] ?? false), array_combine(array_keys($rules), array_keys($rules)));
        try {
            $wordpress->harden($wp, $rules);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not apply the security setting: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $on = count(array_filter($rules));
        $message = count($rules) === 1
            ? ($on ? __(':rule: on.', ['rule' => self::ruleLabels()[array_key_first($rules)][0]]) : __(':rule: off.', ['rule' => self::ruleLabels()[array_key_first($rules)][0]]))
            : __('Recommended security settings applied.');
        $this->dispatch('toast', message: $message, source: $this->getId(), undo: ['method' => 'applyRules', 'args' => [$before]]);
    }

    public function detach(WordPressSites $wordpress): void
    {
        $this->detaching = false;
        $wp = $this->active();
        if ($wp === null) {
            return;
        }
        $path = $wp->path;
        try {
            $wordpress->detach($wp);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not stop managing it: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $this->found = null;
        $this->dispatch('toast', message: __('WordPress is no longer managed; its files stay in :path.', ['path' => $path]),
            source: $this->getId(), undo: ['method' => 'reattach', 'args' => [$path]]);
    }

    /**
     * “停止管理” 的撤销：再次管理同一个文件夹。
     */
    public function reattach(string $path, WordPressSites $wordpress): void
    {
        $site = $this->site();
        if ($site->wordpress === null && preg_match('~^[A-Za-z0-9_][A-Za-z0-9._/-]*$~', $path) && ! str_contains($path, '..')) {
            $wordpress->adopt($site, $path);
        }
    }

    /**
     * “管理” 的撤销：再次停止管理它。
     */
    public function detachQuietly(WordPressSites $wordpress): void
    {
        $wp = $this->active();
        if ($wp !== null) {
            try {
                $wordpress->detach($wp);
            } catch (AgentException) {
                $wp->delete();
            }
        }
    }

    /**
     * 某次操作从 $offset 开始的日志，供 <x-run-log> 使用。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $wp = $this->wp();

        return $wp === null ? null : app(WordPressSites::class)->read($wp, $run, $offset);
    }

    /**
     * @return array<string, string>
     */
    public static function autoUpdateLabels(): array
    {
        return [
            'minor' => __('Only security and maintenance releases'),
            'all' => __('All new versions'),
            'off' => __('Off'),
        ];
    }

    /**
     * 每条规则的名称及其作用。
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function ruleLabels(): array
    {
        return [
            'file_edit' => [__('Turn off the file editor'), __('Plugin and theme files cannot be edited from the dashboard; a hijacked account cannot touch the code.')],
            'config_perms' => [__('Protect wp-config.php'), __('The settings file (with the database password) can be read only by the site\'s user.')],
            'uploads_php' => [__('No PHP in uploads'), __('PHP files put in wp-content/uploads do not run; this stops backdoor uploads.')],
            'sensitive_files' => [__('Hide sensitive files'), __('wp-config.php, readme.html, license.txt and debug.log cannot be opened from outside.')],
            'xmlrpc' => [__('Turn off XML-RPC'), __('Used in password guessing attacks. Leave it on if you use the WordPress mobile app or Jetpack.')],
        ];
    }

    public function render(WordPressSites $wordpress): View
    {
        $site = $this->site();
        $wp = $site->wordpress?->setRelation('site', $site);
        $operations = $wp ? $wp->operations()->limit(30)->get() : collect();
        $state = (array) ($wp->state ?? []);

        return view('livewire.sites.wordpress', [
            'site' => $site,
            'wp' => $wp,
            'state' => $state,
            'plugins' => $wp ? $wp->items('plugins') : [],
            'themes' => $wp ? $wp->items('themes') : [],
            'operations' => $operations,
            'busy' => $operations->contains(fn (WordPressOperation $o) => $o->status->isBusy()),
            'installOp' => $wp?->status === WordPressInstall::INSTALLING || $wp?->status === WordPressInstall::FAILED ? $operations->firstWhere('kind', 'install') : null,
            'restorable' => $wp?->isActive() ? $wordpress->restorable($wp) : null,
            'refusal' => $wp === null || $wp->status === WordPressInstall::FAILED ? $wordpress->installRefusal($site) : null,
            'databaseName' => $wp === null || $wp->status === WordPressInstall::FAILED ? $wordpress->databaseName($site) : null,
            'log' => $this->logId ? $operations->firstWhere('id', $this->logId) : null,
            'restoreOp' => $this->restoreId ? $operations->firstWhere('id', $this->restoreId) : null,
            'rules' => self::ruleLabels(),
            // WordPress 通过 PHP 的 mail() 发送邮件，而本服务器拒绝站点使用它。
            'mailHost' => $wp?->isActive() && app(MailEnv::class)->available() ? app(MailEnv::class)->host() : null,
            'smtpPlugin' => $wp ? MailEnv::wordpressSmtpPlugin($wp->items('plugins')) : null,
            // 预发布副本（复制站点）：属于此站点的，或此副本对应的正式站点。
            'stagingOf' => $site->copy_of_id !== null ? $site->copyOf()->first() : null,
            'stagingCopies' => $site->copy_of_id === null && $wp?->isActive() ? $site->copies()->orderBy('domain')->get() : collect(),
            'canCopy' => $site->copy_of_id === null && $site->preview === null && ! auth()->user()->isReadOnly(),
        ])->title(__('WordPress · :domain · Cpx', ['domain' => $site->domain]));
    }
}
