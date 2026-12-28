<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Laravel 工具包的第二部分：预览环境、长时间运行的进程、按应用
     * 的备份、应用成员和 API 令牌，以及由 Nginx 提供的维护模式。
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // 管理员可看到整个面板；其他账户只能看到其被加入的
            // Laravel 应用。
            $table->boolean('is_admin')->default(true)->after('password');
            // 邀请链接，以哈希形式存储；设置密码后清除。
            $table->string('invite_token', 64)->nullable()->unique()->after('is_admin');
            $table->timestamp('invited_at')->nullable()->after('invite_token');
        });

        Schema::table('laravel_apps', function (Blueprint $table) {
            // 预览环境指向其预览的应用。
            $table->foreignId('preview_of_id')->nullable()->after('site_id')->constrained('laravel_apps')->nullOnDelete();
            // 由拉取请求 webhook 创建的预览。
            $table->boolean('previews_enabled')->default(false);
            // sqlite：每个预览新建一个 SQLite 数据库；parent：沿用
            // 应用自身的数据库设置。
            $table->string('preview_database', 16)->default('sqlite');
            $table->boolean('preview_seed')->default(true);
            // 写在复制而来的 .env 之上的 KEY=VALUE 行。
            $table->text('preview_env')->nullable();
            $table->unsignedSmallInteger('preview_limit')->default(5);

            // cpx（Cpx 在 Nginx 中的页面）、custom（在 Nginx 中使用
            // 自定义 HTML）或 app（php artisan down，应用自身的 503 页面）。
            $table->string('maintenance_mode', 16)->default('cpx');
            $table->boolean('maintenance_on')->default(false);
            $table->text('maintenance_allow')->nullable();
            $table->text('maintenance_html')->nullable();

            // off、daily 或 weekly。
            $table->string('backup_schedule', 8)->default('off');
            $table->string('backup_time', 5)->default('03:00');
            $table->unsignedSmallInteger('backup_keep')->default(7);
            $table->boolean('backup_before_deploy')->default(false);
        });

        Schema::create('laravel_previews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            // 预览自身的站点和应用。
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('preview_app_id')->nullable()->constrained('laravel_apps')->nullOnDelete();
            // pr-212 或分支别名；站点为 <name>.<domain>。
            $table->string('name', 40);
            $table->string('branch');
            $table->unsignedInteger('pr_number')->nullable();
            $table->string('pr_title')->nullable();
            $table->string('pr_url')->nullable();
            // manual 或 webhook
            $table->string('source', 16)->default('manual');
            // creating、active、failed 或 deleting
            $table->string('status', 16)->index();
            $table->text('error')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();
            $table->unique(['laravel_app_id', 'name']);
        });

        Schema::create('laravel_processes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            $table->string('name', 32);
            // horizon、octane、reverb 或 custom
            $table->string('kind', 16);
            $table->boolean('enabled')->default(true);
            // Octane 和 Reverb 监听 127.0.0.1:<port>；由 Nginx 代理。
            $table->unsignedInteger('port')->nullable()->unique();
            $table->string('server', 16)->nullable();
            $table->unsignedSmallInteger('workers')->default(0);
            $table->unsignedInteger('max_requests')->default(500);
            $table->text('command')->nullable();
            $table->timestamps();
            $table->unique(['laravel_app_id', 'name']);
        });

        Schema::create('laravel_backups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            // 该备份在服务器上的名称。
            $table->string('key', 64)->unique();
            // manual、scheduled、deploy（部署前）或 restore（还原
            // 前）
            $table->string('kind', 16);
            // running、succeeded、failed 或 deleted（几分钟后彻底消失）
            $table->string('status', 16)->index();
            $table->jsonb('parts');
            $table->jsonb('part_sizes')->default('{}');
            $table->unsignedBigInteger('size')->nullable();
            $table->string('release', 64)->nullable();
            $table->string('database_driver', 16)->nullable();
            $table->string('run', 64);
            $table->text('error')->nullable();
            $table->string('note')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamp('finished_at')->nullable();
            // 最近一次从该备份进行的还原：其日志和结果。
            $table->string('restore_run', 64)->nullable();
            $table->string('restore_status', 16)->nullable();
            $table->text('restore_error')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
        });

        Schema::create('laravel_app_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // owner、developer 或 viewer
            $table->string('role', 16);
            $table->timestamps();
            $table->unique(['laravel_app_id', 'user_id']);
        });

        Schema::create('laravel_api_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laravel_app_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            // 令牌的 SHA-256；令牌本身只展示一次。
            $table->string('token_hash', 64)->unique();
            $table->string('last_four', 4);
            $table->string('created_by')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->string('last_used_agent')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_api_tokens');
        Schema::dropIfExists('laravel_app_members');
        Schema::dropIfExists('laravel_backups');
        Schema::dropIfExists('laravel_processes');
        Schema::dropIfExists('laravel_previews');
        Schema::table('laravel_apps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preview_of_id');
            $table->dropColumn(['previews_enabled', 'preview_database', 'preview_seed', 'preview_env', 'preview_limit',
                'maintenance_mode', 'maintenance_on', 'maintenance_allow', 'maintenance_html',
                'backup_schedule', 'backup_time', 'backup_keep', 'backup_before_deploy']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['is_admin', 'invite_token', 'invited_at']));
    }
};
