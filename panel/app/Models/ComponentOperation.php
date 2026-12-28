<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 对组件（Software）的一次安装、更新或移除，对某个 PHP 版本扩展的
 * 操作（action 为 ext-install 或 ext-remove，detail 为扩展名），或
 * 对 Ubuntu 软件包的升级（component 为 "system"，action 为
 * "packages"，packages 为所选包，为 null 时表示全部）；agent 将其
 * 步骤写入运行日志。
 */
#[Fillable(['component', 'action', 'detail', 'packages', 'status', 'run', 'error', 'user_id', 'finished_at'])]
class ComponentOperation extends Model
{
    protected $attributes = ['status' => 'queued'];

    protected function casts(): array
    {
        return ['finished_at' => 'datetime', 'packages' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    /**
     * @param  Builder<ComponentOperation>  $query
     */
    public function scopeRunning(Builder $query): void
    {
        $query->whereIn('status', ['queued', 'running']);
    }
}
