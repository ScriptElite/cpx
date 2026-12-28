<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Sites\SiteLogs as Logs;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 日志：站点访问日志和错误日志的末尾部分，输入时即时筛选，
 * 可要求实时跟随，也可完整下载。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteLogs extends Component
{
    public const COUNTS = [100, 500, 1000];

    public int $siteId;

    #[Url(as: 'type', except: 'access')]
    public string $kind = 'access';

    public string $filter = '';

    /** 仅显示失败的请求（4xx、5xx）或错误行。 */
    public bool $problems = false;

    public int $count = 100;

    /** 每隔几秒跟随日志。 */
    public bool $live = false;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser')->findOrFail($this->siteId);
    }

    public function switchTab(string $kind): void
    {
        $this->kind = $kind;
    }

    public function refresh(): void
    {
        // 渲染时会重新读取日志。
    }

    public function render(Logs $logs): View
    {
        $site = $this->site();
        $kinds = Logs::kinds($site);
        if (! isset($kinds[$this->kind])) {
            $this->kind = 'access';
        }
        if (! in_array($this->count, self::COUNTS, true)) {
            $this->count = 100;
        }
        $log = null;
        $error = null;
        try {
            $log = $logs->read($site, $this->kind);
        } catch (AgentException $e) {
            $error = __('The log could not be read: :for_people', ['for_people' => $e->forPeople()]);
        }

        return view('livewire.sites.logs', [
            'site' => $site,
            'kinds' => $kinds,
            'log' => $log,
            'error' => $error,
            'lines' => $log ? Logs::lines($log['content'], $log['truncated'], $this->kind, $this->filter, $this->problems, $this->count) : [],
        ])->title(__('Logs · :domain · Cpx', ['domain' => $site->domain]));
    }
}
