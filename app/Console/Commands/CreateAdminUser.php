<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\WorkspaceRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

final class CreateAdminUser extends Command
{
    protected $signature = 'user:make-admin';

    protected $description = 'Создать первого администратора системы';

    public function handle(): int
    {
        $name = $this->ask('Имя администратора');
        $email = $this->ask('Email администратора');
        $password = $this->secret('Пароль администратора (мин. 8 символов)');

        if (User::query()->where('email', $email)->exists()) {
            $this->error("Пользователь с email {$email} уже существует.");

            return self::FAILURE;
        }

        if (strlen($password) < 8) {
            $this->error('Пароль должен быть минимум 8 символов.');

            return self::FAILURE;
        }

        do {
            $uniqueId = 'U-'.strtoupper(Str::random(8));
        } while (User::query()->where('unique_id', $uniqueId)->exists());

        $user = User::create([
            'unique_id' => $uniqueId,
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'department_id' => null,
        ]);

        $user->assignRole(Role::findOrCreate(WorkspaceRole::Admin->value));

        $this->info('✅ Администратор успешно создан!');
        $this->info("   Имя:        {$user->name}");
        $this->info("   Email:      {$user->email}");
        $this->info("   Уникальный ID: {$user->unique_id}");
        $this->info('   Роль:       admin');

        return self::SUCCESS;
    }
}
