<?php

namespace App\Livewire\Mail;

use App\Enums\MailDomainStatus;
use App\Livewire\Attributes\ForCustomers;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Mail\MailDns;
use App\Services\Mail\MailDomains;
use App\Services\Mail\MailSettings;
use App\Support\Hostnames;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 本服务器上所有启用了邮件的域名：邮箱、已用空间、垃圾邮件
 * 过滤器，以及其 DNS 记录是否已就位。
 */
#[Layout('components.layouts.app')]
#[Title('Email · Cpx')]
#[ForCustomers(feature: 'mail', except: ['setupServer'])]
class MailIndex extends Component
{
    use ChecksMailServer, WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** 空字符串表示所有域名，"problem" 表示需要关注的域名。 */
    #[Url(as: 'status', except: '')]
    public string $filter = '';

    public bool $enabling = false;

    public string $domain = '';

    public function mount(AgentClient $agent, MailSettings $settings): void
    {
        $this->refreshServer($agent, $settings);
        // 从站点页面点击“启用电子邮件”。
        $open = Hostnames::normalize((string) request()->query('enable', ''));
        if ($open !== '' && MailDomain::where('name', $open)->doesntExist() && (auth()->user()->is_admin || $this->candidates()->contains($open))) {
            $this->domain = $open;
            $this->enabling = true;
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function openEnable(): void
    {
        $this->reset('domain');
        $this->resetValidation();
        $this->enabling = true;
    }

    public function enable(MailDomains $domains): void
    {
        $this->domain = Hostnames::normalize($this->domain);
        $this->validate([
            'domain' => [
                'required',
                fn ($attr, $value, $fail) => Hostnames::isValidDomain($value) ? null : $fail(__('Enter a valid domain, for example example.com.')),
                Rule::unique('mail_domains', 'name')->where('status', '!=', MailDomainStatus::Deleting->value),
                fn ($attr, $value, $fail) => auth()->user()->is_admin || $this->candidates(withTaken: true)->contains($value)
                    ? null : $fail(__('You can turn on email only for the domains of your own sites.')),
                fn ($attr, $value, $fail) => $value === app(MailSettings::class)->hostname()
                    ? $fail(__('This is the mail server\'s own name; turn on email for the domain itself.')) : null,
            ],
        ], [
            'domain.unique' => __('Email is already on for this domain.'),
        ], [
            'domain' => __('domain'),
        ]);

        $existing = MailDomain::where('name', $this->domain)->first();
        $domain = $domains->enable($this->domain, Site::visibleTo(auth()->user())->where('domain', $this->domain)->first());
        $this->enabling = false;
        if ($existing !== null) {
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
        $domain = MailDomain::visibleTo(auth()->user())->find($id);
        if ($domain !== null) {
            $domains->disable($domain, purgeNow: $domain->mailboxes()->withTrashed()->doesntExist());
        }
    }

    public function render(MailDns $dns): View
    {
        $domains = MailDomain::visibleTo(auth()->user())
            ->with('site')
            ->withCount('mailboxes')
            ->withSum('mailboxes', 'usage_bytes')
            ->withSum('mailboxes', 'quota_mb')
            ->withCount(['mailboxes as unlimited_count' => fn ($q) => $q->where('quota_mb', 0)])
            ->when($this->search !== '', function ($q) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($this->search)).'%';
                $q->where('name', 'like', $term);
            })
            ->when($this->filter === 'problem', fn ($q) => $q->where('status', MailDomainStatus::Failed))
            ->orderBy('name')
            ->paginate(25);

        return view('livewire.mail.index', [
            'domains' => $domains,
            'dnsStates' => $domains->getCollection()->mapWithKeys(fn (MailDomain $d) => [$d->id => $dns->summary($d)]),
            'busy' => $domains->getCollection()->contains(fn (MailDomain $d) => $d->status->isBusy()),
            // 本服务器上尚未启用邮件的域名，在表单中提供选择。
            'candidates' => $this->candidates(),
        ]);
    }

    /**
     * 可以启用邮件的域名：对管理员而言是服务器上的每个站点和 DNS 区域，
     * 对客户而言是其自己的站点。
     *
     * @return Collection<int, string>
     */
    private function candidates(bool $withTaken = false): Collection
    {
        $user = auth()->user();
        $names = $user->is_admin
            ? Site::pluck('domain')->merge(DnsZone::pluck('name'))
            : Site::visibleTo($user)->pluck('domain');
        if (! $withTaken) {
            $names = $names->diff(MailDomain::pluck('name'));
        }

        return $names->unique()->sort()->values();
    }
}
