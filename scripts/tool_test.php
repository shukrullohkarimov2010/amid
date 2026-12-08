<?php

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;
use Spatie\Permission\Models\Role;

// Ensure we have a user
$user = User::first();
if (! $user) {
    $user = User::create([
        'name' => 'Local Admin',
        'email' => 'local-admin@example.test',
        'password' => bcrypt('password'),
    ]);
}

// Ensure admin role exists and assign
try {
    $role = Role::firstOrCreate(['name' => 'admin']);
    if (! $user->hasRole('admin')) {
        $user->assignRole('admin');
    }
} catch (Throwable $e) {
    echo 'Role assign error: '.$e->getMessage().PHP_EOL;
}

$registry = app(ToolRegistry::class);
$tool = $registry->get('search_nomenclature');
if (! $tool) {
    echo 'Tool not found'.PHP_EOL;
    exit(1);
}

$result = $tool->execute(['query' => 'GVZ-100', 'limit' => 3], $user);

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
