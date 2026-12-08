<?php

/**
 * Эталон для сверки ответов из sweep100 — отдельными запросами в витрину,
 * а не теми же инструментами, которыми отвечал агент. Инструмент, считающий
 * неверно, подтвердил бы сам себя.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\Data\ClickHouseService;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$ch = app(ClickHouseService::class);

$queries = [
    'горизонт продаж' => 'SELECT min(date) AS c, max(date) AS d, count() AS rows FROM analytics.sales',
    'выручка по месяцам' => 'SELECT toStartOfMonth(date) AS m, round(sum(revenue)) AS revenue, round(sum(margin)) AS margin, uniqExact(document_id) AS checks FROM analytics.sales GROUP BY m ORDER BY m',
    'итог за всё время' => 'SELECT round(sum(revenue)) AS rev, round(sum(cost)) AS cst, round(sum(margin)) AS mrg, round(100*sum(margin)/sum(revenue),2) AS margin_pct, round(100*sum(margin)/sum(cost),2) AS markup_pct, uniqExact(document_id) AS checks, round(sum(revenue)/uniqExact(document_id),2) AS avg_check FROM analytics.sales',
    'категории' => 'SELECT category, round(sum(revenue)) AS rev, round(100*sum(margin)/sum(revenue),2) AS margin_pct FROM analytics.sales GROUP BY category ORDER BY rev DESC',
    'склады' => 'SELECT warehouse, round(sum(revenue)) AS rev, uniqExact(document_id) AS checks, round(sum(revenue)/uniqExact(document_id),2) AS avg_check FROM analytics.sales GROUP BY warehouse ORDER BY rev DESC',
    'дни недели' => 'SELECT toDayOfWeek(date) AS dow, round(sum(revenue)) AS revenue FROM analytics.sales GROUP BY dow ORDER BY dow',
    'справочники' => 'SELECT uniqExact(sku) AS skus, uniqExact(category) AS categories, uniqExact(warehouse) AS warehouses FROM analytics.sales',
    'номенклатура' => 'SELECT count() AS rows, uniqExact(sku) AS skus, uniqExact(category) AS categories FROM analytics.nomenclature',
    'остатки' => 'SELECT count() AS rows, uniqExact(sku) AS skus, uniqExact(warehouse) AS warehouses, round(sum(quantity)) AS qty, round(sum(quantity*price)) AS money FROM analytics.stock',
    'остатки по складам' => 'SELECT warehouse, round(sum(quantity)) AS qty, round(sum(quantity*price)) AS money FROM analytics.stock GROUP BY warehouse ORDER BY qty DESC',
    'заказы' => 'SELECT count() AS rows FROM analytics.orders',
    'заказы по статусам' => 'SELECT status, count() AS n FROM analytics.orders GROUP BY status ORDER BY n DESC',
    'топ по выручке' => 'SELECT product_name, round(sum(revenue)) AS revenue FROM analytics.sales GROUP BY product_name ORDER BY revenue DESC LIMIT 10',
    'топ по количеству' => 'SELECT product_name, round(sum(quantity)) AS qty FROM analytics.sales GROUP BY product_name ORDER BY qty DESC LIMIT 10',
    'молоко в продажах' => "SELECT round(sum(revenue)) AS revenue, round(sum(quantity)) AS qty, uniqExact(document_id) AS checks, uniqExact(sku) AS skus FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'молок') > 0",
    'молоко на складе' => "SELECT round(sum(quantity)) AS qty, uniqExact(sku) AS skus FROM analytics.stock WHERE positionCaseInsensitiveUTF8(product_name,'молок') > 0",
    'напитки' => "SELECT category, round(sum(revenue)) AS rev, round(sum(quantity)) AS qty, round(100*sum(margin)/sum(cost),2) AS markup_pct, round(sum(revenue)/sum(quantity),2) AS avg_price FROM analytics.sales WHERE positionCaseInsensitiveUTF8(category,'напит') > 0 GROUP BY category",
    'самый дорогой в остатках' => 'SELECT product_name, max(price) AS price FROM analytics.stock GROUP BY product_name ORDER BY price DESC LIMIT 5',
    'кока-кола' => "SELECT 'stock' AS src, round(sum(quantity)) AS qty FROM analytics.stock WHERE positionCaseInsensitiveUTF8(product_name,'кока') > 0 OR positionCaseInsensitiveUTF8(product_name,'cola') > 0",
    'лимонад' => "SELECT uniqExact(sku) AS skus, round(sum(revenue)) AS revenue FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'лимонад') > 0",
    'квазар' => "SELECT count() AS rows FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'квазар') > 0",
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

    foreach (array_slice($rows, 0, 15) as $row) {
        echo '   '.json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
    }

    if (count($rows) > 15) {
        echo '   ... всего строк: '.count($rows)."\n";
    }
}

file_put_contents(
    __DIR__.'/../storage/logs/truth100.json',
    json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
);
