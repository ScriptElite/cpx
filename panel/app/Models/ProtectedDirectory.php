<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 站点的某个文件夹，要求访客输入用户名和密码（HTTP 基本认证）。
 * 仅保存 SHA-512 crypt 哈希。
 */
#[Fillable(['site_id', 'path', 'realm', 'users'])]
#[Hidden(['users'])]
class ProtectedDirectory extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'users' => 'array',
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
     * @return list<string>
     */
    public function userNames(): array
    {
        return array_values(array_map(fn ($u) => (string) $u['name'], $this->users ?? []));
    }
}
