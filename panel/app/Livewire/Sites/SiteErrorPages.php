<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Sites\SiteDomains;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 错误页面：当 Web 服务器自身（而不是站点的 PHP 代码）返回 403、404
 * 或服务器错误（例如 PHP 无响应）时，访问者看到的页面，用于替代
 * Nginx 的默认页面。站点自身代码（Laravel、WordPress）产生的页面
 * 仍由其自行处理。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteErrorPages extends Component
{
    /** key => [显示的代码, 名称, 显示时机, 标题, 正文, 英文]. */
    public const PAGES = [
        '403' => ['403', 'Access denied', 'When directory listing is off, on blocked paths, and for those who fail password protection',
            'You do not have permission to view this page', 'The page you are looking for is protected or closed to access.', 'You do not have permission to view this page.'],
        '404' => ['404', 'Page not found', 'When a file that does not exist is requested (and the site\'s own code did not answer 404)',
            'Page not found', 'The page you are looking for may have been moved, deleted or never existed.', 'The page you are looking for could not be found.'],
        '50x' => ['500 · 502 · 504', 'Server error', 'When PHP or the application does not answer or times out',
            'There is a temporary problem', 'The site cannot answer right now. Please try again in a few minutes.', 'Something went wrong on our side. Please try again in a few minutes.'],
    ];

    public const MAX_BYTES = 256 * 1024;

    public int $siteId;

    public ?string $editing = null;

    public string $html = '';

    public ?string $resetting = null;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer')->findOrFail($this->siteId);
    }

    /**
     * Cpx 为 $key 生成的初始页面，使用站点的名称和
     * 面板用户的语言。
     */
    public static function template(string $key, string $domain): string
    {
        [$code, , , $title, $text, $english] = self::PAGES[$key];

        return view('sites.error-page', [
            'code' => $key === '50x' ? '500' : $code,
            'title' => __($title),
            'text' => __($text),
            // 其他语言的页面会附带一行英文，供外国访问者阅读。
            'english' => app()->getLocale() === 'en' ? null : $english,
            'domain' => $domain,
        ])->render();
    }

    public function openEdit(string $key): void
    {
        if (! isset(self::PAGES[$key])) {
            return;
        }
        $site = $this->site();
        $this->resetValidation();
        $this->html = $site->error_pages[$key] ?? self::template($key, $site->domain);
        $this->editing = $key;
    }

    public function closeEdit(): void
    {
        $this->editing = null;
    }

    public function save(SiteDomains $domains): void
    {
        $this->resetValidation();
        $key = $this->editing;
        if ($key === null || ! isset(self::PAGES[$key])) {
            return;
        }
        if (trim($this->html) === '') {
            $this->addError('html', __('Write the page\'s HTML; to go back to the web server\'s own page, use "Restore default".'));

            return;
        }
        if (strlen($this->html) > self::MAX_BYTES) {
            $this->addError('html', __('The page can be 256 KB at most.'));

            return;
        }
        $site = $this->site();
        $token = $this->remember($site, $key);
        // 注意：不能用 [...$pages, $key => $html] 展开。error_pages 从 JSON
        // 解出来时 "403"/"404" 已是整数键，展开会把它重编号为 0，
        // agent 会拒绝键 "0"。直接赋值可保留原键。
        $pages = $site->error_pages ?? [];
        $pages[$key] = $this->html;
        try {
            $domains->change($site, fn () => $site->update(['error_pages' => $pages]));
        } catch (AgentException $e) {
            $this->addError('html', __('The server could not save the page: :for_people', ['for_people' => $e->forPeople()]));

            return;
        }
        $this->editing = null;
        $this->dispatch('toast', message: __(':pages page saved.', ['pages' => self::PAGES[$key][1]]), source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function confirmReset(string $key): void
    {
        $this->resetting = isset(self::PAGES[$key]) ? $key : null;
    }

    public function restoreDefault(SiteDomains $domains): void
    {
        $key = $this->resetting;
        $this->resetting = null;
        $site = $this->site();
        if ($key === null || ! isset($site->error_pages[$key])) {
            return;
        }
        $token = $this->remember($site, $key);
        $pages = $site->error_pages;
        unset($pages[$key]);
        try {
            $domains->change($site, fn () => $site->update(['error_pages' => $pages ?: null]));
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The server could not apply the change: :for_people', ['for_people' => $e->forPeople()]));

            return;
        }
        $this->dispatch('toast', message: __('The web server\'s page is used for :pages.', ['pages' => self::PAGES[$key][1]]), source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function undo(SiteDomains $domains, string $token): void
    {
        $saved = Cache::pull('site-error-undo:'.$token);
        $site = $this->site();
        if ($saved === null || $saved['site_id'] !== $site->id) {
            return;
        }
        $pages = $site->error_pages ?? [];
        if ($saved['html'] === null) {
            unset($pages[$saved['key']]);
        } else {
            $pages[$saved['key']] = $saved['html'];
        }
        try {
            $domains->change($site, fn () => $site->update(['error_pages' => $pages ?: null]));
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not undo: :for_people', ['for_people' => $e->forPeople()]));

            return;
        }
        $this->dispatch('toast', message: __('Error page change undone.'));
    }

    /**
     * 保存页面当前的内容，用于撤销。
     */
    private function remember(Site $site, string $key): string
    {
        $token = Str::random(24);
        Cache::put('site-error-undo:'.$token, ['site_id' => $site->id, 'key' => $key, 'html' => $site->error_pages[$key] ?? null], SiteDomains::UNDO_SECONDS);

        return $token;
    }

    public function render(): View
    {
        $site = $this->site();

        return view('livewire.sites.error-pages', [
            'site' => $site,
            'pages' => $site->error_pages ?? [],
        ])->title(__('Error pages · :domain · Cpx', ['domain' => $site->domain]));
    }
}
