<?php

namespace App\Services\Tuning;

use App\Models\TuningChange;
use App\Models\User;
use App\Services\Agent\AgentException;
use App\Services\System\SystemServices;
use App\Support\Bytes;
use Illuminate\Support\Facades\Log;

/**
 * 应用并观察优化建议。变更经由 Targets 执行：数据库服务器的设置
 * （写入 Cpx 的调优文件并在运行中的服务器上设置，无需重启）或 PHP 的设置
 * （php.ini 默认值或站点的进程池；PHP-FPM 会重载）。在接下来的
 * WATCH_MINUTES 内每分钟检查一次服务器；如果服务停止，或机器开始使用交换区、
 * 内存耗尽，则旧值会自动恢复。已应用的变更可在 UNDO_DAYS 内撤销。
 */
class Tuner
{
    public const WATCH_MINUTES = 30;

    public const UNDO_DAYS = 7;

    /** 视为机器内存耗尽所用的交换区增长量。 */
    public const SWAP_GROWTH_MB = 256;

    /** 可用内存低于 RAM 的此比例时回滚变更。 */
    public const MIN_AVAILABLE = 0.03;

    public function __construct(
        private readonly SystemServices $services,
        private readonly Samples $samples,
        private readonly TuningSettings $settings,
        private readonly Targets $targets,
    ) {}

    /**
     * 立即应用建议，或将其安排到维护窗口。返回该变更，或无法执行的原因。
     * 其标题和标签以在各种语言下都可读的形式存储
     * （键为旧语言/历史遗留文本，"mb:4096"）。
     *
     * @param  array<string, mixed>  $suggestion  来自 MysqlAdvisor
     */
    public function apply(string $unit, array $suggestion, bool $now, ?User $user): TuningChange|string
    {
        if ($this->active($unit, $suggestion['key']) !== null) {
            return __('There is already a pending change for this setting.');
        }
        $current = $this->targets->current($unit, $suggestion['values']);
        if (is_string($current)) {
            return $current;
        }
        $change = TuningChange::create([
            'unit' => $unit,
            'key' => $suggestion['key'],
            'title' => $suggestion['title_key'] ?? $suggestion['title'],
            'from_values' => $current,
            'to_values' => $suggestion['values'],
            'from_label' => $suggestion['from_raw'] ?? $suggestion['from_label'],
            'to_label' => $suggestion['to_raw'] ?? $suggestion['to_label'],
            'status' => 'scheduled',
            'scheduled_for' => $now ? now() : $this->settings->nextWindow(now()),
            'user_id' => $user?->id,
        ]);
        if ($now) {
            $error = $this->execute($change);
            if ($error !== null) {
                return $error;
            }
        }

        return $change->fresh();
    }

    /**
     * 使变更生效并开始观察它；无法执行时返回原因。
     */
    public function execute(TuningChange $change): ?string
    {
        $result = $this->set($change->unit, $change->to_values);
        if (is_string($result)) {
            $change->update(['status' => 'failed', 'finished_at' => now(), 'note' => $result]);

            return $result;
        }
        $change->update([
            'status' => 'watching',
            'applied_at' => now(),
            'watch_until' => now()->addMinutes(self::WATCH_MINUTES),
            'baseline' => $this->memory($change->unit),
        ]);

        return null;
    }

    /**
     * 每分钟运行：在维护窗口内执行已计划的变更，并检查正在观察的变更。
     */
    public function tick(): void
    {
        if ($this->settings->inWindow(now())) {
            foreach (TuningChange::where('status', 'scheduled')->where('scheduled_for', '<=', now())->get() as $change) {
                $this->execute($change);
            }
        }
        foreach (TuningChange::where('status', 'watching')->get() as $change) {
            $this->check($change);
        }
    }

