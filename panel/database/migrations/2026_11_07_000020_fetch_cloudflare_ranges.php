<?php

use App\Services\Cloudflare\CloudflareRanges;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * 代理以其构建时内置的 Cloudflare 网段启动；每周更新会获取
     * Cloudflare 当前的列表。现在就获取一次，以免升级后的服务器要等到
     * 周一。
     */
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        dispatch(function () {
            try {
                app(CloudflareRanges::class)->update();
            } catch (Throwable $e) {
                Log::warning('Cloudflare ranges not updated: '.$e->getMessage());
            }
        });
    }

    public function down(): void {}
};
