<?php

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;

// Ensure user
$user = User::role('admin')->first() ?: User::first();
if (! $user) {
    $user = User::create([
        'name' => 'Local Admin',
        'email' => 'local-admin@example.test',
        'password' => bcrypt('password'),
    ]);
    $user->assignRole('admin');
}

/** @var AgentService $agent */
$agent = app(AgentService::class);

try {
    $response = $agent->processQuery('Сколько на складе GVZ-100?', $user);
    echo json_encode($response->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $e) {
    echo 'AGENT ERROR: '.$e->getMessage().PHP_EOL;
    // Fallback: call the tool directly
    try {
        $registry = app(ToolRegistry::class);
        $tool = $registry->get('search_nomenclature');
        if ($tool) {
            $result = $tool->execute(['query' => 'GVZ-100', 'limit' => 5], $user);
            echo "FALLBACK TOOL RESULT:\n".json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
        } else {
            echo 'Tool search_nomenclature not found'.PHP_EOL;
        }
    } catch (Throwable $e2) {
        echo 'FALLBACK ERROR: '.$e2->getMessage().PHP_EOL;
    }
}
