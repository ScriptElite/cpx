<?php

use Illuminate\Console\Application;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('cpx:ssl-renew')->hourly()->withoutOverlapping();
Schedule::command('cpx:mail-usage')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('cpx:mail-senders')->hourlyAt(17)->withoutOverlapping();
Schedule::command('cpx:disk-usage')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('cpx:disk-quota')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cpx:laravel-backups')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cpx:components-check')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('cpx:monitor-record')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:terminal-sessions')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:backups')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cpx:update-check')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('cpx:files-trash')->dailyAt('03:40')->withoutOverlapping();
Schedule::command('cpx:security-scan')->weeklyOn(0, '03:20')->withoutOverlapping();
Schedule::command('cpx:fail2ban-sync')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:services-check')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:jobs-recover')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:notify')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cpx:settings-check')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:cron-history')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cpx:stats-collect')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:stats-rollup')->hourlyAt(3)->withoutOverlapping();
Schedule::command('cpx:stats-prune')->dailyAt('04:10')->withoutOverlapping();
Schedule::command('cpx:wordpress-check')->dailyAt('05:20')->withoutOverlapping();
Schedule::command('cpx:tuning-measure')->hourlyAt(7)->withoutOverlapping();
Schedule::command('cpx:tuning')->everyMinute()->withoutOverlapping();
Schedule::command('cpx:cloudflare-sync')->everyFiveMinutes()->withoutOverlapping();

// 卡住的检查不能堆积：timeout 会在 15 分钟后终止它，
// withoutOverlapping 可防止在其仍运行时启动下一次。
$stopped = fn (string $command, int $minutes) => (is_executable('/usr/bin/timeout') ? '/usr/bin/timeout -k 10 '.($minutes * 60).' ' : '')
    .Application::formatCommandString($command);

Schedule::exec($stopped('cpx:uptime', 15))->everyMinute()->withoutOverlapping(5);
Schedule::command('cpx:uptime --prune')->dailyAt('04:15')->withoutOverlapping();
Schedule::exec($stopped('cpx:laravel-watch', 15))->everyMinute()->withoutOverlapping(5);
Schedule::command('cpx:cloudflare-ips')->weeklyOn(1, '04:50')->withoutOverlapping();
