<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 服务与 PHP 版本：每个站点自身的 PHP 设置和 PHP-FPM 池选项，以及
     * 托管套餐允许客户更改的范围。组件操作会记录其安装或移除的是哪个
     * PHP 扩展。
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // {ini: {key: value}, custom: "key = value\n...", pm, max_children,
            // max_requests, request_timeout, allow_functions}；null 表示默认值。
            $table->json('php_settings')->nullable();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('allow_php_settings')->default(true);
            // 客户为站点可设置的 memory_limit 上限；null 表示不限制。
            $table->unsignedInteger('max_php_memory_mb')->nullable();
        });
        $caps = ['Starter' => 256, 'Professional' => 512, 'Laravel Pro' => 1024];
        foreach ($caps as $name => $mb) {
            DB::table('packages')->where('name', $name)->update(['max_php_memory_mb' => $mb]);
        }

        Schema::table('component_operations', function (Blueprint $table) {
            // 扩展安装或移除所涉及的 PHP 扩展。
            $table->string('detail', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('component_operations', fn (Blueprint $table) => $table->dropColumn('detail'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn(['allow_php_settings', 'max_php_memory_mb']));
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('php_settings'));
    }
};
