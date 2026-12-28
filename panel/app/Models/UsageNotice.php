<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 通过邮件发送给客户的磁盘或流量警告（级别 warn 或 crit）。
 */
#[Fillable(['customer_id', 'kind', 'level', 'sent_at'])]
class UsageNotice extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
