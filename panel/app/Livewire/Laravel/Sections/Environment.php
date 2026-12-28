<?php

namespace App\Livewire\Laravel\Sections;

use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\LaravelEnvVersion;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Components\Components;
use App\Services\Customers\Quotas;
use App\Services\Databases\Databases;
use App\Services\Databases\DatabaseServers;
use App\Services\Laravel\EnvFile;
use App\Services\Laravel\Environments;
use App\Services\Laravel\MailEnv;
use App\Services\Laravel\Redis as RedisValues;
use App\Services\Sites\SiteRedis;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Lazy;

/**
 * 应用的 .env，可以显示为变量表格或文本。保存时会把
 * 之前的文件保留在历史中，并重新生成配置缓存。
 */
#[Lazy]
class Environment extends Section
{
    protected const ABILITY = 'operate';

    /** 创建数据库会计入所有者的套餐。 */
    protected const MANAGE_METHODS = ['createDatabase', 'undoCreateDatabase'];

    /** 保留多少个更早的版本。 */
    public const HISTORY = Environments::HISTORY;

    /** rows 或 text */
    public string $mode = 'rows';

    /** @var list<array{key: string, value: string}> */
    public array $rows = [];

    public string $text = '';

    /** 加载时的文件内容，用于判断改动了什么。 */
    public ?string $original = null;

    public ?string $example = null;

    public bool $missing = false;

    public bool $comparing = false;

    public bool $showingHistory = false;

    public bool $settingMail = false;

    public ?int $mailboxId = null;

    public string $mailPassword = '';

    /** 在另一个操作自行保存并报告时设置。 */
    private bool $quiet = false;

    public function mount(int $appId): void
    {
        parent::mount($appId);
        $this->load();
    }

    public function load(): void
    {
        $files = $this->agent('laravel.env.get', $this->app()->agentApp());
        if ($files === null) {
            return;
        }
        $this->missing = $files['env'] === null;
        $this->original = (string) ($files['env'] ?? '');
        $this->example = $files['example'];
        $this->loadContent($this->original);
        $this->resetValidation();
    }

    public function updatedMode(string $mode): void
    {
        // 在两种视图之间切换时保留编辑内容。
        if ($mode === 'text') {
            $this->text = EnvFile::apply($this->text, $this->values());
        } else {
            $this->rows = $this->rowsOf($this->text);
        }
    }

    public function addRow(string $key = ''): void
    {
        $this->rows[] = ['key' => $key, 'value' => ''];
    }

    public function removeRow(int $i): void
    {
        unset($this->rows[$i]);
        $this->rows = array_values($this->rows);
    }

    /**
     * 添加 .env.example 有而 .env 缺少的键，值为空。
     */
    public function addMissing(): void
    {
        $have = array_column($this->rows, 'key');
        foreach (EnvFile::compare(EnvFile::apply($this->text, $this->values()), $this->example)['missing'] as $key) {
            if (! in_array($key, $have, true)) {
                $this->rows[] = ['key' => $key, 'value' => (string) (EnvFile::values((string) $this->example)[$key] ?? '')];
            }
        }
        $this->comparing = false;
    }

