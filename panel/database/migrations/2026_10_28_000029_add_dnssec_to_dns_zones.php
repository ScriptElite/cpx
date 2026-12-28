<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 每个区域的 DNSSEC：是否已签名、其私钥（用应用密钥加密；关闭签名后
     * 仍保留，以便再次开启时注册商的 DS 记录依然有效），以及 PowerDNS
     * 为其报告的 DS 记录。
     */
    public function up(): void
    {
        Schema::table('dns_zones', function (Blueprint $table) {
            $table->boolean('dnssec')->default(false)->after('minimum');
            $table->text('dnssec_key')->nullable()->after('dnssec');
            $table->json('dnssec_info')->nullable()->after('dnssec_key');
        });
    }

    public function down(): void
    {
        Schema::table('dns_zones', function (Blueprint $table) {
            $table->dropColumn(['dnssec', 'dnssec_key', 'dnssec_info']);
        });
    }
};
