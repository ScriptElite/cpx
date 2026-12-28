@php
    use App\Services\Sites\SiteCache;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $select = 'h-9 rounded-md border border-line bg-surface px-2 text-[13px] outline-none focus:border-accent disabled:opacity-50';
    $row = 'grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6';
@endphp
<div class="space-y-6">
    <div>
        <x-site-header :site="$site" active="overview" :tool="__('Cache and speed')" />
        <div class="mt-6 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <h1 class="text-[18px] font-semibold tracking-tight">{{ __('Cache and speed') }}</h1>
            <div class="flex flex-wrap gap-2">
            @if ($cloudflare)
                <button type="button" wire:click="purgeCloudflare" wire:loading.attr="disabled" class="{{ $btn }}">
                    <x-icon name="cloud" />
                    <span wire:loading.remove wire:target="purgeCloudflare">{{ __('Purge Cloudflare cache') }}</span>
                    <span wire:loading wire:target="purgeCloudflare">{{ __('Clearing…') }}</span>
                </button>
            @endif
            @if ($saved['page'])
                <button type="button" wire:click="purge" wire:loading.attr="disabled" class="{{ $btn }}">
                    <x-icon name="trash-2" />
                    <span wire:loading.remove wire:target="purge">{{ __('Clear cache') }}</span>
                    <span wire:loading wire:target="purge">{{ __('Clearing…') }}</span>
                </button>
            @endif
            </div>
        </div>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('Send pages without running PHP, keep images and scripts in the visitor\'s browser, compress text. Settings are tried on the web server before they are kept.') }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <form wire:submit="save" class="divide-y divide-line px-5 text-[13.5px]">
            {{-- 页面缓存 --}}
            <div class="{{ $row }}">
                <div>
                    <p class="font-medium">{{ __('Page cache') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">{{ __('Nginx keeps the page PHP made and sends it again') }}</p>
                </div>
                <div class="space-y-3">
                    <label @class(['flex items-start gap-2.5', 'opacity-50' => $blocked])>
                        <input type="checkbox" wire:model="page" @disabled($blocked && ! $saved['page']) class="mt-0.5 size-4 accent-accent">
                        <span>{{ __('Cache pages') }}
                            <span class="block text-[12.5px] text-muted">{{ $blocked ?? __('Only GET requests of visitors who are not signed in. Responses that set a cookie or that the application marks "private", and sign-in, admin, cart, checkout and API pages are never kept.') }}</span>
                        </span>
                    </label>
                    @error('page')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                    <div x-show="$wire.page" x-cloak class="space-y-3 border-l-2 border-line pl-4">
                        <label class="flex flex-wrap items-center gap-3">
                            <span class="w-40 text-muted">{{ __('Keep for') }}</span>
                            <select wire:model="pageMinutes" class="{{ $select }}">
                                @foreach (SiteCache::PAGE_MINUTES as $minutes => $label)
                                    <option value="{{ $minutes }}">{{ __($label) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <div>
                            <label for="cache-exclude" class="block text-muted">{{ __('Paths never cached') }}</label>
                            <textarea id="cache-exclude" wire:model="exclude" rows="3" spellcheck="false" placeholder="/shop/cart&#10;/member" class="mt-1.5 w-full max-w-md rounded-md border bg-surface px-3 py-2 font-mono text-[12.5px] outline-none focus:border-accent {{ $errors->has('exclude') ? 'border-crit' : 'border-line' }}"></textarea>
                            @error('exclude')
                                <p class="mt-1 text-[13px] text-crit">{{ $message }}</p>
                            @else
                                <p class="mt-1 text-2xs text-muted"><x-t text="One path per line; addresses starting with it are not kept. :paths and the like are always left out."><x-slot:paths><span class="font-mono">/wp-admin/ /login /cart /checkout /api/</span></x-slot:paths></x-t></p>
                            @enderror
                        </div>
                    </div>
                </div>
            </div>

            {{-- 浏览器缓存 --}}
            <div class="{{ $row }}">
                <div>
                    <p class="font-medium">{{ __('Browser cache') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">{{ __('Images, CSS, JavaScript, fonts and video') }}</p>
                </div>
                <div class="space-y-3">
                    <label class="flex items-start gap-2.5">
                        <input type="checkbox" wire:model="browser" class="mt-0.5 size-4 accent-accent">
                        <span>{{ __('Let browsers keep these files') }}
                            <span class="block text-[12.5px] text-muted">{{ __('Returning visitors do not download them again. When you change a file, change its name or version suffix (?v=2).') }}</span>
                        </span>
                    </label>
                    <label x-show="$wire.browser" x-cloak class="flex flex-wrap items-center gap-3 border-l-2 border-line pl-4">
                        <span class="w-40 text-muted">{{ __('Duration') }}</span>
                        <select wire:model="browserDays" class="{{ $select }}">
                            @foreach (SiteCache::BROWSER_DAYS as $days => $label)
                                <option value="{{ $days }}">{{ __($label) }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
            </div>

            {{-- 压缩 --}}
            <div class="{{ $row }}">
                <div>
                    <p class="font-medium">{{ __('Compression') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">gzip</p>
                </div>
                <label class="flex items-start gap-2.5">
                    <input type="checkbox" wire:model="gzip" class="mt-0.5 size-4 accent-accent">
                    <span>{{ __('Compress text responses') }}
                        <span class="block text-[12.5px] text-muted">{{ __('HTML, CSS, JavaScript, JSON, SVG and fonts usually shrink to a third of their size.') }}</span>
                    </span>
                </label>
            </div>

            {{-- 状态 --}}
            @if ($saved['page'])
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium">{{ __('Cached pages') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('At most 256 MB; the least used go first') }}</p>
                    </div>
                    <div class="space-y-1.5">
                        <p>
                            @if ($usage === null)
                                <span class="text-muted">{{ __('The server agent cannot be reached.') }}</span>
                            @elseif ($usage['files'] === 0)
                                <span class="text-muted">{{ __('No pages yet; it fills with the first visits.') }}</span>
                            @else
                                {{ trans_choice(':count page|:count pages', $usage['files'], ['count' => \App\Support\Num::format($usage['files'], 0)]) }} · {{ \App\Support\Bytes::format($usage['bytes']) }}
                            @endif
                        </p>
                        <p class="text-2xs text-muted"><x-t text="The :header response header tells whether a page came from the cache: HIT from the cache, MISS freshly made, BYPASS never kept."><x-slot:header><span class="font-mono">X-Cpx-Cache</span></x-slot:header></x-t></p>
                    </div>
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-3 py-4 sm:pl-[244px]">
                <button type="submit" wire:loading.attr="disabled" class="{{ $primary }}">
                    <span wire:loading.remove wire:target="save">{{ __('Save') }}</span>
                    <span wire:loading wire:target="save">{{ __('Applying…') }}</span>
                </button>
                <p class="text-2xs text-muted">{{ __('Clear the cache after changing content to see it at once; otherwise it renews when its time is up.') }}</p>
            </div>
        </form>
    </section>
</div>
