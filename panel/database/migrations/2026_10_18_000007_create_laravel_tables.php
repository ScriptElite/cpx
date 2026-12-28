<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 站点上的 Laravel 应用，及其部署、队列工作进程、从面板执行的
     * 命令，以及其 .env 的历史版本。
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // Nginx 提供服务的目录，相对于站点目录；null 表示
            // public_html。
            $table->string('web_root')->nullable()->after('document_root');
        });

        Schema::create('laravel_apps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();
            // 应用目录，相对于站点目录：由 Cpx 部署时为
            // laravel/current。
            $table->string('path');
            $table->string('status', 16)->index();
            // create（新项目）、git 或 existing（在站点上发现）。
            $table->string('source', 16);
            $table->string('package')->nullable();
            $table->string('repository')->nullable();
            $table->string('branch')->nullable();
            $table->boolean('frontend')->default(true);
            $table->string('package_manager', 8)->nullable();
            $table->boolean('migrate')->default(true);
            $table->jsonb('hooks')->default('{}');
            $table->string('health_path')->default('/up');
            $table->boolean('auto_rollback')->default(true);
            $table->unsignedSmallInteger('keep_releases')->default(5);
            $table->boolean('auto_deploy')->default(false);
            $table->string('webhook_token', 64)->unique();
            $table->text('deploy_key')->nullable();
            $table->string('laravel_version', 32)->nullable();
            $table->string('php_requirement', 64)->nullable();
            $table->string('current_release', 64)->nullable();
            $table->boolean('scheduler')->default(false);
            $table->string('maintenance_secret', 64)->nullable();
            $table->unsignedInteger('maintenance_retry')->default(60);
            $table->jsonb('saved_commands')->default('{}');
            // 队列工作进程和调度器在后台应用。
            $table->string('processes_state', 16)->default('ok');
            $table->text('processes_error')->nullable();
            $table->text('last_error')->nullable();
            // 首个 .env 的值（含数据库密码），已加密，保留到安装
            // 成功为止，以便重试。
            $table->text('install_env')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('laravel_deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            // install、deploy 或 rollback
            $table->string('kind', 16);
            $table->string('status', 16)->index();
            $table->string('ref')->nullable();
            $table->string('commit', 64)->nullable();
            $table->string('message')->nullable();
            $table->string('triggered_by')->nullable();
            $table->string('release', 64)->nullable();
            $table->string('run', 64);
            $table->boolean('migrate')->default(true);
            $table->boolean('frontend')->default(true);
            $table->unsignedSmallInteger('health_status')->nullable();
            $table->unsignedInteger('health_ms')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['laravel_app_id', 'number']);
        });

        Schema::create('laravel_workers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            $table->string('name', 32);
            $table->string('connection', 32)->nullable();
            $table->string('queue', 200)->default('default');
            $table->unsignedSmallInteger('processes')->default(1);
            $table->unsignedInteger('timeout')->default(60);
            $table->unsignedSmallInteger('tries')->default(1);
            $table->unsignedInteger('backoff')->default(0);
            $table->unsignedSmallInteger('sleep')->default(3);
            $table->unsignedInteger('max_jobs')->default(1000);
            $table->unsignedInteger('max_time')->default(3600);
            $table->unsignedSmallInteger('memory')->default(128);
            $table->timestamps();
            $table->unique(['laravel_app_id', 'name']);
        });

        Schema::create('laravel_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tool', 16);
            $table->text('command');
            $table->string('run', 64);
            $table->string('status', 16);
            $table->integer('exit_code')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('laravel_env_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            // 保存之前的 .env，使用 APP_KEY 加密。
            $table->text('content');
            $table->string('summary');
            $table->string('user_name')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_env_versions');
        Schema::dropIfExists('laravel_commands');
        Schema::dropIfExists('laravel_workers');
        Schema::dropIfExists('laravel_deployments');
        Schema::dropIfExists('laravel_apps');
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('web_root'));
    }
};
