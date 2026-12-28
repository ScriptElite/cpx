<?php

namespace App\Models;

use App\Models\Concerns\OwnedThroughAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 站点的一个 SFTP 账户，限定在站点的某个文件夹内。密码只存在于
 * 服务器上。已移入回收站的账户在撤销时限内等待，且无法登录。
 */
#[Fillable(['site_id', 'system_user_id', 'name', 'directory', 'note', 'password_changed_at'])]
class FtpAccount extends Model
{
    use OwnedThroughAccount, SoftDeletes;

    protected function casts(): array
    {
        return [
            'password_changed_at' => 'datetime',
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
     * @return BelongsTo<SystemUser, $this>
     */
    public function systemUser(): BelongsTo
    {
        return $this->belongsTo(SystemUser::class);
    }

    /**
     * 面板中显示的文件夹："public_html/"或站点文件夹。
     */
    public function folderLabel(): string
    {
        return $this->directory === '' ? __('Whole site folder') : $this->directory.'/';
    }

    /**
     * 该文件夹在服务器上的绝对路径。
     */
    public function path(): string
    {
        $base = '/home/'.$this->systemUser->name.'/web/'.$this->site->domain;

        return $this->directory === '' ? $base : $base.'/'.$this->directory;
    }

    /**
     * 账户登录后看到的内容：其文件夹的名称。
     */
    public function remoteFolder(): string
    {
        return '/'.($this->directory === '' ? $this->site->domain : basename($this->directory));
    }
}
