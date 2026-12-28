<?php

use App\Models\LaravelApp;
use App\Services\Laravel\LaravelApps;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * 在 0.1.32 之前，每个队列工作进程都以面板自身的数据库连接名
     * （queue:work pgsql）连接服务器，并在启动时崩溃。重新写一次工作
     * 进程即可修复已完成配置的服务器。
     */
    public function up(): void
    {
        $apps = app(LaravelApps::class);
        LaravelApp::query()->whereHas('workers')->each(function (LaravelApp $app) use ($apps) {
            if (! $app->status->isBusy()) {
                $apps->syncProcesses($app);
            }
        });
    }

    public function down(): void {}
};
