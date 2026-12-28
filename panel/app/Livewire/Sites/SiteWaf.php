<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Livewire\Security\BlocksAddresses;
use App\Models\IpBlock;
use App\Models\Site;
use App\Models\WafExclusion;
use App\Services\Agent\AgentException;
use App\Services\Security\Waf;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 站点的 Web 应用防火墙：其模式（跟随服务器、关闭、仅记录或阻止）、
 * 因其拦截了站点自身的请求而被关闭的规则，以及防火墙在站点上捕获到的内容。
 * 客户的套餐包含站点安全功能时，可以自行管理其站点的 WAF；封锁某个地址
 * （影响整个服务器）仍由管理员负责。
 */
#[Layout('components.layouts.app')]
#[ForCustomers(feature: 'security', except: ['openBlock', 'saveBlock', 'unblock'])]
class SiteWaf extends Component
{
    use BlocksAddresses;

    public int $siteId;

    public const TABS = ['events' => 'Events', 'exceptions' => 'Rule exceptions'];

    #[Url(except: 'events')]
    public string $tab = 'events';

    /** '' 表示跟随服务器。 */
    public string $mode = '';

    public bool $excluding = false;

    public string $ruleId = '';

    public string $path = '';

    public string $note = '';

    /** 从 “安全 → WAF” 的 “命名例外” 打开。 */
    #[Url(as: 'rule', except: '')]
    public string $prefillRule = '';

    #[Url(as: 'path', except: '')]
    public string $prefillPath = '';

    public function mount(int $site): void
    {
        $model = Site::visibleTo(auth()->user())->findOrFail($site);
        $this->siteId = $model->id;
        $this->mode = (string) $model->waf_mode;
        if ($this->prefillRule !== '') {
            $this->ruleId = preg_replace('/\D/', '', $this->prefillRule);
            $this->path = $this->prefillPath;
            $this->excluding = true;
            $this->tab = 'exceptions';
            $this->prefillRule = $this->prefillPath = '';
        }
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer')->findOrFail($this->siteId);
    }

    public function saveMode(Waf $waf): void
    {
        $this->validate(['mode' => ['nullable', Rule::in(['', ...array_keys(Waf::MODES)])]]);
        $site = $this->site();
        $previous = (string) $site->waf_mode;
        if ($previous === $this->mode) {
            return;
        }
        try {
            $waf->setMode($site, $this->mode ?: null);
        } catch (AgentException $e) {
            $this->mode = $previous;
            $this->addError('mode', Waf::message($e));

            return;
        }
        $this->dispatch('toast',
            message: $site->domain.': WAF '.($this->mode === '' ? __('follows the server setting.') : __('in :mode mode.', ['mode' => mb_strtolower(__(Waf::MODES[$this->mode]))])),
            source: $this->getId(),
            undo: ['method' => 'undoMode', 'args' => [$previous]],
        );
    }

    public function undoMode(string $previous, Waf $waf): void
    {
        if ($previous !== '' && ! array_key_exists($previous, Waf::MODES)) {
            return;
        }
        try {
            $waf->setMode($this->site(), $previous ?: null);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: Waf::message($e));

            return;
        }
        $this->mode = $previous;
    }

    public function openExclude(?int $rule = null, string $path = ''): void
    {
        $this->resetValidation();
        $this->ruleId = $rule ? (string) $rule : '';
        $this->path = $path;
        $this->note = '';
        $this->excluding = true;
    }

    public function saveExclusion(Waf $waf): void
    {
        $this->resetValidation();
        $site = $this->site();
        $rule = (int) preg_replace('/\D/', '', $this->ruleId);
        $path = trim($this->path);
        $this->note = trim($this->note);
        $problems = $waf->problems($site, $rule, $path);
        if (mb_strlen($this->note) > 200) {
            $problems['note'] = __('The note can be 200 characters at most.');
        }
        if ($problems !== []) {
            foreach ($problems as $field => $message) {
                $this->addError($field === 'rule' ? 'ruleId' : $field, $message);
            }

            return;
        }
        try {
            $exclusion = $waf->exclude($site, $rule, $path, $this->note ?: null, auth()->user());
        } catch (AgentException $e) {
            $this->addError('ruleId', Waf::message($e));

            return;
        }
        $this->excluding = false;
        $this->dispatch('toast', message: $path === '' ? __('Rule :rule turned off for this site.', ['rule' => $rule]) : __('Rule :rule turned off under :path.', ['rule' => $rule, 'path' => $path]), source: $this->getId(),
            undo: ['method' => 'removeExclusion', 'args' => [$exclusion->id]]);
    }

    public function removeExclusion(int $id, Waf $waf): void
    {
        $exclusion = WafExclusion::where('site_id', $this->siteId)->find($id);
        if ($exclusion === null) {
            return;
        }
        try {
            $waf->removeExclusion($exclusion);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: Waf::message($e));

            return;
        }
        $this->dispatch('toast', message: __('Rule :rule_id turned on again.', ['rule_id' => $exclusion->rule_id]), source: $this->getId(),
            undo: ['method' => 'restoreExclusion', 'args' => [$exclusion->id]]);
    }

    public function restoreExclusion(int $id, Waf $waf): void
    {
        $exclusion = WafExclusion::onlyTrashed()->where('site_id', $this->siteId)->find($id);
        if ($exclusion === null) {
            return;
        }
        try {
            $waf->restoreExclusion($exclusion);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: Waf::message($e));
        }
    }

    public function render(Waf $waf): View
    {
        $site = $this->site();
        $installed = $waf->installed();
        $server = $installed ? $waf->server() : ['mode' => 'detect', 'paranoia' => 1];
        $events = [];
        $error = null;
        if ($installed) {
            try {
                $events = $waf->events(collect([$site]), limit: 50)['events'];
            } catch (AgentException $e) {
                $error = Waf::message($e);
            }
        }

        return view('livewire.sites.waf', [
            'site' => $site,
            'installed' => $installed,
            'server' => $server,
            'effective' => $site->waf_mode ?? $server['mode'],
            'exclusions' => WafExclusion::with('user')->where('site_id', $site->id)->orderBy('rule_id')->get(),
            'events' => $events,
            'wafError' => $error,
            'admin' => auth()->user()->is_admin,
            'blocked' => auth()->user()->is_admin ? IpBlock::active()->pluck('address')->all() : [],
        ])->title('WAF · '.$site->domain.' · Cpx');
    }
}
