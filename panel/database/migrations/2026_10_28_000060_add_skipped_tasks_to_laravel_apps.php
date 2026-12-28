<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 在 Cpx 中关闭的 Laravel 应用的计划任务，按代理为每个任务生成的键
     * 记录。调度器会跳过它们。
     */
    public function up(): void
    {
        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->json('skipped_tasks')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->dropColumn('skipped_tasks');
        });
    }
};
