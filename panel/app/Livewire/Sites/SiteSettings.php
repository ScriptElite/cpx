<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Services\Security\Scans;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 站点设置：只作用于该域名的选项。目前是安全扫描白名单，
 * 用于放行站点对外提供的下载文件（zip、sql 等压缩包和数据库导出），
 * 扫描不再把它们当作暴露的文件报告。
 */
#[Layout('components.layouts.app')]
#[ForCustomers(feature: 'security')]
class SiteSettings extends Component
{
    /** 一个站点最多保留的白名单条数。 */
    public const MAX_PATTERNS = 100;

    public int $siteId;

    /** 每行一个匹配模式，例如 public_html/download/*.zip。 */
    public string $whitelist = '';

    public function mount(int $site): void
    {
        $site = Site::visibleTo(auth()->user())->findOrFail($site);
        $this->siteId = $site->id;
        $this->whitelist = implode("\n", $site->scanWhitelist());
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->findOrFail($this->siteId);
    }

    public function save(): void
    {
        $this->resetValidation();
        $patterns = [];
        foreach (preg_split('/\R/', $this->whitelist) ?: [] as $line) {
            $line = ltrim(trim($line), '/');
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (! preg_match('#^[A-Za-z0-9._~%@+\-*/?]+$#', $line) || str_contains($line, '..')) {
                $this->addError('whitelist', __('Each line is a path inside the site, such as public_html/download/*.zip; it may contain letters, digits and ._~%@+*-?/.'));

                return;
            }
            $patterns[] = $line;
        }
        if (count($patterns) > self::MAX_PATTERNS) {
            $this->addError('whitelist', __('At most :max patterns can be kept on a site.', ['max' => self::MAX_PATTERNS]));

            return;
        }
        $site = $this->site();
        $site->update(['scan_whitelist' => $patterns === [] ? null : array_values(array_unique($patterns))]);

        // 白名单立即生效：已经报告过、现在被放行的文件标记为已消失。
        foreach (SecurityFinding::where('site_id', $site->id)->where('status', 'open')->get() as $finding) {
            if (Scans::whitelisted($site, (string) $finding->path, (string) $finding->url)) {
                $finding->update(['status' => 'gone', 'resolved_at' => now()]);
            }
        }
        Scans::forget();

        $this->whitelist = implode("\n", $site->scanWhitelist());
        $this->dispatch('toast', message: __('Security scan whitelist saved.'));
    }

    public function render(): View
    {
        $site = $this->site();

        return view('livewire.sites.settings', ['site' => $site])
            ->title(__('Site settings · :domain · Cpx', ['domain' => $site->domain]));
    }
}
