<?php

namespace App\Livewire\Components;

use App\Models\ComponentOperation;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Livewire\Attributes\Json;
use Livewire\Attributes\Renderless;

/**
 * 软件操作的进度窗口（livewire.components.progress）：
 * 显示的是哪个操作及其运行日志，日志在写入的同时从代理读取。
 */
trait ShowsComponentOperations
{
    /** 正在显示进度的操作。 */
    public ?int $operationId = null;

    /**
     * 显示某一行上正在运行的操作的日志。
     */
    public function show(int $operationId): void
    {
        if (ComponentOperation::whereKey($operationId)->exists()) {
            $this->operationId = $operationId;
        }
    }

    public function closeOperation(): void
    {
        $this->operationId = null;
    }

    /**
     * 所显示操作的运行日志，从 $offset 开始。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, status: string, error?: ?string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $op = ComponentOperation::where('run', $run)->first();
        if ($op === null) {
            return null;
        }
        try {
            $chunk = app(AgentClient::class)->call('component.run.read', ['run' => $run, 'offset' => max(0, $offset)]);
        } catch (AgentException) {
            return ['data' => '', 'offset' => $offset, 'more' => false, 'done' => ! $op->isRunning(), 'status' => $op->status, 'error' => __('The server agent cannot be reached.')];
        }
        $next = (int) ($chunk['offset'] ?? 0);

        return [
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $next < (int) ($chunk['size'] ?? 0),
            'done' => ! $op->isRunning(),
            'status' => $op->status,
            'error' => $op->status === 'failed' ? $op->error : null,
        ];
    }
}
