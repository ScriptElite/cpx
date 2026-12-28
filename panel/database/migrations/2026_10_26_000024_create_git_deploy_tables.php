<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 面向非 Laravel 应用站点的 Git 部署：站点文件夹所来源的仓库，
     * 以及其每次部署。
     */
    public function up(): void
    {
        Schema::create('git_repositories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('repository', 300);
            $table->string('branch', 200)->default('main');
            // 代码放入的文件夹，相对于站点目录。
            $table->string('path', 200)->default('public_html');
            // 用于 https:// 仓库的访问令牌，已加密。
            $table->text('token')->nullable();
            // 每次部署后以站点用户在文件夹中运行。
            $table->text('commands')->nullable();
            $table->boolean('auto_deploy')->default(false);
            $table->string('webhook_token', 64)->unique();
            $table->text('deploy_key')->nullable();
            $table->string('live_commit', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('git_deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('git_repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            // deploy、rollback（回退到较早的提交）或 undo（撤销首次部署）
            $table->string('kind', 16);
            $table->string('status', 16)->index();
            $table->string('branch', 200)->nullable();
            $table->string('commit', 64)->nullable();
            $table->string('previous_commit', 64)->nullable();
            $table->string('message')->nullable();
            $table->string('author')->nullable();
            $table->unsignedInteger('changed_files')->nullable();
            // 首次部署覆盖的现有文件（为其撤销而保留）。
            $table->unsignedInteger('saved_files')->nullable();
            $table->string('triggered_by')->nullable();
            $table->string('run', 64);
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['git_repository_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('git_deployments');
        Schema::dropIfExists('git_repositories');
    }
};
