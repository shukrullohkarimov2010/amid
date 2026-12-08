<?php

/**
 * QA: что планировщик вопросов построит для каждого вопроса — БЕЗ ClickHouse и БЕЗ LLM.
 *
 *   . scripts/qa_env.sh && php scripts/qa_plan_probe.php файл_с_вопросами.txt > план.jsonl
 *
 * Справочники (номенклатура, магазины) берутся из MySQL-схемы distributor_warehouse_test под учёткой
 * только на чтение и подаются в планировщик вместо витрины. «Сегодня» зафиксировано 2026-11-16.
 * Вторая колонка файла (через « || ») — предыдущий вопрос диалога, если нужен контекст.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;

require_once __DIR__.'/../tests/Support/FakeAssortment.php';
require_once __DIR__.'/../tests/Support/FakeDepartments.php';
require_once __DIR__.'/../tests/Support/FakeStores.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

Carbon::setTestNow('2026-11-16 12:00:00');

$creds = parse_ini_file(__DIR__.'/../storage/app/qa/_creds.env');
$pdo = new PDO(
    "mysql:host={$creds['QA_DB_HOST']};port={$creds['QA_DB_PORT']};dbname={$creds['QA_DW_SCHEMA']};charset=utf8mb4",
    $creds['QA_DW_READER_USER'],
    $creds['QA_DW_READER_PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$products = $pdo->query('SELECT Code, Description, Category FROM Catalog_Nomenclature WHERE IsFolder = 0')->fetchAll(PDO::FETCH_ASSOC);
$stores = $pdo->query('SELECT Description, City, Format, IsDistributionCenter FROM Catalog_Stores')->fetchAll(PDO::FETCH_ASSOC);

$names = array_column($products, 'Description');
$skus = array_column($products, 'Code');
$categories = array_values(array_unique(array_column($products, 'Category')));

$votes = [];

foreach ($products as $p) {
    $stem = mb_strtolower(mb_substr(preg_split('/\s+/u', trim($p['Description']))[0], 0, 6));
    $votes[$stem][$p['Category']] = ($votes[$stem][$p['Category']] ?? 0) + 1;
}

$categoryOfStem = [];

foreach ($votes as $stem => $byCategory) {
    arsort($byCategory);
    $categoryOfStem[$stem] = (string) array_key_first($byCategory);
}

$warehouses = array_column($stores, 'Description');
$assortment = new FakeAssortment(names: $names, categories: $categories, skus: $skus, categoryOfStem: $categoryOfStem, warehouses: $warehouses);
$directory = new FakeStores(array_map(static fn (array $s): array => [
    'name' => $s['Description'], 'city' => $s['City'], 'format' => $s['Format'], 'is_distribution_center' => (bool) $s['IsDistributionCenter'],
], $stores));

$planner = new QueryPlanner(
    new IntentClassifier,
    new SubjectResolver($assortment),
    new AnalyticsSchema,
    new PeriodResolver,
    new FakeDepartments,
    warehouses: new WarehouseResolver($assortment, $directory),
    martIsTheSource: static fn (): bool => true,
);

foreach (file($argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$question, $previous] = array_pad(explode(' || ', $line, 2), 2, null);
    $missing = $planner->missingEntity($question);
    $plans = $planner->planAll($question, null, $previous);

    echo json_encode([
        'question' => $question,
        'previous' => $previous,
        'missing_entity' => $missing,
        'plans' => array_map(static fn ($p): array => ['tool' => $p->tool, 'arguments' => $p->arguments], $plans),
    ], JSON_UNESCAPED_UNICODE), "\n";
}
