<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 安全：每个站点的 WAF 模式、规则排除、密码保护目录和被封锁路径；
     * 安全扫描及其发现；以及面板账户的双因素登录。套餐可为站点安全
     * 工具设置开关。
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // null 表示沿用服务器模式；off、detect 或 block。
            $table->string('waf_mode', 8)->nullable();
            // Nginx 拒绝的 URL 路径（安全扫描给出的修复项）。
            $table->json('denied_paths')->nullable();
        });

        Schema::create('waf_exclusions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('rule_id');
            // 为空表示整个站点；否则为诸如 /wp-admin/ 的路径。
            $table->string('path', 200)->default('');
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('protected_directories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // 两端带斜杠的 URL 路径，例如 /admin/。
            $table->string('path', 200);
            $table->string('realm', 60)->nullable();
            // [{name, hash}]：SHA-512 crypt 哈希，不保存明文密码。
            $table->json('users');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('security_scans', function (Blueprint $table) {
            $table->id();
            // server（所有站点及面板自身的设置）或 site。
            $table->string('scope', 8);
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            // manual、schedule 或 upload。
            $table->string('trigger', 8)->default('manual');
            $table->string('status', 12)->default('queued');
            $table->unsignedSmallInteger('sites_total')->default(0);
            $table->unsignedSmallInteger('sites_done')->default(0);
            $table->unsignedInteger('files')->default(0);
            $table->boolean('clamav')->default(false);
            $table->text('error')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('security_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scan_id')->nullable()->constrained('security_scans')->nullOnDelete();
            // null：关于服务器或面板本身的发现。
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('check', 16);
            $table->string('code', 32);
            // critical、high、medium 或 low。
            $table->string('severity', 8);
            // 相对于站点文件夹。
            $table->string('path', 1000)->default('');
            $table->string('url', 1000)->nullable();
            $table->string('detail', 300)->nullable();
            $table->json('fixes');
            $table->unsignedInteger('count')->default(0);
            // 站点、检查项、代码和路径：用于跨扫描识别同一问题。
            $table->string('fingerprint', 64)->index();
            // open、fixed、ignored 或 gone（已不再发现）。
            $table->string('status', 8)->default('open');
            $table->string('fix_action', 16)->nullable();
            // 撤销修复所需的信息：回收站 ID、原有权限模式或所有者。
            $table->json('fix_data')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'severity']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('allow_security')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('allow_security'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));
        Schema::dropIfExists('security_findings');
        Schema::dropIfExists('security_scans');
        Schema::dropIfExists('protected_directories');
        Schema::dropIfExists('waf_exclusions');
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn(['waf_mode', 'denied_paths']));
    }
};
