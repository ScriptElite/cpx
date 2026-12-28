<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 某一站点（没有站点时为整个服务器）在一分钟内的资源使用情况。
 */
#[Fillable(['recorded_at', 'site_id', 'cpu', 'memory', 'io', 'requests', 'server_errors', 'php_busy', 'php_max', 'db_active', 'mail_per_hour', 'memory_total', 'net_rx', 'net_tx', 'disk_used', 'disk_total', 'load'])]
class MonitorSample extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime'];
    }
}
