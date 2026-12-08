<?php

/**
 * QA: наполнение служебной схемы amid_ai_qa — пользователи по ролям и подключение к
 * тестовой базе distributor_warehouse_test под учёткой только на чтение.
 *
 * Запускать ТОЛЬКО с подменой окружения на QA-схему (scripts/qa_env.ps1 / qa_env.sh):
 * скрипт откажется работать, если приложение смотрит не в amid_ai_qa.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Models\OneCSetting;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'amid_ai_qa') {
    fwrite(STDERR, 'Отказ: приложение подключено к «'.DB::connection()->getDatabaseName()."», а не к amid_ai_qa.\n");
    exit(1);
}

$creds = parse_ini_file(__DIR__.'/../storage/app/qa/_creds.env') ?: [];

$people = [
    ['qa-admin@example.test', 'QA Admin', 'admin'],
    ['qa-client@example.test', 'QA Client', 'client'],
    ['qa-client2@example.test', 'QA Client Two', 'client'],
    ['qa-marketer@example.test', 'QA Marketer', 'marketer'],
    ['qa-finance@example.test', 'QA Finance', 'financial-analyst'],
    ['qa-category@example.test', 'QA Category', 'category-manager'],
];

foreach ($people as [$email, $name, $role]) {
    $user = User::query()->firstOrNew(['email' => $email]);
    $user->name = $name;
    $user->password = 'QaPassw0rd!2026';
    $user->email_verified_at = now();
    $user->save();
    $user->syncRoles([$role]);
}

OneCSetting::query()->update(['is_active' => false]);

OneCSetting::query()->create([
    'base_url' => 'http://127.0.0.1:9/qa-no-http',
    'odata_url' => 'http://127.0.0.1:9/qa-no-odata',
    'username' => 'qa',
    'password' => '',
    'test_path' => '',
    'test_method' => 'GET',
    'verify_ssl' => true,
    'departments_endpoint' => 'Catalog_Departments',
    'stock_endpoint' => 'Register_StockBalances',
    'sales_endpoint' => 'Document_SalesLines',
    'documents_endpoint' => 'Document_Invoices',
    'employees_endpoint' => 'Catalog_Employees',
    'sql_driver' => 'mysql',
    'currency' => 'RUB',
    'mysql_host' => $creds['QA_DB_HOST'],
    'mysql_port' => (int) $creds['QA_DB_PORT'],
    'mysql_database' => $creds['QA_DW_SCHEMA'],
    'mysql_username' => $creds['QA_DW_READER_USER'],
    'mysql_password' => $creds['QA_DW_READER_PASSWORD'],
    'is_active' => true,
]);

echo 'Пользователей: '.User::count().'; активное подключение: '.OneCSetting::getActive()?->mysql_database."\n";