    public function check(TuningChange $change): void
    {
        $service = $this->services->find($change->unit);
        if ($service !== null && ! in_array($service['state'] ?? '', ['active', 'reloading'], true)) {
            $this->rollBack($change, __(':name stopped after the change.', ['name' => $service['name'] ?? $change->unit]));

            return;
        }
        $now = $this->memory($change->unit);
        $base = (array) $change->baseline;
        if ($now !== null && $base !== []) {
            $grown = $now['swap_used_mb'] - (int) ($base['swap_used_mb'] ?? 0);
            if ($grown > self::SWAP_GROWTH_MB) {
                $this->rollBack($change, __('After the change the server started swapping (:size).', ['size' => Bytes::format($grown << 20)]));

                return;
            }
            if ($now['memory_mb'] > 0 && $now['available_mb'] < self::MIN_AVAILABLE * $now['memory_mb']) {
                $this->rollBack($change, __('After the change the server was about to run out of free memory.'));

                return;
            }
        }
        if ($change->watch_until !== null && $change->watch_until->isPast()) {
            $change->update(['status' => 'applied']);
        }
    }

    /**
     * 自动恢复旧值并通知管理员。
     */
    public function rollBack(TuningChange $change, string $reason): void
    {
        $result = $this->set($change->unit, $change->from_values);
        $change->update([
            'status' => 'rolled_back',
            'finished_at' => now(),
            'note' => is_string($result) ? $reason.' '.__('The old value could not be restored: :error', ['error' => $result]) : $reason,
        ]);
        Log::warning('Tuning change rolled back', ['unit' => $change->unit, 'key' => $change->key, 'reason' => $reason]);
    }

    public function canUndo(TuningChange $change): bool
    {
        return in_array($change->status, TuningChange::IN_FORCE, true) && $change->applied_at?->gt(now()->subDays(self::UNDO_DAYS));
    }

    /**
     * 撤销已应用的变更；无法撤销时返回原因。
     */
    public function undo(TuningChange $change): ?string
    {
        if (! $this->canUndo($change)) {
            return __('This change can no longer be undone.');
        }
        $result = $this->set($change->unit, $change->from_values);
        if (is_string($result)) {
            return $result;
        }
        $change->update(['status' => 'undone', 'finished_at' => now()]);

        return null;
    }

    public function cancel(TuningChange $change): void
    {
        if ($change->status === 'scheduled') {
            $change->update(['status' => 'cancelled', 'finished_at' => now()]);
        }
    }

    /**
     * 隐藏一条建议一周。
     *
     * @param  array<string, mixed>  $suggestion
     */
    public function dismiss(string $unit, array $suggestion, ?User $user): void
    {
        TuningChange::create([
            'unit' => $unit, 'key' => $suggestion['key'], 'title' => $suggestion['title_key'] ?? $suggestion['title'],
            'from_values' => [], 'to_values' => $suggestion['values'], 'from_label' => $suggestion['from_raw'] ?? $suggestion['from_label'], 'to_label' => $suggestion['to_raw'] ?? $suggestion['to_label'],
            'status' => 'dismissed', 'finished_at' => now(), 'user_id' => $user?->id,
        ]);
    }

    /**
     * 某个设置已计划或正在观察中的变更。
     */
    public function active(string $unit, string $key): ?TuningChange
    {
        return TuningChange::where('unit', $unit)->where('key', $key)->whereIn('status', ['scheduled', 'watching'])->latest('id')->first();
    }

    /**
     * 设置服务的各项设置，其余设置保持不变。
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|string
     */
    private function set(string $unit, array $values): array|string
    {
        return $this->targets->set($unit, $values);
    }

    /**
     * 机器当前的内存情况，来自一次新的测量。
     *
     * @return array{memory_mb: int, available_mb: int, swap_used_mb: int}|null
     */
    private function memory(string $unit): ?array
    {
        try {
            $data = $this->samples->record($unit)->data;
        } catch (AgentException) {
            return null;
        }

        return [
            'memory_mb' => (int) ($data['memory_mb'] ?? 0),
            'available_mb' => (int) ($data['available_mb'] ?? 0),
            'swap_used_mb' => (int) ($data['swap_used_mb'] ?? 0),
        ];
    }
}
