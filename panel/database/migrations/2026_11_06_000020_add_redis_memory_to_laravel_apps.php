<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel 应用自带 Redis 的内存上限（null 表示 Cpx 的默认值 128 MB），
 * 由优化建议设置。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->unsignedInteger('redis_memory_mb')->nullable()->after('redis_password');
        });
    }

    public function down(): void
    {
        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->dropColumn('redis_memory_mb');
        });
    }
};
