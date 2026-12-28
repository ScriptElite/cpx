<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 服务器拒绝其访客的国家（Security > IP blocks > Countries）。agent
 * 将该列表保存在 Nginx 中，当整个服务器对其关闭时，还会保存在
 * 防火墙中。
 */
#[Fillable(['code', 'user_id'])]
class CountryBlock extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
