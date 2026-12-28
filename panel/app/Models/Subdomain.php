<?php

namespace App\Models;

use App\Models\Concerns\SyncsMailSenders;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 站点的一个子域名（blog.example.com）：从站点文件夹内其自身的文档根
 * 目录提供服务，使用站点的 PHP 并以站点用户身份运行。
 */
#[Fillable(['site_id', 'name', 'web_root'])]
class Subdomain extends Model
{
    use SyncsMailSenders;

    /** 对这些字段的更改会改变该站点可以发信的域名。 */
    protected const SENDER_FIELDS = ['site_id', 'name'];

    /** 新子域名获得的文件夹，位于站点文件夹之下。 */
    public const FOLDER = 'subdomains';

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 站点域名之前的部分：blog.example.com 对应“blog”。
     */
    public function label(): string
    {
        $suffix = '.'.$this->site->domain;

        return str_ends_with($this->name, $suffix) ? substr($this->name, 0, -strlen($suffix)) : $this->name;
    }

    /**
     * 当子域名从主站点的一个文件夹提供服务时为 true。
     */
    public function insideMainSite(): bool
    {
        return $this->web_root === Site::PUBLIC_HTML || str_starts_with($this->web_root, Site::PUBLIC_HTML.'/');
    }
}
