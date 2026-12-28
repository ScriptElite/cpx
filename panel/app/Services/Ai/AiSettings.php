<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * AI 的服务器级设置。Claude API 密钥使用面板的应用密钥
 * 加密存储。
 */
class AiSettings
{
    public function apiKey(): ?string
    {
        $stored = Setting::get('ai.key');
        if (! is_string($stored) || $stored === '') {
            return null;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    public function setApiKey(?string $key): void
    {
        Setting::put('ai.key', $key === null || $key === '' ? null : Crypt::encryptString($key));
    }

    /**
     * "sk-ant-…a1b2"，用于展示已保存的是哪个密钥。
     */
    public function maskedKey(): ?string
    {
        $key = $this->apiKey();

        return $key === null ? null : mb_substr($key, 0, 7).'…'.mb_substr($key, -4);
    }

    public function enabled(): bool
    {
        return (bool) Setting::get('ai.enabled', true);
    }

    /**
     * 助手可以作答时为 true：已启用且已保存密钥。
     */
    public function ready(): bool
    {
        return $this->enabled() && $this->apiKey() !== null;
    }

    public function model(): string
    {
        $model = trim((string) Setting::get('ai.model', Models::DEFAULT));

        return $model === '' ? Models::DEFAULT : $model;
    }

    /**
     * 助手对接的 API：Anthropic 的 Messages API，或任意兼容
     * OpenAI 的 chat completions 端点。
     */
    public function provider(): string
    {
        $provider = (string) Setting::get('ai.provider', 'anthropic');

        return in_array($provider, ['anthropic', 'openai'], true) ? $provider : 'anthropic';
    }

    /**
     * 自定义 API 基础地址；为 null 时使用服务商自带的地址。
     */
    public function baseUrl(): ?string
    {
        $url = trim((string) Setting::get('ai.base_url', ''));

        return $url === '' ? null : $url;
    }

    /**
     * 助手是否可以自行封禁攻击地址并限制站点（均有时间上限）。
     * 否则这些操作也会以提议的形式给出。
     */
    public function autoActions(): bool
    {
        return (bool) Setting::get('ai.auto_actions', true);
    }

    /**
     * 每月消费上限（美元）；为 null 表示不限制。
     */
    public function budget(): ?float
    {
        $budget = Setting::get('ai.budget');

        return is_numeric($budget) && $budget > 0 ? (float) $budget : null;
    }

    /**
     * 本月至今的预估花费（美元）。
     */
    public function spentThisMonth(): float
    {
        return (float) AiUsage::where('created_at', '>=', now()->startOfMonth())->sum('cost');
    }

    public function overBudget(): bool
    {
        $budget = $this->budget();

        return $budget !== null && $this->spentThisMonth() >= $budget;
    }
}
