<?php

namespace App\Livewire\Ssl;

use App\Enums\CertificateStatus;
use App\Livewire\Attributes\ForCustomers;
use App\Models\Certificate;
use App\Models\Site;
use App\Services\Ssl\Certificates;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 服务器上的每个站点（客户的自己的站点）及其
 * 证书状态。
 */
#[Layout('components.layouts.app')]
#[Title('SSL Certificates · Cpx')]
#[ForCustomers]
class SslIndex extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** 空字符串表示所有站点，"problem" 表示需要关注的站点。 */
    #[Url(as: 'status', except: '')]
    public string $filter = '';

    /** @var list<int> */
    public array $selected = [];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    /**
     * 为选中的站点申请 Let's Encrypt 证书（续期
     * 已有证书的站点）。
     */
    public function issueSelected(Certificates $certificates): void
    {
        $count = 0;
        foreach (Site::visibleTo(auth()->user())->with('certificate', 'certificates')->whereKey($this->selected)->get() as $site) {
            if ($site->status->isBusy() || $site->certificates->contains('status', CertificateStatus::Issuing)) {
                continue;
            }
            if ($site->certificate !== null && ! $site->certificate->isLetsEncrypt()) {
                // 上传的证书只能在站点自己的页面上替换。
                continue;
            }
            $certificate = $site->certificate;
            if ($certificate !== null) {
                $certificates->reissue($certificate);
            } else {
                $certificates->letsEncrypt($site);
            }
            $count++;
        }
        $this->selected = [];
        $this->dispatch('toast', message: match ($count) {
            0 => __('The selected sites have no certificate to get; uploaded certificates are changed on their own page.'),
            1 => __('Getting a Let\'s Encrypt certificate.'),
            default => __('Getting Let\'s Encrypt certificates for :count site.|Getting Let\'s Encrypt certificates for :count sites.', ['count' => $count]),
        });
    }

    public function render(): View
    {
        $user = auth()->user();
        $sites = Site::visibleTo($user)
            ->with('certificate', 'certificates')
            ->when($this->search !== '', function (Builder $q) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($this->search)).'%';
                $q->where('domain', 'like', $term);
            })
            ->when($this->filter === 'problem', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereNull('certificate_id')
                ->orWhereHas('certificate', fn (Builder $q) => $q->needsAttention())))
            ->orderBy('domain')
            ->paginate(25);

        // 面板和邮件服务器自己的证书由管理员
        // 负责。
        $admin = $user->is_admin;

        return view('livewire.ssl.index', [
            'sites' => $sites,
            'busy' => $sites->getCollection()->contains(fn (Site $s) => $s->sslState()->isBusy()),
            'attention' => $admin ? Certificate::attentionCount() : Certificate::attentionCount($user),
            'panel' => $admin ? Certificate::where('kind', 'panel')->first() : null,
            'mail' => $admin ? Certificate::where('kind', 'mail')->first() : null,
        ]);
    }
}
