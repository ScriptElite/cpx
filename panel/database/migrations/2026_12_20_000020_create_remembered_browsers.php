<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * “记住我”：账户勾选过的每个浏览器各占一行。浏览器的 cookie 保存该行的
 * id 和一个密钥，行中保存密钥的哈希以及浏览器不再被记住的日期，
 * 因此由服务器决定，而不是 cookie 自身的有效期。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remembered_browsers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64);
            // 记住浏览器时账户的密码；此后更改过密码，记住状态即结束。
            $table->char('password_hash', 64);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('last_used_at');
            $table->timestamp('expires_at')->index();
        });

        // 在此之前，勾选过的浏览器拿到的是 Laravel 自带的 cookie（400 天，
        // 绑定在本列上）。清空它即可结束所有这些记忆：升级后每个人重新登录一次。
        DB::table('users')->whereNotNull('remember_token')->update(['remember_token' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('remembered_browsers');
    }
};
