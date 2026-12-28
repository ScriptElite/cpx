<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 站点一天的服务统计（按面板时区计算日期，保留两年）。
 */
#[Fillable(['site_id', 'day', 'requests', 'bytes', 'visitors', 'pages', 'bot_requests', 'bot_bytes', 's2xx', 's3xx', 's4xx', 's5xx'])]
class SiteStatDay extends Model
{
    protected $table = 'site_stats_daily';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['day' => 'date'];
    }
}
