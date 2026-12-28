<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 面板用户通过 OAuth 连接的 GitHub、GitLab 和 Bitbucket 账户，以便
     * 从列表中选择仓库。以此方式选择的仓库会记住该账户以及 Cpx 添加到
     * 其中的部署密钥和 webhook，因此断开连接时会再次移除这两者。
     */
    public function up(): void
    {
        Schema::create('git_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('remote_id', 100);
            $table->string('username', 200);
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'provider']);
        });

        foreach (['git_repositories', 'laravel_apps'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('git_account_id')->nullable()->constrained()->nullOnDelete();
                $table->string('remote_repository', 300)->nullable();
                $table->string('remote_key_id', 100)->nullable();
                $table->string('remote_hook_id', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['git_repositories', 'laravel_apps'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('git_account_id');
                $table->dropColumn(['remote_repository', 'remote_key_id', 'remote_hook_id']);
            });
        }
        Schema::dropIfExists('git_accounts');
    }
};
