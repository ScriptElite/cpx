<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Livewire\Security\HandlesFindings;
use App\Models\SecurityFinding;
use App\Models\SecurityScan;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Security\Scans;
use App\Services\Security\WebAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 站点的安全扫描：启动一次扫描，查看并修复发现的问题（每次修复都可撤销），
 * 以及访客不得访问的路径。客户的套餐包含站点安全功能时，可在自己的站点上
 * 使用。
 */
#[Layout('components.layouts.app')]
#[ForCustomers(feature: 'security')]
class SiteScan extends Component
{
    use HandlesFindings, WithPagination;

    public const TABS = ['findings' => 'Findings', 'blocked' => 'Blocked paths'];

    public int $siteId;

    #[Url(except: 'findings')]
    public string $tab = 'findings';

    #[Url(as: 'status', except: 'open')]
    public string $findingStatus = 'open';

    public bool $denying = false;

    public string $denyPath = '';

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer')->findOrFail($this->siteId);
    }

    protected function findingScope(): Builder
    {
        return SecurityFinding::visibleTo(auth()->user())->where('site_id', $this->siteId);
    }

    public function updatedFindingStatus(): void
    {
        $this->selected = [];
        $this->resetPage();
    }

    public function scan(Scans $scans): void
    {
        $scan = $scans->start($this->site(), 'manual', auth()->user());
        $this->dispatch('toast', message: is_string($scan) ? $scan : __('Scan started.'));
    }

    public function openDeny(): void
    {
        $this->resetValidation();
        $this->denyPath = '';
        $this->denying = true;
    }

    public function saveDeny(WebAccess $access): void
    {
        $this->resetValidation();
        $site = $this->site();
        $path = '/'.ltrim(trim($this->denyPath), '/');
        if ($path === '/' || ! WebAccess::validPath($path)) {
            $this->addError('denyPath', __('Write the path like /backup.sql or /old/; it may contain letters, digits and ._~%@+-.'));

            return;
        }
        if (in_array($path, $site->denied_paths ?? [], true)) {
            $this->addError('denyPath', __('This path is already blocked.'));

            return;
        }
        if (count($site->denied_paths ?? []) >= WebAccess::MAX_DENIED) {
            $this->addError('denyPath', __('At most :max_denied paths can be blocked on a site.', ['max_denied' => WebAccess::MAX_DENIED]));

            return;
        }
        try {
            $access->deny($site, [$path]);
        } catch (AgentException $e) {
            $this->addError('denyPath', WebAccess::message($e));

            return;
        }
        $this->denying = false;
        $this->dispatch('toast', message: __(':path can no longer be downloaded.', ['path' => $path]), source: $this->getId(), undo: ['method' => 'allow', 'args' => [$path]]);
    }

    public function allow(string $path, WebAccess $access): void
    {
        $site = $this->site();
        if (! in_array($path, $site->denied_paths ?? [], true)) {
            return;
        }
        try {
            $access->allow($site, [$path]);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: WebAccess::message($e));

            return;
        }
        $this->dispatch('toast', message: __(':path is reachable again.', ['path' => $path]), source: $this->getId(), undo: ['method' => 'deny', 'args' => [$path]]);
    }

    public function deny(string $path, WebAccess $access): void
    {
        $site = $this->site();
        if (! WebAccess::validPath($path) || $path === '/') {
            return;
        }
        try {
            $access->deny($site, [$path]);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: WebAccess::message($e));
        }
    }

    public function render(): View
    {
        $site = $this->site();
        $running = SecurityScan::running()->where(fn ($q) => $q->where('site_id', $site->id)->orWhere('scope', 'server'))->latest('id')->first();
        $last = SecurityScan::whereNotIn('status', ['queued', 'running'])->where('trigger', '!=', 'upload')
            ->where(fn ($q) => $q->where('site_id', $site->id)->orWhere('scope', 'server'))->latest('id')->first();
        $status = in_array($this->findingStatus, ['open', 'fixed', 'ignored'], true) ? $this->findingStatus : 'open';

        return view('livewire.sites.scan', [
            'site' => $site,
            'running' => $running,
            'last' => $last,
            'findings' => $this->findingScope()->with('resolver')->where('status', $status)->worstFirst()->paginate(50),
            'statusCounts' => $this->findingScope()->whereIn('status', ['open', 'fixed', 'ignored'])->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'denied' => $site->denied_paths ?? [],
        ])->title(__('Security scan · :domain · Cpx', ['domain' => $site->domain]));
    }
}
