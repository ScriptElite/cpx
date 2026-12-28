<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 新的登录地址会暂存于此，直到发送至该地址的链接被打开；仅保存该
     * 链接的哈希。
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('pending_email', 190)->nullable();
            $table->string('pending_email_token', 64)->nullable()->unique();
            $table->timestamp('pending_email_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['pending_email', 'pending_email_token', 'pending_email_at']));
    }
};
