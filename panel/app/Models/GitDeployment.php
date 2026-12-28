<?php

namespace App\Models;

use App\Enums\GitDeploymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 站点文件夹的一次 Git 部署：部署分支、返回到较早的提交（回滚）或
 * 撤销首次部署。其输出是 agent 名为 run 的运行日志。
 */
#[Fillable(['git_repository_id', 'number', 'kind', 'status', 'branch', 'commit', 'previous_commit', 'message', 'author',
    'changed_files', 'saved_files', 'triggered_by', 'run', 'error', 'started_at', 'finished_at'])]
class GitDeployment extends Model
{
    protected $attributes = [
        'status' => 'queued',
        'kind' => 'deploy',
    ];

    protected function casts(): array
    {
        return [
            'status' => GitDeploymentStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<GitRepository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(GitRepository::class, 'git_repository_id');
    }

    public function shortCommit(): ?string
    {
        return $this->commit ? substr($this->commit, 0, 7) : null;
    }

    /**
     * "1 分 09 秒"或"58 秒"；尚未完成时为 null。
     */
    public function durationLabel(): ?string
    {
        if ($this->started_at === null || $this->finished_at === null) {
            return null;
        }
        $seconds = (int) $this->started_at->diffInSeconds($this->finished_at);

        return $seconds < 60 ? __(':seconds s', ['seconds' => $seconds]) : __(':minutes min :seconds s', ['minutes' => intdiv($seconds, 60), 'seconds' => str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT)]);
    }
}
