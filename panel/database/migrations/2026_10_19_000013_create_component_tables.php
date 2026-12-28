<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 从“软件”中安装、更新或移除的软件、每个站点运行的 Web 服务器栈，
     * 以及 Laravel 应用使用的 Redis 实例。
     */
    public function up(): void
    {
        Schema::create('component_operations', function (Blueprint $table) {
            $table->id();
            $table->string('component', 32)->index();
            // install、update 或 remove。
            $table->string('action', 16);
            // queued、running、succeeded 或 failed。
            $table->string('status', 16)->index();
            // 该操作的代理日志（component.run.read）。
            $table->string('run', 64)->unique();
            $table->text('error')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::table('sites', function (Blueprint $table) {
            // nginx（Nginx + PHP-FPM）或 apache（Nginx + Apache + PHP-FPM）。
            $table->string('web_server', 16)->default('nginx');
        });

        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->unsignedInteger('redis_port')->nullable()->unique();
            $table->text('redis_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->dropColumn(['redis_port', 'redis_password']);
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('web_server');
        });
        Schema::dropIfExists('component_operations');
    }
};
