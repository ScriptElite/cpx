<?php

namespace App\Livewire\Databases;

use App\Services\Databases\DatabaseServers;
use App\Services\Settings\PanelSettings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * 数据库服务器（仅限管理员）：安装了哪些、哪些正在运行、
 * 在 MySQL/MariaDB 之外添加 PostgreSQL 以及修复。
 * Web 数据库管理器与面板共用端口（设置 → 常规）。
 */
#[Layout('components.layouts.app')]
#[Title('Database servers · Cpx')]
class DatabaseSettingsPage extends Component
{
    use ChecksDatabaseServers;

    public int $port = DatabaseServers::DEFAULT_PORT;

    public function mount(DatabaseServers $servers): void
    {
        $this->refreshServer($servers);
        $this->port = app(PanelSettings::class)->port();
    }

    /**
     * 在兼容 MySQL 的服务器之外安装 PostgreSQL。
     */
    public function addPostgres(DatabaseServers $servers): void
    {
        if (! $servers->isInstalled(DatabaseServers::POSTGRESQL)) {
            $this->startSetup($servers, [...array_values($servers->products()), 'postgresql']);
        }
    }

    public function render(DatabaseServers $servers): View
    {
        $status = $servers->status() ?? [];

        return view('livewire.databases.settings', [
            'servers' => $status['servers'] ?? [],
            'manager' => $status['manager'] ?? [],
            'installed' => $servers->products(),
        ]);
    }
}
