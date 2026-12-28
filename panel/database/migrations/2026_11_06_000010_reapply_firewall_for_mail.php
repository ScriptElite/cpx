<?php

use App\Jobs\ReapplyFirewall;
use App\Services\Security\Firewall;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * 在 0.1.66 之前，防火墙规则只在保存时写入，因此在设置邮件之前就在
     * 安装向导中开启防火墙的服务器，其邮件端口会一直关闭：发信正常，
     * 但从其他服务器发来的邮件始终无法到达。重新写一次规则即可在已完成
     * 设置的服务器上打开这些端口。
     */
    public function up(): void
    {
        if (app(Firewall::class)->enabled()) {
            ReapplyFirewall::dispatch();
        }
    }

    public function down(): void {}
};
