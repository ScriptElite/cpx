<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 站点复制：一个站点可以是另一个站点的暂存副本（其数据库也是对方的
     * 副本），并记录它经历的复制、刷新和发布。缓存与速度：站点的页面缓存、
     * 浏览器缓存和压缩。Composer 与 Node.js：站点命令使用的 Node.js 版本，
     * 以及在其上运行的命令。
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->foreignId('copy_of_id')->nullable()->constrained('sites')->nullOnDelete();
            // 要求搜索引擎不要收录（X-Robots-Tag: noindex）。
            $table->boolean('noindex')->default(false);
            $table->json('cache')->nullable();
            $table->string('node_version', 4)->nullable();
        });

        Schema::table('databases', function (Blueprint $table) {
            $table->foreignId('copy_of_id')->nullable()->constrained('databases')->nullOnDelete();
        });

        Schema::create('site_copies', function (Blueprint $table) {
            $table->id();
            // 线上站点。
            $table->foreignId('source_id')->constrained('sites')->cascadeOnDelete();
            // 暂存副本，无论文件以何种方式传输；删除后为 null，
            // 以便未能创建的副本仍能说明原因。
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain');
            // create、refresh（源 → 副本）或 publish（副本 → 源）。
            $table->string('kind', 16);
            // 文件和/或数据库。
            $table->json('parts');
            $table->string('run', 64);
            // queued、running、succeeded、failed 或 undone。
            $table->string('status', 16)->default('queued');
            // 代理自身无法完成的事项（代码和主题）。
            $table->json('notes')->nullable();
            $table->text('error')->nullable();
            // 发布前会先备份线上站点；撤销时将其还原。
            $table->foreignId('backup_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('restore_id')->nullable()->constrained('backup_restores')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('site_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // composer、npm、pnpm、yarn 或 bun。
            $table->string('tool', 16);
            // 文件夹，相对于站点目录（"" 表示站点自身目录）。
            $table->string('path', 200)->default('');
            $table->text('command');
            $table->string('run', 64);
            $table->string('status', 16)->default('queued');
            $table->integer('exit_code')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_commands');
        Schema::dropIfExists('site_copies');
        Schema::table('databases', function (Blueprint $table) {
            $table->dropConstrainedForeignId('copy_of_id');
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('copy_of_id');
            $table->dropColumn(['noindex', 'cache', 'node_version']);
        });
    }
};
