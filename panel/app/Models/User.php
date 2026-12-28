<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Locales;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * 一个面板账户。管理员管理整个服务器；客户的登录只能看到该客户自己的
 * 站点、邮件、DNS、证书以及其套餐范围内的 Laravel 应用；其他账户只能
 * 在他们被添加到的 Laravel 应用上工作，并拥有在那里被赋予的角色。
 */
#[Fillable(['name', 'email', 'password', 'is_admin', 'customer_id', 'invite_token', 'invited_at', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'role', 'last_login_at', 'last_login_ip', 'removed_at', 'locale', 'pending_email', 'pending_email_token', 'pending_email_at'])]
#[Hidden(['password', 'remember_token', 'invite_token', 'two_factor_secret', 'two_factor_recovery_codes', 'pending_email_token'])]
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** 每个角色的权限等级，以及每项能力所需的等级。 */
    private const ROLE_RANK = ['viewer' => 1, 'developer' => 2, 'owner' => 3];

    private const ABILITY_RANK = ['view' => 1, 'operate' => 2, 'manage' => 3];

    /** 管理员角色：key => [名称, 可执行的操作]。 */
    public const ROLES = [
        'full' => ['Full administrator', 'Everything, including Settings, administrators and API keys.'],
        'support' => ['Support', 'Sites, customers and all work on the server, except Settings.'],
        'readonly' => ['Read-only', 'Sees every page, cannot change anything; cannot use AI.'],
    ];

    protected $attributes = [
        'is_admin' => true,
    ];

    /**
     * 此人阅读面板和邮件的语言。
     */
    public function preferredLocale(): string
    {
        return Locales::forUser($this);
    }

    /**
     * 获取应进行类型转换的属性。
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'invited_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'removed_at' => 'datetime',
            'pending_email_at' => 'datetime',
        ];
    }

    /**
     * 此登录所归属的客户（如果有）。
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function isCustomer(): bool
    {
        return ! $this->is_admin && $this->customer_id !== null;
    }

    /**
     * 管理员为 full、support 或 readonly；其他所有人为 null。
     */
    public function adminRole(): ?string
    {
        return $this->is_admin ? ($this->role ?? 'full') : null;
    }

    /**
     * 还可以更改面板本身的管理员：设置、管理员、API 密钥和更新。
     */
    public function isFullAdmin(): bool
    {
        return $this->adminRole() === 'full';
    }

    /**
     * 可以查看所有内容但不能更改任何内容的管理员。
     */
    public function isReadOnly(): bool
    {
        return $this->adminRole() === 'readonly';
    }

    public function roleName(): string
    {
        return isset(self::ROLES[$this->adminRole()]) ? __(self::ROLES[$this->adminRole()][0]) : ($this->isCustomer() ? __('Customer') : __('Laravel team'));
    }

    /**
     * 该账户是否可以使用某个套餐功能（参见 Package::FEATURES）：管理员
     * 始终可以，客户在其套餐包含该功能时可以，其他人始终不可以。
     */
    public function allows(string $feature): bool
    {
        if ($this->is_admin) {
            return true;
        }

        return (bool) $this->customer?->package?->allows($feature);
    }

    /**
     * 当该账户可以查看 $site 时为 true。
     */
    public function canSeeSite(Site $site): bool
    {
        return $this->is_admin || ($this->customer_id !== null && $site->systemUser?->customer_id === $this->customer_id);
    }

    /**
     * @return HasMany<LaravelAppMember, $this>
     */
    public function laravelMemberships(): HasMany
    {
        return $this->hasMany(LaravelAppMember::class);
    }

    /**
     * owner、developer、viewer 或 null。管理员拥有每个应用；预览环境
     * 拥有其所预览应用的成员。
     */
    public function laravelRole(LaravelApp $app): ?string
    {
        if ($this->is_admin) {
            return 'owner';
        }
        // 当客户的套餐包含 Laravel 工具包时，客户拥有
        // 其自己站点上的应用。
        if ($this->customer_id !== null && $this->allows('laravel')) {
            $root = $app->preview_of_id !== null ? LaravelApp::with('site.systemUser')->find($app->preview_of_id) : $app;
            if ($root?->site !== null && $this->canSeeSite($root->site)) {
                return 'owner';
            }
        }

        return $this->laravelMemberships->firstWhere('laravel_app_id', $app->preview_of_id ?? $app->id)?->role;
    }

    /**
     * view（查看应用）、operate（部署、运行、更改设置）或 manage
     * （成员、令牌、还原、移除）。
     */
    public function canOnApp(LaravelApp $app, string $ability): bool
    {
        return (self::ROLE_RANK[$this->laravelRole($app)] ?? 0) >= self::ABILITY_RANK[$ability];
    }

    /**
     * 该账户是否可以在 $app 上使用某个套餐功能：取决于拥有该应用所在
     * 站点的客户的套餐功能。管理员始终可以；没有所有者的应用拥有所有
     * 功能。
     */
    public function mayUseOnApp(LaravelApp $app, string $feature): bool
    {
        if ($this->is_admin) {
            return true;
        }
        $app->loadMissing('site.systemUser.customer.package');
        $package = $app->site?->customer()?->package;

        return $package === null || $package->allows($feature);
    }

    /**
     * 当账户确认了身份验证器应用后为 true：此时登录还会要求输入验证码。
     */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /**
     * 当账户等待其邀请被接受时为 true。
     */
    public function isInvited(): bool
    {
        return $this->invite_token !== null;
    }
}
