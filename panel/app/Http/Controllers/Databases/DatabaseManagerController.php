<?php

namespace App\Http\Controllers\Databases;

use App\Http\Controllers\Controller;
use App\Models\Database;
use App\Services\Agent\AgentException;
use App\Services\Databases\Databases;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 无需密码即可在 phpMyAdmin 或 Adminer 中打开数据库：agent 创建一个
 * 临时用户和一个有效期为一次性的登录链接（一分钟内有效），由 Cpx
 * 自有的 Web 服务器在其端口上提供。
 */
class DatabaseManagerController extends Controller
{
    public function __invoke(Request $request, int $database, Databases $databases): RedirectResponse
    {
        $db = Database::visibleTo($request->user())->findOrFail($database);
        if ($db->systemUser?->customer?->isSuspended()) {
            return $this->fail($db, __('The account is suspended; the database manager cannot be opened.'));
        }

        try {
            return redirect()->away($databases->managerUrl($db, $request->getHost()));
        } catch (AgentException $e) {
            return $this->fail($db, __(':manager_label could not be opened: :reason', ['manager_label' => $db->managerLabel(), 'reason' => $e->reason]));
        }
    }

    private function fail(Database $database, string $message): RedirectResponse
    {
        return redirect()->route('databases.show', $database)->with('toast', $message);
    }
}
