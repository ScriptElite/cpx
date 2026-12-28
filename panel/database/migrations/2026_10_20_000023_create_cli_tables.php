<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * cpx 命令行：其登录所用的密钥（每个人自己的密钥，在浏览器中批准）、
     * 等待该批准的登录，以及 Laravel 应用令牌可执行的操作。
     */
    public function up(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            // panel：在 API 密钥下创建（完全管理员）；
            // cli：命令行登录，以其本人身份操作。
            $table->string('kind', 8)->default('panel')->after('user_id');
            $table->string('client', 120)->nullable()->after('name');
        });

        Schema::create('cli_logins', function (Blueprint $table) {
            $table->id();
            // 用户在浏览器中输入或看到的码：ABCD-2345。
            $table->string('code', 9)->unique();
            // 命令行请求所用密钥的 SHA-256。
            $table->string('device_hash', 64)->unique();
            // 计算机名称，由命令行发送。
            $table->string('client', 120);
            $table->string('ip', 45)->nullable();
            // pending、approved、denied 或 collected。
            $table->string('status', 12)->default('pending');
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('api_key_id')->nullable()->constrained()->nullOnDelete();
            // 新密钥，直到命令行取走一次为止。
            $table->text('secret')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::table('laravel_api_tokens', function (Blueprint $table) {
            // deploy：部署和预览；operate：还可操作 .env、命令、
            // 队列、维护模式和日志。
            $table->string('ability', 12)->default('deploy')->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('laravel_api_tokens', fn (Blueprint $table) => $table->dropColumn('ability'));
        Schema::dropIfExists('cli_logins');
        Schema::table('api_keys', fn (Blueprint $table) => $table->dropColumn(['kind', 'client']));
    }
};
