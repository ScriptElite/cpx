<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 站点关闭的一条 Core Rule Set 规则（全局或某个路径下），当该规则
 * 拦截站点自身的合法请求时使用。被放入回收站的排除项在服务器上已关闭，
 * 并等待撤销。
 */
#[Fillable(['site_id', 'rule_id', 'path', 'note', 'user_id'])]
class WafExclusion extends Model
{
    use SoftDeletes;

    protected $attributes = [
        'path' => '',
    ];

    protected function casts(): array
    {
        return [
            'rule_id' => 'integer',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pathLabel(): string
    {
        return $this->path === '' ? __('Whole site') : $this->path;
    }
}
