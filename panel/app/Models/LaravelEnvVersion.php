<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 保存前的 .env 内容。内容使用面板密钥加密，因此数据库转储不会
 * 携带应用的机密。
 */
#[Fillable(['laravel_app_id', 'content', 'summary', 'user_name'])]
class LaravelEnvVersion extends Model
{
    protected function casts(): array
    {
        return [
            'content' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }
}
