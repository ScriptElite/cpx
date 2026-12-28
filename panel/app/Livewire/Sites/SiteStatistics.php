<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Stats\SiteStats;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 统计：某段时间内站点的访客数、页面浏览量、请求数和带宽，以及它们的
 * 图表，还有热门页面、来源、国家和机器人。数据由 Cpx 根据站点的访问
 * 日志统计；没有外部服务能看到访客。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteStatistics extends Component
{
    public int $siteId;

    #[Url(as: 'period', except: '30d')]
    public string $period = '30d';

    #[Url(except: 'page')]
    public string $tab = 'page';

    /** 图表显示的内容：访客、页面、请求或字节。 */
    #[Url(as: 'chart', except: 'visitors')]
    public string $metric = 'visitors';

    public const METRICS = ['visitors' => 'Visitors', 'pages' => 'Page views', 'requests' => 'Requests', 'bytes' => 'Bandwidth'];

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    public function switchTab(string $tab): void
    {
        $this->tab = $tab;
    }

    public function render(SiteStats $stats): View
    {
        $site = Site::visibleTo(auth()->user())->findOrFail($this->siteId);
        if (! isset(SiteStats::PERIODS[$this->period])) {
            $this->period = '30d';
        }
        if (! isset(SiteStats::TABS[$this->tab])) {
            $this->tab = 'page';
        }
        if (! isset(self::METRICS[$this->metric])) {
            $this->metric = 'visitors';
        }

        return view('livewire.sites.statistics', [
            'site' => $site,
            'totals' => $stats->totals([$site->id], $this->period),
            'series' => $stats->series([$site->id], $this->period),
            'items' => $stats->items([$site->id], $this->period, $this->tab),
            'countriesReady' => SiteStats::countriesReady(),
        ])->title(__('Statistics · :domain · Cpx', ['domain' => $site->domain]));
    }
}
