<?php

namespace App\Livewire\Settings;

use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 设置 → 活动日志：通过面板、API 和 AI 做了什么，
 * 由谁在何时完成，并在适用时提供撤销。
 */
#[Layout('components.layouts.app')]
#[Title('Activity log · Cpx')]
class AuditLogPage extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'who', except: '')]
    public string $who = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedWho(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $term = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower(trim($this->search))).'%';
        $entries = AuditEntry::query()
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q->whereRaw('lower(message) like ?', [$term])
                ->orWhereRaw('lower(section) like ?', [$term])->orWhereRaw('lower(actor) like ?', [$term])))
            ->when($this->who !== '', fn ($q) => match (true) {
                $this->who === 'api', $this->who === 'ai' => $q->where('via', $this->who),
                $this->who === 'customers' => $q->whereNotNull('customer_id'),
                ctype_digit($this->who) => $q->where('user_id', (int) $this->who),
                default => $q,
            })
            ->latest('id')
            ->paginate(50);

        return view('livewire.settings.audit', [
            'entries' => $entries,
            'admins' => User::where('is_admin', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
