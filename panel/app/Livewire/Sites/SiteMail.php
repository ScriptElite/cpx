<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Livewire\Mail\ChecksMailServer;
use App\Models\MailDomain;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Mail\MailDomains;
use App\Services\Mail\MailSettings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 站点内的邮件：为站点的域名开启邮件，并在不离开站点的情况下管理其
 * 邮箱、转发和设置。菜单中的 “Email” 仍是服务器上所有邮件域名的列表。
 */
#[Layout('components.layouts.app')]
#[ForCustomers(feature: 'mail', except: ['setupServer'])]
class SiteMail extends Component
{
    use ChecksMailServer;

    public int $siteId;

    public function mount(int $site, AgentClient $agent, MailSettings $settings): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
        $this->refreshServer($agent, $settings);
    }

    public function enable(MailDomains $domains, MailSettings $settings): void
    {
        $site = $this->site();
        if ($this->domain($site) !== null) {
            return;
        }
        if ($site->domain === $settings->hostname()) {
            $this->dispatch('toast', message: __('This is the mail server\'s own name; turn on email for the domain itself.'));

            return;
        }
        $existing = MailDomain::where('name', $site->domain)->exists();
        $domain = $domains->enable($site->domain, $site);
        if ($existing) {
            $this->dispatch('toast', message: __('Email turned on again for :name; the mailboxes are back.', ['name' => $domain->name]));

            return;
        }
        $this->dispatch('toast',
            message: __('Email turned on for :name.', ['name' => $domain->name]),
            source: $this->getId(),
            undo: ['method' => 'undoEnable', 'args' => [$domain->id]],
        );
    }

    public function undoEnable(int $id, MailDomains $domains): void
    {
        $domain = MailDomain::visibleTo(auth()->user())->where('site_id', $this->siteId)->find($id);
        if ($domain !== null) {
            $domains->disable($domain, purgeNow: $domain->mailboxes()->withTrashed()->doesntExist());
        }
    }

    public function render(): View
    {
        $site = $this->site();
        $domain = $this->domain($site);

        // 站点的其他名称，它们可以拥有自己的邮件。
        $aliases = collect($site->aliases ?? [])->reject(fn ($name) => str_starts_with($name, 'www.'))->values();
        $aliasMail = MailDomain::visibleTo(auth()->user())->whereIn('name', $aliases)->pluck('id', 'name');

        return view('livewire.sites.mail', [
            'site' => $site,
            'domain' => $domain,
            'aliases' => $aliases,
            'aliasMail' => $aliasMail,
        ])->title(__(':domain · Email · Cpx', ['domain' => $site->domain]));
    }

    /**
     * 站点的邮件域名，在其邮件正被关闭时也会返回（此时其页面
     * 会提供撤销）。
     */
    private function domain(Site $site): ?MailDomain
    {
        return MailDomain::visibleTo(auth()->user())->where('name', $site->domain)->first();
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'certificate')->findOrFail($this->siteId);
    }
}
