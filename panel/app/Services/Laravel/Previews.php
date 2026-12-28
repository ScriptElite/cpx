<?php

namespace App\Services\Laravel;

use App\Jobs\CreateLaravelPreview;
use App\Jobs\DeleteLaravelPreview;
use App\Models\LaravelApp;
use App\Models\LaravelPreview;
use App\Models\Site;
use App\Models\User;
use App\Services\Customers\Quotas;
use App\Support\Hostnames;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 预览环境：将应用的某个分支或拉取请求部署到 <name>.<domain>，拥有
 * 独立的站点、.env 和 SQLite 数据库，拉取请求关闭时删除。
 */
class Previews
{
    /**
     * 在应用 .env 副本之上，每个预览的 .env 都会获得的值：
     * 它的任何操作都不会影响到应用的用户、队列、缓存或会话。
     */
    public const ENV = [
        'APP_ENV' => 'staging',
        'APP_KEY' => '',
        'QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'log',
        'CACHE_STORE' => 'file',
        'SESSION_DRIVER' => 'file',
        'SESSION_DOMAIN' => 'null',
        'BROADCAST_CONNECTION' => 'log',
        'SCOUT_DRIVER' => 'null',
    ];

    /**
     * 拉取请求或分支对应预览的名称：pr-212，或把分支名作为
     * 主机名标签。
     */
    public static function nameFor(string $branch, ?int $pr = null): string
    {
        if ($pr !== null) {
            return 'pr-'.$pr;
        }
        $slug = trim(substr(Str::slug(str_replace(['/', '_', '.'], '-', $branch)), 0, 40), '-');

        return $slug === '' ? 'preview' : $slug;
    }

    /**
     * 启动 $branch 的预览。再次打开同一个拉取请求时，
     * 会改为重新部署其预览。
     *
     * @throws RuntimeException 并带有面向用户的消息
     */
    public function create(LaravelApp $app, string $branch, ?User $user = null, ?int $pr = null, ?string $title = null, ?string $url = null, string $source = 'manual', ?string $by = null): LaravelPreview
    {
        $by ??= $source === 'manual' ? $user?->name : self::trigger($source);
        if ($app->isPreview() || ! $app->isManaged() || $app->repository === null) {
            throw new RuntimeException(__('Preview environments can only be opened for applications deployed from a Git repository.'));
        }
        $name = self::nameFor($branch, $pr);
        $existing = $app->previews()->where('name', $name)->first();
        if ($existing !== null) {
            if ($existing->status === 'failed' && $existing->preview_app_id === null) {
                $existing->update(['status' => 'creating', 'error' => null, 'branch' => $branch]);
                CreateLaravelPreview::dispatch($existing);

                return $existing;
            }
            $this->redeploy($existing, $title, $by);

            return $existing;
        }
        if (($refusal = app(Quotas::class)->refusal($app->site->customer(), 'disk')) !== null) {
            throw new RuntimeException($refusal);
        }
        $domain = $name.'.'.$app->site->domain;
        if (! Hostnames::isValidDomain($domain) || strlen($domain) > 200) {
            throw new RuntimeException(__(':domain is not a valid domain; choose a shorter branch name.', ['domain' => $domain]));
        }
        if (Site::where('domain', $domain)->exists()) {
            throw new RuntimeException(__(':domain is already a site; the preview needs another name.', ['domain' => $domain]));
        }
        if ($app->previews()->where('status', '!=', 'deleting')->count() >= $app->preview_limit) {
            throw new RuntimeException(__('At most :preview_limit preview environments can be open; delete one first.', ['preview_limit' => $app->preview_limit]));
        }
        $preview = $app->previews()->create([
            'name' => $name,
            'branch' => $branch,
            'pr_number' => $pr,
            'pr_title' => $title !== null ? Str::limit($title, 250) : null,
            'pr_url' => $url,
            'source' => in_array($source, ['manual', 'api'], true) ? $source : 'webhook',
            'status' => 'creating',
            'created_by' => $by,
        ]);
        CreateLaravelPreview::dispatch($preview);

        return $preview;
    }

    /**
     * 重新部署预览的分支（拉取请求有了新提交）。
     */
    public function redeploy(LaravelPreview $preview, ?string $title = null, ?string $by = null): void
    {
        if ($title !== null) {
            $preview->update(['pr_title' => Str::limit($title, 250)]);
        }
        $app = $preview->previewApp;
        if ($app === null || ! $app->canDeploy()) {
            return;
        }
        app(LaravelApps::class)->deploy($app, $preview->branch, triggeredBy: $by);
    }

    /**
     * 删除预览：其应用、站点、证书、DNS 记录
     * 和数据库。
     */
    public function delete(LaravelPreview $preview): void
    {
        if ($preview->status === 'deleting') {
            return;
        }
        $preview->update(['status' => 'deleting']);
        DeleteLaravelPreview::dispatch($preview);
    }

    /**
     * 新预览的 .env：应用的配置、预览专用的值，以及
     * 应用自身的预览覆盖项。
     *
     * @param  array<string, string>  $parent
     * @return array<string, string>
     */
    public static function env(LaravelApp $app, LaravelPreview $preview, Site $site, array $parent): array
    {
        $base = '/home/'.$site->systemUser->name.'/web/'.$site->domain.'/laravel';
        $env = array_merge($parent, self::ENV, [
            'APP_URL' => ($app->site->hasHttps() ? 'https://' : 'http://').$site->domain,
            'APP_NAME' => ($parent['APP_NAME'] ?? $app->site->domain).' ('.$preview->name.')',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $base.'/shared/database/database.sqlite',
            // 共享 Redis 或 Memcached 中的键不会冲突。
            'CACHE_PREFIX' => Str::slug($site->domain, '_').'_cache_',
            'REDIS_PREFIX' => Str::slug($site->domain, '_').'_',
        ]);
        foreach (EnvFile::values((string) $app->preview_env) as $key => $value) {
            $env[$key] = $value;
        }

        return array_map('strval', $env);
    }

    private static function trigger(string $source): string
    {
        return match ($source) {
            'github' => 'GitHub pull request',
            'gitlab' => 'GitLab merge request',
            'bitbucket' => 'Bitbucket pull request',
            default => 'Webhook',
        };
    }
}
