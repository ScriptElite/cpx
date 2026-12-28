<?php

namespace App\Livewire\Laravel\Sections;

use App\Http\Controllers\Auth\InvitationController;
use App\Models\LaravelApiToken;
use App\Models\LaravelAppMember;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Lazy;

/**
 * 谁可以在该应用上工作、拥有什么角色，以及 CI 和命令行
 * 部署所用的 API 令牌。
 */
#[Lazy]
class Access extends Section
{
    protected const MANAGE_METHODS = ['openAdd', 'add', 'setRole', 'remove', 'restoreMember', 'openToken', 'createToken', 'revoke', 'unrevoke', 'newInvite'];

    /** 已撤销的令牌仍可恢复的分钟数。 */
    public const UNDO_MINUTES = 10;

    public bool $adding = false;

    public string $email = '';

    public string $name = '';

    public string $role = 'developer';

    public bool $tokenForm = false;

    public string $tokenName = 'GitHub Actions';

    /** deploy 或 operate（LaravelApiToken::ABILITIES）。 */
    public string $tokenAbility = 'deploy';

    /** 只显示一次：新令牌或邀请链接。 */
    public ?string $secret = null;

    public ?string $secretKind = null;

    public function openAdd(): void
    {
        $this->reset('email', 'name', 'role');
        $this->resetValidation();
        $this->adding = true;
    }

    public function add(): void
    {
        $this->email = Str::lower(trim($this->email));
        $this->validate([
            'email' => ['required', 'email', 'max:190'],
            'name' => ['nullable', 'string', 'max:100'],
            'role' => ['required', Rule::in(array_keys(LaravelAppMember::ROLES))],
        ], [], ['email' => 'email', 'name' => 'name', 'role' => 'role']);
        $app = $this->app();
        $user = User::where('email', $this->email)->first();
        if ($user?->is_admin) {
            $this->addError('email', __('This person is a server administrator; they are already an owner of every application.'));

            return;
        }
        if ($user !== null && $app->members()->where('user_id', $user->id)->exists()) {
            $this->addError('email', __('This person is already added.'));

            return;
        }
        $invite = null;
        if ($user === null) {
            $invite = Str::random(48);
            $user = User::forceCreate([
                'name' => trim($this->name) ?: Str::before($this->email, '@'),
                'email' => $this->email,
                'password' => Hash::make(Str::random(40)),
                'is_admin' => false,
                'invite_token' => hash('sha256', $invite),
                'invited_at' => now(),
            ]);
        }
        $app->members()->create(['user_id' => $user->id, 'role' => $this->role]);
        $this->adding = false;
        if ($invite !== null) {
            $this->showSecret(route('invitation', $invite), 'invite');
        } else {
            $this->dispatch('toast', message: __(':name added.', ['name' => $user->name]));
        }
    }

    /**
     * 为尚未设置密码的人生成新的邀请链接。
     */
    public function newInvite(int $memberId): void
    {
        $member = $this->member($memberId);
        if ($member === null || ! $member->user->isInvited()) {
            return;
        }
        $invite = Str::random(48);
        $member->user->forceFill(['invite_token' => hash('sha256', $invite), 'invited_at' => now()])->save();
        $this->showSecret(route('invitation', $invite), 'invite');
    }

    public function setRole(int $memberId, string $role): void
    {
        $member = $this->member($memberId);
        if ($member === null || ! array_key_exists($role, LaravelAppMember::ROLES) || $member->role === $role) {
            return;
        }
        $before = $member->role;
        $member->update(['role' => $role]);
        $this->dispatch('toast',
            message: __(':name is now :roles.', ['name' => $member->user->name, 'roles' => LaravelAppMember::ROLES[$role][0]]),
            source: $this->getId(),
            undo: ['method' => 'setRole', 'args' => [$member->id, $before]],
        );
    }

    public function remove(int $memberId): void
    {
        $member = $this->member($memberId);
        if ($member === null) {
            return;
        }
        $copy = ['user_id' => $member->user_id, 'role' => $member->role];
        $member->delete();
        $this->dispatch('toast',
            message: __(':name was removed from this application.', ['name' => $member->user->name]),
            source: $this->getId(),
            undo: ['method' => 'restoreMember', 'args' => [$copy]],
        );
    }

    /**
     * @param  array{user_id: int, role: string}  $data
     */
    public function restoreMember(array $data): void
    {
        $app = $this->app();
        if (User::whereKey($data['user_id'] ?? 0)->exists() && array_key_exists($data['role'] ?? '', LaravelAppMember::ROLES)
            && $app->members()->where('user_id', $data['user_id'])->doesntExist()) {
            $app->members()->create(['user_id' => $data['user_id'], 'role' => $data['role']]);
        }
    }

    public function openToken(): void
    {
        $this->tokenName = 'GitHub Actions';
        $this->tokenAbility = 'deploy';
        $this->resetValidation();
        $this->tokenForm = true;
    }

    public function createToken(): void
    {
        $this->tokenName = trim($this->tokenName);
        $this->validate([
            'tokenName' => ['required', 'max:64'],
            'tokenAbility' => ['required', Rule::in(array_keys(LaravelApiToken::ABILITIES))],
        ], [], ['tokenName' => 'name', 'tokenAbility' => __('rights')]);
        $app = $this->app();
        if ($app->apiTokens()->whereNull('revoked_at')->count() >= 20) {
            $this->addError('tokenName', __('There can be 20 keys at most; revoke the unused ones.'));

            return;
        }
        [, $plain] = LaravelApiToken::issue($app, $this->tokenName, auth()->user(), $this->tokenAbility);
        $this->tokenForm = false;
        $this->showSecret($plain, 'token');
    }

    public function revoke(int $id): void
    {
        $token = $this->token($id);
        if ($token === null || $token->revoked_at !== null) {
            return;
        }
        $token->update(['revoked_at' => now()]);
        $this->dispatch('toast',
            message: __('Key :name revoked; it no longer works.', ['name' => $token->name]),
            source: $this->getId(),
            undo: ['method' => 'unrevoke', 'args' => [$token->id]],
        );
    }

    public function unrevoke(int $id): void
    {
        $token = $this->token($id);
        if ($token !== null && $token->revoked_at?->gt(now()->subMinutes(self::UNDO_MINUTES))) {
            $token->update(['revoked_at' => null]);
        }
    }

    public function closeSecret(): void
    {
        $this->reset('secret', 'secretKind');
    }

    private function showSecret(string $secret, string $kind): void
    {
        $this->secret = $secret;
        $this->secretKind = $kind;
    }

    private function member(int $id): ?LaravelAppMember
    {
        return LaravelAppMember::with('user')->where('laravel_app_id', $this->appId)->find($id);
    }

    private function token(int $id): ?LaravelApiToken
    {
        return LaravelApiToken::where('laravel_app_id', $this->appId)->find($id);
    }

    public function render(): View
    {
        $app = $this->app();

        return view('livewire.laravel.sections.access', [
            'app' => $app,
            'members' => $app->members()->with('user')->get()->sortBy(fn ($m) => [array_search($m->role, array_keys(LaravelAppMember::ROLES)), $m->user->name])->values(),
            'admins' => User::where('is_admin', true)->orderBy('name')->get(['id', 'name', 'email']),
            'tokens' => $app->apiTokens()->whereNull('revoked_at')->get(),
            'manage' => auth()->user()->canOnApp($app, 'manage'),
            'inviteDays' => InvitationController::DAYS,
        ]);
    }
}
