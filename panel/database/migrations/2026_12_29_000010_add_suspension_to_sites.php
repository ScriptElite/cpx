<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 站点暂停：管理员或站点所属客户可以让单个站点停止对外服务，访客看到
 * 预置的暂停页面，页面下方可以写一行原因。与客户级暂停（suspended_at
 * 在 customers 表）互相独立，二者都会让站点显示暂停页。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('provisioned_at');
            $table->string('suspend_reason', 120)->nullable()->after('suspended_at');
            // 谁按下的暂停；客户只能恢复自己暂停的站点。
            $table->unsignedBigInteger('suspended_by')->nullable()->after('suspend_reason');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['suspended_at', 'suspend_reason', 'suspended_by']);
        });
    }
};
