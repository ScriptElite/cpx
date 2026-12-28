<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 站点某一天的热门页面、引荐来源、国家/地区或机器人中的一项；空值汇总其余部分。
 */
#[Fillable(['site_id', 'day', 'kind', 'value', 'requests', 'bytes', 'visitors'])]
class SiteStatItem extends Model
{
    protected $table = 'site_stats_items';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['day' => 'date'];
    }
}