    public function save(AgentClient $agent): void
    {
        $app = $this->app();
        if ($this->mode === 'rows') {
            foreach ($this->rows as $i => $row) {
                $this->rows[$i]['key'] = strtoupper(trim($row['key']));
            }
            $this->validate([
                'rows.*.key' => ['required', 'regex:/^[A-Z_][A-Z0-9_]*$/', 'distinct'],
                'rows.*.value' => ['nullable', 'string', 'max:65535'],
            ], [
                'rows.*.key.required' => __('The key cannot be empty.'),
                'rows.*.key.regex' => __('The key may contain uppercase letters, digits and _.'),
                'rows.*.key.distinct' => __('This key appears twice.'),
            ]);
            $content = EnvFile::apply($this->text, $this->values());
        } else {
            $this->validate(['text' => ['nullable', 'string', 'max:262144']]);
            $content = str_replace("\r\n", "\n", $this->text);
        }

        $before = $this->original ?? '';
        if ($content === $before) {
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        try {
            ['version' => $version, 'cached' => $cached] = app(Environments::class)->save($app, $before, $content, auth()->user()?->name);
        } catch (AgentException $e) {
            $this->agentError = __('.env could not be saved: :value', ['value' => self::agentMessage($e)]);

            return;
        }
        $this->agentError = null;
        $this->original = $content;
        $this->missing = false;
        $this->loadContent($content);
        if ($this->quiet) {
            return;
        }
        $this->dispatch('toast',
            message: $cached ? __('.env saved, config:cache refreshed.') : __('.env saved.'),
            source: $this->getId(),
            undo: ['method' => 'restore', 'args' => [$version->id]],
        );
    }

    /**
     * 在服务器的数据库服务器上为应用创建数据库和用户，
     * 并写入 .env（DB_CONNECTION、DB_HOST、
     * DB_PORT、DB_DATABASE、DB_USERNAME、DB_PASSWORD）。
     */
    public function createDatabase(AgentClient $agent, Databases $databases, DatabaseServers $servers, Quotas $quotas): void
    {
        $app = $this->app();
        $site = $app->site;
        $server = $servers->defaultServer();
        if ($server === null) {
            $this->agentError = __('No database server is installed on this server.');

            return;
        }
        if (($refusal = $quotas->refusal($site->customer(), 'databases')) !== null) {
            $this->agentError = $refusal;

            return;
        }
        $prefix = Databases::prefix($site->systemUser);
        $name = $prefix.'laravel';
        for ($i = 2; Database::withTrashed()->where('server', $server)->where('name', $name)->exists()
            || DatabaseUser::withTrashed()->where('server', $server)->where('name', Str::limit($name, Databases::MAX_USER, ''))->exists(); $i++) {
            $name = $prefix.'laravel'.$i;
        }
        $user = Str::limit($name, Databases::MAX_USER, '');
        $password = Databases::password();
        try {
            $database = $databases->create($site, $server, $name, $user, $password);
        } catch (AgentException $e) {
            $this->agentError = __('The database could not be created: :value', ['value' => self::agentMessage($e)]);

            return;
        }
        $c = $database->connection($user, $password);
        $this->mode = 'text';
        $this->text = EnvFile::apply((string) $this->original, [
            'DB_CONNECTION' => $c['driver'],
            'DB_HOST' => $c['host'],
            'DB_PORT' => $c['port'],
            'DB_DATABASE' => $c['database'],
            'DB_USERNAME' => $c['username'],
            'DB_PASSWORD' => $c['password'],
        ]);
        $this->quiet = true;
        $this->save($agent);
        $this->quiet = false;
        if ($this->agentError !== null) {
            // 应用无法使用它；会被再次丢弃。
            $this->discard($database, $databases);

            return;
        }
        $app->update(['database_id' => $database->id]);
        $this->mode = 'rows';
        $this->dispatch('toast',
            message: __(':name was created and written to the .env file. Run migrate under Commands to create the tables.', ['name' => $database->name]),
            source: $this->getId(),
            undo: ['method' => 'undoCreateDatabase', 'args' => [$database->id]],
        );
    }

    /**
     * 把站点 Redis 实例的参数写入当前应用的 .env。
     * 若站点还没开 Redis，先提示用户到站点 Redis 页开启；
     * 若 .env 已连外部 Redis（REDIS_HOST != 127.0.0.1），
     * 用户显式确认后才覆盖。
     */
    public function writeSiteRedisToEnv(AgentClient $agent, SiteRedis $siteRedis, Components $components): void
    {
        $app = $this->app();
        if ($app->isPreview()) {
            return;
        }
        if (! $components->isInstalled('redis')) {
            $this->agentError = __('Redis is not installed on this server.');

            return;
        }
        $cred = $siteRedis->credentials($app->site);
        if ($cred === null) {
            $this->agentError = __('No Redis instance is configured for this site yet. Open the site\'s Redis page to start one.');

            return;
        }
        $values = RedisValues::env($cred['port'], $cred['password']);
        // 用户明确请求覆盖外部 Redis：直接写入，让 .env 的 REDIS_HOST 回到 127.0.0.1。
        $this->mode = 'text';
        $this->text = EnvFile::apply((string) $this->original, $values);
        $this->quiet = true;
        $this->save($agent);
        $this->quiet = false;
        if ($this->agentError !== null) {
            $this->loadContent((string) $this->original);
            $this->mode = 'rows';

            return;
        }
        $this->mode = 'rows';
        $this->dispatch('toast',
            message: __('Redis settings copied from the site (127.0.0.1::redis_port).', ['redis_port' => $cred['port']]),
            source: $this->getId(),
            undo: ['method' => 'restore', 'args' => [$app->envVersions()->first()?->id]],
        );
    }

    /**
     * 撤销在此创建的数据库：恢复之前的 .env，
     * 并删除数据库（不备份，因为它原本是空的）。
     */
    public function undoCreateDatabase(int $databaseId, AgentClient $agent, Databases $databases): void
    {
        $app = $this->app();
        $database = Database::where('site_id', $app->site_id)->find($databaseId);
        if ($database === null) {
            return;
        }
        $version = $app->envVersions()->first();
        if ($version !== null) {
            $this->restore($version->id, $agent);
        }
        $app->update(['database_id' => null]);
        $this->discard($database, $databases);
    }

    /**
     * 删除在此创建的数据库及随之创建的用户。
     */
    private function discard(Database $database, Databases $databases): void
    {
        foreach ($database->users()->get() as $user) {
            if ($user->databases()->count() === 1) {
                $databases->deleteUser($user);
            }
        }
        $databases->delete($database, backup: false);
    }

    /**
     * 打开将某个邮箱的 SMTP 登录信息写入 .env 的表单。
     */
    public function openMail(): void
    {
        $boxes = MailEnv::mailboxes($this->app()->site);
        $preferred = collect(['noreply', 'no-reply', 'info'])->map(fn ($name) => collect($boxes)->firstWhere('name', $name))->filter()->first() ?? ($boxes[0] ?? null);
        $this->mailboxId = $preferred?->id;
        $this->mailPassword = '';
        $this->resetValidation();
        $this->settingMail = true;
    }

    /**
     * 写入站点某个邮箱的 SMTP 登录信息（邮件服务器的 587 端口）
     * 并将其地址作为发件人。
     */
    public function saveMail(AgentClient $agent, MailEnv $mail): void
    {
        $app = $this->app();
        $mailbox = collect(MailEnv::mailboxes($app->site))->firstWhere('id', $this->mailboxId);
        if ($mailbox === null) {
            $this->addError('mailboxId', __('Choose a mailbox.'));

            return;
        }
        if ($this->mailPassword === '' || ! MailEnv::passwordMatches($mailbox, $this->mailPassword)) {
            $this->addError('mailPassword', __('This is not the mailbox\'s password.'));

            return;
        }
        if ($this->original === null || $mail->host() === null) {
            return;
        }
        $this->mode = 'text';
        $this->text = MailEnv::write($this->original, $mail->values($mailbox, $this->mailPassword, EnvFile::values($this->original)));
        $this->quiet = true;
        $this->save($agent);
        $this->quiet = false;
        $this->mode = 'rows';
        $this->mailPassword = '';
        if ($this->agentError !== null) {
            $this->loadContent((string) $this->original);

            return;
        }
        $this->settingMail = false;
        $this->dispatch('toast',
            message: __('Sends as the :address mailbox (:host, port :port).', ['address' => $mailbox->address(), 'host' => $mail->host(), 'port' => MailEnv::PORT]),
            source: $this->getId(),
            undo: ['method' => 'restore', 'args' => [$app->envVersions()->first()?->id]],
        );
    }

    /**
     * 恢复 .env 的一个更早版本（它像一次编辑那样保存，
     * 因此当前文件会进入历史）。
     */
    public function restore(?int $versionId, AgentClient $agent): void
    {
        $version = LaravelEnvVersion::where('laravel_app_id', $this->appId)->find($versionId);
        if ($version === null) {
            return;
        }
        $this->mode = 'text';
        $this->text = $version->content;
        $this->showingHistory = false;
        $this->save($agent);
    }

    public function render(): View
    {
        $app = $this->app();
        $current = $this->original === null ? '' : ($this->mode === 'rows' ? EnvFile::apply($this->text, $this->values()) : $this->text);
        $siteRedis = app(SiteRedis::class);
        $cred = $siteRedis->credentials($app->site);
        $existing = EnvFile::values($current);
        $values = $cred !== null ? RedisValues::env($cred['port'], $cred['password']) : [];
        $matched = $cred !== null && ! array_diff_assoc($values, array_intersect_key($existing, $values));
        $hasLocalSiteRedis = $cred !== null;
        $hasExternalRedis = ($existing['REDIS_HOST'] ?? '') !== '' && ($existing['REDIS_HOST'] ?? '') !== '127.0.0.1';
        $canManage = auth()->user()->canOnApp($app, 'manage') && ! $app->isPreview();

        return view('livewire.laravel.sections.environment', [
            'app' => $app,
            'canCreateDatabase' => $app->database_id === null && app(DatabaseServers::class)->installed() !== [] && $canManage,
            'redisStatus' => [
                'site_enabled' => $hasLocalSiteRedis,
                'env_matched' => $matched,
                'external' => $hasExternalRedis,
                'site_port' => $cred['port'] ?? null,
                'env_host' => $existing['REDIS_HOST'] ?? null,
                'can_write' => $canManage && app(Components::class)->isInstalled('redis'),
            ],
            'diff' => EnvFile::compare($current, $this->example),
            'mailProblems' => $this->original === null ? [] : app(MailEnv::class)->problems(MailEnv::fromEnv(EnvFile::values($this->original))),
            'mailHost' => app(MailEnv::class)->host(),
            'mailboxes' => $this->settingMail ? MailEnv::mailboxes($app->site) : [],
            'history' => $this->showingHistory ? $app->envVersions()->limit(self::HISTORY)->get() : collect(),
        ]);
    }

    private function loadContent(string $content): void
    {
        $this->text = $content;
        $this->rows = $this->rowsOf($content);
    }

    /**
     * @return list<array{key: string, value: string}>
     */
    private function rowsOf(string $content): array
    {
        $rows = [];
        foreach (EnvFile::values($content) as $key => $value) {
            $rows[] = ['key' => $key, 'value' => $value];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function values(): array
    {
        $values = [];
        foreach ($this->rows as $row) {
            $key = strtoupper(trim($row['key']));
            if ($key !== '') {
                $values[$key] = (string) $row['value'];
            }
        }

        return $values;
    }
}
