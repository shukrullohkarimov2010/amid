<?php

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;

// Use or create an admin user for authorized tool calls
$user = User::role('admin')->first() ?: User::first();
if (! $user) {
    $user = User::create([
        'name' => 'Local Admin',
        'email' => 'local-admin@example.test',
        'password' => bcrypt('password'),
    ]);
    $user->assignRole('admin');
}

$sku = 'CHEM001';
$registry = app(ToolRegistry::class);
$tool = $registry->get('search_nomenclature');
if (! $tool) {
    echo "Tool 'search_nomenclature' not found\n";
    exit(1);
}

$result = $tool->execute(['query' => $sku, 'limit' => 20], $user);

$products = $result['data']['products'] ?? [];
$totalAcrossProducts = 0;
$warehouses = [];

foreach ($products as $p) {
    $productTotal = 0;
    if (isset($p['total_stock'])) {
        $productTotal = (float) $p['total_stock'];
        // If individual warehouse breakdown exists, aggregate per-warehouse too
        if (isset($p['stock']) && is_array($p['stock'])) {
            foreach ($p['stock'] as $s) {
                $q = (float) ($s['quantity'] ?? 0);
                $wh = $s['warehouse'] ?? 'unknown';
                $warehouses[$wh] = ($warehouses[$wh] ?? 0) + $q;
            }
        }
    } elseif (isset($p['stock']) && is_array($p['stock'])) {
        foreach ($p['stock'] as $s) {
            $q = (float) ($s['quantity'] ?? 0);
            $productTotal += $q;
            $wh = $s['warehouse'] ?? 'unknown';
            $warehouses[$wh] = ($warehouses[$wh] ?? 0) + $q;
        }
    }

    // Note: per-warehouse aggregation handled above when stock array present.

    $totalAcrossProducts += $productTotal;
}

// If warehouses totals are missing because only total_stock present, try to distribute equally (not ideal)
// But prefer reporting totalAcrossProducts.

$output = [
    'query' => $sku,
    'products_found' => count($products),
    'total_available' => $totalAcrossProducts,
    'by_warehouse' => $warehouses,
    'raw_tool_result' => $result,
];

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
