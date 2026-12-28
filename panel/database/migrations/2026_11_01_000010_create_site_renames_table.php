<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 更改域名：站点域名的每次变更，包括请求其执行的内容、实际执行的
     * 内容以及回退方式。
     */
    public function up(): void
    {
        Schema::create('site_renames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('from_domain');
            $table->string('to_domain');
            // 对话框中做出的选择：www、旧域名（重定向、别名或无）、
            // 备份。
            $table->json('options');
            $table->string('run', 64);
            // queued、running、succeeded、failed 或 undone。
            $table->string('status', 16)->default('queued');
            // 发生的具体情况，供用户查看：代码和主题。
            $table->json('notes')->nullable();
            // 重命名在面板中所改动的内容，用于撤销。
            $table->json('before')->nullable();
            $table->text('error')->nullable();
            // 本次撤销所对应的重命名（当本次是撤销时）。
            $table->foreignId('undo_of_id')->nullable()->constrained('site_renames')->nullOnDelete();
            $table->foreignId('backup_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_renames');
    }
};
