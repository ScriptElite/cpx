<?php

namespace App\Livewire\Sites;

use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Files\WebTerminal;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * SSH 终端：在浏览器中运行的站点用户 Shell（WebTerminal）。管理员点击时
 * 页面会请求一个票据；浏览器中的终端（resources/js/terminal.js）会自行
 * 用它建立连接。
 */
#[Layout('components.layouts.app')]
class SiteTerminal extends Component
{
    public int $siteId;

    public function mount(int $site): void
    {
        abort_unless(auth()->user()->isFullAdmin(), 403);
        $this->siteId = Site::findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::with('systemUser.customer')->findOrFail($this->siteId);
    }

    /**
     * 新会话的票据，或 ['error' => 原因]。
     *
     * @return array<string, mixed>
     */
    public function start(WebTerminal $terminal): array
    {
        abort_unless(auth()->user()->isFullAdmin(), 403);
        $ticket = $terminal->open(auth()->user(), $this->site(), request()->ip());

        return is_string($ticket) ? ['error' => $ticket] : $ticket;
    }

    /**
     * 页面的连接已关闭：记录一次结束并说明原因。
     */
    public function ended(WebTerminal $terminal, string $id): ?string
    {
        abort_unless(auth()->user()->isFullAdmin(), 403);

        return $terminal->ended($this->site(), $id);
    }

    /**
     * 结束此账户的另一个已打开会话（另一个标签页、另一位
     * 管理员）。
     */
    public function endSession(WebTerminal $terminal, string $id): void
    {
        abort_unless(auth()->user()->isFullAdmin(), 403);
        $site = $this->site();
        try {
            $terminal->close($site->systemUser, $id);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: $e->forPeople());

            return;
        }
        $this->dispatch('toast', message: __('Terminal session closed.'));
    }

    public function render(WebTerminal $terminal): View
    {
        $site = $this->site();
        $refusal = $terminal->refusal(auth()->user(), $site);
        $open = $site->systemUser === null ? [] : array_values(array_filter($terminal->sessions($site->systemUser), fn ($s) => $s['state'] !== 'ended'));

        return view('livewire.sites.terminal', [
            'site' => $site,
            'account' => $site->systemUser,
            'refusal' => $refusal,
            'open' => $open,
            'idle' => WebTerminal::IDLE_MINUTES,
            'max' => WebTerminal::MAX_MINUTES,
        ])->title(__('SSH terminal · :domain · Cpx', ['domain' => $site->domain]));
    }
}
