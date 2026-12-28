<?php

namespace App\Livewire\Concerns;

use App\Models\AppTemplate;
use App\Models\LaravelApp;
use App\Models\Site;
use App\Services\Customers\Quotas;
use App\Services\Databases\Databases;
use App\Services\Laravel\AppTemplates;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * 安装表单中的应用模板部分（添加站点、Laravel 安装、模板的
 * “安装到站点”）：模板、其问题以及第一个管理员。
 * 该组件使用 WithFileUploads。
 */
trait InstallsAppTemplate
{
    /** 所选模板的 id，为空字符串表示未选。 */
    public string $templateId = '';

    /** @var array<string, string> 问题键 => 答案 */
    public array $answers = [];

    /** @var array<string, TemporaryUploadedFile|null> 问题键 => 上传文件 */
    public array $uploads = [];

    public string $adminName = '';

    public string $adminEmail = '';

    /** 单个问题允许的最大文件，单位为千字节。 */
    protected int $templateFileKb = 256;

    /**
     * 当前登录用户可安装的模板，按名称排序。
     *
     * @return Collection<int, AppTemplate>
     */
    protected function installableTemplates()
    {
        return AppTemplate::installableBy(auth()->user())->orderByRaw('lower(name)')->get();
    }

    protected function pickedTemplate(): ?AppTemplate
    {
        return $this->templateId === '' ? null : AppTemplate::installableBy(auth()->user())->find((int) $this->templateId);
    }

    /**
     * 用模板的默认值填充答案（站点和客户的占位符已填入），
     * 并用客户信息填充管理员。
     */
    protected function prepareTemplateForm(?Site $site, ?string $customerName = null, ?string $customerEmail = null, ?string $domain = null): void
    {
        $this->answers = [];
        $this->uploads = [];
        $template = $this->pickedTemplate();
        if ($template === null) {
            return;
        }
        $customer = $site?->customer();
        $name = $customerName ?? $customer?->displayName() ?? '';
        $email = $customerEmail ?? (string) ($customer?->email ?? '');
        $domain ??= $site?->domain ?? '';
        $values = ['site.domain' => $domain, 'site.url' => $domain !== '' ? 'https://'.$domain : '', 'customer.name' => $name, 'customer.email' => $email];
        foreach ($template->questions() as $q) {
            if ($q['type'] === 'file') {
                $this->uploads[$q['key']] = null;
            } else {
                $this->answers[$q['key']] = $q['secret'] ? '' : AppTemplates::fill($q['default'], $values);
            }
        }
        $this->adminName = $name;
        $this->adminEmail = $email;
    }

    /**
     * 模板部分的校验规则。
     *
     * @return array<string, mixed>
     */
    protected function templateRules(AppTemplate $template): array
    {
        $rules = [];
        foreach ($template->questions() as $q) {
            $rules[$q['type'] === 'file' ? "uploads.{$q['key']}" : "answers.{$q['key']}"] = $q['type'] === 'file'
                ? [$q['required'] ? 'required' : 'nullable', 'file', 'max:'.$this->templateFileKb]
                : [$q['required'] ? 'required' : 'nullable', 'string', 'max:1000'];
        }
        if ($template->create_admin) {
            $rules['adminName'] = ['required', 'string', 'max:100'];
            $rules['adminEmail'] = ['required', 'email', 'max:200'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function templateAttributes(AppTemplate $template): array
    {
        $names = ['adminName' => __('administrator name'), 'adminEmail' => __('administrator email')];
        foreach ($template->questions() as $q) {
            $names[($q['type'] === 'file' ? 'uploads.' : 'answers.').$q['key']] = mb_strtolower($q['label'] ?: $q['key']);
        }

        return $names;
    }

    /**
     * 为什么现在无法在 $site 上安装该模板，或返回 null。
     */
    protected function templateRefusal(AppTemplate $template, Site $site): ?string
    {
        $quotas = app(Quotas::class);
        if (($refusal = $quotas->refusal($site->customer(), 'laravel_apps')) !== null) {
            return $refusal;
        }
        if (in_array($template->database, ['mysql', 'postgresql'], true) && ($refusal = $quotas->refusal($site->customer(), 'databases')) !== null) {
            return $refusal;
        }
        if ($template->isPackage() ? ! $template->latest_package && ! $template->package_url : ! $template->repository) {
            return __('The template\'s source is incomplete; complete it on the template\'s page.');
        }

        return null;
    }

    /**
     * 开始安装（模板已通过校验），并将第一个管理员的密码留存到
     * 应用页面，在那里显示一次。
     */
    protected function startTemplateInstall(AppTemplate $template, Site $site): LaravelApp
    {
        $answers = [];
        foreach ($template->questions() as $q) {
            if ($q['type'] === 'text') {
                $answers[$q['key']] = trim((string) ($this->answers[$q['key']] ?? ''));
            }
        }
        $files = [];
        foreach ($this->uploads as $key => $upload) {
            if ($upload instanceof TemporaryUploadedFile) {
                $files[$key] = ['name' => $upload->getClientOriginalName(), 'content' => (string) file_get_contents($upload->getRealPath())];
            }
        }
        $admin = $template->create_admin
            ? ['name' => trim($this->adminName), 'email' => trim($this->adminEmail), 'password' => self::adminPassword()]
            : null;
        $app = app(AppTemplates::class)->install($template, $site, $answers, $files, $admin, auth()->user());
        if ($admin !== null) {
            session()->flash('template_admin', Crypt::encrypt($admin + ['template' => $template->name, 'app' => $app->id]));
        }

        return $app;
    }

    /**
     * 一个便于抄写的密码：20 个字母和数字，每五个一组。
     */
    public static function adminPassword(): string
    {
        return implode('-', str_split(Str::password(20, symbols: false), 5));
    }

    /**
     * 表单显示该模板会带来的内容，用一行表示。
     */
    protected function templateSummary(AppTemplate $template, ?Site $site): string
    {
        $parts = [];
        if ($template->php_version) {
            $parts[] = 'PHP '.$template->php_version;
        }
        $parts[] = match ($template->database) {
            'mysql', 'postgresql' => __('new :db database', ['db' => $template->database === 'mysql' ? 'MySQL' : 'PostgreSQL'])
                .($site ? ' ('.Databases::prefix($site->systemUser).$template->databaseSuffix().')' : ''),
            'sqlite' => __('SQLite'),
            default => __('no database'),
        };
        if (! $template->isPackage() && $template->frontend) {
            $parts[] = __('front-end build');
        }
        if ($template->worker) {
            $parts[] = __('queue worker');
        }
        if ($template->scheduler) {
            $parts[] = __('scheduler');
        }

        return implode(', ', $parts);
    }
}
