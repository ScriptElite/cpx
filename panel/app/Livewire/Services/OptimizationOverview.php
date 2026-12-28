<?php

namespace App\Livewire\Services;

use App\Services\Tuning\AiNotes;
use App\Services\Tuning\Optimization;
use App\Services\Tuning\TuningSettings;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * 服务 → 优化：各服务共享的内存预算，优化功能所查看的
 * 服务器及其建议，以及此处的运行方式
 * （级别、维护窗口、内存限制）。
 */
class OptimizationOverview extends Component
{
    public string $level = TuningSettings::SUGGEST;

    public string $windowStart = '03:00';

    public string $windowEnd = '05:00';

    public string $memoryPercent = '80';

    public function mount(TuningSettings $settings): void
    {
        $this->level = $settings->level();
        [$this->windowStart, $this->windowEnd] = $settings->window();
        $this->memoryPercent = (string) $settings->memoryPercent();
    }

    public function save(TuningSettings $settings): void
    {
        abort_unless(auth()->user()->is_admin && ! auth()->user()->isReadOnly(), 403);
        $this->validate([
            'level' => ['required', 'in:'.implode(',', TuningSettings::LEVELS)],
            'windowStart' => ['required', 'date_format:H:i'],
            'windowEnd' => ['required', 'date_format:H:i', 'different:windowStart'],
            'memoryPercent' => ['required', 'integer', 'between:'.TuningSettings::MEMORY_MIN.','.TuningSettings::MEMORY_MAX],
        ], [], [
            'windowStart' => __('window start'), 'windowEnd' => __('window end'), 'memoryPercent' => __('memory limit'),
        ]);
        $settings->save($this->level, $this->windowStart, $this->windowEnd, (int) $this->memoryPercent);
        foreach (app(Optimization::class)->servers() as $s) {
            Optimization::forgetCount($s['unit']);
        }
        $this->dispatch('toast', message: __('Optimization settings saved.'));
    }

    public function render(Optimization $optimization, TuningSettings $settings): View
    {
        $servers = [];
        $budget = null;
        foreach ($optimization->servers() as $s) {
            $report = $settings->enabled() ? $optimization->report($s['unit']) : null;
            $servers[] = ['unit' => $s['unit'], 'name' => $s['name'], 'report' => $report];
            $b = $report['budget'] ?? null;
            if ($b === null) {
                continue;
            }
            if ($budget === null) {
                $budget = $b;

                continue;
            }
            // 每个服务的建议都从同一份内存预算中支取。
            foreach ($b['after'] as $part => $mb) {
                $more = $mb - ($b['now'][$part] ?? 0);
                $budget['after'][$part] = ($budget['after'][$part] ?? 0) + $more;
                $budget['used_after'] += $more;
            }
        }

        return view('livewire.services.optimization-overview', [
            'servers' => $servers,
            'budget' => $budget,
            'aiOn' => app(AiNotes::class)->available(),
            'enabled' => $settings->enabled(),
        ]);
    }
}
