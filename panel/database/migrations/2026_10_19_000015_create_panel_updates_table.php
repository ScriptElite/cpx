<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cpx 自身的更新与回滚（设置 → 更新）。由代理执行；本表记录其历史。
     */
    public function up(): void
    {
        Schema::create('panel_updates', function (Blueprint $table) {
            $table->id();
            // upgrade 或 rollback。
            $table->string('kind', 16);
            $table->string('from_version', 64);
            $table->string('to_version', 64);
            // queued、backing_up、running、succeeded、failed 或 rolled_back
            //（失败，并重新运行上一版本）。
            $table->string('status', 16)->index();
            // 本次运行的代理日志（update.run.read）。
            $table->string('run', 64)->unique();
            $table->text('error')->nullable();
            // 先前所做的面板备份（备份）。
            $table->foreignId('backup_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panel_updates');
    }
};
