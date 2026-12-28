<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 失败的请求每天重试一次；从未到达 Let's Encrypt 的请求（查找或
     * 连接失败）则改为按 retry_at 在一小时内重试。
     */
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->timestamp('retry_at')->nullable()->after('attempted_at');
        });

        // 在配置 PowerDNS 期间因本服务器无法解析 Let's Encrypt
        // 而失败的请求：立即重试。
        DB::table('certificates')
            ->where('status', 'failed')
            ->where('last_error', 'like', '%lookup acme-v02.api.letsencrypt.org%')
            ->update(['retry_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropColumn('retry_at');
        });
    }
};
