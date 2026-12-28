<?php

namespace App\Console\Commands;

use App\Jobs\ApplySitePhp;
use App\Models\Setting;
use App\Services\System\SystemServices;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每分钟运行：读取哪些系统服务已停止或失败，供“概览”和菜单使用。
 * 更新后的首次运行还会重新写入客户的 PHP-FPM 池，使在 PHP 设置出现之前
 * 创建的站点也能获得禁用函数配置。
 */
#[Signature('cpx:services-check')]
#[Description('Record stopped or failed system services')]
class CheckServices extends Command
{
    public function handle(SystemServices $services): int
    {
        $error = null;
        if ($services->list($error) === null) {
            $this->warn($error ?? __('The server agent cannot be reached.'));

            return self::FAILURE;
        }
        if (! Setting::get('php.pools_synced', false)) {
            Setting::put('php.pools_synced', true);
            ApplySitePhp::forCustomers();
        }
        $n = count(SystemServices::problems());
        $this->info($n === 0 ? __('All services are running.') : __(':n service has stopped.|:n services have stopped.', ['n' => $n]));

        return self::SUCCESS;
    }
}
