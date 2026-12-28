<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 备份集中的一个归档：一个站点（其文件、数据库、邮件、证书以及面板
 * 对该站点的描述）或面板本身。
 */
#[Fillable(['backup_id', 'name', 'site_id', 'customer_id', 'size', 'parts', 'incremental', 'skipped', 'warnings', 'meta', 'status', 'error'])]
class BackupItem extends Model
{
    /** 归档的各部分，按 agent 的命名。 */
    public const PARTS = [
        'files' => 'Files',
        'home' => 'Account files',
        'databases' => 'Databases',
        'mail' => 'Email',
        'certificates' => 'SSL certificates',
        'laravel' => 'Laravel database',
        'database' => 'Panel database',
        'settings' => 'Panel settings',
        'agent' => 'Agent settings',
    ];

    protected $attributes = [
        'parts' => '{}',
        'incremental' => '[]',
        'skipped' => '{}',
        'warnings' => '[]',
        'status' => 'succeeded',
    ];

    protected function casts(): array
    {
        return [
            'parts' => 'array',
            'incremental' => 'array',
            'skipped' => 'array',
            'warnings' => 'array',
            'meta' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Backup, $this>
     */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 用户可见的归档：管理员可见全部，客户可见其自己站点的。
     *
     * @param  Builder<BackupItem>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->is_admin) {
            return;
        }
        if ($user->customer_id === null) {
            $query->whereRaw('false');

            return;
        }
        $query->where('name', '!=', 'panel')->where(fn ($q) => $q->where('customer_id', $user->customer_id)
            ->orWhereIn('site_id', Site::visibleTo($user)->select('sites.id')));
    }

    public function isPanel(): bool
    {
        return $this->name === 'panel';
    }

    public function isIncremental(): bool
    {
        return ($this->incremental ?? []) !== [];
    }

    /**
     * "Files、Databases、Email"
     */
    public function partsLabel(): string
    {
        return implode(', ', array_map(fn ($p) => self::PARTS[$p] ?? $p, array_values(array_intersect(array_keys(self::PARTS), array_keys(array_filter($this->parts ?? [], fn ($s) => $s !== null))))));
    }

    /**
     * 该归档所含的 Backup::RESTORE_PARTS 部分。
     *
     * @return list<string>
     */
    public function restorable(): array
    {
        $parts = $this->parts ?? [];
        $meta = $this->meta ?? [];
        $out = [];
        if (isset($parts['files']) || isset($parts['home'])) {
            $out[] = 'files';
        }
        if (isset($parts['databases']) || isset($parts['laravel'])) {
            $out[] = 'databases';
        }
        // 在目标端发现的备份会在获取后加以描述。
        $unknown = $this->meta === null;
        if (isset($parts['mail']) || ($meta['mail'] ?? null) !== null) {
            $out[] = 'mail';
        }
        if (($meta['dns'] ?? null) !== null || $unknown) {
            $out[] = 'dns';
        }
        if (isset($parts['certificates'])) {
            $out[] = 'certificates';
        }

        return $out;
    }

    /**
     * 下载时使用的归档文件名：coffee.example.com-20261019-0300.tar。
     */
    public function fileName(): string
    {
        return $this->name.'-'.$this->backup->created_at->format('Ymd-Hi').'.tar';
    }
}
