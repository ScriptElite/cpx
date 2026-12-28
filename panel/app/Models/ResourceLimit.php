<?php

namespace App\Models;

use App\Support\Num;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 对某站点 CPU、内存或 PHP worker 的临时上限。agent 会在 expires_at
 * 时自行结束该限制。
 */
#[Fillable(['site_id', 'cpu', 'memory_mb', 'php_workers', 'reason', 'source', 'user_id', 'expires_at', 'removed_at'])]
class ResourceLimit extends Model
{
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /**
     * 当前生效的限制。
     *
     * @param  Builder<ResourceLimit>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('removed_at')->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->removed_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * "CPU 50% · 1 GB 内存 · 4 PHP workers"。
     */
    public function summary(): string
    {
        $parts = [];
        if ($this->cpu) {
            $parts[] = 'CPU '.Num::percent($this->cpu);
        }
        if ($this->memory_mb) {
            $parts[] = __(':size memory', ['size' => $this->memory_mb >= 1024 && $this->memory_mb % 1024 === 0 ? ($this->memory_mb / 1024).' GB' : $this->memory_mb.' MB']);
        }
        if ($this->php_workers) {
            $parts[] = __(':php_workers PHP worker|:php_workers PHP workers', ['php_workers' => $this->php_workers]);
        }

        return implode(' · ', $parts);
    }
}
