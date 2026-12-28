<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 设置：管理员角色、通过面板执行的每项操作日志、API 密钥、关于问题
     * 的通知，以及每个站点的计划任务及其套餐上限。
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // 仅管理员：full、support 或 readonly。
            $table->string('role', 16)->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            // 已移除的管理员无法再登录；撤销窗口结束后账户
            // 即被删除。
            $table->timestamp('removed_at')->nullable();
        });
        DB::table('users')->where('is_admin', true)->update(['role' => 'full']);

        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // 操作发生时的身份：用户名、"AI" 或 "API: <key>"。
            $table->string('actor', 120);
            // panel、api、ai 或 system。
            $table->string('via', 16)->default('panel');
            // 由客户执行时，该操作所属的客户。
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('section', 120)->nullable();
            $table->text('message');
            // 发生位置及在此处撤销的方式：页面、Livewire
            // 组件及 {method, args}。
            $table->string('url', 500)->nullable();
            $table->string('component', 160)->nullable();
            $table->json('undo')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->index();
        });

        Schema::create('api_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // 开头若干字符，在列表中展示（sfx_live_a91c…）。
            $table->string('prefix', 24);
            $table->string('token_hash', 64)->unique();
            // read 或 write。
            $table->string('scope', 16)->default('read');
            $table->json('allowed_ips')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notification_events', function (Blueprint $table) {
            $table->id();
            // certificate、backup、update、disk 或 service。
            $table->string('kind', 16);
            // 问题所指对象，问题持续期间保持不变。
            $table->string('key', 191)->unique();
            $table->string('title', 255);
            $table->text('detail')->nullable();
            $table->string('url', 500)->nullable();
            // open 或 resolved。
            $table->string('state', 16)->default('open');
            // 已收到开启和解决通知的渠道：{email: true, webhook: false}。
            $table->json('sent')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cron_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('schedule', 100);
            $table->text('command');
            $table->string('note', 100)->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('timeout')->default(3600);
            // 根据面板读取的最近一次运行：ok、failed、timeout 或 skipped。
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 16)->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('max_cron_jobs')->nullable();
        });
        foreach (['Starter' => 2, 'Professional' => 10, 'Laravel Pro' => 20] as $name => $max) {
            DB::table('packages')->where('name', $name)->whereNull('max_cron_jobs')->update(['max_cron_jobs' => $max]);
        }
    }

    public function down(): void
    {
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('max_cron_jobs'));
        Schema::dropIfExists('cron_jobs');
        Schema::dropIfExists('notification_events');
        Schema::dropIfExists('api_keys');
        Schema::dropIfExists('audit_entries');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['role', 'last_login_at', 'last_login_ip', 'removed_at']));
    }
};
