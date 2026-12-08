<?php

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\OneCSetting;
use Illuminate\Contracts\Console\Kernel;

OneCSetting::query()->update(['is_active' => false]);

$settings = OneCSetting::create([
    'base_url' => 'http://localhost/1c/hs',
    'odata_url' => 'http://localhost/1c/odata/standard.odata',
    'username' => 'exchange',
    'password' => '',
    'test_path' => '',
    'test_method' => 'GET',
    'verify_ssl' => true,
    'ca_bundle_path' => null,
    'updated_by' => null,
    'departments_endpoint' => 'Catalog_Departments',
    'stock_endpoint' => 'Register_StockBalances',
    'sales_endpoint' => 'Document_SalesLines',
    'documents_endpoint' => 'Document_Invoices',
    'employees_endpoint' => 'Catalog_Employees',
    'sql_driver' => 'mysql',
    'currency' => 'RUB',
    'mysql_host' => '127.127.126.26',
    'mysql_port' => 3306,
    'mysql_database' => 'distributor_warehouse',
    'mysql_username' => 'root',
    'mysql_password' => '',
    'is_active' => true,
]);

$active = OneCSetting::getActive();

echo 'ACTIVE_SOURCE='.$active?->mysql_database.'@'.$active?->mysql_host.':'.$active?->mysql_port.PHP_EOL;
echo 'HAS_MYSQL='.(($active?->hasMysqlConnection() ?? false) ? '1' : '0').PHP_EOL;
