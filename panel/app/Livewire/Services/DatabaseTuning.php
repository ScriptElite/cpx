<?php

namespace App\Livewire\Services;

use App\Models\TuningChange;
use App\Services\Agent\AgentException;
use App\Services\System\SystemServices;
use App\Services\Tuning\AiNotes;
use App\Services\Tuning\Optimization;
use App\Services\Tuning\Samples;
use App\Services\Tuning\Tuner;
use App\Services\Tuning\TuningSettings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * 服务 → MySQL（或 MariaDB、某个 PHP-FPM 版本、Nginx、PostgreSQL、
 * Memcached、站点的 Redis 实例）→ 建议：上周的测量结果
 * 说明了什么，带有“应用”、“今晚应用”和“忽略”的建议，
 * 正在观察或回滚的更改，状态良好的设置，
 * 以及针对数据库服务器的慢查询语句。
 */
class DatabaseTuning extends Component
{
    #[Locked]
    public string $unit;

    /** 当前打开了“应用”对话框的建议。 */
    public ?string $confirming = null;

    /** now 或 window */
    public string $when = 'now';

    public ?string $error = null;

    public function mount(string $unit): void
    {
        abort_unless(Optimization::supports($unit), 404);
        $this->unit = $unit;
    }

    public function measure(Samples $samples, Optimization $optimization): void
    {
        try {
            $samples->record($this->unit);
        } catch (AgentException $e) {
            $this->error = SystemServices::message($e);

            return;
        }
        $this->error = null;
        $optimization->refreshAi($this->unit);
        $this->dispatch('toast', message: __('Measured.'));
    }

    public function confirm(string $key, TuningSettings $settings): void
    {
        $this->confirming = $key;
        // 需要重启的更改优先安排到维护窗口。
        $this->when = $settings->level() === TuningSettings::WINDOW || Optimization::disruption($this->unit, $key) === 'restart' ? 'window' : 'now';
    }

    public function apply(Optimization $optimization, Tuner $tuner, TuningSettings $settings): void
    {
        $key = $this->confirming;
        $this->confirming = null;
        $suggestion = $key ? $optimization->suggestion($this->unit, $key) : null;
        if ($suggestion === null || $suggestion['blocked'] !== null || $settings->isLocked($this->unit, $key)) {
            $this->error = __('This suggestion no longer applies; the page was refreshed.');

            return;
        }
        $now = $this->when === 'now' && $settings->level() !== TuningSettings::WINDOW;
        $result = $tuner->apply($this->unit, $suggestion, $now, auth()->user());
        if (is_string($result)) {
            $this->error = __('Could not be applied; the previous value stays: :error', ['error' => $result]);

            return;
        }
        $this->error = null;
        $this->dispatch('toast', message: $now
            ? __(':title: applied, watched for :minutes minutes.', ['title' => $result->title, 'minutes' => Tuner::WATCH_MINUTES])
            : __(':title: will be applied in the maintenance window.', ['title' => $result->title]));
    }

    public function applyTonight(string $key, TuningSettings $settings, Optimization $optimization, Tuner $tuner): void
    {
        $this->confirming = $key;
        $this->when = 'window';
        $this->apply($optimization, $tuner, $settings);
    }

    public function dismiss(string $key, Optimization $optimization, Tuner $tuner): void
    {
        if ($suggestion = $optimization->suggestion($this->unit, $key)) {
            $tuner->dismiss($this->unit, $suggestion, auth()->user());
            $this->dispatch('toast', message: __('The suggestion will not be shown for 7 days.'));
        }
    }

    public function cancel(int $id, Tuner $tuner): void
    {
        $tuner->cancel(TuningChange::where('unit', $this->unit)->findOrFail($id));
        $this->dispatch('toast', message: __('Scheduled change cancelled.'));
    }

    public function undo(int $id, Tuner $tuner): void
    {
        $error = $tuner->undo(TuningChange::where('unit', $this->unit)->findOrFail($id));
        if ($error !== null) {
            $this->error = $error;

            return;
        }
        $this->dispatch('toast', message: __('Previous value restored.'));
    }

    public function render(Optimization $optimization, TuningSettings $settings, Tuner $tuner): View
    {
        Optimization::forgetCount($this->unit);
        $level = $settings->level();
        $report = $level === TuningSettings::OFF ? null : $optimization->report($this->unit);
        $confirm = null;
        if ($this->confirming && $report) {
            $confirm = collect($report['cards'])->first(fn ($c) => $c['key'] === $this->confirming && $c['state'] === 'new');
        }

        return view('livewire.services.database-tuning', [
            'level' => $level,
            'report' => $report,
            'confirm' => $confirm,
            'aiOn' => app(AiNotes::class)->available(),
            'window' => $settings->window(),
            'nextWindow' => $settings->nextWindow(now()),
            'tuner' => $tuner,
        ]);
    }
}
