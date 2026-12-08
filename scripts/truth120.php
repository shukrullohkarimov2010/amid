<?php

/**
 * Эталон для сверки ответов из sweep120 — отдельными запросами в витрину,
 * а не теми инструментами, которыми отвечал агент.
 *
 * Дополняет truth100: здесь только то, чего в прошлом наборе не было.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\Data\ClickHouseService;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$ch = app(ClickHouseService::class);

$aug = "date >= toDate('2026-08-01') AND date <= toDate('2026-08-13')";
$d30 = "date >= toDate('2026-07-15') AND date <= toDate('2026-08-13')";
$d90 = "date >= toDate('2026-05-16') AND date <= toDate('2026-08-13')";

$queries = [
    'топ категорий по марже, авг1-13' => "SELECT category, round(sum(margin),2) AS mrg FROM analytics.sales WHERE {$aug} GROUP BY category ORDER BY mrg DESC LIMIT 5",
    'выручка по годам' => 'SELECT toYear(date) AS y, round(sum(revenue),2) AS rev FROM analytics.sales GROUP BY y ORDER BY rev DESC',
    'единиц на складах' => 'SELECT round(sum(quantity),2) AS qty, uniqExact(sku) AS skus FROM analytics.stock',
    'артикулов в номенклатуре' => 'SELECT count() AS rows, uniqExact(sku) AS skus, countIf(is_active = 1) AS active FROM analytics.nomenclature',
    'чеков за 30 дней' => "SELECT uniqExact(document_id) AS checks FROM analytics.sales WHERE {$d30}",
    'заказов доставлено 30д' => "SELECT count() AS n FROM analytics.orders WHERE created_at >= toDateTime('2026-07-15 00:00:00') AND status = 'Доставлен'",
    'напитки: прибыль 30д' => "SELECT round(sum(margin),2) AS mrg, round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$d30} AND category = 'Напитки безалкогольные'",
    'отдел напитки и табак: sku' => "SELECT uniqExact(sku) AS skus FROM analytics.nomenclature WHERE category IN ('Напитки безалкогольные','Алкогольная продукция','Табачная продукция','Чай и кофе')",
    'йогурт лугово' => "SELECT product_name, round(sum(revenue),2) AS rev, round(sum(quantity)) AS qty FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'лугово') > 0 GROUP BY product_name ORDER BY rev DESC LIMIT 3",
    'майонез житница' => "SELECT product_name, round(sum(revenue),2) AS rev FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'житница') > 0 GROUP BY product_name ORDER BY rev DESC LIMIT 3",
    'виски виноградник в справочнике' => "SELECT sku, name, price FROM analytics.nomenclature WHERE positionCaseInsensitiveUTF8(name,'виски') > 0 AND positionCaseInsensitiveUTF8(name,'виноградник') > 0 ORDER BY sku",
    'арифметика' => 'SELECT round(2350000 * 15 / 100, 2) AS percent_of, round(4500 / 15, 2) AS division',
];

$report = [];

foreach ($queries as $label => $sql) {
    try {
        $rows = $ch->query($sql);
    } catch (Throwable $e) {
        $rows = [['ОШИБКА' => $e->getMessage()]];
    }

    $report[$label] = $rows;

    echo "== {$label}\n";

    foreach (array_slice($rows, 0, 10) as $row) {
        echo '   '.json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
    }
}

file_put_contents(
    __DIR__.'/../storage/logs/truth120.json',
    json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
);
