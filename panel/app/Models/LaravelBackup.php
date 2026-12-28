<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 一个 Laravel 应用的备份：其当前 release、.env、storage 和数据库，
 * 打包为一个归档，由 agent 保存在服务器上。
 */
#[Fillable(['laravel_app_id', 'key', 'kind', 'status', 'parts', 'part_sizes', 'size', 'release', 'database_driver', 'run', 'error', 'note', 'user_name', 'finished_at', 'restore_run', 'restore_status', 'restore_error', 'restored_at'])]
class LaravelBackup extends Model
{
    /** 备份可包含的内容，按顺序排列。 */
    public const PARTS = ['code' => 'Code', 'env' => '.env', 'storage' => 'storage', 'database' => 'Database'];

    public const KINDS = ['manual' => 'Manual', 'scheduled' => 'Scheduled', 'deploy' => 'Before deployment', 'restore' => 'Before restore'];

    protected $attributes = [
        'status' => 'running',
        'part_sizes' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'parts' => 'array',
            'part_sizes' => 'array',
            'finished_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }

    /**
     * "Code、.env、storage、Database"
     */
    public function partsLabel(): string
    {
        return implode(', ', array_map(fn (string $p) => self::PARTS[$p] ?? $p, array_values(array_intersect(array_keys(self::PARTS), $this->parts ?? []))));
    }

    public function kindLabel(): string
    {
        return ($this->kind === 'deploy' && $this->note) ? $this->note : (self::KINDS[$this->kind] ?? $this->kind);
    }

    /**
     * 归档在服务器上的名称：<key>.tar。
     */
    public function fileName(): string
    {
        return $this->app->site->domain.'-'.$this->created_at->format('Ymd-His').'.tar';
    }
}
