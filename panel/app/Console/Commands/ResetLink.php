<?php

namespace App\Console\Commands;

use App\Services\Security\PasswordReset;
use App\Services\Setup\FirstRun;
use App\Support\When;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 为任意账户生成一次性密码重置链接并打印出来：
 * `sudo cpx reset-password <邮箱>`，用于面板无法发送邮件或邮件未送达的
 * 情况。能运行此命令的人本就能修改面板，因此该链接无需其他验证。
 */
#[Signature('cpx:reset-link {email : The account\'s e-mail address} {--json : Print the link as JSON (cpx reset-password)}')]
#[Description('Make a one-time link that sets a new password for an account')]
class ResetLink extends Command
{
    public function handle(PasswordReset $resets, FirstRun $firstRun): int
    {
        $user = $resets->account((string) $this->argument('email'));
        if ($user === null) {
            $message = __('There is no account with the address :email.', ['email' => $this->argument('email')]);
            if ($this->option('json')) {
                $this->line((string) json_encode(['error' => $message], JSON_UNESCAPED_UNICODE));
            } else {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        ['urls' => $urls, 'expires_at' => $expires] = $resets->linksForServer($user, $firstRun->panelUrls());
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'email' => $user->email,
                'url' => $urls[0],
                'urls' => $urls,
                'expires_at' => $expires->toIso8601String(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->components->info(__('Password reset link for :email (works once, until :until):', ['email' => $user->email, 'until' => When::dateTime($expires)]));
        foreach ($urls as $url) {
            $this->line('  '.$url);
        }

        return self::SUCCESS;
    }
}
