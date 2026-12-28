<?php

namespace App\Http\Controllers\Customers;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Audit\AuditLog;
use App\Support\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * “以客户身份登录”：管理员完全以客户视角查看面板，之后返回自己的
 * 账户。
 */
class ImpersonationController extends Controller
{
    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $admin = $request->user();
        $user = $customer->user;
        abort_unless($admin->is_admin && $user !== null && ! $user->is_admin, 403);
        // 只读管理员若以此登录会获得客户的完整权限。
        abort_if($admin->isReadOnly(), 403);
        AuditLog::record(__('Signed in to the panel as :name.', ['name' => $customer->displayName()]), $admin, extra: ['section' => __('Customers & Plans'), 'url' => route('customers.show', $customer, false)]);

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(Impersonation::KEY, $admin->id);

        return redirect()->route('dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $admin = Impersonation::administrator();
        abort_if($admin === null, 403);
        $customerId = $request->user()?->customer_id;

        Auth::login($admin);
        $request->session()->forget(Impersonation::KEY);
        $request->session()->regenerate();

        return $customerId && Customer::withTrashed()->whereKey($customerId)->exists()
            ? redirect()->route('customers.show', $customerId)
            : redirect()->route('customers.index');
    }
}
