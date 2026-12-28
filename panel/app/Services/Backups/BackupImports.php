<?php

namespace App\Services\Backups;

use App\Models\Backup;
use App\Models\BackupTarget;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 从别处引入的备份，用于从另一台 Cpx 服务器迁移站点，或重建本服务器：
 * 从浏览器上传的归档、复制到 /var/lib/cpx/backups/import 的归档，
 * 或远程目标上找到的备份（同一存储桶中另一台服务器的文件夹）。
 * 仅限管理员。cPanel 归档则改走 Sites → Move from another server
 * （SiteMigrations）。
 */
class BackupImports
{
    /** 每次浏览器上传请求的字节数（低于 Nginx 默认的 1 MB）。 */
    public const UPLOAD_CHUNK = 960 * 1024;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 等待在导入文件夹中的归档。
     *
     * @return list<array{file: string, name: ?string, server: ?string, created: ?string, encrypted: bool}>
     */
    public function files(): array
    {
        $found = (array) $this->agent->call('backup.scan', [], 60);

        return array_values(array_map(fn ($f) => [
            'file' => (string) ($f['file'] ?? ''),
            'name' => $f['inspection']['manifest']['name'] ?? null,
            'server' => $f['inspection']['manifest']['server'] ?? null,
            'created' => $f['inspection']['manifest']['created'] ?? null,
            'encrypted' => (bool) ($f['encrypted'] ?? false),
        ], $found));
    }

    /**
     * 从导入文件夹（$file）或一次上传（$upload）导入归档。
     * 返回该备份，或以文本说明失败原因。
     */
    public function import(?string $file, ?string $upload, ?string $passphrase, ?User $user): Backup|string
    {
        $key = now()->format('Ymd-His').'-'.Str::lower(Str::random(10));
        try {
            $in = (array) $this->agent->call('backup.import', array_filter([
                'file' => $file,
                'upload' => $upload,
                'key' => $key,
                'passphrase' => $passphrase,
            ]), config('cpx.agent.backup_timeout'));
        } catch (AgentException $e) {
            return $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : $this->reason($e);
        }
        $m = (array) ($in['manifest'] ?? []);
        if (($m['incremental'] ?? []) !== []) {
            $this->agent->call('backup.delete', ['key' => $key, 'local' => true], config('cpx.agent.job_timeout'));

            return __('This archive is an incremental backup; it cannot be restored on its own. Import the chain\'s full backup or scan the destination the backup is on.');
        }
        $name = (string) ($m['name'] ?? '');
        $meta = isset($in['meta']) ? (is_string($in['meta']) ? json_decode($in['meta'], true) : (array) $in['meta']) : null;
        $backup = Backup::create([
            'key' => $key,
            'scope' => $name === 'panel' ? 'server' : 'site',
            'type' => 'full',
            'trigger' => 'import',
            'local' => true,
            'status' => 'succeeded',
            'size' => (int) ($in['size'] ?? 0),
            'run' => 'import-'.Str::lower(Str::random(12)),
            'source_host' => ($m['server'] ?? '') ?: '?',
            'user_id' => $user?->id,
            'started_at' => now(),
            'finished_at' => now(),
            'created_at' => isset($m['created']) ? Carbon::parse($m['created']) : now(),
        ]);
        $backup->items()->create([
            'name' => $name,
            'site_id' => $name === 'panel' ? null : Site::where('domain', $name)->value('id'),
            'size' => (int) ($in['size'] ?? 0),
            'parts' => (array) ($m['parts'] ?? []),
            'meta' => $meta,
            'status' => 'succeeded',
        ]);

        return $backup;
    }

    /**
     * 目标上的备份，来自所有写入其文件夹的服务器，
     * 并标明每一份是否已在此列出。
     *
     * @return list<array<string, mixed>>|string
     */
    public function scan(BackupTarget $target): array|string
    {
        $spec = $target->agentSpec(trim((string) ($target->config['folder'] ?? ''), '/'));
        try {
            $found = (array) $this->agent->call('backup.scan', ['target' => $spec], 300);
        } catch (AgentException $e) {
            return $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('The destination could not be scanned: :reason', ['reason' => $this->reason($e)]);
        }
        $known = Backup::whereIn('key', array_map(fn ($f) => $f['descriptor']['key'] ?? '', $found))->pluck('key')->all();

        return array_values(array_map(function ($f) use ($known) {
            $d = (array) $f['descriptor'];

            return [
                'key' => $d['key'],
                'path' => (string) ($f['path'] ?? ''),
                'server' => (string) ($d['server'] ?? ''),
                'scope' => (string) ($d['scope'] ?? 'site'),
                'created' => (string) ($d['created'] ?? ''),
                'incremental' => (bool) ($d['incremental'] ?? false),
                'encrypted' => (bool) ($f['encrypted'] ?? false),
                'size' => array_sum(array_map(fn ($i) => (int) ($i['size'] ?? 0), (array) ($d['items'] ?? []))),
                'names' => array_values(array_filter(array_map(fn ($i) => ($i['error'] ?? '') === '' ? ($i['name'] ?? null) : null, (array) ($d['items'] ?? [])))),
                'items' => (array) ($d['items'] ?? []),
                'known' => in_array($d['key'], $known, true),
            ];
        }, $found));
    }

