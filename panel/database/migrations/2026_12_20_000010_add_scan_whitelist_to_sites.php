<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 站点的安全扫描白名单：每行一个匹配模式，扫描不会报告这些文件。
 * 例如对外提供下载的 zip、sql 文件，可以按域名单独放行。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->text('scan_whitelist')->nullable()->after('denied_paths');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('scan_whitelist');
        });
    }
};
