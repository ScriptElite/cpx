<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 整个服务器一小时的数据：CPU、内存、磁盘、网络和负载（保留 400 天）。
 */
#[Fillable(['hour', 'cpu', 'cpu_max', 'memory', 'memory_max', 'memory_total', 'disk_used', 'disk_total', 'net_rx', 'net_tx', 'load'])]
class ServerStat extends Model
{
    protected $table = 'server_stats';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['hour' => 'datetime'];
    }
}
