<?php

namespace App\Livewire\Ai;

use App\Models\AiUsage;
use App\Models\Setting;
use App\Services\Ai\AiSettings;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\ClaudeException;
use App\Services\Ai\Models;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * AI 设置：开启或关闭、Claude API 密钥和模型、
 * 是否可以自行阻止和限制、每月支出上限，
 * 以及目前为止的花费。
 */
#[Layout('components.layouts.app')]
#[Title('AI settings · Cpx')]
class AiSettingsPage extends Component
{
    public bool $enabled = true;

    /** 新密钥；留空则保留已保存的密钥。 */
    public string $key = '';

    public string $model = Models::DEFAULT;

    /** anthropic 或 openai（任意兼容 OpenAI 的端点）。 */
    public string $provider = 'anthropic';

    /** 自定义 API 基础地址；留空则使用服务提供商自己的地址。 */
    public string $baseUrl = '';

    public bool $auto = true;

    public string $budget = '';

    /** 「测试连接」的结果：[是否成功, 消息]。 */
    public ?array $check = null;

    public function mount(AiSettings $settings): void
    {
        $this->enabled = $settings->enabled();
        $this->model = $settings->model();
        $this->provider = $settings->provider();
        $this->baseUrl = $settings->baseUrl() ?? '';
        $this->auto = $settings->autoActions();
        $budget = $settings->budget();
        $this->budget = $budget === null ? '' : rtrim(rtrim(number_format($budget, 2, '.', ''), '0'), '.');
    }

    public function save(AiSettings $settings): void
    {
        $this->key = trim($this->key);
        $this->baseUrl = trim($this->baseUrl);
        $this->model = trim($this->model);
        $this->budget = str_replace(',', '.', trim($this->budget));
        $this->validate([
            'key' => ['nullable', 'string', 'max:300'],
            'provider' => ['required', 'in:anthropic,openai'],
            'baseUrl' => ['nullable', 'url', 'max:300'],
            'model' => ['required', 'string', 'max:120'],
            'budget' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ], [], [
            'key' => __('API key'),
            'baseUrl' => __('API base URL'),
            'model' => __('Model'),
            'budget' => __('spending limit'),
        ]);

        $previous = $this->current($settings);
        Setting::put('ai.enabled', $this->enabled);
        Setting::put('ai.model', $this->model);
        Setting::put('ai.provider', $this->provider);
        Setting::put('ai.base_url', $this->baseUrl === '' ? null : $this->baseUrl);
        Setting::put('ai.auto_actions', $this->auto);
        Setting::put('ai.budget', $this->budget === '' || (float) $this->budget <= 0 ? null : (float) $this->budget);
        if ($this->key !== '') {
            $settings->setApiKey($this->key);
            $this->key = '';
        }
        $this->check = null;
        $this->dispatch('toast', message: __('AI settings saved.'), source: $this->getId(),
            undo: ['method' => 'undoSave', 'args' => [encrypt($previous)]]);
    }

    public function undoSave(string $previous, AiSettings $settings): void
    {
        $previous = decrypt($previous);
        foreach (['ai.enabled', 'ai.model', 'ai.provider', 'ai.base_url', 'ai.auto_actions', 'ai.budget', 'ai.key'] as $key) {
            Setting::put($key, $previous[$key] ?? null);
        }
        $this->mount($settings);
        $this->resetValidation();
        $this->dispatch('toast', message: __('Change undone.'));
    }

    public function removeKey(AiSettings $settings): void
    {
        $previous = $this->current($settings);
        $settings->setApiKey(null);
        $this->check = null;
        $this->dispatch('toast', message: __('API key deleted.'), source: $this->getId(),
            undo: ['method' => 'undoSave', 'args' => [encrypt($previous)]]);
    }

    /**
     * 使用所选模型检查手动输入的密钥或已保存的密钥。
     */
    public function test(AiSettings $settings, ClaudeClient $claude): void
    {
        $key = trim($this->key) ?: $settings->apiKey();
        if ($key === null) {
            $this->check = [false, __('Enter an API key first.')];

            return;
        }
        try {
            $claude->check($key, trim($this->model) ?: Models::DEFAULT, $this->provider, trim($this->baseUrl) ?: null);
            $this->check = [true, __('The connection works: :model is available.', ['model' => trim($this->model) ?: Models::DEFAULT])];
        } catch (ClaudeException $e) {
            $this->check = [false, $e->getMessage()];
        }
    }

    public function render(AiSettings $settings): View
    {
        $month = fn ($from, $to) => AiUsage::where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->select(DB::raw('count(*) as requests'), DB::raw('coalesce(sum(input_tokens + cache_read_tokens + cache_write_tokens), 0) as input'),
                DB::raw('coalesce(sum(output_tokens), 0) as output'), DB::raw('coalesce(sum(cost), 0) as cost'))
            ->first();

        return view('livewire.ai.settings', [
            'masked' => $settings->maskedKey(),
            'thisMonth' => $month(now()->startOfMonth(), now()->addDay()),
            'lastMonth' => $month(now()->startOfMonth()->subMonth(), now()->startOfMonth()),
            'savedBudget' => $settings->budget(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function current(AiSettings $settings): array
    {
        return [
            'ai.enabled' => Setting::get('ai.enabled'),
            'ai.model' => Setting::get('ai.model'),
            'ai.provider' => Setting::get('ai.provider'),
            'ai.base_url' => Setting::get('ai.base_url'),
            'ai.auto_actions' => Setting::get('ai.auto_actions'),
            'ai.budget' => Setting::get('ai.budget'),
            'ai.key' => Setting::get('ai.key'),
        ];
    }
}
