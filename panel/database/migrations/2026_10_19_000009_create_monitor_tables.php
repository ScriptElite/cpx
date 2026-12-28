<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 实时监控：被封锁的地址、临时资源限制，以及每个站点每分钟的
     * 资源使用历史。
     */
    public function up(): void
    {
        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->id();
            // 地址或前缀，采用代理规范化后的形式。
            $table->string('address', 64)->index();
            $table->string('reason', 200)->nullable();
            // 被攻击的站点（如果存在）。
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            // 标记该地址的规则：flood、login、scan、mail、ssh。
            $table->string('kind', 16)->nullable();
            // 发起者：panel（人工）、ai（AI）或 api。
            $table->string('source', 16)->default('panel');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // null 表示持续封锁直到被移除。
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('resource_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // 占单个 CPU 核心的百分比。
            $table->unsignedSmallInteger('cpu')->nullable();
            $table->unsignedInteger('memory_mb')->nullable();
            $table->unsignedSmallInteger('php_workers')->nullable();
            $table->string('reason', 200)->nullable();
            $table->string('source', 16)->default('panel');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });

        // 每个站点每分钟一行（site_id 为 null 表示整台服务器），
        // 保留一天。
        Schema::create('monitor_samples', function (Blueprint $table) {
            $table->id();
            $table->timestamp('recorded_at');
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->float('cpu')->default(0);
            $table->unsignedBigInteger('memory')->default(0);
            $table->float('io')->default(0);
            $table->float('requests')->default(0);
            $table->float('server_errors')->default(0);
            $table->float('php_busy')->nullable();
            $table->unsignedSmallInteger('php_max')->nullable();
            $table->float('db_active')->default(0);
            $table->float('mail_per_hour')->default(0);
            $table->index(['site_id', 'recorded_at']);
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_samples');
        Schema::dropIfExists('resource_limits');
        Schema::dropIfExists('ip_blocks');
    }
};
