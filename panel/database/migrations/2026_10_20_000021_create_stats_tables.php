<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 统计：每个站点提供的服务量（一个月内按小时、两年内按天）、其背后
     * 的页面、来源、国家和机器人、每个邮件域的消息数、服务器按小时的
     * 资源使用情况，以及发送给客户的用量警告。
     */
    public function up(): void
    {
        $counts = function (Blueprint $table) {
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            // 当天首次出现的访客，按该小时统计（每日行：当天
            // 去重后的访客数）。
            $table->unsignedBigInteger('visitors')->default(0);
            $table->unsignedBigInteger('pages')->default(0);
            $table->unsignedBigInteger('bot_requests')->default(0);
            $table->unsignedBigInteger('bot_bytes')->default(0);
            $table->unsignedBigInteger('s2xx')->default(0);
            $table->unsignedBigInteger('s3xx')->default(0);
            $table->unsignedBigInteger('s4xx')->default(0);
            $table->unsignedBigInteger('s5xx')->default(0);
        };

        Schema::create('site_stats_hourly', function (Blueprint $table) use ($counts) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->timestamp('hour');
            $counts($table);
            $table->unique(['site_id', 'hour']);
            $table->index('hour');
        });

        // 按面板时区计的日期。
        Schema::create('site_stats_daily', function (Blueprint $table) use ($counts) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $counts($table);
            $table->unique(['site_id', 'day']);
            $table->index('day');
        });

        // 某站点某日排名靠前的页面、来源、国家和机器人；""
        // 汇总其余项。
        Schema::create('site_stats_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('kind', 10);
            $table->string('value', 255);
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedBigInteger('visitors')->default(0);
            $table->unique(['site_id', 'day', 'kind', 'value']);
            $table->index(['site_id', 'kind', 'day']);
        });

        Schema::create('mail_stats_daily', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 253);
            $table->date('day');
            $table->unsignedBigInteger('sent')->default(0);
            $table->unsignedBigInteger('received')->default(0);
            $table->unsignedBigInteger('rejected')->default(0);
            $table->unsignedBigInteger('bounced')->default(0);
            $table->unique(['domain', 'day']);
        });

        // 整台服务器，每小时一行，保留 400 天。
        Schema::create('server_stats', function (Blueprint $table) {
            $table->id();
            $table->timestamp('hour')->unique();
            $table->float('cpu')->default(0);
            $table->float('cpu_max')->default(0);
            $table->unsignedBigInteger('memory')->default(0);
            $table->unsignedBigInteger('memory_max')->default(0);
            $table->unsignedBigInteger('memory_total')->default(0);
            $table->unsignedBigInteger('disk_used')->nullable();
            $table->unsignedBigInteger('disk_total')->nullable();
            // 该小时内接收和发送的字节数。
            $table->unsignedBigInteger('net_rx')->default(0);
            $table->unsignedBigInteger('net_tx')->default(0);
            $table->float('load')->default(0);
        });

        // 服务器的分钟采样包含生成每小时行所需的数据。
        Schema::table('monitor_samples', function (Blueprint $table) {
            $table->unsignedBigInteger('memory_total')->nullable();
            $table->float('net_rx')->nullable();
            $table->float('net_tx')->nullable();
            $table->unsignedBigInteger('disk_used')->nullable();
            $table->unsignedBigInteger('disk_total')->nullable();
            $table->float('load')->nullable();
        });

        // 站点文件夹占用的空间，连同其账户主目录一起测量。
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedBigInteger('disk_bytes')->nullable();
        });

        // 就客户的磁盘或流量通过邮件发送的警告：每个级别一条，
        // 仅在用量降到该级别以下后才再次发送。
        Schema::create('usage_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('level', 8);
            $table->timestamp('sent_at');
            $table->unique(['customer_id', 'kind', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_notices');
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('disk_bytes'));
        Schema::table('monitor_samples', fn (Blueprint $table) => $table->dropColumn(['memory_total', 'net_rx', 'net_tx', 'disk_used', 'disk_total', 'load']));
        Schema::dropIfExists('server_stats');
        Schema::dropIfExists('mail_stats_daily');
        Schema::dropIfExists('site_stats_items');
        Schema::dropIfExists('site_stats_daily');
        Schema::dropIfExists('site_stats_hourly');
    }
};
