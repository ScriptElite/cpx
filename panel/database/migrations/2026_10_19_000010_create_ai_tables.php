<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI：与助手的对话、其已执行或提议的操作、每次请求 Claude 的费用，
     * 以及其读取、提议和执行内容的审计日志。
     */
    public function up(): void
    {
        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            // idle、running（一轮对话已排队或进行中）或 failed。
            $table->string('status', 16)->default('idle');
            $table->text('error')->nullable();
            // 用户发起请求的地址，AI 永远不得封锁此地址。
            $table->string('client_ip', 64)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_conversation_id')->constrained()->cascadeOnDelete();
            // user（提问）、assistant（Claude 返回的原始回答）或
            // tool_results（面板对 Claude 工具调用的应答）。
            $table->string('kind', 16);
            // 与 API 收发时完全一致的内容块。
            $table->jsonb('content');
            // 用户消息中用户输入的文本。
            $table->text('text')->nullable();
            $table->string('model', 64)->nullable();
            $table->string('stop_reason', 32)->nullable();
            $table->timestamps();
        });

        Schema::create('ai_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_conversation_id')->constrained()->cascadeOnDelete();
            // 发起该操作的 tool call。
            $table->string('tool_use_id', 64)->index();
            // auto（无需询问即执行）或 proposal（等待批准）。
            $table->string('kind', 16);
            $table->string('action', 32);
            $table->jsonb('params');
            $table->string('title', 200);
            $table->text('reason')->nullable();
            // pending、applied、rejected、undone 或 failed。
            $table->string('status', 16)->default('pending');
            // 撤销所需的信息。
            $table->jsonb('undo')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model', 64);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            // 根据 App\Services\Ai\Models 中的标价估算。
            $table->decimal('cost', 12, 6)->default(0);
            $table->timestamp('created_at')->index();
        });

        Schema::create('ai_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // read、auto、proposed、applied、rejected、undone、failed。
            $table->string('type', 16)->index();
            $table->string('tool', 48)->nullable();
            $table->string('summary', 300);
            $table->jsonb('data')->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_events');
        Schema::dropIfExists('ai_usage');
        Schema::dropIfExists('ai_actions');
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_conversations');
    }
};
