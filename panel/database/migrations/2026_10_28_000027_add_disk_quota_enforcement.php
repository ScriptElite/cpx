<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 由文件系统用户配额实施的磁盘限制：管理员可给某个客户设置与套餐
     * 不同的磁盘上限（disk_override，disk_override_mb 为 null 表示不限
     * 制）；disk_full_at 为客户磁盘写满的时间（此后拒绝写入和接收邮件）；
     * quota_limit_bytes 为最近一次设置在账户 Linux 用户上的配额上限。
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('disk_override')->default(false)->after('package_id');
            $table->unsignedInteger('disk_override_mb')->nullable()->after('disk_override');
            $table->timestamp('disk_full_at')->nullable()->after('suspend_reason');
        });
        Schema::table('system_users', function (Blueprint $table) {
            $table->unsignedBigInteger('quota_limit_bytes')->nullable()->after('disk_measured_at');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['disk_override', 'disk_override_mb', 'disk_full_at']);
        });
        Schema::table('system_users', function (Blueprint $table) {
            $table->dropColumn('quota_limit_bytes');
        });
    }
};
