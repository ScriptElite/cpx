<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 客户在 MySQL/MariaDB 或 PostgreSQL 上的数据库、其用户，以及哪个
     * 用户可在哪个数据库上做什么。服务器保存数据和密码；面板保存
     * 所有权关系。
     */
    public function up(): void
    {
        Schema::create('databases', function (Blueprint $table) {
            $table->id();
            // mysql（MySQL 或 MariaDB）或 postgresql。
            $table->string('server', 20);
            $table->string('name', 64);
            // 名称前缀所对应的账户；配额计入该账户所属的客户。
            $table->foreignId('system_user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            // 采用代理最近一次测量的结果。
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->unsignedInteger('tables')->nullable();
            $table->timestamp('measured_at')->nullable();
            // 在删除等待撤销窗口期间设置：数据库被删除前是否
            // 先做备份。
            $table->boolean('backup_on_delete')->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->unique(['server', 'name']);
        });

        Schema::create('database_users', function (Blueprint $table) {
            $table->id();
            $table->string('server', 20);
            $table->string('name', 32);
            $table->foreignId('system_user_id')->nullable()->constrained()->nullOnDelete();
            // 该用户可连接的其他机器：%、地址、10.8.0.% 通配符或
            // CIDR 范围。为空：仅限本服务器。
            $table->jsonb('hosts')->default('[]');
            $table->softDeletes();
            $table->timestamps();
            $table->unique(['server', 'name']);
        });

        Schema::create('database_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('database_id')->constrained()->cascadeOnDelete();
            $table->foreignId('database_user_id')->constrained()->cascadeOnDelete();
            // all、readwrite 或 readonly。
            $table->string('access', 12);
            $table->timestamps();
            $table->unique(['database_id', 'database_user_id']);
        });

        Schema::table('laravel_apps', function (Blueprint $table) {
            // Cpx 为该应用创建的数据库（若有）。
            $table->foreignId('database_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('database_id');
        });
        Schema::dropIfExists('database_grants');
        Schema::dropIfExists('database_users');
        Schema::dropIfExists('databases');
    }
};
