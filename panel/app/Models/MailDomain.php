<?php

namespace App\Models;

use App\Enums\MailDomainStatus;
use App\Models\Concerns\OwnedThroughSite;
use App\Models\Concerns\SyncsMailSenders;
use Database\Factories\MailDomainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['site_id', 'name', 'status', 'spam_filter', 'manage_dns', 'dkim_name', 'dkim_record', 'last_error', 'synced_at', 'disabled_at'])]
class MailDomain extends Model
{
    /** @use HasFactory<MailDomainFactory> */
    use HasFactory;

    use OwnedThroughSite;
    use SyncsMailSenders;

    /** 对这些字段的更改会改变该站点可以发信的域名。 */
    protected const SENDER_FIELDS = ['site_id', 'name'];

    protected $attributes = [
        'status' => 'syncing',
        'spam_filter' => true,
        'manage_dns' => true,
    ];

    protected function casts(): array
    {
        return [
            'status' => MailDomainStatus::class,
            'spam_filter' => 'boolean',
            'manage_dns' => 'boolean',
            'synced_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 正在使用的邮箱；已删除、正在等待清除的邮箱会被放入回收站。
     *
     * @return HasMany<Mailbox, $this>
     */
    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class)->orderBy('name');
    }

    /**
     * 转发器，其中包括全捕获（"*"）转发。
     *
     * @return HasMany<MailForwarder, $this>
     */
    public function forwarders(): HasMany
    {
        return $this->hasMany(MailForwarder::class)->orderBy('name');
    }

    public function address(string $name): string
    {
        return $name.'@'.$this->name;
    }

    /**
     * agent 的 mail.domain.apply 方法所需的参数。
     *
     * @return array<string, mixed>
     */
    public function agentSpec(): array
    {
        $this->loadMissing('mailboxes', 'forwarders');
        $catchAll = $this->forwarders->firstWhere('name', MailForwarder::CATCH_ALL);

        return [
            'domain' => $this->name,
            'spam_filter' => $this->spam_filter,
            'mailboxes' => $this->mailboxes->map(fn (Mailbox $m) => $m->agentSpec())->values()->all(),
            'aliases' => $this->forwarders->where('name', '!=', MailForwarder::CATCH_ALL)
                ->map(fn (MailForwarder $f) => ['name' => $f->name, 'to' => array_values($f->destinations)])
                ->values()->all(),
            'catch_all' => array_values($catchAll->destinations ?? []),
            'suspended' => (bool) $this->site?->isSuspended(),
            // 仅在强制执行磁盘限制（DiskQuotas）时才设置。
            'disk_full' => $this->site?->customer()?->disk_full_at !== null,
        ];
    }
}
