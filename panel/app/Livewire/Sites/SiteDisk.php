<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Customers\Usage;
use App\Services\Stats\DiskBreakdown;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 磁盘占用：站点的空间由哪些部分组成（网站文件、邮件、数据库、
 * 应用备份），每 30 分钟或在收到请求时统计一次。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteDisk extends Component
{
    public int $siteId;

    public ?string $agentError = null;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser')->findOrFail($this->siteId);
    }

    public function measure(Usage $usage): void
    {
        $this->agentError = null;
        try {
            $usage->measureDisk(collect([$this->site()->systemUser]));
        } catch (AgentException $e) {
            $this->agentError = __('The disk could not be measured: :for_people', ['for_people' => $e->forPeople()]);

            return;
        }
        $this->dispatch('toast', message: __('Disk usage measured.'));
    }

    public function render(DiskBreakdown $disk): View
    {
        $site = $this->site();

        return view('livewire.sites.disk', [
            'site' => $site,
            'disk' => $disk->site($site),
            'customer' => $site->customer(),
        ])->title(__('Disk usage · :domain · Cpx', ['domain' => $site->domain]));
    }
}
