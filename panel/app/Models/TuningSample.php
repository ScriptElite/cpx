<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 数据库服务器的一次测量（agent service.measure）：机器信息、设置、
 * 自服务器启动以来的计数器及其开销最大的语句。
 */
#[Fillable(['unit', 'data', 'created_at'])]
class TuningSample extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
