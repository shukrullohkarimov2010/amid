<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

final class MakeAdminUser extends Command
{
    protected $signature = 'user:make-admin {email : Email администратора} {--name= : Имя нового пользователя}';

    protected $description = 'Create a new administrator or grant administrator access to an existing user';

    public function handle(): int
    {
        $email = mb_strtolower((string) $this->argument('email'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Укажите корректный email.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $name = (string) ($this->option('name') ?: $this->ask('Имя администратора'));
            $password = (string) $this->secret('Пароль (минимум 8 символов)');
            $confirmation = (string) $this->secret('Повторите пароль');

            if ($name === '' || mb_strlen($password) < 8 || $password !== $confirmation) {
                $this->error('Имя обязательно; пароль должен содержать минимум 8 символов и совпадать.');

                return self::FAILURE;
            }

            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        }

        $user->update(['department_id' => null]);
        $user->syncRoles('admin');

        $this->info("Администратор {$user->email} готов к входу.");

        return self::SUCCESS;
    }
}
