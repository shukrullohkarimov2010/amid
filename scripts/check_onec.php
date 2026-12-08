<?php

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\OneCSetting;
use App\Services\Data\OneCService;
use Illuminate\Contracts\Console\Kernel;

$settings = OneCSetting::getActive();
if (! $settings) {
    echo "No active OneC settings found\n";
    exit(0);
}

echo "Active OneC settings:\n";
echo "- base_url: {$settings->base_url}\n";
echo "- test_path: {$settings->test_path}\n";
echo "- test_method: {$settings->test_method}\n";
echo "- odata_url: {$settings->odata_url}\n";
echo "- username: {$settings->username}\n";
echo '- verify_ssl: '.(($settings->verify_ssl) ? 'true' : 'false')."\n";
echo '- ca_bundle_path: '.($settings->ca_bundle_path ?? 'null')."\n";
echo '- updated_by: '.($settings->updated_by ?? 'null')."\n";
echo '- saved_at: '.($settings->created_at?->toIso8601String() ?? 'null')."\n";

// Attempt a read
$oneC = app(OneCService::class);
$url = rtrim($settings->base_url, '/').$settings->test_path;
try {
    $response = $oneC->read($url, $settings->test_method);
    echo "\nConnection test to: {$url}\n";
    echo '- HTTP status: '.$response->status()."\n";
    echo '- successful: '.($response->successful() ? 'yes' : 'no')."\n";
    echo '- body (snippet): '.substr($response->body(), 0, 500)."\n";
} catch (Throwable $e) {
    echo "\nConnection test failed: ".$e->getMessage()."\n";
}
