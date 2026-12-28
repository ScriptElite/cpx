<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 一次对 Claude 的请求所消耗的 token 与预估费用。
 */
#[Fillable(['user_id', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cost', 'created_at'])]
class AiUsage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_usage';

    protected function casts(): array
    {
        return ['cost' => 'float', 'created_at' => 'datetime'];
    }
}
