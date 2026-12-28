<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 由本服务器提供解析的 DNS 区域及其记录。面板是唯一数据源；
     * cpx-agent 让 PowerDNS 严格按此提供解析。
     */
    public function up(): void
    {
        Schema::create('dns_zones', function (Blueprint $table) {
            $table->id();
            // 创建该区域时所属的站点；当用户选择保留区域时，
            // 区域可在站点删除后继续存在。
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 253)->unique();
            $table->string('status', 16)->index();
            $table->string('hostmaster')->nullable();
            $table->unsignedInteger('default_ttl');
            $table->unsignedInteger('refresh');
            $table->unsignedInteger('retry');
            $table->unsignedInteger('expire');
            $table->unsignedInteger('minimum');
            $table->unsignedBigInteger('serial')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('dns_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dns_zone_id')->constrained()->cascadeOnDelete();
            // 相对于区域名称；"@" 表示根域。
            $table->string('name', 253);
            $table->string('type', 10);
            // 不含优先级的展示形式，例如 MX 为 "mail.example.com."，
            // SRV 为 "5 5060 sip.example.com."，TXT 为不带引号的文本。
            $table->text('content');
            $table->unsignedSmallInteger('priority')->nullable();
            $table->unsignedInteger('ttl');
            $table->timestamps();

            $table->index(['dns_zone_id', 'name', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_records');
        Schema::dropIfExists('dns_zones');
    }
};
