<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 站点的 SFTP 账户，每个账户限定在站点的一个文件夹内。服务器保存
     * 密码；面板保存所有权关系。套餐可为其设置上限。
     */
    public function up(): void
    {
        Schema::create('ftp_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // 站点的账户：其前缀、服务器上的 UID，以及配额计入的
            // 客户。
            $table->foreignId('system_user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 32)->unique();
            // 站点文件夹内的子文件夹；'' 表示整个站点文件夹。
            $table->string('directory', 200)->default('');
            $table->string('note', 100)->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('max_ftp_accounts')->nullable();
        });
        foreach (['Starter' => 2, 'Professional' => 10, 'Laravel Pro' => 20] as $name => $max) {
            DB::table('packages')->where('name', $name)->whereNull('max_ftp_accounts')->update(['max_ftp_accounts' => $max]);
        }
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('max_ftp_accounts');
        });
        Schema::dropIfExists('ftp_accounts');
    }
};
