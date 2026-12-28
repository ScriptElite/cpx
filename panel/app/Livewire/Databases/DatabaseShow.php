<?php

namespace App\Livewire\Databases;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\LaravelApp;
use App\Services\Agent\AgentException;
use App\Services\Databases\Databases;
use App\Services\Databases\DatabaseServers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * 单个数据库：它是什么、如何连接、谁可以使用它、它的
 * PostgreSQL 扩展，以及带撤销的删除。
 */
#[Layout('components.layouts.app')]
#[ForCustomers(except: ['setupServer'])]
class DatabaseShow extends Component
{
    use ChecksDatabaseServers, EditsDatabaseUsers;

    #[Locked]
    public int $databaseId;

    // “添加用户”
    public bool $adding = false;

    /** new 或 existing */
    public string $addMode = 'new';

    public string $newUserSuffix = '';

    public string $newUserPassword = '';

    public ?int $existingUser = null;

    public string $addAccess = 'all';

    // “删除数据库”
    public bool $deleting = false;

    public string $confirmName = '';

    public bool $backup = true;

    // “导入转储”
    public bool $importing = false;

    /**
     * 所提供的 PostgreSQL 扩展的状态；服务器无法说明时为 null
     * （extensionsError 说明原因）。
     *
     * @var list<array{name: string, enabled: bool, version?: string, available?: string}>|null
     */
    #[Locked]
    public ?array $extensions = null;

    #[Locked]
    public ?string $extensionsError = null;

    public function mount(int $database, DatabaseServers $servers, Databases $databases): void
    {
        $this->databaseId = Database::withTrashed()->visibleTo(auth()->user())->findOrFail($database)->id;
        $this->refreshServer($servers);
        $this->loadExtensions($databases);
    }

