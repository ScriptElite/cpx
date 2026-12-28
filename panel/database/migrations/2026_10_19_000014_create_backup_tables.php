<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 备份：远程存储备份的发送位置、备份集（整机备份或单个站点的备份）、
     * 每个备份集中的归档（每个站点一个，另加面板自身的归档）、还原操作，
     * 以及套餐允许的范围。
     */
    public function up(): void
    {
        Schema::create('backup_targets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64);
            // s3 或 sftp；本地磁盘不单独作为一行记录。
            $table->string('type', 8);
            // 地址和凭据，使用面板密钥加密。
            $table->text('config');
            // untested、ok 或 failed（最近一次测试的结果）。
            $table->string('status', 16)->default('untested');
            $table->text('last_error')->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            // 该备份集在服务器上及目标存储上的名称。
            $table->string('key', 64)->unique();
            // server（所有站点及面板）或 site。
            $table->string('scope', 8);
            // full 或 incremental。
            $table->string('type', 16)->default('full');
            // scheduled、manual、safety（还原前）或 import。
            $table->string('trigger', 16);
            // 增量备份链中的上一个备份。
            $table->foreignId('base_id')->nullable()->constrained('backups')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->constrained('backup_targets')->nullOnDelete();
            // 归档所在位置：本服务器或目标存储上。
            $table->boolean('local')->default(true);
            $table->boolean('remote')->default(false);
            $table->boolean('encrypted')->default(false);
            // 远程副本加密所用的口令（其本身用面板密钥加密），
            // 以免日后更改导致旧备份无法读取。
            $table->text('passphrase')->nullable();
            // 备份集在目标存储上所位于的文件夹。
            $table->string('remote_prefix', 200)->nullable();
            // queued、running、succeeded、partial（部分归档失败）、
            // failed 或 deleted（撤销期间隐藏）。
            $table->string('status', 16)->index();
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedInteger('seconds')->nullable();
            $table->string('run', 64)->unique();
            $table->text('error')->nullable();
            // 导入的备份集来自何处。
            $table->string('source_host')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // 客户自己的备份（计入其套餐配额）。
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // 为下载或还原而临时获取的、仅存于远程的备份集。
            $table->timestamp('cached_at')->nullable();
            $table->timestamps();
            $table->index(['scope', 'trigger', 'created_at']);
        });

        Schema::create('backup_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_id')->constrained()->cascadeOnDelete();
            // 站点域名，或 "panel"。
            $table->string('name');
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('size')->default(0);
            // 各部分的大小（文件、主目录、数据库、邮件等）。
            $table->json('parts')->default('{}');
            $table->json('incremental')->default('[]');
            $table->json('skipped')->default('{}');
            $table->json('warnings')->default('[]');
            // 备份时面板对站点的描述（账户、数据库、邮箱、DNS
            // 记录、证书）。
            $table->json('meta')->nullable();
            // succeeded 或 failed。
            $table->string('status', 16)->default('succeeded');
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['backup_id', 'name']);
            $table->index('name');
        });

        Schema::create('backup_restores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain');
            $table->json('parts');
            // 为支持撤销而先对当前状态所做的备份。
            $table->foreignId('safety_backup_id')->nullable()->constrained('backups')->nullOnDelete();
            // 站点已不存在，并已从备份重新创建。
            $table->boolean('recreated')->default(false);
            // queued、running、succeeded 或 failed。
            $table->string('status', 16)->index();
            $table->string('run', 64)->unique();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::table('packages', function (Blueprint $table) {
            // 客户自行创建并立即保留的备份数量。
            $table->unsignedInteger('max_backups')->nullable();
            // 关闭：客户的站点不参与计划备份，
            // 他们也没有“备份”页面。
            $table->boolean('allow_backups')->default(true);
        });
        foreach (['Starter' => 3, 'Professional' => 5, 'Laravel Pro' => 10] as $name => $max) {
            DB::table('packages')->where('name', $name)->whereNull('max_backups')->update(['max_backups' => $max]);
        }
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['max_backups', 'allow_backups']);
        });
        Schema::dropIfExists('backup_restores');
        Schema::dropIfExists('backup_items');
        Schema::dropIfExists('backups');
        Schema::dropIfExists('backup_targets');
    }
};
