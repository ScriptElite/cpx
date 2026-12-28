<?php

namespace App\Console\Commands;

use App\Services\Setup\FirstRun;
use App\Support\When;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 生成打开新面板的一次性链接：install.sh 会打印该链接，丢失后可运行
 * `sudo cpx setup-url` 重新生成。能运行此命令的人本就能修改面板，
 * 因此该链接无需其他验证。
 */
#[Signature('cpx:setup-url {--json : Print the link as JSON (install.sh, cpx setup-url)}')]
#[Description('Make the one-time link that creates the first administrator')]
class SetupUrl extends Command
{
    public function handle(FirstRun $firstRun): int
    {
        if (! $firstRun->needsAdministrator()) {
            $message = __('This panel already has an administrator; sign in with your email and password. If the password is lost, use Forgot password on the sign-in page or run sudo cpx reset-password <email>.');
            if ($this->option('json')) {
                $this->line((string) json_encode(['error' => $message], JSON_UNESCAPED_UNICODE));
            } else {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        ['token' => $token, 'expires_at' => $expires] = $firstRun->newToken();
        $urls = array_map(fn ($base) => $base.'/install/'.$token, $firstRun->panelUrls());
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'url' => $urls[0],
                'urls' => $urls,
                'expires_at' => $expires->toIso8601String(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->components->info(__('Setup link (works once, until :until):', ['until' => When::dateTime($expires)]));
        foreach ($urls as $url) {
            $this->line('  '.$url);
        }

        return self::SUCCESS;
    }
}
