<?php

namespace App\Support;

use App\Exceptions\ReadOnlyAccount;
use App\Livewire\Attributes\ForEveryAccount;
use Closure;
use Livewire\Component;
use ReflectionClass;

/**
 * 阻止只读管理员（角色为只读）修改任何内容，共分三层：
 *
 * - Livewire：超出查看范围的方法（open、close、show、select、search……）
 *   不会被调用，并通过提示气泡说明原因；
 * - agent：只有读取类方法能够到达 agent；
 * - 数据库：登录记账之外（sessions、cache、该账户自身的行、日志）的
 *   INSERT、UPDATE 或 DELETE 都会失败，以此兜住前两层漏掉的情况。
 */
final class ReadOnlyGuard
{
    /** 仅用于查看的 Livewire 方法。 */
    private const LOOKING = '/^(\$refresh|\$set|\$toggle|\$sync|\$commit|\$parent|open|close|show|hide|cancel|select|view|search|filter|sort|load|refresh|poll|tab|go|next|previous|setPage|resetPage|gotoPage|preview|watch|expand|collapse|more|back|clear|toggleDetail|switchTab)/';

    /** 仅用于读取的 agent 方法。 */
    private const READING = '/(^|\.)(status|list|get|info|logs|log|live|ping|versions|addresses|events|rules|health|usage|runs|timezones|check|scan|search|stat|read|queue|limits|inspect)$/';

    /** 登录流程本身、日志以及用户自己的命令行密钥所写入的表。 */
    private const BOOKKEEPING = ['sessions', 'cache', 'cache_locks', 'users', 'audit_entries', 'api_keys', 'cli_logins', 'password_reset_tokens'];

    /** bookkeeping() 运行期间为 true。 */
    private static bool $bookkeeping = false;

    /**
     * 执行 $write；该闭包仅用于对账户本身做修改（例如通知收件人中的
     * 地址），即使是只读管理员也会放行。
     */
    public static function bookkeeping(Closure $write): mixed
    {
        $was = self::$bookkeeping;
        self::$bookkeeping = true;
        try {
            return $write();
        } finally {
            self::$bookkeeping = $was;
        }
    }

    /**
     * 当已登录账户为只读管理员时为 true。这里从不会加载账户：
     * 它是在数据库查询内部被询问的。
     */
    public static function active(): bool
    {
        if (! app()->bound('auth')) {
            return false;
        }
        $guard = auth()->guard();

        return $guard->hasUser() && (bool) $guard->user()?->isReadOnly();
    }

    /**
     * Livewire 的 'call' 钩子。
     */
    public static function gate(Component $component, string $method, Closure $returnEarly): void
    {
        if (! self::active() || preg_match(self::LOOKING, $method) || $method === '__dispatch'
            || (new ReflectionClass($component))->getAttributes(ForEveryAccount::class) !== []) {
            return;
        }
        $component->dispatch('toast', message: __(ReadOnlyAccount::MESSAGE));
        $returnEarly();
    }

    /**
     * @throws ReadOnlyAccount
     */
    public static function agent(string $method): void
    {
        if (self::active() && ! preg_match(self::READING, $method)) {
            throw new ReadOnlyAccount;
        }
    }

    /**
     * DB::beforeExecuting.
     *
     * @throws ReadOnlyAccount
     */
    public static function query(string $sql): void
    {
        if (! preg_match('/^\s*(insert\s+into|update|delete\s+from|truncate|alter|drop|create)\s+(?:table\s+)?"?([a-z0-9_]+)"?/i', $sql, $m)) {
            return;
        }
        if (self::$bookkeeping || in_array(strtolower($m[2]), self::BOOKKEEPING, true)) {
            return;
        }
        if (self::active()) {
            throw new ReadOnlyAccount;
        }
    }
}
