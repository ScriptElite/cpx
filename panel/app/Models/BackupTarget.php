<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 备份所复制到的远程存储：兼容 S3 的存储（AWS、COS、Qiniu、Upyun、
 * R2、B2、Wasabi、MinIO、Hetzner……）或 SFTP/FTP 服务器。地址和凭据
 * 使用面板的应用密钥加密；每次调用时提供给 agent，且不保留。
 */
#[Fillable(['name', 'type', 'config', 'status', 'last_error', 'tested_at'])]
#[Hidden(['config'])]
class BackupTarget extends Model
{
    use SoftDeletes;

    public const TYPES = [
        's3' => 'S3-compatible storage',
        'cos' => 'Tencent Cloud COS',
        'qiniu' => 'Qiniu Kodo',
        'upyun' => 'Upyun',
        'r2' => 'Cloudflare R2',
        'sftp' => 'SFTP',
        'ftp' => 'FTP',
    ];

    /** 使用 agent 的 S3 客户端的对象存储类型。 */
    public const OBJECT_TYPES = ['s3', 'cos', 'qiniu', 'upyun', 'r2'];

    /** 表单中提供的 S3 提供商：键 => [标签, endpoint（含 {region}）, 默认区域, path style]。 */
    public const PROVIDERS = [
        'aws' => ['Amazon S3', '', 'eu-central-1', false],
        'b2' => ['Backblaze B2', 's3.{region}.backblazeb2.com', 'eu-central-003', false],
        'wasabi' => ['Wasabi', 's3.{region}.wasabisys.com', 'eu-central-2', false],
        'hetzner' => ['Hetzner Object Storage', '{region}.your-objectstorage.com', 'fsn1', false],
        'cos' => ['Tencent Cloud COS', 'cos.{region}.myqcloud.com', 'ap-shanghai', false],
        'qiniu' => ['Qiniu Kodo', 's3.{region}.qiniucs.com', 'cn-east-1', true],
        'upyun' => ['Upyun', 's3.api.upyun.com', 'us-east-1', true],
        'r2' => ['Cloudflare R2', '', 'auto', true],
        'minio' => ['MinIO or another S3-compatible', '', 'us-east-1', true],
    ];

    public static function isObjectType(string $type): bool
    {
        return in_array($type, self::OBJECT_TYPES, true);
    }

    protected $attributes = [
        'status' => 'untested',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'tested_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Backup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class, 'target_id');
    }

    /**
     * 按 agent 备份方法所需形式表示的目标，备份位于 $prefix 之下（文件夹
     * 加上服务器名称）。
     *
     * @return array<string, mixed>
     */
    public function agentSpec(?string $prefix = null): array
    {
        $c = $this->config ?? [];
        $spec = ['type' => $this->type, 'prefix' => $prefix ?? $this->prefix()];
        if (self::isObjectType($this->type)) {
            return $spec + [
                'endpoint' => (string) ($c['endpoint'] ?? ''),
                'region' => (string) ($c['region'] ?? ''),
                'bucket' => (string) ($c['bucket'] ?? ''),
                'access_key' => (string) ($c['access_key'] ?? ''),
                'secret_key' => (string) ($c['secret_key'] ?? ''),
                'path_style' => (bool) ($c['path_style'] ?? false),
            ];
        }

        $spec += [
            'host' => (string) ($c['host'] ?? ''),
            'port' => (int) ($c['port'] ?? ($this->type === 'ftp' ? 21 : 22)),
            'user' => (string) ($c['user'] ?? ''),
        ];
        if ($this->type === 'ftp') {
            return $spec + [
                'password' => (string) ($c['password'] ?? ''),
                'passive' => (bool) ($c['passive'] ?? true),
                'tls' => (bool) ($c['tls'] ?? false),
            ];
        }

        return $spec + ['host_key' => (string) ($c['host_key'] ?? '')];
    }

    /**
     * 本服务器的备份在目标端存放的位置：表单中设置的文件夹，然后加上
     * 服务器的主机名，以便多台服务器共享同一个 bucket。
     */
    public function prefix(): string
    {
        $folder = trim((string) ($this->config['folder'] ?? ''), '/');
        $server = self::serverName();

        return $folder === '' ? $server : $folder.'/'.$server;
    }

    /**
     * 本服务器用于目标文件夹的名称：其主机名，经过安全处理。
     */
    public static function serverName(): string
    {
        $name = strtolower(preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) (gethostname() ?: 'cpx')));

        return trim($name, '.-') ?: 'cpx';
    }

    /**
     * "cpx-备份 · s3.eu-central-1.wasabisys.com" 或 "备份@host:/folder"。
     */
    public function address(): string
    {
        $c = $this->config ?? [];
        if (in_array($this->type, ['sftp', 'ftp'], true)) {
            $defaultPort = $this->type === 'ftp' ? 21 : 22;

            return ($c['user'] ?? '').'@'.($c['host'] ?? '').(($c['port'] ?? $defaultPort) != $defaultPort ? ':'.$c['port'] : '').':'.$this->prefix();
        }
        $endpoint = ($c['endpoint'] ?? '') !== '' ? preg_replace('#^https?://#', '', $c['endpoint']) : 's3.'.($c['region'] ?? 'us-east-1').'.amazonaws.com';

        return $endpoint.' · '.($c['bucket'] ?? '').'/'.$this->prefix();
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
