<?php

namespace App\Http\Controllers\Sites;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Audit\AuditLog;
use App\Services\Sites\WordPressSites;
use Illuminate\Http\RedirectResponse;

/**
 * “登录 WordPress”：以站点 WordPress 后台首位管理员的身份，通过一次
 * 性链接在新标签页中登录。需通过表单提交，因此只有主动操作时才会
 * 生成链接。
 */
class WordPressLoginController extends Controller
{
    public function __invoke(int $site, WordPressSites $wordpress): RedirectResponse
    {
        $user = auth()->user();
        $model = Site::visibleTo($user)->with('systemUser', 'wordpress')->findOrFail($site);
        $install = $model->wordpress;
        abort_if($install === null || ! $install->isActive(), 404);
        abort_if($user->isReadOnly(), 403);
        $install->setRelation('site', $model);
        try {
            $url = $wordpress->loginUrl($install);
        } catch (AgentException $e) {
            return redirect()->route('sites.wordpress', $model)
                ->with('toast', __('Could not create a WordPress sign-in link: :reason', ['reason' => $e->reason ?: $e->getMessage()]));
        }
        AuditLog::record(__('Signed in to the WordPress dashboard of :domain.', ['domain' => $model->domain]), $user, 'panel', [
            'section' => __('Sites').' · '.$model->domain,
            'url' => route('sites.wordpress', $model, false),
        ]);

        return redirect()->away($url);
    }
}
