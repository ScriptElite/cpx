<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 管理员已连接的 Cloudflare API 令牌。DNS 托管在 Cloudflare 的
        // 区域照常在面板中保存，并通过其中之一写入 Cloudflare。
        Schema::create('cloudflare_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('token');
            $table->string('account_id')->nullable();
            $table->string('account_name')->nullable();
            $table->unsignedInteger('zones_count')->default(0);
            // 最近一次检查所发现的该令牌可执行的操作：key => true|false。
            $table->json('checks')->nullable();
            // ok | invalid
            $table->string('status')->default('ok');
            $table->text('last_error')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        Schema::table('dns_zones', function (Blueprint $table) {
            $table->foreignId('cloudflare_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('cloudflare_zone_id')->nullable();
            // status、name_servers、original_name_servers、ssl、dnssec 等。
            $table->json('cloudflare_info')->nullable();
            // 上次同步时写入或见到的记录 ID：此后从面板中消失的即为
            // 在 Cloudflare 上被删除，未列出的则是 Cloudflare 上新增的。
            $table->json('cloudflare_known_ids')->nullable();
            $table->timestamp('cloudflare_synced_at')->nullable();
        });

        Schema::table('dns_records', function (Blueprint $table) {
            // 经由 Cloudflare 代理（橙色云朵）；null 表示尚未确定，
            // 由 Cpx 在首次写入该记录时决定。
            $table->boolean('proxied')->nullable();
            $table->string('cloudflare_id')->nullable();
            // 上次同步时该记录的状态，用于判断此后是哪一侧作了更改。
            $table->string('cloudflare_hash')->nullable();
            $table->timestamp('cloudflare_modified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dns_records', function (Blueprint $table) {
            $table->dropColumn(['proxied', 'cloudflare_id', 'cloudflare_hash', 'cloudflare_modified_at']);
        });
        Schema::table('dns_zones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cloudflare_account_id');
            $table->dropColumn(['cloudflare_zone_id', 'cloudflare_info', 'cloudflare_known_ids', 'cloudflare_synced_at']);
        });
        Schema::dropIfExists('cloudflare_accounts');
    }
};
