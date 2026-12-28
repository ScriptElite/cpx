<?php

namespace App\Livewire\Dns;

use App\Support\DnsRecords;

/**
 * “添加记录 / 编辑”对话框，由区域的记录和服务器范围的模板共用。
 * 组件提供用于将主机名转换为绝对名称的区域名称。
 */
trait EditsRecords
{
    public bool $editingRecord = false;

    /** 正在编辑的记录的键；添加时为 null。 */
    public int|string|null $recordKey = null;

    public string $recordType = 'A';

    public string $recordName = '';

    public string $recordValue = '';

    public string $recordPriority = '10';

    public int $recordTtl = 3600;

    /**
     * 打开对话框，内容为空或填入现有记录。
     *
     * @param  array{name: string, type: string, content: string, priority: ?int, ttl: int}|null  $record
     */
    protected function openRecordForm(int|string|null $key = null, ?array $record = null, int $defaultTtl = 3600): void
    {
        $this->resetValidation();
        $this->recordKey = $key;
        $this->recordType = $record['type'] ?? 'A';
        $this->recordName = ($record['name'] ?? '@') === '@' ? '' : $record['name'];
        $this->recordValue = $record['content'] ?? '';
        $this->recordPriority = (string) ($record['priority'] ?? 10);
        $this->recordTtl = $record['ttl'] ?? $defaultTtl;
        $this->editingRecord = true;
    }

    /**
     * 根据 $zone 校验对话框。返回要存储的记录，
     * 或在添加错误后返回 null。
     *
     * @return array{name: string, type: string, content: string, priority: ?int, ttl: int}|null
     */
    protected function validatedRecord(string $zone): ?array
    {
        $this->resetValidation();
        $ok = true;

        if (! in_array($this->recordType, DnsRecords::TYPES, true)) {
            $this->addError('recordType', __('Unsupported record type.'));
            $ok = false;
        }
        $name = DnsRecords::normalizeName($this->recordName, $zone);
        if ($name === null) {
            $this->addError('recordName', __('The host may contain only letters, digits, - and _; for example www or _dmarc.'));
            $ok = false;
        }
        [$content, $error] = $ok ? DnsRecords::normalizeContent($this->recordType, $this->recordValue, $zone) : [null, null];
        if ($error !== null) {
            $this->addError('recordValue', $error);
            $ok = false;
        }
        $withPriority = in_array($this->recordType, DnsRecords::WITH_PRIORITY, true);
        if ($withPriority && ! DnsRecords::isValidPriority($this->recordPriority)) {
            $this->addError('recordPriority', __('Must be between 0 and 65535.'));
            $ok = false;
        }
        if ($this->recordTtl < DnsRecords::MIN_TTL || $this->recordTtl > DnsRecords::MAX_TTL) {
            $this->addError('recordTtl', __('TTL must be between :min_ttl and :max_ttl seconds.', ['min_ttl' => DnsRecords::MIN_TTL, 'max_ttl' => DnsRecords::MAX_TTL]));
            $ok = false;
        }
        if (! $ok) {
            return null;
        }

        return [
            'name' => $name,
            'type' => $this->recordType,
            'content' => $content,
            'priority' => $withPriority ? (int) $this->recordPriority : null,
            'ttl' => $this->recordTtl,
        ];
    }

    /**
     * 将新增或修改的记录与区域中的其他记录进行比对：没有重复，
     * 且 CNAME 必须单独存在且绝不能位于顶点。
     *
     * @param  array{name: string, type: string, content: string, priority: ?int, ttl: int}  $record
     * @param  iterable<array{name: string, type: string, content: string, priority: ?int, ttl: int}>  $others  区域中的其他所有记录
     */
    protected function conflictsWith(array $record, iterable $others): bool
    {
        if ($record['type'] === 'CNAME' && $record['name'] === '@') {
            $this->addError('recordName', __('A CNAME cannot be added to the domain itself; use an A or AAAA record.'));

            return true;
        }
        foreach ($others as $o) {
            if ($o['name'] !== $record['name']) {
                continue;
            }
            if ($o['type'] === $record['type'] && $o['content'] === $record['content'] && $o['priority'] === $record['priority']) {
                $this->addError('recordValue', __('This record already exists.'));

                return true;
            }
            if ($record['type'] === 'CNAME' || $o['type'] === 'CNAME') {
                $this->addError('recordName', $record['type'] === 'CNAME'
                    ? __('This host has other records; a CNAME must stand alone.')
                    : __('This host has a CNAME record; no other record can be added next to it.'));

                return true;
            }
        }

        return false;
    }
}
