<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 站点自身 Linux 账户的 SSH 访问权限：off（关闭）、限定在其主目录内
     * 的 SFTP，或由管理员授予的 shell。其公钥保存在此处；密码只保存在
     * 服务器上。套餐可为其设置开关。
     */
    public function up(): void
    {
        Schema::table('system_users', function (Blueprint $table) {
            $table->string('ssh_access', 8)->default('off');
            // 密码最近一次设置的时间；密码登录关闭时为 null。
            $table->timestamp('ssh_password_at')->nullable();
        });

        Schema::create('ssh_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('system_user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->text('public_key');
            $table->string('fingerprint', 100);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('allow_ssh')->default(false);
        });
        DB::table('packages')->whereIn('name', ['Professional', 'Laravel Pro', 'Business'])->update(['allow_ssh' => true]);
    }

    public function down(): void
    {
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('allow_ssh'));
        Schema::dropIfExists('ssh_keys');
        Schema::table('system_users', fn (Blueprint $table) => $table->dropColumn(['ssh_access', 'ssh_password_at']));
    }
};
