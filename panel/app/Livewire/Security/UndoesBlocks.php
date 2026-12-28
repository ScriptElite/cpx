<?php

namespace App\Livewire\Security;

use App\Services\Agent\AgentException;
use App\Services\Monitor\MonitorException;
use App\Services\Security\BlockUndo;

/**
 * IP 封禁页面共用的内容：每个操作都会弹出的带“撤销”的提示、
 * 拒绝横幅，以及访问者连接所用的地址，该地址永远不会被封禁。
 */
trait UndoesBlocks
{
    /** 上次操作无法完成的原因，显示在卡片上方。 */
    public ?string $refused = null;

    public function undo(string $token, BlockUndo $undo): void
    {
        try {
            $done = $undo->run($token, auth()->user());
        } catch (AgentException|MonitorException $e) {
            $this->refused = __('Could not undo: :for_people', ['for_people' => self::why($e)]);

            return;
        }
        if ($done) {
            $this->dispatch('toast', message: __('Undone.'));
        }
    }

    /**
     * 说明已完成的操作，并在有可撤销内容时提供“撤销”。
     *
     * @param  array<string, mixed>  $steps  参见 BlockUndo
     */
    protected function done(string $message, array $steps = []): void
    {
        $this->refused = null;
        if (array_filter($steps) === []) {
            $this->dispatch('toast', message: $message);

            return;
        }
        $this->dispatch('toast', message: $message, source: $this->getId(),
            undo: ['method' => 'undo', 'args' => [app(BlockUndo::class)->keep($steps, auth()->user())]]);
    }

    /**
     * 此请求来自的地址。
     *
     * @return list<string>
     */
    protected function mine(): array
    {
        return array_values(array_filter([(string) request()->ip()]));
    }

    protected static function why(AgentException|MonitorException $e): string
    {
        return $e instanceof AgentException ? $e->forPeople() : $e->getMessage();
    }

    /**
     * 某个操作遗漏的地址，作为横幅中的一句话。
     *
     * @param  list<array{text: string, message: string}>  $skipped
     */
    protected static function leftOut(array $skipped): ?string
    {
        if ($skipped === []) {
            return null;
        }
        $shown = array_map(fn (array $s) => $s['text'].' ('.$s['message'].')', array_slice($skipped, 0, 5));
        $more = count($skipped) - count($shown);

        return __('Skipped addresses: :list', ['list' => implode('; ', $shown)]).($more > 0 ? ' '.__('and :count more.', ['count' => $more]) : '');
    }
}
