<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 站点失败时所执行的操作："delete" 表示未完成的删除（站点页面会
     * 提供再次删除），否则为 null（创建或更改它；“重试”会再次执行）。
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('failed_action', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('failed_action'));
    }
};
