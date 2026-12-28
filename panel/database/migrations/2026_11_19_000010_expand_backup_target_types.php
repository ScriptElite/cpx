<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 在现有的通用 S3 和 SFTP 目标之外，允许显式的 COS、七牛、又拍云、
     * R2 和 FTP 备份目标类型。
     */
    public function up(): void
    {
        Schema::table('backup_targets', function (Blueprint $table) {
            $table->string('type', 16)->change();
        });
    }

    public function down(): void
    {
        Schema::table('backup_targets', function (Blueprint $table) {
            $table->string('type', 8)->change();
        });
    }
};
