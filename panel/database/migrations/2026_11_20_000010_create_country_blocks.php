<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 安全 > IP 封锁 > 国家：服务器拒绝哪些国家的访客。范围（仅站点或
     * 整个服务器）对所有国家共用一项设置。
     */
    public function up(): void
    {
        Schema::create('country_blocks', function (Blueprint $table) {
            $table->id();
            // ISO 3166-1 alpha-2，大写。
            $table->char('code', 2)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('country_blocks');
    }
};
