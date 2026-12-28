<?php

namespace App\Models;

use App\Models\Concerns\OwnedThroughAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * MySQL/MariaDB 或 PostgreSQL 上的数据库用户（登录名）。密码只存在
 * 于服务器上。已移入回收站的用户在撤销时限内等待，且无法访问任何
 * 数据库。
 */
#[Fillable(['server', 'name', 'system_user_id', 'hosts'])]
class DatabaseUser extends Model
{
    use HasFactory, OwnedThroughAccount, SoftDeletes;

    /** 访问级别：键 => [标签, 说明]。 */
    public const ACCESS = [
        'all' => ['Full access', 'Creates, changes and deletes tables; reads and writes data.'],
        'readwrite' => ['Read-write', 'Reads, adds, updates and deletes data; cannot touch the table structure.'],
        'readonly' => ['Read-only', 'Reads only.'],
    ];

    protected $attributes = [
        'hosts' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'hosts' => 'array',
        ];
    }

    /**
     * @return BelongsTo<SystemUser, $this>
     */
    public function systemUser(): BelongsTo
    {
        return $this->belongsTo(SystemUser::class);
    }

    /**
     * 该用户可使用的数据库，其访问级别在 pivot->access 中。
     *
     * @return BelongsToMany<Database, $this>
     */
    public function databases(): BelongsToMany
    {
        return $this->belongsToMany(Database::class, 'database_grants')->withPivot('access')->withTimestamps()->orderBy('name');
    }

    /**
     * "仅本服务器"或远程主机。
     */
    public function hostsLabel(): string
    {
        $hosts = $this->hosts ?? [];
        if ($hosts === []) {
            return __('This server only');
        }

        return in_array('%', $hosts, true) ? __('Anywhere') : implode(', ', $hosts);
    }

    public static function accessLabel(string $access): string
    {
        return self::ACCESS[$access][0] ?? $access;
    }
}
