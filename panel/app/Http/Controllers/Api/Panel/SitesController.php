<?php

namespace App\Http\Controllers\Api\Panel;

use App\Enums\SiteStatus;
use App\Jobs\DeleteSite;
use App\Livewire\Sites\SiteIndex;
use App\Models\Customer;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Php\PhpVersions;
use App\Services\Sites\SiteCreator;
use App\Support\Hostnames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 站点。管理员可查看并修改全部站点；客户只能操作自己的站点，
 * 且在其自身账户和套餐范围内创建。
 */
class SitesController extends ApiController
{
    /**
     * GET /api/v1/sites[?customer=<id>]
     */
    public function index(Request $request): JsonResponse
    {
        $sites = Site::visibleTo($this->user($request))->with('systemUser.customer', 'certificate')
            ->when($request->filled('customer'), fn ($q) => $q->whereHas('systemUser', fn ($u) => $u->where('customer_id', (int) $request->query('customer'))))
            ->orderBy('domain')->get();

        return response()->json(['data' => $sites->map(fn (Site $s) => $this->site($s))->values()]);
    }

    public function show(Request $request, string $domain): JsonResponse
    {
        return response()->json(['data' => $this->site($this->findSite($request, $domain))]);
    }

    /**
     * POST /api/v1/sites {domain, php_version?, www?, preferred_host?, customer_id?, account?}
     */
    public function store(Request $request, AgentClient $agent, Quotas $quotas, PhpVersions $php, SiteCreator $creator): JsonResponse
    {
        $user = $this->user($request);
        $request->merge(['domain' => Hostnames::normalize((string) $request->input('domain'))]);
        $data = $request->validate([
            'domain' => ['required', 'string', fn ($attr, $value, $fail) => Hostnames::isValidDomain($value) ? null : $fail(__('Enter a valid domain, for example example.com.')), Rule::unique('sites', 'domain')],
            'php_version' => ['nullable', 'string', 'regex:/^\d\.\d$/'],
            'www' => ['nullable', 'boolean'],
            'preferred_host' => ['nullable', Rule::in(Site::PREFERRED)],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'account' => ['nullable', 'string', 'regex:'.Hostnames::SYSTEM_USER_PATTERN, Rule::notIn(Hostnames::RESERVED_USERS)],
        ], ['domain.unique' => __('This domain already belongs to a site.')]);
        if ($user->isCustomer()) {
            // 客户的站点置于其自己的账户之下。
            $data['customer_id'] = $user->customer_id;
            unset($data['account']);
        }
        $customer = isset($data['customer_id']) ? Customer::with('package')->find($data['customer_id']) : null;
        $account = $customer?->username ?? ($data['account'] ?? Hostnames::suggestUser($data['domain']));
        $existing = SystemUser::where('name', $account)->first();
        if ($customer === null && $existing?->customer_id !== null && isset($data['account'])) {
            return $this->refuse(__('This account belongs to a customer; name the customer with customer_id.'));
        }
        $owner = $customer ?? $existing?->customer;
        if ($user->isCustomer() && SiteIndex::zoneTakenByOthers($data['domain'], $owner)) {
            return $this->refuse(__('This domain or its parent domain belongs to another account.'));
        }
        if ($refusal = $quotas->refusal($owner, 'sites')) {
            return $this->refuse($refusal);
        }
        try {
            $installed = array_values($agent->call('php.versions') ?? []);
        } catch (AgentException $e) {
            return $this->refuse(__('The server agent could not be reached: :reason', ['reason' => $e->reason]), 503);
        }
        $allowed = $owner?->package ? $owner->package->phpVersionsFrom($installed) : $installed;
        $version = $data['php_version'] ?? $php->default($allowed);
        if ($version === null || ! in_array($version, $allowed, true)) {
            return $this->refuse(__('PHP :version cannot be used; installed and allowed: :allowed.', ['version' => $data['php_version'] ?? '', 'allowed' => implode(', ', $allowed) ?: '—']));
        }

        $site = $creator->create($data['domain'], $account, $version, (bool) ($data['www'] ?? true), $customer, $owner, $data['preferred_host'] ?? Site::PREFER_BARE);
        $this->audit($request, __('Sites'), __('Creating :domain.', ['domain' => $site->domain]), route('sites.show', $site, false));

        return response()->json(['data' => $this->site($site->fresh(['systemUser.customer', 'certificate']))], 202);
    }

    /**
     * DELETE /api/v1/sites/{domain}[?keep_dns=1][&backup=0]：删除站点及其
     * DNS 区域、邮件和数据库，以及在没有其他站点使用时的账户。除非
     * 管理员密钥指定 backup=0，否则会先做备份；空间不足时不删除站点。
     */
    public function destroy(Request $request, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain);
        if ($site->status === SiteStatus::Deleting) {
            return response()->json(['data' => $this->site($site)], 202);
        }
        $keep = $request->boolean('keep_dns');
        $site->update(['status' => SiteStatus::Deleting]);
        $backup = $request->boolean('backup', true) || ! $request->user()->is_admin;
        DeleteSite::dispatch($site, removeUser: true, removeZone: ! $keep, removeMail: true, removeDatabases: true, backup: $backup, userId: $request->user()->id);
        $this->audit($request, __('Sites'), __('Deleting :domain.', ['domain' => $site->domain]));

        return response()->json(['data' => $this->site($site)], 202);
    }

    /**
     * @return array<string, mixed>
     */
    private function site(Site $site): array
    {
        $customer = $site->systemUser?->customer;

        return [
            'id' => $site->id,
            'domain' => $site->domain,
            'aliases' => $site->aliases ?? [],
            'preferred_host' => $site->preferred_host,
            'status' => $site->status->value,
            'php_version' => $site->php_version,
            'web_server' => $site->web_server,
            'account' => $site->systemUser?->name,
            'customer' => $customer ? ['id' => $customer->id, 'name' => $customer->displayName()] : null,
            'https' => $site->hasHttps(),
            'https_redirect' => (bool) $site->https_redirect,
            'certificate_expires_at' => $site->certificate?->not_after?->toIso8601String(),
            'disk_bytes' => $site->disk_bytes,
            'last_error' => $site->last_error,
            'created_at' => $site->created_at?->toIso8601String(),
        ];
    }
}
