<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Security\EmailChange;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 一次性修改账户的登录邮箱地址：
 * `sudo cpx change-email <旧地址> <新地址>`，用于发往新地址的确认
 * 链接迟迟不到的情况。能运行此命令的人本就能修改面板，因此不再询问
 * 密码或确认链接。
 */
#[Signature('cpx:change-email {email : The account\'s current e-mail address} {new : The new e-mail address} {--json : Print the result as JSON (cpx change-email)}')]
#[Description('Change an account\'s e-mail address without a confirmation link')]
class ChangeEmail extends Command
{
    public function handle(EmailChange $changes): int
    {
        $user = User::whereRaw('lower(email) = ?', [Str::lower(trim((string) $this->argument('email')))])->whereNull('removed_at')->first();
        try {
            if ($user === null) {
                throw new RuntimeException(__('There is no account with the address :email.', ['email' => $this->argument('email')]));
            }
            $old = $user->email;
            $changes->changeOnServer($user, (string) $this->argument('new'));
        } catch (RuntimeException $e) {
            if ($this->option('json')) {
                $this->line((string) json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
            } else {
                $this->components->error($e->getMessage());
            }

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['old' => $old, 'email' => $user->email], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->components->info(__('The e-mail address changed from :old to :new.', ['old' => $old, 'new' => $user->email]));
        }

        return self::SUCCESS;
    }
}
