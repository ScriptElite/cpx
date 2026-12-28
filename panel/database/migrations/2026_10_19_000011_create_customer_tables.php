<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 托管套餐及其客户。客户拥有 Linux 账户（并借此拥有站点、邮件、
     * DNS 和 Laravel 应用），并使用自己的登录账号登录面板。
     */
    public function up(): void
    {
        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->boolean('is_default')->default(false);
            // 限制；null 表示不限制。
            $table->unsignedInteger('max_sites')->nullable();
            $table->unsignedInteger('max_disk_mb')->nullable();
            $table->unsignedInteger('max_traffic_gb')->nullable();
            $table->unsignedInteger('max_mailboxes')->nullable();
            $table->unsignedInteger('max_databases')->nullable();
            $table->unsignedInteger('max_laravel_apps')->nullable();
            // 新站点可使用的 PHP 版本；null 允许所有已安装版本。
            $table->jsonb('php_versions')->nullable();
            $table->boolean('allow_laravel')->default(true);
            // Artisan、Composer 和 npm 命令，以及浏览器中的 Tinker。
            $table->boolean('allow_shell')->default(false);
            $table->boolean('allow_mail')->default(true);
            $table->boolean('allow_dns')->default(true);
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained()->restrictOnDelete();
            $table->string('company', 120)->nullable();
            $table->string('name', 100);
            $table->string('email', 190);
            $table->string('phone', 40)->nullable();
            $table->text('notes')->nullable();
            // 新站点创建时所属的 Linux 账户。
            $table->string('username', 32)->unique();
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspend_reason', 200)->nullable();
            // 在删除等待撤销窗口期间设置：客户的站点是否
            // 也一并删除。
            $table->boolean('delete_sites')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::table('system_users', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('id')->constrained()->nullOnDelete();
            // 主目录大小，采用代理最近一次测量的结果。
            $table->unsignedBigInteger('disk_bytes')->nullable();
            $table->timestamp('disk_measured_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        Schema::create('site_traffic', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            // 发送给访客的字节数（响应正文）。
            $table->unsignedBigInteger('bytes')->default(0);
            $table->timestamps();

            $table->unique(['site_id', 'month']);
        });

        // 可作为起点的预设；所有值均可更改。
        $now = now();
        $gb = 1024;
        DB::table('packages')->insert([
            ['name' => 'Starter', 'is_default' => false, 'max_sites' => 1, 'max_disk_mb' => 5 * $gb, 'max_traffic_gb' => 100, 'max_mailboxes' => 5, 'max_databases' => 2, 'max_laravel_apps' => 0,
                'allow_laravel' => false, 'allow_shell' => false, 'allow_mail' => true, 'allow_dns' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Professional', 'is_default' => true, 'max_sites' => 5, 'max_disk_mb' => 20 * $gb, 'max_traffic_gb' => 500, 'max_mailboxes' => 25, 'max_databases' => 10, 'max_laravel_apps' => 2,
                'allow_laravel' => true, 'allow_shell' => false, 'allow_mail' => true, 'allow_dns' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Laravel Pro', 'is_default' => false, 'max_sites' => 10, 'max_disk_mb' => 50 * $gb, 'max_traffic_gb' => 1000, 'max_mailboxes' => 25, 'max_databases' => 20, 'max_laravel_apps' => 10,
                'allow_laravel' => true, 'allow_shell' => true, 'allow_mail' => true, 'allow_dns' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Business', 'is_default' => false, 'max_sites' => null, 'max_disk_mb' => 100 * $gb, 'max_traffic_gb' => 2000, 'max_mailboxes' => null, 'max_databases' => null, 'max_laravel_apps' => null,
                'allow_laravel' => true, 'allow_shell' => true, 'allow_mail' => true, 'allow_dns' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('site_traffic');
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('customer_id'));
        Schema::table('system_users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn(['disk_bytes', 'disk_measured_at']);
        });
        Schema::dropIfExists('customers');
        Schema::dropIfExists('packages');
    }
};
