<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/**
 * 用于在 $repository 中存有 Git 仓库地址的模型：它位于哪个主机、其
 * owner/name，以及它的部署密钥添加位置。
 */
trait HasGitRepository
{
    /**
     * 根据仓库地址返回 github、gitlab、bitbucket 或 null。
     */
    public function provider(): ?string
    {
        $host = $this->repositoryHost();
        foreach (['github', 'gitlab', 'bitbucket'] as $p) {
            if ($host !== null && str_contains($host, $p)) {
                return $p;
            }
        }

        return null;
    }

    public function providerLabel(): string
    {
        return match ($this->provider()) {
            'github' => 'GitHub',
            'gitlab' => 'GitLab',
            'bitbucket' => 'Bitbucket',
            default => 'Git',
        };
    }

    /**
     * 仓库的 owner/name，用于显示。
     */
    public function repositoryName(): ?string
    {
        if ($this->repository === null) {
            return null;
        }
        $path = preg_replace('~^(?:https://[^/]+/|ssh://[^/]+/|[^@]+@[^:]+:)~', '', $this->repository);

        return Str::of($path)->trim('/')->beforeLast('.git')->value() ?: $this->repository;
    }

    private function repositoryHost(): ?string
    {
        if ($this->repository === null) {
            return null;
        }
        if (preg_match('~^(?:https://|ssh://[^@]+@)([^/:]+)~', $this->repository, $m) || preg_match('~^[^@]+@([^:]+):~', $this->repository, $m)) {
            return strtolower($m[1]);
        }

        return null;
    }

    /**
     * 当提供方已知时，仓库部署密钥的添加位置。
     */
    public function deployKeysUrl(): ?string
    {
        $host = $this->repositoryHost();
        $name = $this->repositoryName();

        return match ($this->provider()) {
            'github' => "https://{$host}/{$name}/settings/keys",
            'gitlab' => "https://{$host}/{$name}/-/settings/repository",
            'bitbucket' => "https://{$host}/{$name}/admin/access-keys/",
            default => null,
        };
    }
}
