<?php

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;

$user = User::role('admin')->first() ?: User::first();
if (! $user) {
    $user = User::create([
        'name' => 'Local Admin',
        'email' => 'local-admin@example.test',
        'password' => bcrypt('password'),
    ]);
    $user->assignRole('admin');
}

$registry = app(ToolRegistry::class);
$tool = $registry->get('search_nomenclature');
if (! $tool) {
    echo "Tool not found\n";
    exit(1);
}

$cases = [
    ['label' => 'normal', 'params' => ['query' => 'CHEM001', 'limit' => 5]],
    ['label' => 'server_error', 'params' => ['query' => 'CHEM001', 'limit' => 5, 'simulate' => 'error']],
    ['label' => 'timeout', 'params' => ['query' => 'CHEM001', 'limit' => 5, 'simulate' => 'timeout']],
];

foreach ($cases as $case) {
    echo "--- CASE: {$case['label']} ---\n";
    try {
        $res = $tool->execute($case['params'], $user);
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
    } catch (Throwable $e) {
        echo 'TOOL EXCEPTION: '.$e->getMessage().PHP_EOL;
    }
}
