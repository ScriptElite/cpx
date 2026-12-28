<?php

namespace App\Providers;

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureFullAdmin;
use App\Http\Middleware\EnsureHostingAccess;
use App\Http\Middleware\EnsureTwoFactor;
use App\Livewire\Access;
use App\Models\LaravelApp;
use App\Services\Agent\AgentClient;
use App\Services\Audit\AuditLog;
use App\Services\Databases\DatabaseServers;
use App\Services\Queue\RunningJobs;
use App\Services\Settings\PanelSettings;
use App\Support\Locales;
use App\Support\PanelValidator;
use App\Support\ReadOnlyGuard;
use App\Support\Translator;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Livewire\Component;
use Livewire\Livewire;

use function Livewire\on;

class AppServiceProvider extends ServiceProvider
{
    /**
     * 注册应用的所有服务。
     */
    public function register(): void
    {
        $this->app->extend('translator', fn ($translator) => Translator::from($translator));
        // 在一次请求或任务内记忆代理的数据库状态。
        $this->app->scoped(DatabaseServers::class);
        $this->app->singleton(AgentClient::class, fn ($app) => new AgentClient(
            socket: $app['config']->get('cpx.agent.socket'),
            timeout: $app['config']->get('cpx.agent.timeout'),
        ));
    }

    /**
     * 引导应用的所有服务。
     */
    public function boot(): void
    {
        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new PanelValidator($translator, $data, $rules, $messages, $attributes));
        foreach (['view', 'operate', 'manage'] as $ability) {
            Gate::define('laravel.'.$ability, fn ($user, LaravelApp $app) => $user->canOnApp($app, $ability));
        }

        // 只有当面板能连上数据库时，GET /up 才返回 200：无法连上时，
        // 更新会回退到上一个版本。
        Event::listen(DiagnosingHealth::class, fn () => DB::connection()->getPdo()->query('select 1'));

        // 面板的时区与会话时长（设置）。
        PanelSettings::apply();
        // 视图中回显的固定标签以读者所用语言显示
        // （参见 Locales::label）。
        Blade::setEchoFormat('e(\\App\\Support\\Locales::label(%s))');
        // 排队任务使用发起者所用的语言执行。
        Queue::createPayloadUsing(fn () => ['locale' => app()->getLocale()]);
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => Locales::apply($event->job->payload()['locale'] ?? Locales::serverDefault()));
        // 运行中的任务持有锁，其工作进程停止时锁会丢失，因此可以区分出
        // 被停止的工作进程遗留的任务（RunningJobs）。
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => app(RunningJobs::class)->started($event->job));
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn (JobProcessed|JobExceptionOccurred $event) => app(RunningJobs::class)->finished($event->job));

        // 每次 Livewire 挂载与调用都会在组件运行之前在此处完成授权
        // （参见 Access）。
        on('call', fn (Component $component, string $method) => Access::authorize($component, $method));
        on('mount', fn (Component $component) => Access::authorize($component, null));
        // 只读管理员只能查看、不能修改（ReadOnlyGuard）。
        on('call', fn (Component $component, string $method, $params, $context, $returnEarly) => ReadOnlyGuard::gate($component, $method, $returnEarly));
        DB::beforeExecuting(fn (string $query) => ReadOnlyGuard::query($query));
        // 活动日志：每次调用告知用户已执行的操作，以及从日志打开的
        // 撤销链接。
        on('call', fn (Component $component, string $method, $params) => AuditLog::watch($component, $method, (array) $params));
        on('mount', fn (Component $component) => AuditLog::undoOnMount($component));
        Event::listen(Login::class, function (Login $event) {
            // 提交了登录表单。在这些页面上被记住的浏览器重新进入时，
            // 由 RememberedBrowsers 记录。
            if (request()->isMethod('POST') && request()->is('login', 'login/two-factor', 'invite/*')) {
                // 在登录页选择语言后，若用户尚未选择语言，该语言即成为
                // 其个人语言。
                $picked = $event->user->locale === null && request()->hasSession() ? request()->session()->get('locale') : null;
                $event->user->forceFill(['last_login_at' => now(), 'last_login_ip' => request()->ip()] + (Locales::supports($picked) ? ['locale' => $picked] : []))->saveQuietly();
                Locales::apply(Locales::forUser($event->user));
                AuditLog::record(__('Signed in to the panel.'), $event->user);
            }
        });
        // 已打开页面的更新与加载时经过相同的检查：被暂停的客户
        // 已打开的标签页也会停止工作。
        Livewire::addPersistentMiddleware([EnsureActiveAccount::class, EnsureTwoFactor::class, EnsureHostingAccess::class, EnsureAdmin::class, EnsureFullAdmin::class]);
    }
}
