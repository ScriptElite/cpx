<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 可以在某个 Laravel 应用上工作的人员，带有一个角色。
 */
#[Fillable(['laravel_app_id', 'user_id', 'role'])]
class LaravelAppMember extends Model
{
    /** role => [标签, 该角色可执行的操作] */
    public const ROLES = [
        'owner' => ['Owner', 'Everything, including adding people, API keys, restoring from backup and removal'],
        'developer' => ['Developer', 'Deploys, previews, commands and Tinker, .env, queues, processes, taking backups, maintenance mode'],
        'viewer' => ['Read-only', 'Sees status, deployments and logs; cannot see .env or backups, cannot make changes'],
    ];

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
