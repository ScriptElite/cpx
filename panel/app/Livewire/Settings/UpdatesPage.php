<?php

namespace App\Livewire\Settings;

use App\Models\PanelUpdate;
use App\Services\Updates\Updates;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 更新（设置，仅限管理员）：正在运行的 Cpx
 * 版本、带说明的更新版本、带实时显示步骤的一键更新、
 * 返回上一版本、更新历史和通道。更新运行期间面板会重启，
 * 因此其进度通过普通请求（UpdateProgressController）读取，
 * 这些请求会在重启期间持续重试。
 */
#[Layout('components.layouts.app')]
#[Title('Updates · Cpx')]
class UpdatesPage extends Component
{
    #[Url(except: 'history')]
    public string $tab = 'history';

    /** upgrade 或 rollback，在请求确认期间。 */
    public ?string $confirming = null;

    public string $channel = 'stable';

    public ?string $refused = null;

    public function mount(Updates $updates): void
    {
        if (! in_array($this->tab, ['history', 'policy'], true)) {
            $this->tab = 'history';
        }
        $this->channel = $updates->channel();
        $updates->reconcile();
    }

    public function check(Updates $updates): void
    {
        $this->refused = null;
        $result = $updates->check();
        if (is_string($result)) {
            $this->refused = $result;

            return;
        }
        $release = $updates->available($result);
        $this->dispatch('toast', message: $release ? __('Cpx :version is ready.', ['version' => $release['version']]) : __('Cpx is up to date.'));
    }

    public function ask(string $kind): void
    {
        if (in_array($kind, ['upgrade', 'rollback'], true)) {
            $this->refused = null;
            $this->confirming = $kind;
        }
    }

    public function confirm(Updates $updates): void
    {
        $kind = $this->confirming;
        $this->confirming = null;
        if ($kind === null) {
            return;
        }
        $result = $kind === 'rollback' ? $updates->rollback(auth()->user()) : $updates->start(auth()->user());
        if (is_string($result)) {
            $this->refused = $result;
        }
    }

    public function saveChannel(Updates $updates): void
    {
        $this->validate(['channel' => ['required', Rule::in(array_keys(Updates::CHANNELS))]]);
        $previous = $updates->channel();
        if ($previous === $this->channel) {
            return;
        }
        $updates->setChannel($this->channel);
        $updates->check();
        $this->dispatch('toast',
            message: __('Channel: :channels.', ['channels' => Updates::CHANNELS[$this->channel]]),
            source: $this->getId(),
            undo: ['method' => 'undoChannel', 'args' => [$previous]],
        );
    }

    public function undoChannel(string $previous, Updates $updates): void
    {
        if (array_key_exists($previous, Updates::CHANNELS)) {
            $updates->setChannel($previous);
            $this->channel = $previous;
            $updates->check();
        }
    }

    public function render(Updates $updates): View
    {
        $status = $updates->status(true, $error);
        $running = PanelUpdate::running()->latest('id')->first();
        $last = PanelUpdate::whereNotIn('status', PanelUpdate::RUNNING)->latest('id')->first();
        $releases = $updates->available($status) ? (array) $status['releases'] : [];

        return view('livewire.settings.updates', [
            'status' => $status,
            'agentError' => $status === null ? ($error ?: __('The server agent cannot be reached.')) : null,
            'releases' => $releases,
            'release' => $releases[0] ?? null,
            'running' => $running,
            // 运行结束后会在一段时间内显示，并提供撤销。
            'recent' => $last !== null && $running === null && $last->finished_at?->gt(now()->subMinutes(30)) ? $last : null,
            'history' => PanelUpdate::with('user')->latest('id')->limit(20)->get(),
            'blocked' => $updates->refusal($status, $error),
        ]);
    }
}
