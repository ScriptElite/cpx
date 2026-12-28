<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 站点自己的 Redis 实例参数。实例以站点账户身份运行，
 * 端口和密码由面板生成并保存，供 CMS 或应用填入设置。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedInteger('redis_port')->nullable()->unique()->after('php_settings');
            $table->text('redis_password')->nullable()->after('redis_port');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropUnique(['redis_port']);
            $table->dropColumn(['redis_port', 'redis_password']);
        });
    }
};
