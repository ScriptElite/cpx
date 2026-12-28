<?php

namespace App\Livewire\Ai;

use App\Models\AiEvent;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * AI 的审计日志：它读取、建议和执行的所有内容，
 * 以及人们做出的决定，最新的在前。
 */
#[Layout('components.layouts.app')]
#[Title('AI log · Cpx')]
class AiAudit extends Component
{
    use WithPagination;

    #[Url(as: 'type', except: '')]
    public string $type = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $type = isset(AiEvent::TYPES[$this->type]) || $this->type === 'changes' ? $this->type : '';
        $search = trim($this->search);

        return view('livewire.ai.audit', [
            'events' => AiEvent::with('user', 'conversation')
                ->when($type === 'changes', fn ($q) => $q->where('type', '!=', 'read'))
                ->when($type !== '' && $type !== 'changes', fn ($q) => $q->where('type', $type))
                ->when($search !== '', fn ($q) => $q->where('summary', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
                ->latest('created_at')->latest('id')
                ->paginate(50),
        ]);
    }
}
