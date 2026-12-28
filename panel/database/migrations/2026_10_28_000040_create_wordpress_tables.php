<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WordPress 工具包：站点拥有的 WordPress 安装（每个站点一个）、代理
     * 最近一次从其中读取的内容，以及其安装、更新和回到还原点的操作。
     */
    public function up(): void
    {
        Schema::create('wordpress_installs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();
            // WordPress 文件夹，相对于站点目录。
            $table->string('path', 200);
            // installing、active 或 failed。
            $table->string('status', 16)->default('active');
            $table->foreignId('database_id')->nullable()->constrained()->nullOnDelete();
            $table->string('version', 32)->nullable();
            $table->string('core_update', 32)->nullable();
            // 可用的更新：WordPress 核心、插件和主题合计。
            $table->unsignedInteger('update_count')->default(0);
            $table->boolean('maintenance')->default(false);
            $table->text('problem')->nullable();
            // 代理最近一次 wordpress.status 的应答。
            $table->json('state')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wordpress_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wordpress_install_id')->constrained()->cascadeOnDelete();
            // install、update 或 restore。
            $table->string('kind', 16);
            $table->string('run', 64);
            $table->string('status', 16)->default('queued');
            // 所请求的内容：core、plugins、themes；还原时的操作 id。
            $table->json('request')->nullable();
            // 变更内容：kind、name、from、to。
            $table->json('changes')->nullable();
            // 更新所产生的还原点（其运行标识）。
            $table->string('point', 64)->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('triggered_by', 120)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wordpress_operations');
        Schema::dropIfExists('wordpress_installs');
    }
};
