<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 安全 > IP 封锁：被封锁地址所在的国家、封锁的结束方式及操作者
     *（用于历史记录），以及永不封锁的地址。
     */
    public function up(): void
    {
        Schema::table('ip_blocks', function (Blueprint $table) {
            // 该地址的注册地（ISO 3166），国家表无法识别时为 ZZ，
            // 尚未查询前为 null。
            $table->char('country', 2)->nullable();
            // 与 removed_at 一起设置。封锁的结束方式：user（手动解除）、
            // console（通过 `cpx firewall unblock` 解除）、allowed（地址被
            // 加入允许列表）、replaced（Fail2ban 的封禁转为面板封锁）或
            // sync（Fail2ban 自行解除封禁）。自然到期的封锁则两者皆无。
            $table->string('ended', 16)->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('ip_allows', function (Blueprint $table) {
            $table->id();
            // 地址或前缀，采用代理规范化后的形式。
            $table->string('address', 64)->unique();
            $table->char('country', 2)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_allows');
        Schema::table('ip_blocks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_by');
            $table->dropColumn(['country', 'ended']);
        });
    }
};
