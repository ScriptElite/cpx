<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 从其他面板（cPanel）迁移的账户：已读取的归档、其内容、管理员选择
     * 迁入的项目，以及每个站点的迁移结果。迁移过程中生成的新密码以加密
     * 形式保留，供报告使用。
     */
    public function up(): void
    {
        Schema::create('site_migrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 16)->default('cpanel');
            // 导入文件夹中的归档，或由代理上传并保存的归档。
            $table->string('file')->nullable();
            $table->string('upload', 64)->nullable();
            $table->string('name');
            $table->unsignedBigInteger('size')->default(0);
            $table->string('status', 16)->default('ready');
            $table->json('plan');
            $table->json('options')->nullable();
            $table->json('result')->nullable();
            $table->text('secrets')->nullable();
            $table->string('run', 64)->nullable();
            $table->string('backup_key', 64)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_migrations');
    }
};