    /**
     * 把目标上找到的备份登记到此处，以便从中还原；其归档会留在
     * 目标上直到被使用。增量备份会连同同一扫描中其所在链的
     * 更早备份一起带上。
     *
     * @param  list<array<string, mixed>>  $scan  scan() 返回的内容
     */
    public function adopt(BackupTarget $target, array $scan, string $key, ?string $passphrase, ?User $user): Backup|string
    {
        $found = collect($scan)->firstWhere('key', $key);
        if ($found === null) {
            return __('The backup was not found on the destination; scan again.');
        }
        if ($found['encrypted'] && ($passphrase === null || strlen($passphrase) < 12)) {
            return __('This backup is encrypted; enter the encryption passphrase of the server it was taken on.');
        }
        $chain = [$found];
        if ($found['incremental']) {
            $older = collect($scan)->filter(fn ($f) => $f['path'] === $found['path'] && $f['scope'] === 'server' && $f['created'] < $found['created'])
                ->sortByDesc('created')->values();
            foreach ($older as $f) {
                array_unshift($chain, $f);
                if (! $f['incremental']) {
                    break;
                }
            }
            if ($chain[0]['incremental']) {
                return __('The full backup this incremental backup depends on is not on the destination.');
            }
        }
        $backup = null;
        foreach ($chain as $f) {
            $backup = $f['known'] ? Backup::where('key', $f['key'])->first() : $this->adoptOne($target, $f, $passphrase, $user);
        }

        return $backup ?? __('The backup could not be added.');
    }

    /**
     * @param  array<string, mixed>  $found
     */
    private function adoptOne(BackupTarget $target, array $found, ?string $passphrase, ?User $user): Backup
    {
        $folder = trim((string) ($target->config['folder'] ?? ''), '/');
        $prefix = trim($folder.'/'.$found['path'], '/');
        $backup = Backup::create([
            'key' => $found['key'],
            'scope' => $found['scope'] === 'server' ? 'server' : 'site',
            'type' => $found['incremental'] ? 'incremental' : 'full',
            'trigger' => 'import',
            'target_id' => $target->id,
            'remote_prefix' => $prefix === '' ? null : $prefix,
            'local' => false,
            'remote' => true,
            'encrypted' => (bool) $found['encrypted'],
            'passphrase' => $found['encrypted'] ? $passphrase : null,
            'status' => 'succeeded',
            'size' => (int) $found['size'],
            'run' => 'import-'.Str::lower(Str::random(12)),
            'source_host' => ($found['server'] ?? '') ?: '?',
            'user_id' => $user?->id,
            'started_at' => now(),
            'finished_at' => now(),
            'created_at' => $found['created'] !== '' ? Carbon::parse($found['created']) : now(),
        ]);
        foreach ($found['items'] as $i) {
            if (($i['error'] ?? '') !== '') {
                continue;
            }
            $backup->items()->create([
                'name' => $i['name'],
                'site_id' => $i['name'] === 'panel' ? null : Site::where('domain', $i['name'])->value('id'),
                'size' => (int) ($i['size'] ?? 0),
                'parts' => (array) ($i['parts'] ?? []),
                'incremental' => array_values((array) ($i['incremental'] ?? [])),
                'skipped' => (array) ($i['skipped'] ?? []),
                'warnings' => array_values((array) ($i['warnings'] ?? [])),
                'status' => 'succeeded',
            ]);
        }

        return $backup;
    }

    private function reason(AgentException $e): string
    {
        $why = $e->reason ?: $e->getMessage();

        return match (true) {
            str_contains($why, 'passphrase is wrong') || str_contains($why, 'wrong passphrase') => __('Wrong encryption passphrase.'),
            str_contains($why, 'enter its passphrase') => __('The archive is encrypted; enter the encryption passphrase.'),
            str_contains($why, 'not a Cpx backup') => __('This file is not a Cpx backup. For cPanel backups use Sites → Move from another server.'),
            $e->getCode() === -32006 => __(Backups::BUSY),
            default => $why,
        };
    }
}
