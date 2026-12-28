<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Services\Sites\Uptime;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * 站点 → 概览 → 运行时间：cpx:uptime 最近 24 小时的检查结果，24 小时和
 * 30 天内的正常比例、响应时间、故障记录，以及设置（是否开启、检查的
 * 路径）。
 */
#[ForCustomers]
class SiteUptime extends Component
{
    #[Locked]
    public int $siteId;

    public bool $editing = false;

    public bool $enabled = true;

    public string $path = '';

    public function mount(int $siteId): void
    {
        $this->siteId = $siteId;
        abort_if($this->site() === null, 404);
    }

    public function openSettings(): void
    {
        $site = $this->site() ?? abort(404);
        $this->enabled = $site->uptime_enabled;
        $this->path = (string) $site->uptime_path;
        $this->resetErrorBag();
        $this->editing = true;
    }

    public function save(): void
    {
        $site = $this->site() ?? abort(404);
        $this->path = trim($this->path);
        $this->validate(['path' => ['nullable', 'string', 'max:200', 'regex:#^/[^\s]*$#']], ['path.regex' => __('The path must start with / and contain no spaces.')]);
        $changed = $site->uptime_path !== ($this->path ?: null);
        $site->forceFill([
            'uptime_enabled' => $this->enabled,
            'uptime_path' => $this->path ?: null,
        ]);
        if (! $this->enabled || $changed) {
            // 新地址（或不进行检查）会重新开始：当前未结束的故障会结束，
            // 站点将重新等待它的首个响应。
            $site->outages()->whereNull('ended_at')->update(['ended_at' => now()]);
            $site->forceFill(['uptime_state' => null, 'uptime_failures' => 0, 'uptime_error' => null, 'uptime_cause' => null, 'uptime_since' => null]);
        }
        $site->save();
        $this->editing = false;
        $this->dispatch('toast', message: $this->enabled ? __('Uptime monitoring settings saved.') : __('Uptime monitoring turned off.'));
    }

    private function site(): ?Site
    {
        return Site::visibleTo(auth()->user())->with('laravelApp', 'certificate', 'systemUser.customer')->find($this->siteId);
    }

    public function render(Uptime $uptime): View
    {
        $site = $this->site() ?? abort(404);

        return view('livewire.sites.uptime', [
            'site' => $site,
            'summary' => $uptime->summary($site),
            'defaultPath' => $site->laravelApp?->health_path ?: '/',
        ]);
    }
}
