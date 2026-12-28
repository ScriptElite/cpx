<?php

namespace App\Livewire\Databases;

use App\Jobs\SetupDatabaseServers;
use App\Services\Components\Components;
use App\Services\Databases\DatabaseServers;
use Illuminate\Validation\Rule;

/**
 * 数据库页面所用的数据库服务器状态，以及设置表单。
 */
trait ChecksDatabaseServers
{
    /**
     * 状态为 ready、missing、installing、upgrading、failed、
     * stopped 或 offline 之一；step 说明正在安装什么，
     * upgrading 说明正在升级到新主版本的服务器。
     *
     * @var array{state: string, step?: ?string, error?: ?string, stopped?: list<string>, upgrading?: list<string>}
     */
    public array $server = ['state' => 'ready'];

    /** 设置表单：mysql 或 mariadb。 */
    public string $setupProduct = 'mysql';

    public bool $setupPostgres = false;

    /** @var array<string, string> 产品 => 所选的主版本（未选则为默认版本） */
    public array $setupVersions = [];

    /**
     * 在服务器安装期间进行轮询。
     */
    public function refreshServer(DatabaseServers $servers): void
    {
        $setup = $servers->setup();
        if (($setup['state'] ?? null) === 'installing') {
            $this->server = ['state' => 'installing', 'step' => $setup['step'] ?? null];

            return;
        }
        $status = $servers->status($error);
        if ($status === null) {
            $this->server = ['state' => 'offline', 'error' => $error];

            return;
        }
        $installed = collect($status['servers'] ?? [])->filter(fn ($s) => $s['installed'] ?? false);
        $upgrading = $installed->filter(fn ($s) => $s['upgrading'] ?? false);
        $stopped = $installed->reject(fn ($s) => ($s['running'] ?? false) || ($s['upgrading'] ?? false));
        $this->server = match (true) {
            $upgrading->isNotEmpty() => ['state' => 'upgrading', 'upgrading' => $upgrading->map(fn ($s) => DatabaseServers::PRODUCTS[$s['product']][1] ?? $s['product'])->values()->all()],
            // 首次设置失败时会再次提供选择。
            $installed->isEmpty() => ['state' => 'missing', 'error' => ($setup['state'] ?? null) === 'failed' ? ($setup['error'] ?? null) : null],
            ($setup['state'] ?? null) === 'failed' => ['state' => 'failed', 'error' => $setup['error'] ?? null],
            $stopped->isNotEmpty() => ['state' => 'stopped', 'stopped' => $stopped->map(fn ($s) => DatabaseServers::PRODUCTS[$s['product']][1] ?? $s['product'])->values()->all(), 'error' => $stopped->first()['error'] ?? null],
            ! ($status['manager']['configured'] ?? false) => ['state' => 'nomanager'],
            default => ['state' => 'ready'],
        };
    }

    /**
     * 在后台安装所选的服务器（或修复已安装的服务器）。
     */
    public function setupServer(DatabaseServers $servers): void
    {
        $installed = $servers->products();
        if ($installed === []) {
            $this->validate([
                'setupProduct' => ['required', Rule::in(['mysql', 'mariadb'])],
                'setupPostgres' => ['boolean'],
            ]);
            $products = [$this->setupProduct, ...($this->setupPostgres ? ['postgresql'] : [])];
            $versions = [];
            foreach ($products as $product) {
                $major = $this->setupVersions[$product] ?? null;
                if ($major === null || $major === '') {
                    continue;
                }
                $offered = array_column(app(Components::class)->candidate($product)['choices'] ?? [], 'major');
                if (! in_array($major, $offered, true)) {
                    $this->addError('setupVersions', __('This version of :name is not offered.', ['name' => DatabaseServers::PRODUCTS[$product][1] ?? $product]));

                    return;
                }
                $versions[$product] = $major;
            }
        } else {
            $products = array_values($installed);
            $versions = [];
        }
        $this->startSetup($servers, $products, $versions);
    }

    /**
     * @param  list<string>  $products
     * @param  array<string, string>  $versions  product => 新服务器使用的主版本号
     */
    protected function startSetup(DatabaseServers $servers, array $products, array $versions = []): void
    {
        $servers->saveSetup(['state' => 'installing', 'products' => $products, 'step' => $products[0] ?? 'manager', 'error' => null]);
        $this->server = ['state' => 'installing', 'step' => $products[0] ?? 'manager'];
        SetupDatabaseServers::dispatch($products, $versions);
    }
}
