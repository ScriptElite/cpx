<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // 这些开启时，暂存副本的 WordPress 不发送邮件，也不运行
            // WP-Cron（Cpx 的暂存插件）。
            $table->boolean('copy_blocks_mail')->default(true);
            $table->boolean('copy_blocks_cron')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['copy_blocks_mail', 'copy_blocks_cron']);
        });
    }
};
