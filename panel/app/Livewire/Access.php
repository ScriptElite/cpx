<?php

namespace App\Livewire;

use App\Livewire\Attributes\ForCustomers;
use App\Livewire\Attributes\ForEveryAccount;
use App\Livewire\Laravel\GuardsAppCalls;
use App\Models\LaravelApp;
use App\Models\User;
use Livewire\Component;
use ReflectionClass;

/**
 * 谁可以挂载哪个 Livewire 组件，以及调用其中的哪个方法。
 * 在每次挂载和调用之前运行（见 AppServiceProvider）：
 *
 * - 管理员可以使用一切；
 * - 客户可以使用标记为 #[ForCustomers] 且其套餐包含对应功能的组件，
 *   并在拥有工具包时使用 Laravel 页面；
 * - 其他账户（Laravel 团队成员）只能使用 Laravel 页面；
 * - 所有账户都可以使用标记为 #[ForEveryAccount] 的组件（即其自己的账户）。
 *
 * 在 Laravel 应用页面上，每次调用还会根据调用者在该应用上的角色进行校验。
 */
final class Access
{
    /** @var array<class-string, ForCustomers|null> */
    private static array $attributes = [];

    public static function authorize(Component $component, ?string $method): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);

        if ($method !== null && in_array(GuardsAppCalls::class, class_uses_recursive($component), true)) {
            $app = LaravelApp::find($component->appId);
            if ($app !== null) {
                abort_unless($user->canOnApp($app, $component->ability($method)), 403);
                $feature = defined($component::class.'::FEATURE') ? $component::FEATURE : null;
                abort_unless($feature === null || $user->mayUseOnApp($app, $feature), 403);
            }

            return;
        }
        abort_unless(self::allows($user, $component::class, $method), 403);
    }

    /**
     * @param  class-string<Component>  $class
     */
    public static function allows(User $user, string $class, ?string $method = null): bool
    {
        if ($user->is_admin || (new ReflectionClass($class))->getAttributes(ForEveryAccount::class) !== []) {
            return true;
        }
        $laravel = str_starts_with($class, 'App\\Livewire\\Laravel\\');
        if ($user->isCustomer()) {
            if ($laravel) {
                return $user->allows('laravel');
            }
            $attr = self::attribute($class);

            return $attr !== null
                && ($attr->feature === null || $user->allows($attr->feature))
                && ($method === null || ! in_array($method, $attr->except, true));
        }

        return $laravel && ! ($method !== null && defined($class.'::ADMIN_METHODS') && in_array($method, $class::ADMIN_METHODS, true));
    }

    private static function attribute(string $class): ?ForCustomers
    {
        if (! array_key_exists($class, self::$attributes)) {
            $found = (new ReflectionClass($class))->getAttributes(ForCustomers::class);
            self::$attributes[$class] = $found === [] ? null : $found[0]->newInstance();
        }

        return self::$attributes[$class];
    }
}
