<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 从“软件 → Ubuntu 更新”请求升级的 Ubuntu 软件包（null 表示全部）。
     */
    public function up(): void
    {
        Schema::table('component_operations', function (Blueprint $table) {
            $table->json('packages')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('component_operations', fn (Blueprint $table) => $table->dropColumn('packages'));
    }
};
