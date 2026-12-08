<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(RoleAndPermissionSeeder::class);

        // Администратор с известным паролем «password» — для разработки и тестов. На рабочем сервере
        // такая запись — открытая дверь: там администратор создаётся командой user:make-admin
        // или задаётся SEED_ADMIN_EMAIL и SEED_ADMIN_PASSWORD, но не по умолчанию.
        $email = env('SEED_ADMIN_EMAIL');
        $password = env('SEED_ADMIN_PASSWORD');

        if (! app()->environment(['local', 'testing'])) {
            if (! is_string($email) || $email === '' || ! is_string($password) || strlen($password) < 12) {
                $this->command?->warn('Администратор не создан: задайте SEED_ADMIN_EMAIL и SEED_ADMIN_PASSWORD (не короче 12 символов).');

                return;
            }
        }

        $user = User::query()->firstOrCreate([
            'email' => is_string($email) && $email !== '' ? $email : 'test@example.com',
        ], [
            'name' => 'Test User',
            'password' => is_string($password) && $password !== '' ? $password : 'password',
        ]);

        if (! $user->hasAnyRole(['admin', 'category-manager', 'client', 'marketer', 'financial-analyst'])) {
            $user->assignRole('admin');
        }
    }
}
