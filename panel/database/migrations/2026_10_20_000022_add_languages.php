<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 语言：每个人自己选择的语言（null 表示服务器默认值），以及面板中
     * 各种语言的通知文本，以便每位管理员用自己的语言阅读。
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 8)->nullable()->after('role');
        });
        Schema::table('notification_events', function (Blueprint $table) {
            // locale => {title, detail}
            $table->json('texts')->nullable()->after('detail');
        });
    }

    public function down(): void
    {
        Schema::table('notification_events', fn (Blueprint $table) => $table->dropColumn('texts'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('locale'));
    }
};
