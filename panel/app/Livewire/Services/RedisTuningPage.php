<?php

namespace App\Livewire\Services;

use App\Models\LaravelApp;
use App\Services\Tuning\Optimization;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 服务 → Redis（站点缓存）：Laravel 应用自带的 Redis 实例
 * 的优化建议，这些实例并不是独立于应用的
 * 服务。
 */
#[Layout('components.layouts.app')]
class RedisTuningPage extends Component
{
    public function render(): View
    {
        return view('livewire.services.redis-tuning-page', [
            'apps' => LaravelApp::with('site')->whereNotNull('redis_port')->get()->sortBy(fn ($a) => $a->site?->domain)->values(),
            'unit' => Optimization::REDIS,
        ])->title(__(':name · Services · Cpx', ['name' => __('Redis (site caches)')]));
    }
}
