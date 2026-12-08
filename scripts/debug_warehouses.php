<?php

require __DIR__.'/../vendor/autoload.php';
$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;

$user = User::role('admin')->first() ?: User::first();
$registry = app(ToolRegistry::class);
$tool = $registry->get('search_nomenclature');
$result = $tool->execute(['query' => 'CHEM001', 'limit' => 20], $user);
$products = $result['data']['products'] ?? [];
$warehouses = [];
foreach ($products as $p) {
    if (isset($p['stock']) && is_array($p['stock'])) {
        foreach ($p['stock'] as $s) {
            $wh = $s['warehouse'] ?? 'unknown';
            $q = (float) ($s['quantity'] ?? 0);
            $warehouses[$wh] = ($warehouses[$wh] ?? 0) + $q;
        }
    }
}
var_export($warehouses);
echo PHP_EOL;
var_export($products);
