<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareZones;
use App\Services\Sites\SiteCache;
use App\Services\Sites\SiteDomains;
use App\Support\Num;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 缓存与速度：站点的页面缓存、浏览器缓存和压缩（SiteCache），
 * 在保存之前先由 Web 服务器试用，另外还有一个清空页面缓存的按钮。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteCaching extends Component
{
    public int $siteId;

    public bool $page = false;

    public int $pageMinutes = SiteCache::DEFAULT_MINUTES;

    public string $exclude = '';

    public bool $browser = false;

    public int $browserDays = SiteCache::DEFAULT_DAYS;

    public bool $gzip = false;

    public function mount(int $site): void
    {
        $site = Site::visibleTo(auth()->user())->findOrFail($site);
        $this->siteId = $site->id;
        $this->useSettings(SiteCache::settings($site));
    }

    /**
     * @param  array{page: bool, page_minutes: int, exclude: list<string>, browser: bool, browser_days: int, gzip: bool}  $s
     */
    private function useSettings(array $s): void
    {
        $this->page = $s['page'];
        $this->pageMinutes = $s['page_minutes'];
        $this->exclude = implode("\n", $s['exclude']);
        $this->browser = $s['browser'];
        $this->browserDays = $s['browser_days'];
        $this->gzip = $s['gzip'];
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer', 'laravelApp.processes')->findOrFail($this->siteId);
    }

    public function save(SiteDomains $domains): void
    {
        $this->resetValidation();
        $site = $this->site();
        $exclude = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $this->exclude) ?: []))));
        if (count($exclude) > SiteCache::MAX_EXCLUDE) {
            $this->addError('exclude', __('At most :count paths can be entered.', ['count' => SiteCache::MAX_EXCLUDE]));
        }
        foreach ($exclude as $path) {
            if (! preg_match(SiteCache::EXCLUDE_PATTERN, $path) || str_contains($path, '..')) {
                $this->addError('exclude', __(':path is not a valid path; it must start with / and contain no spaces or quotes.', ['path' => Str::limit($path, 60)]));
                break;
            }
        }
        if (! array_key_exists($this->pageMinutes, SiteCache::PAGE_MINUTES)) {
            $this->addError('pageMinutes', __('Choose a duration from the list.'));
        }
        if (! array_key_exists($this->browserDays, SiteCache::BROWSER_DAYS)) {
            $this->addError('browserDays', __('Choose a duration from the list.'));
        }
        if ($this->page && ($blocked = SiteCache::pageCacheBlocked($site)) !== null) {
            $this->addError('page', $blocked);
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        $cache = [
            'page' => $this->page,
            'page_minutes' => $this->pageMinutes,
            'exclude' => $exclude,
            'browser' => $this->browser,
            'browser_days' => $this->browserDays,
            'gzip' => $this->gzip,
        ];
        $before = $site->cache;
        if (SiteCache::settings($site) === $cache) {
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        try {
            $domains->change($site, fn () => $site->update(['cache' => $cache]));
        } catch (AgentException $e) {
            $this->addError('page', $e->forPeople());

            return;
        }
        $this->exclude = implode("\n", $exclude);
        $token = Str::random(24);
        Cache::put('site-cache-undo:'.$token, ['site_id' => $site->id, 'cache' => $before], SiteDomains::UNDO_SECONDS);
        $this->dispatch('toast', message: __('Cache settings applied.'), source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function undo(SiteDomains $domains, string $token): void
    {
        $saved = Cache::pull('site-cache-undo:'.$token);
        $site = $this->site();
        if ($saved === null || $saved['site_id'] !== $site->id) {
            return;
        }
        try {
            $domains->change($site, fn () => $site->update(['cache' => $saved['cache']]));
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not undo: :for_people', ['for_people' => $e->forPeople()]));

            return;
        }
        $this->useSettings(SiteCache::settings($site));
        $this->resetValidation();
        $this->dispatch('toast', message: __('Cache settings are back as they were.'));
    }

    public function purge(SiteCache $cache): void
    {
        try {
            $files = $cache->purge($this->site());
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The cache could not be cleared: :for_people', ['for_people' => $e->forPeople()]));

            return;
        }
        $this->dispatch('toast', message: $files > 0
            ? __('Cache cleared: :count pages removed.', ['count' => Num::format($files, 0)])
            : __('The cache was already empty.'));
    }

    /**
     * 从 Cloudflare 的缓存中清除站点的页面。
     */
    public function purgeCloudflare(CloudflareZones $cloudflare): void
    {
        try {
            $cloudflare->purge($this->site());
        } catch (CloudflareException $e) {
            $this->dispatch('toast', message: __('Cloudflare\'s cache could not be purged: :error', ['error' => $e->getMessage()]));

            return;
        }
        $this->dispatch('toast', message: __('Cloudflare\'s cache purged; pages are fetched again within seconds.'));
    }

    public function render(SiteCache $cache): View
    {
        $site = $this->site();
        $saved = SiteCache::settings($site);

        return view('livewire.sites.cache', [
            'site' => $site,
            'saved' => $saved,
            'usage' => $saved['page'] ? $cache->usage($site) : null,
            'blocked' => SiteCache::pageCacheBlocked($site),
            'cloudflare' => app(CloudflareZones::class)->zoneOf($site),
        ])->title(__('Cache and speed · :domain · Cpx', ['domain' => $site->domain]));
    }
}
