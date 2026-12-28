<?php

namespace App\Models;

use App\Models\Concerns\SyncsMailSenders;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 服务器上拥有站点的 Linux 账户，以及它所归属的客户（如果有）。
 */
#[Fillable(['customer_id', 'name', 'uid', 'home', 'disk_bytes', 'disk_measured_at', 'quota_limit_bytes', 'ssh_access', 'ssh_password_at'])]
class SystemUser extends Model
{
    use HasFactory, SyncsMailSenders;

    /** 对这些字段的更改会改变该站点可以发信的域名。 */
    protected const SENDER_FIELDS = ['name'];

    protected function casts(): array
    {
        return [
            'disk_measured_at' => 'datetime',
            'ssh_password_at' => 'datetime',
        ];
    }

    /**
     * 该账户所属的客户；已删除的客户在其撤销期限过去之前仍可见。
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /**
     * @return HasMany<Site, $this>
     */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /**
     * @return HasMany<SshKey, $this>
     */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(SshKey::class);
    }
}
