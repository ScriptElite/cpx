<?php

namespace App\Livewire\Laravel;

use App\Models\LaravelApp;
use App\Services\Laravel\RunLogs;
use Livewire\Attributes\Json;
use Livewire\Attributes\Renderless;

/**
 * 让 <x-run-log> 在写入的同时读取此组件所属应用的部署或命令输出。
 */
trait ReadsRunLogs
{
    abstract protected function app(): ?LaravelApp;

    /**
     * $run 从 $offset 起的日志；当该运行不属于此应用时为 null。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $app = $this->app();

        return $app === null ? null : app(RunLogs::class)->read($app, $run, $offset);
    }
}
