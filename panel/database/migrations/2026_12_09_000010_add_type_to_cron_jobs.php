<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cron_jobs', function (Blueprint $table) {
            // shell：执行 command 中的命令；url_get / url_post：用 curl 请求 command 中的地址。
            $table->string('type', 16)->default('shell')->after('site_id');
        });
    }

    public function down(): void
    {
        Schema::table('cron_jobs', fn (Blueprint $table) => $table->dropColumn('type'));
    }
};
