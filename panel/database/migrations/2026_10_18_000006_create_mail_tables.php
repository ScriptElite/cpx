<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 邮件域及其邮箱和转发器。面板是唯一数据源；cpx-agent 让
     * Postfix、Dovecot 和 Rspamd 遵循此配置。
     */
    public function up(): void
    {
        Schema::create('mail_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 253)->unique();
            $table->string('status', 16)->index();
            // Rspamd 标记为垃圾邮件的邮件会进入垃圾箱。
            $table->boolean('spam_filter')->default(true);
            // Cpx 在该域的 DNS 区域中维护 MX、SPF、DKIM 和 DMARC。
            $table->boolean('manage_dns')->default(true);
            // 代理返回的 DKIM TXT 记录（域区域内的名称及内容）。
            $table->string('dkim_name')->nullable();
            $table->text('dkim_record')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('synced_at')->nullable();
            // 在邮件被关闭但仍可恢复时设置。
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mailboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_domain_id')->constrained()->cascadeOnDelete();
            // @ 之前的部分。
            $table->string('name', 64);
            // Dovecot 哈希，例如 {SHA512-CRYPT}$6$...；绝不会是明文密码。
            $table->string('password_hash');
            // 0 表示不限制。
            $table->unsignedInteger('quota_mb');
            $table->jsonb('forward_to')->default('[]');
            $table->boolean('keep_copy')->default(true);
            // {enabled, subject, body, until}；关闭时保留。
            $table->jsonb('autoreply')->nullable();
            $table->unsignedBigInteger('usage_bytes')->nullable();
            $table->timestamp('usage_at')->nullable();
            // 已删除的邮箱在清除前会保留其邮件，以便撤销。
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['mail_domain_id', 'name']);
        });

        Schema::create('mail_forwarders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_domain_id')->constrained()->cascadeOnDelete();
            // @ 之前的部分，或 "*" 表示所有不存在的地址
            // （全收）。
            $table->string('name', 64);
            $table->jsonb('destinations');
            $table->timestamps();

            $table->unique(['mail_domain_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_forwarders');
        Schema::dropIfExists('mailboxes');
        Schema::dropIfExists('mail_domains');
    }
};
