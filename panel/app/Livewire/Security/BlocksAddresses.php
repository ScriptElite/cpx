<?php

namespace App\Livewire\Security;

use App\Models\IpBlock;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\MonitorException;

/**
 * WAF 列表中的“封禁 IP”：将整个服务器对某个地址封锁
 * （与实时监控相同的封禁），支持撤销。
 */
trait BlocksAddresses
{
    public bool $blocking = false;

    /** @var array{address: string, minutes: int, reason: string, site: ?int} */
    public array $block = ['address' => '', 'minutes' => 1440, 'reason' => '', 'site' => null];

    public function openBlock(string $address, ?int $site = null, string $reason = ''): void
    {
        $this->block = ['address' => $address, 'minutes' => 1440, 'reason' => mb_substr($reason, 0, 200), 'site' => $site];
        $this->resetValidation();
        $this->blocking = true;
    }

    public function saveBlock(IpBlocks $blocks): void
    {
        $this->validate([
            'block.address' => ['required', 'string', 'max:64'],
            'block.minutes' => ['required', 'integer', 'in:'.implode(',', array_keys(IpBlocks::DURATIONS))],
            'block.reason' => ['nullable', 'string', 'max:200'],
        ], [], ['block.address' => 'address', 'block.reason' => 'reason']);
        $site = $this->block['site'] ? Site::find($this->block['site']) : null;
        try {
            $b = $blocks->block((string) $this->block['address'], (int) $this->block['minutes'], trim((string) $this->block['reason']), $site,
                'waf', auth()->user(), protect: [(string) request()->ip()]);
        } catch (MonitorException $e) {
            $this->addError('block.address', $e->getMessage());

            return;
        } catch (AgentException $e) {
            $this->addError('block.address', $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('The address could not be blocked: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->blocking = false;
        $this->dispatch('toast',
            message: $b->expires_at
                ? __(':address blocked for :duration.', ['address' => $b->address, 'duration' => IpBlocks::DURATIONS[(int) $this->block['minutes']]])
                : __(':address blocked permanently.', ['address' => $b->address]),
            source: $this->getId(),
            undo: ['method' => 'unblock', 'args' => [$b->id]],
        );
    }

    public function unblock(int $id, IpBlocks $blocks): void
    {
        $b = IpBlock::find($id);
        if ($b === null) {
            return;
        }
        try {
            $blocks->unblock($b);
        } catch (AgentException $e) {
            $this->refused = __('The block could not be removed: :reason', ['reason' => $e->reason]);
        }
    }
}
