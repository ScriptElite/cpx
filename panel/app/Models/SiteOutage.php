<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 站点无响应的一段时间：从第一次检查失败到其后第一次检查成功
 * （持续期间为 null）。
 */
#[Fillable(['site_id', 'started_at', 'ended_at', 'error', 'cause'])]
class SiteOutage extends Model
{
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 持续时长（仍在持续时计算到当前），以整分钟计，至少为 1。
     */
    public function minutes(): int
    {
        return max(1, (int) round($this->started_at->diffInSeconds($this->ended_at ?? now()) / 60));
    }
}
