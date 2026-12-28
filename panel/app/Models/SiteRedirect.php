<?php

namespace App\Models;

use App\Models\Concerns\SyncsMailSenders;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 站点的一个重定向：将整个域名（及其 www）发送到某个地址，或将站点
 * 自身名称上的某个路径发送到别处。
 */
#[Fillable(['site_id', 'kind', 'source', 'with_www', 'target', 'code', 'keep_path'])]
class SiteRedirect extends Model
{
    use SyncsMailSenders;

    /** 对这些字段的更改会改变该站点可以发信的域名。 */
    protected const SENDER_FIELDS = ['site_id', 'kind', 'source', 'with_www'];

    public const DOMAIN = 'domain';

    public const PATH = 'path';

    public const CODES = [
        301 => 'Permanent (301)',
        302 => 'Temporary (302)',
    ];

    protected $attributes = [
        'with_www' => false,
        'code' => 301,
        'keep_path' => true,
    ];

    protected function casts(): array
    {
        return [
            'with_www' => 'boolean',
            'keep_path' => 'boolean',
            'code' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function isDomain(): bool
    {
        return $this->kind === self::DOMAIN;
    }

    /**
     * 域名重定向所响应的主机名。
     *
     * @return list<string>
     */
    public function hosts(): array
    {
        if (! $this->isDomain()) {
            return [];
        }

        return $this->with_www ? [$this->source, 'www.'.$this->source] : [$this->source];
    }

    /**
     * agent 的 site.apply 重定向参数。
     *
     * @return array<string, mixed>
     */
    public function agentSpec(): array
    {
        return [
            ...($this->isDomain() ? ['hosts' => $this->hosts()] : ['path' => $this->source]),
            'target' => $this->target,
            'code' => $this->code,
            'keep_path' => $this->keep_path,
        ];
    }
}
