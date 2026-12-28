<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 一个 Laravel 应用的预览环境：部署在其独立子域名上的分支或 pull
 * request，拥有自己的站点、.env 和数据库。
 */
#[Fillable(['laravel_app_id', 'site_id', 'preview_app_id', 'name', 'branch', 'pr_number', 'pr_title', 'pr_url', 'source', 'status', 'error', 'created_by'])]
class LaravelPreview extends Model
{
    protected $attributes = [
        'source' => 'manual',
        'status' => 'creating',
    ];

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function previewApp(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'preview_app_id');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 预览的主机名：<name>.<应用的域名>。
     */
    public function domain(): string
    {
        return $this->name.'.'.$this->app->site->domain;
    }

    public function isBusy(): bool
    {
        return in_array($this->status, ['creating', 'deleting'], true);
    }
}