    /**
     * 开启或关闭某个提供的扩展（PostgreSQL）；撤销则执行相反操作。
     */
    public function setExtension(string $name, bool $enabled, Databases $databases): void
    {
        abort_unless(isset(Databases::extensionInfo()[$name]), 422);
        $database = $this->database();
        abort_if($database->trashed() || $database->server !== 'postgresql', 403);
        $label = Databases::extensionInfo()[$name][0];
        try {
            $databases->setExtension($database, $name, $enabled);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: str_contains($e->reason, 'remove them first')
                ? __(':name could not be turned off: columns or indexes in this database use it. Remove them first.', ['name' => $label])
                : __(':name could not be changed: :reason', ['name' => $label, 'reason' => $e->reason]));
            $this->loadExtensions($databases);

            return;
        }
        $this->loadExtensions($databases);
        $this->dispatch('toast',
            message: $enabled
                ? __(':name is on. This database\'s users can now use vector columns.', ['name' => $label])
                : __(':name is off.', ['name' => $label]),
            source: $this->getId(),
            undo: ['method' => 'setExtension', 'args' => [$name, ! $enabled]],
        );
    }

    public function openAdd(): void
    {
        $this->resetValidation();
        $this->addMode = 'new';
        $this->newUserSuffix = '';
        $this->newUserPassword = Databases::password();
        $this->existingUser = $this->candidates($this->database())->first()?->id;
        $this->addAccess = 'all';
        $this->adding = true;
    }

    public function add(Databases $databases): void
    {
        $database = $this->database();
        abort_if($database->trashed() || $database->systemUser === null, 403);
        $prefix = Databases::prefix($database->systemUser);
        $this->newUserSuffix = trim($this->newUserSuffix);
        $this->validate($this->addMode === 'new' ? [
            'newUserSuffix' => ['required', 'regex:'.Databases::NAME_PATTERN, 'max:'.(Databases::MAX_USER - strlen($prefix)),
                fn ($a, $v, $fail) => DatabaseUser::withTrashed()->where('server', $database->server)->where('name', $prefix.$v)->exists() ? $fail(__('A user with this name already exists.')) : null],
            'newUserPassword' => ['required', 'string', 'min:12', 'max:128', 'regex:/^\S+$/'],
            'addAccess' => ['required', Rule::in(array_keys(DatabaseUser::ACCESS))],
        ] : [
            'existingUser' => ['required', Rule::in($this->candidates($database)->pluck('id')->all())],
            'addAccess' => ['required', Rule::in(array_keys(DatabaseUser::ACCESS))],
        ], [
            'newUserSuffix.regex' => __('Use only lowercase letters, digits and _.'),
            'newUserSuffix.max' => __('The username can be :max characters at most.'),
            'newUserPassword.min' => __('The password must be at least 12 characters.'),
            'newUserPassword.regex' => __('The password cannot contain spaces.'),
            'existingUser.required' => __('Choose a user.'),
        ], ['newUserSuffix' => __('username'), 'newUserPassword' => 'password']);

        try {
            if ($this->addMode === 'new') {
                $user = $databases->createUser($database->systemUser, $database->server, $prefix.$this->newUserSuffix, $this->newUserPassword, [], [$database->id => $this->addAccess]);
                $this->credentials = $this->credentialsFor($user->name, $this->newUserPassword, $database->server, $database->name);
            } else {
                $user = DatabaseUser::findOrFail($this->existingUser);
                $databases->grant($database, $user, $this->addAccess);
            }
        } catch (AgentException $e) {
            $this->addError($this->addMode === 'new' ? 'newUserSuffix' : 'existingUser', __('The server did not accept the change: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->adding = false;
        $this->dispatch('toast', message: __(':name can use this database.', ['name' => $user->name]));
    }

    public function setAccess(int $userId, string $access, Databases $databases): void
    {
        abort_unless(isset(DatabaseUser::ACCESS[$access]), 422);
        $database = $this->database();
        $user = $database->users()->whereKey($userId)->firstOrFail();
        $before = $user->pivot->access;
        try {
            $databases->grant($database, $user, $access);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The privileges could not be changed: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast',
            message: "{$user->name}: ".DatabaseUser::accessLabel($access).'.',
            source: $this->getId(),
            undo: ['method' => 'setAccess', 'args' => [$user->id, $before]],
        );
    }

    public function revoke(int $userId, Databases $databases): void
    {
        $database = $this->database();
        $user = $database->users()->whereKey($userId)->firstOrFail();
        $before = $user->pivot->access;
        try {
            $databases->revoke($database, $user);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The access could not be removed: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast',
            message: __(':name can no longer connect to this database.', ['name' => $user->name]),
            source: $this->getId(),
            undo: ['method' => 'regrant', 'args' => [$user->id, $before]],
        );
    }

    public function regrant(int $userId, string $access, Databases $databases): void
    {
        $user = DatabaseUser::visibleTo(auth()->user())->findOrFail($userId);
        abort_unless(isset(DatabaseUser::ACCESS[$access]), 422);
        $databases->grant($this->database(), $user, $access);
    }

    public function openDelete(): void
    {
        $this->reset('confirmName');
        $this->backup = true;
        $this->resetValidation();
        $this->deleting = true;
    }

    public function delete(Databases $databases): void
    {
        $database = $this->database();
        if ($this->confirmName !== $database->name) {
            $this->addError('confirmName', __('Type the database name exactly.'));

            return;
        }
        $databases->delete($database, $this->backup);
        $this->deleting = false;
        $this->dispatch('toast',
            message: __(':name deleted.', ['name' => $database->name]),
            source: $this->getId(),
            undo: ['method' => 'undoDelete', 'args' => []],
        );
    }

    public function undoDelete(Databases $databases): void
    {
        $database = $this->database();
        if ($database->trashed()) {
            $databases->restore($database);
            $this->dispatch('toast', message: __(':name is back; users keep their access.', ['name' => $database->name]));
        }
    }

    public function openImport(): void
    {
        $this->resetValidation();
        $this->importing = true;
    }

    /**
     * 供浏览器上传转储文件时使用的新上传 id。
     */
    #[Renderless]
    public function newUpload(): string
    {
        return 'up-'.Str::lower(Str::random(20));
    }

    public function importDump(string $upload, Databases $databases): void
    {
        if (! preg_match('/^up-[a-z0-9]{20}$/', $upload)) {
            return;
        }
        $database = $this->database();
        abort_if($database->trashed(), 403);
        try {
            $databases->import($database, $upload);
        } catch (AgentException $e) {
            $this->addError('importDump', __('The import failed: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->importing = false;
        $this->dispatch('toast', message: __(':name was imported.', ['name' => $database->name]));
    }

    public function render(DatabaseServers $servers): View
    {
        $database = $this->database();
        $database->load(['site', 'systemUser.customer', 'users']);

        return view('livewire.databases.show', [
            'database' => $database,
            'serverLabel' => $servers->label($database->server),
            'apps' => LaravelApp::where('database_id', $database->id)->with('site')->get(),
            'candidates' => $this->candidates($database),
            'prefix' => $database->systemUser ? Databases::prefix($database->systemUser) : '',
            ...$this->userDialogData(),
        ])->title(__(':name · Databases · Cpx', ['name' => $database->name]));
    }

    private function loadExtensions(Databases $databases): void
    {
        $database = $this->database();
        $this->extensions = $this->extensionsError = null;
        if ($database->server !== 'postgresql' || $database->trashed() || in_array($this->server['state'], ['offline', 'installing', 'upgrading', 'missing'], true)) {
            return;
        }
        try {
            $this->extensions = $databases->extensions($database);
        } catch (AgentException $e) {
            $this->extensionsError = $e->reason;
        }
    }

    private function database(): Database
    {
        return Database::withTrashed()->visibleTo(auth()->user())->findOrFail($this->databaseId);
    }

    /**
     * 同一账户和服务器上尚未获得访问权限的用户。
     *
     * @return Collection<int, DatabaseUser>
     */
    private function candidates(Database $database): Collection
    {
        return DatabaseUser::where('server', $database->server)
            ->where('system_user_id', $database->system_user_id)
            ->whereDoesntHave('databases', fn ($q) => $q->whereKey($database->id))
            ->orderBy('name')->get();
    }
}
