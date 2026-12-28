<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\PicksGitRepository;
use App\Models\AppTemplate;
use App\Models\LaravelApp;
use App\Services\Laravel\AppTemplates;
use App\Services\Laravel\LaravelApps;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * 设置 → 应用模板：管理员自己的 Laravel 应用，
 * 描述一次即可安装到任意站点。添加时只需指定代码来源；
 * 其余内容在其页面上设置。
 */
#[Layout('components.layouts.app')]
#[Title('Application templates · Cpx')]
class AppTemplateIndex extends Component
{
    use PicksGitRepository;
    use WithFileUploads;

    public bool $adding = false;

    public string $name = '';

    /** git 或 package */
    public string $source = 'git';

    public string $provider = 'github';

    /** 手动输入仓库地址，尽管可以使用主机的列表。 */
    public bool $typeAddress = false;

    public string $repository = '';

    public bool $private = false;

    public string $refType = 'branch';

    /** 分支或标签（选择器会用默认分支填充）。 */
    public string $branch = 'main';

    public string $packageAsset = '*.zip';

    public string $packageUrl = '';

    public bool $importing = false;

    /** @var TemporaryUploadedFile|null */
    public $file = null;

    public function mount(): void
    {
        // 从连接 Git 账户返回：表单保持离开时的状态。
        $provider = request()->query('provider');
        if (is_string($provider) && isset(AppTemplate::PROVIDERS[$provider])) {
            $this->openAdd();
            $this->provider = $provider;
            $this->source = request()->query('source') === 'package' ? 'package' : 'git';
        }
    }

    protected function pickingFrom(): ?string
    {
        return $this->adding && ! $this->typeAddress && isset($this->gitHosts()[$this->provider]) ? $this->provider : null;
    }

    protected function pickerReturnPath(string $provider): string
    {
        return route('settings.templates', ['provider' => $provider, 'source' => $this->source], false);
    }

    public function openAdd(): void
    {
        $this->reset('name', 'source', 'provider', 'typeAddress', 'repository', 'private', 'refType', 'branch', 'packageAsset', 'packageUrl');
        $this->resetPicker();
        $this->resetValidation();
        $this->adding = true;
    }

    public function updatedProvider(): void
    {
        $this->resetPicker();
        $this->typeAddress = false;
    }

    public function updatedSource(): void
    {
        // 没有 Git 主机的软件包会从某个地址下载。
        $this->resetValidation();
    }

    public function add(AppTemplates $templates): void
    {
        $picked = null;
        if ($this->pickingFrom() !== null) {
            $picked = $this->pickedRepository();
            if ($picked === null) {
                return;
            }
        }
        $this->name = trim($this->name);
        $this->repository = trim($this->repository);
        $this->branch = trim($this->branch);
        $this->packageUrl = trim($this->packageUrl);
        $package = $this->source === 'package';
        $byUrl = $package && $this->provider === 'other';
        $this->validate([
            'name' => ['required', 'max:60', Rule::unique('app_templates', 'name')],
            'source' => ['required', Rule::in(AppTemplate::SOURCES)],
            'provider' => ['required', Rule::in(array_keys(AppTemplate::PROVIDERS))],
            'repository' => [$picked === null && ! $byUrl ? 'required' : 'nullable', 'max:300', 'regex:'.LaravelApps::REPOSITORY_PATTERN],
            'refType' => ['required', Rule::in(['branch', 'tag'])],
            'branch' => [$package ? 'nullable' : 'required', 'max:200', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~', 'not_regex:~\.\.~'],
            'packageAsset' => [$package && ! $byUrl ? 'required' : 'nullable', 'max:200', 'regex:~^[A-Za-z0-9*?._\[\]-]+$~'],
            'packageUrl' => [$byUrl ? 'required' : 'nullable', 'max:2048', 'url:https'],
        ], [
            'name.unique' => __('A template with this name already exists.'),
            'repository.required' => __('Enter the repository address.'),
            'repository.regex' => __('The repository address must look like "user/repository", https://… or git@….'),
            'branch.required' => __('Enter the branch or tag name.'),
            'branch.regex' => __('The branch or tag name is not valid.'),
            'packageAsset.regex' => __('The file name pattern may only contain letters, digits, . - _ and *.'),
        ], [
            'name' => __('name'),
            'packageAsset' => __('file name'),
            'packageUrl' => __('package address'),
        ]);

        $template = AppTemplate::create([
            'name' => $this->name,
            'source' => $this->source,
            'provider' => $this->provider,
            'git_account_id' => $picked['account']->id ?? null,
            'repository' => $picked !== null ? $picked['repo']['name'] : ($byUrl ? null : $this->repository),
            'remote_repository' => $picked['repo']['name'] ?? null,
            // 从列表中选择的仓库会使用每个站点的部署密钥拉取，
            // 与 Laravel 安装的方式相同。
            'private' => $picked !== null || $this->private,
            'ref_type' => $package ? 'tag' : $this->refType,
            'ref' => $package ? null : $this->branch,
            'package_asset' => $package && ! $byUrl ? $this->packageAsset : null,
            'package_url' => $byUrl ? $this->packageUrl : null,
            // 新应用的 Laravel 默认值。
            'database' => 'mysql',
            'package_manager' => 'npm',
            'migrate' => ! $package,
            'frontend' => ! $package,
        ]);
        $templates->check($template, force: true);

        session()->flash('toast', __('Template ":name" created. Set up its database, .env and setup steps here.', ['name' => $template->name]));
        $this->redirectRoute('settings.templates.show', $template, navigate: true);
    }

    public function openImport(): void
    {
        $this->reset('file');
        $this->resetValidation();
        $this->importing = true;
    }

    public function import(AppTemplates $templates): void
    {
        $this->validate(['file' => ['required', 'file', 'max:256']], [], ['file' => __('file')]);
        $data = json_decode((string) file_get_contents($this->file->getRealPath()), true);
        try {
            $template = $templates->import(is_array($data) ? $data : []);
        } catch (InvalidArgumentException $e) {
            $this->addError('file', $e->getMessage());

            return;
        }
        $this->importing = false;
        session()->flash('toast', __('":name" imported. Check the Git account and the version.', ['name' => $template->name]));
        $this->redirectRoute('settings.templates.show', $template, navigate: true);
    }

    /**
     * 撤销“删除模板”：恢复该模板，并让其安装项
     * 像之前一样重新关联到它。
     */
    public function undoDelete(string $token): void
    {
        $saved = Cache::pull('app-template-undo:'.$token);
        if (! is_array($saved) || AppTemplate::whereKey($saved['attributes']['id'] ?? 0)->exists()) {
            return;
        }
        $template = new AppTemplate;
        $template->setRawAttributes($saved['attributes']);
        $template->save();
        LaravelApp::whereIn('id', $saved['apps'] ?? [])->whereNull('app_template_id')->update(['app_template_id' => $template->id]);
        $this->dispatch('toast', message: __('":name" restored.', ['name' => $template->name]), source: $this->getId());
    }

    public function render(): View
    {
        $templates = AppTemplate::with('gitAccount')->withCount('apps')->orderByRaw('lower(name)')->get();
        $behind = [];
        foreach ($templates as $t) {
            $behind[$t->id] = $t->apps()->get(['id', 'template_version'])->filter(fn ($a) => $t->isBehind($a))->count();
        }

        return view('livewire.settings.app-templates', [
            'templates' => $templates,
            'behind' => $behind,
            'picker' => $this->adding ? $this->picker() : null,
            'hosts' => $this->adding ? $this->gitHosts() : [],
        ]);
    }
}
