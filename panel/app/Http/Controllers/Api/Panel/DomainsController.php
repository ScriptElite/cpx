<?php

namespace App\Http\Controllers\Api\Panel;

use App\Livewire\Sites\SiteDomainList;
use App\Models\Site;
use App\Models\SiteRedirect;
use App\Models\Subdomain;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Sites\SiteDomains;
use App\Support\Hostnames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 站点的其他名称（域名）：拥有独立文档根目录的子域名、打开同一
 * 站点的附加域名，以及重定向。与面板中一致，每次变更都会立即
 * 验证并写入服务器，且受所有者套餐的限制。
 */
class DomainsController extends ApiController
{
    public function __construct(private readonly SiteDomains $domains) {}

    /**
     * GET /api/v1/sites/{domain}/domains
     */
    public function index(Request $request, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['subdomains', 'redirects']);

        return response()->json(['data' => $this->names($site)]);
    }

    /**
     * POST /api/v1/sites/{domain}/subdomains {name, root?}："blog" 或
     * "blog.example.com"；root 相对于站点目录（默认 subdomains/<name>）。
     */
    public function storeSubdomain(Request $request, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['subdomains', 'redirects']);
        $data = $request->validate(['name' => ['required', 'string', 'max:253'], 'root' => ['nullable', 'string', 'max:200']], [], ['name' => __('name')]);
        $label = Hostnames::normalize($data['name']);
        if (str_ends_with($label, '.'.$site->domain)) {
            $label = substr($label, 0, -strlen('.'.$site->domain));
        }
        $name = $label === '' ? '' : $label.'.'.$site->domain;
        if ($label === '' || str_contains($label, '/') || ! Hostnames::isValidDomain($name)) {
            return $this->refuse(__('Use letters, digits and hyphens; for example blog or api.v2.'));
        }
        if ($problem = $this->domains->nameRefusal($site, $name, $this->user($request))) {
            return $this->refuse($problem);
        }
        $root = trim((string) ($data['root'] ?? ''), " /\t") ?: SiteDomains::defaultRoot($label);
        if ($problem = SiteDomains::rootProblem($root)) {
            return $this->refuse($problem);
        }
        if ($refusal = $this->domains->limitRefusal($site, 'subdomains')) {
            return $this->refuse($refusal);
        }
        try {
            $this->domains->addSubdomain($site, $name, $root);
        } catch (AgentException $e) {
            return $this->refuse(__('The server could not add the subdomain: :for_people', ['for_people' => $e->forPeople()]), 502);
        }
        Quotas::forget();
        $this->audit($request, __('Domains · :domain', ['domain' => $site->domain]), __(':name added.', ['name' => $name]), route('sites.domains', $site, false));

        return response()->json(['data' => $this->names($site->fresh(['subdomains', 'redirects']))], 201);
    }

    /**
     * POST /api/v1/sites/{domain}/aliases {name, dns?}：打开同一站点的
     * 另一个域名；dns（默认 true）会创建其 DNS 区域。
     */
    public function storeAlias(Request $request, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['subdomains', 'redirects']);
        $data = $request->validate(['name' => ['required', 'string', 'max:253'], 'dns' => ['nullable', 'boolean']], [], ['name' => __('name')]);
        $name = Hostnames::normalize($data['name']);
        if ($problem = $this->domains->nameRefusal($site, $name, $this->user($request))) {
            return $this->refuse($problem);
        }
        if ($refusal = $this->domains->limitRefusal($site, 'aliases')) {
            return $this->refuse($refusal);
        }
        try {
            $this->domains->addAlias($site, $name, ($data['dns'] ?? true) && $this->user($request)->allows('dns'));
        } catch (AgentException $e) {
            return $this->refuse(__('The server could not add the domain alias: :for_people', ['for_people' => $e->forPeople()]), 502);
        }
        Quotas::forget();
        $this->audit($request, __('Domains · :domain', ['domain' => $site->domain]), __(':name now opens the :domain site.', ['name' => $name, 'domain' => $site->domain]), route('sites.domains', $site, false));

        return response()->json(['data' => $this->names($site->fresh(['subdomains', 'redirects']))], 201);
    }

    /**
     * POST /api/v1/sites/{domain}/redirects {source, target, code?, keep_path?, www?, dns?}：
     * 以 / 开头的 source 会对站点的该路径做重定向；否则它是一个
     * 域名（除非 www 为 false，否则含 www.），会被发送到 target。
     */
    public function storeRedirect(Request $request, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['subdomains', 'redirects']);
        $data = $request->validate([
            'source' => ['required', 'string', 'max:253'],
            'target' => ['required', 'string', 'max:2000'],
            'code' => ['nullable', 'integer'],
            'keep_path' => ['nullable', 'boolean'],
            'www' => ['nullable', 'boolean'],
            'dns' => ['nullable', 'boolean'],
        ], [], ['source' => __('source'), 'target' => __('target')]);
        $kind = str_starts_with(trim($data['source']), '/') ? SiteRedirect::PATH : SiteRedirect::DOMAIN;
        $target = trim($data['target']);
        $code = (int) ($data['code'] ?? 301);
        $keepPath = (bool) ($data['keep_path'] ?? true);
        $withWww = (bool) ($data['www'] ?? true);
        if (! isset(SiteRedirect::CODES[$code])) {
            return $this->refuse(__('The redirect code can be :codes.', ['codes' => implode(', ', array_keys(SiteRedirect::CODES))]));
        }
        if ($problem = SiteDomainList::targetProblem($target, $kind, $keepPath)) {
            return $this->refuse($problem);
        }
        $user = $this->user($request);
        if ($kind === SiteRedirect::DOMAIN) {
            $source = Hostnames::normalize($data['source']);
            if (str_starts_with($source, 'www.')) {
                $source = substr($source, 4);
                $withWww = true;
            }
            if (($problem = $this->domains->nameRefusal($site, $source, $user))
                || ($withWww && ($problem = $this->domains->nameRefusal($site, 'www.'.$source, $user)))) {
                return $this->refuse($problem);
            }
            if (parse_url($target, PHP_URL_HOST) === $source) {
                return $this->refuse(__('The target cannot be the redirected domain itself.'));
            }
            if ($refusal = $this->domains->limitRefusal($site, 'aliases')) {
                return $this->refuse($refusal);
            }
        } else {
            $source = '/'.trim(trim($data['source']), '/');
            if ($problem = SiteDomainList::pathProblem($source)) {
                return $this->refuse($problem);
            }
            if ($site->redirects->where('kind', SiteRedirect::PATH)->contains('source', $source)) {
                return $this->refuse(__('This path already has a redirect.'));
            }
        }
        try {
            $this->domains->addRedirect($site, [
                'kind' => $kind,
                'source' => $source,
                'with_www' => $kind === SiteRedirect::DOMAIN && $withWww,
                'target' => $target,
                'code' => $code,
                'keep_path' => $keepPath,
            ], ($data['dns'] ?? true) && $user->allows('dns'));
        } catch (AgentException $e) {
            return $this->refuse(__('The server could not add the redirect: :for_people', ['for_people' => $e->forPeople()]), 502);
        }
        Quotas::forget();
        $this->audit($request, __('Domains · :domain', ['domain' => $site->domain]), __('Redirect added.'), route('sites.domains', $site, false));

        return response()->json(['data' => $this->names($site->fresh(['subdomains', 'redirects']))], 201);
    }

    /**
     * DELETE /api/v1/sites/{domain}/domains?name=<name>：删除子域名、
     * 附加域名或重定向（按来源匹配），以实际存在的为准。
     */
    public function destroy(Request $request, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['subdomains', 'redirects']);
        $name = trim((string) $request->query('name', $request->input('name', '')));
        $host = Hostnames::normalize($name);
        if (! str_starts_with($name, '/') && ! str_contains($host, '.') && $host !== '') {
            $host .= '.'.$site->domain;
        }
        [$kind, $key] = match (true) {
            str_starts_with($name, '/') => ['redirect', $site->redirects->where('kind', SiteRedirect::PATH)->firstWhere('source', '/'.trim($name, '/'))?->id],
            ($sub = $site->subdomains->firstWhere('name', $host)) !== null => ['subdomain', $sub->id],
            in_array($host, $site->aliases ?? [], true) => ['alias', $host],
            default => ['redirect', $site->redirects->where('kind', SiteRedirect::DOMAIN)->first(fn (SiteRedirect $r) => $r->source === $host || ($r->with_www && 'www.'.$r->source === $host))?->id],
        };
        if ($key === null) {
            $this->missing(__(':name is not one of this site\'s names.', ['name' => $name]));
        }
        try {
            $this->domains->remove($site, $kind, $key);
        } catch (AgentException $e) {
            return $this->refuse(__('The server could not remove it: :for_people', ['for_people' => $e->forPeople()]), 502);
        }
        Quotas::forget();
        $this->audit($request, __('Domains · :domain', ['domain' => $site->domain]), __(':name removed.', ['name' => $name]), route('sites.domains', $site, false));

        return response()->json(['data' => $this->names($site->fresh(['subdomains', 'redirects']))]);
    }

    /**
     * 以 HTTPS 提供服务、等待 DNS 或证书（与页面显示一致）。
     *
     * @return array{text: string, tone: string, hint: string}
     */
    private function state(Site $site, string $name): array
    {
        $state = $this->domains->state($site, $name);

        return ['text' => $state['badge']->label(), 'tone' => $state['badge']->tone(), 'hint' => $state['hint']];
    }

    /**
     * @return array<string, mixed>
     */
    private function names(Site $site): array
    {
        return [
            'site' => $site->domain,
            'subdomains' => $site->subdomains->sortBy('name')->map(fn (Subdomain $s) => [
                'name' => $s->name,
                'root' => $s->web_root,
                'state' => $this->state($site, $s->name),
            ])->values(),
            'aliases' => collect($site->aliases ?? [])->sort()->map(fn (string $a) => [
                'name' => $a,
                'state' => $this->state($site, $a),
            ])->values(),
            'redirects' => $site->redirects->map(fn (SiteRedirect $r) => [
                'kind' => $r->kind,
                'source' => $r->source,
                'www' => (bool) $r->with_www,
                'target' => $r->target,
                'code' => $r->code,
                'keep_path' => (bool) $r->keep_path,
            ])->values(),
        ];
    }
}
