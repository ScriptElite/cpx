<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // cpx:uptime 每分钟以访客的方式访问一次站点。
            $table->boolean('uptime_enabled')->default(true);
            // 所检查的路径；null 表示 Laravel 健康检查路径或 "/"。
            $table->string('uptime_path', 200)->nullable();
            // up、down，或在站点首次应答前为 null。
            $table->string('uptime_state', 10)->nullable();
            $table->unsignedSmallInteger('uptime_failures')->default(0);
            $table->timestamp('uptime_checked_at')->nullable();
            $table->timestamp('uptime_since')->nullable();
            $table->unsignedInteger('uptime_ms')->nullable();
            $table->string('uptime_error', 300)->nullable();
            $table->string('uptime_cause', 300)->nullable();
        });

        // 按 15 分钟分桶的检查记录，保留 90 天。
        Schema::create('site_uptime', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->timestamp('bucket_at');
            $table->unsignedSmallInteger('checks')->default(0);
            $table->unsignedSmallInteger('failures')->default(0);
            // 成功检查的响应时间之和。
            $table->unsignedBigInteger('ms_total')->default(0);
            $table->unique(['site_id', 'bucket_at']);
        });

        Schema::create('site_outages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('error', 300);
            $table->string('cause', 300)->nullable();
            $table->timestamps();
            $table->index(['site_id', 'started_at']);
        });

        Schema::table('cron_jobs', function (Blueprint $table) {
            // 连续失败的运行次数，截至最近一次。
            $table->unsignedSmallInteger('failed_runs')->default(0);
        });

        Schema::table('laravel_apps', function (Blueprint $table) {
            // cpx:laravel-watch：最近几分钟内工作进程和进程的重启情况，
            // 以及调度器中失败的任务。
            $table->json('watch')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('laravel_apps', fn (Blueprint $table) => $table->dropColumn('watch'));
        Schema::table('cron_jobs', fn (Blueprint $table) => $table->dropColumn('failed_runs'));
        Schema::dropIfExists('site_outages');
        Schema::dropIfExists('site_uptime');
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['uptime_enabled', 'uptime_path', 'uptime_state', 'uptime_failures', 'uptime_checked_at', 'uptime_since', 'uptime_ms', 'uptime_error', 'uptime_cause']);
        });
    }
};
