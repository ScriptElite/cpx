<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 访客最终访问的是站点的裸域名还是其 www. 名称：裸域名、www. 名称，
     * 或两者皆可（两者都会打开站点）。已存在的站点两者会继续打开；
     * 新站点在创建时选择。
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('preferred_host', 8)->default('none');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('preferred_host');
        });
    }
};
