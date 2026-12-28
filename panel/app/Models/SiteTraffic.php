<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 站点一个月内发送给访客的字节数。
 */
#[Fillable(['site_id', 'month', 'bytes'])]
class SiteTraffic extends Model
{
    protected $table = 'site_traffic';

    protected function casts(): array
    {
        return [
            'month' => 'date',
        ];
    }
}
