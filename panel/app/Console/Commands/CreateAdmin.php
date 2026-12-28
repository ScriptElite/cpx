<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * 创建面板的首个管理员，或重置该账号。客户登录账号绝不会被改动。
 */
#[Signature('cpx:admin {--email= : E-mail address used to sign in} {--name= : Display name} {--password= : Password (prompted when omitted)}')]
#[Description('Create or reset the Cpx administrator account')]
class CreateAdmin extends Command
{
    public function handle(): int
    {
        $admin = User::query()->where('is_admin', true)->whereNull('customer_id')->oldest('id')->first();

        $email = $this->option('email') ?? text(
            label: __('Email address'),
            default: $admin?->email ?? '',
            required: true,
        );
        $name = $this->option('name') ?? text(
            label: __('Name'),
            default: $admin?->name ?? __('Administrator'),
            required: true,
        );
        $password = $this->option('password') ?? password(
            label: __('Password'),
            required: true,
            hint: __('At least 12 characters.'),
        );

        $validator = Validator::make(
            compact('email', 'name', 'password'),
            [
                'email' => ['required', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', 'min:12'],
            ],
            attributes: ['email' => __('email address'), 'name' => __('name'), 'password' => __('password')],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        if ($admin === null) {
            User::create(compact('email', 'name', 'password'));
            $this->components->info(__('Administrator :email created.', ['email' => $email]));
        } else {
            $admin->update(compact('email', 'name', 'password'));
            $this->components->info(__('Administrator :email updated.', ['email' => $email]));
        }

        return self::SUCCESS;
    }
}
