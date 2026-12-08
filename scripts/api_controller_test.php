<?php

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Http\Controllers\Api\AgentChatController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

$user = User::role('admin')->first() ?: User::first();
if (! $user) {
    $user = User::create([
        'name' => 'Local Admin',
        'email' => 'local-admin@example.test',
        'password' => bcrypt('password'),
    ]);
    $user->assignRole('admin');
}

$controller = app(AgentChatController::class);

$request = Request::create('/api/v1/chat/ask', 'POST', [
    'query' => 'Сколько на складе GVZ-100?',
]);

// Attach the authenticated user resolver
$request->setUserResolver(fn () => $user);

$response = $controller->ask($request);

echo json_encode($response->getData(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
