<?php

/**
 * Эталон для сверки sweep260: отдельные запросы в витрину, независимо от
 * инструментов агента. Даты считаются от последней даты в данных, а не
 * зашиты, — витрина обновляется, и зашитые даты устаревают (так и вышло
 * с truth200, который держится за 13 августа).
 *
 * Результат: storage/logs/truth260.json
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\Data\ClickHouseService;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$ch = app(ClickHouseService::class);

$last = $ch->query('SELECT toString(max(date)) AS d FROM analytics.sales')[0]['d'];
$first = $ch->query('SELECT toString(min(date)) AS d FROM analytics.sales')[0]['d'];

$sept = "date >= toDate('2026-09-01') AND date <= toDate('{$last}')";
$aug = "date >= toDate('2026-08-01') AND date <= toDate('2026-08-31')";
$q3 = "date >= toDate('2026-07-01') AND date <= toDate('{$last}')";
$d7 = "date > toDate('{$last}') - 7 AND date <= toDate('{$last}')";
$d14 = "date > toDate('{$last}') - 14 AND date <= toDate('{$last}')";
$d30 = "date > toDate('{$last}') - 30 AND date <= toDate('{$last}')";
$d90 = "date > toDate('{$last}') - 90 AND date <= toDate('{$last}')";

$queries = [
    'границы данных' => 'SELECT toString(min(date)) AS first_day, toString(max(date)) AS last_day, uniqExact(date) AS days FROM analytics.sales',
    'магазины (склады)' => 'SELECT warehouse, round(sum(revenue),2) AS rev FROM analytics.sales GROUP BY warehouse ORDER BY rev DESC',
    'выручка: сентябрь' => "SELECT round(sum(revenue),2) AS rev, round(sum(revenue-cost),2) AS margin, uniqExact(document_id) AS checks, round(sum(revenue)/uniqExact(document_id),2) AS avg_check FROM analytics.sales WHERE {$sept}",
    'выручка: август' => "SELECT round(sum(revenue),2) AS rev, round(sum(revenue-cost),2) AS margin FROM analytics.sales WHERE {$aug}",
    'выручка: 1-15 сентября' => "SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE date >= toDate('2026-09-01') AND date <= toDate('2026-09-15')",
    'выручка: Q3' => "SELECT round(sum(revenue),2) AS rev, round(sum(revenue-cost),2) AS margin FROM analytics.sales WHERE {$q3}",
    'выручка: последние 7' => "SELECT round(sum(revenue),2) AS rev, uniqExact(document_id) AS checks FROM analytics.sales WHERE {$d7}",
    'выручка: последние 14' => "SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$d14}",
    'выручка: последние 30' => "SELECT round(sum(revenue),2) AS rev, round(sum(revenue-cost),2) AS margin FROM analytics.sales WHERE {$d30}",
    'выручка: последние 90' => "SELECT round(sum(revenue),2) AS rev, round(sum(revenue-cost),2) AS margin, round(sum(cost),2) AS cost FROM analytics.sales WHERE {$d90}",
    'выручка: последний день данных' => 'SELECT toString(max(date)) AS day, round(sumIf(revenue, date = (SELECT max(date) FROM analytics.sales)),2) AS rev FROM analytics.sales',
    'выручка: 2025' => 'SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE toYear(date) = 2025',
    'выручка: декабрь 2025' => "SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE date >= toDate('2025-12-01') AND date <= toDate('2025-12-31')",
    'выручка: сентябрь 2025' => "SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE date >= toDate('2025-09-01') AND date <= toDate('2025-09-30')",
    'выручка: выходные сентября' => "SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$sept} AND toDayOfWeek(date) IN (6,7)",
    'выручка: 2031' => 'SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE toYear(date) = 2031',
    'категории: сентябрь' => "SELECT category, round(sum(revenue),2) AS rev, round(100*sum(revenue)/(SELECT sum(revenue) FROM analytics.sales WHERE {$sept}),2) AS share, round(sum(revenue-cost),2) AS margin FROM analytics.sales WHERE {$sept} GROUP BY category ORDER BY rev DESC",
    'категории: Q3 гигиена' => "SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$q3} AND category = 'Гигиена и красота'",
    'магазины: сентябрь' => "SELECT warehouse, round(sum(revenue),2) AS rev, uniqExact(document_id) AS checks, round(sum(revenue)/uniqExact(document_id),2) AS avg_check, round(100*sum(revenue-cost)/sum(revenue),2) AS margin_pct FROM analytics.sales WHERE {$sept} GROUP BY warehouse ORDER BY rev DESC",
    'магазины: Q3 Юг' => "SELECT warehouse, round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$q3} AND positionCaseInsensitiveUTF8(warehouse,'Юг') > 0 GROUP BY warehouse",
    'топ 10 товаров: сентябрь по выручке' => "SELECT product_name, round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$sept} GROUP BY product_name ORDER BY rev DESC LIMIT 10",
    'топ товар за год по количеству' => "SELECT product_name, round(sum(quantity)) AS qty FROM analytics.sales WHERE date > toDate('{$last}') - 365 GROUP BY product_name ORDER BY qty DESC LIMIT 3",
    'самая маржинальная позиция (последние 30)' => "SELECT product_name, round(sum(revenue-cost),2) AS margin FROM analytics.sales WHERE {$d30} GROUP BY product_name ORDER BY margin DESC LIMIT 3",
    'йогурт лугово: 30 дней' => "SELECT round(sum(quantity)) AS qty, round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$d30} AND positionCaseInsensitiveUTF8(product_name,'лугово') > 0 AND positionCaseInsensitiveUTF8(product_name,'йогурт') > 0",
    'сыр: 30 дней, штук' => "SELECT round(sum(quantity)) AS qty FROM analytics.sales WHERE {$d30} AND match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])сыр[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'виски виноградник: цена' => "SELECT name, price FROM analytics.nomenclature WHERE positionCaseInsensitiveUTF8(name,'виноградник') > 0 AND positionCaseInsensitiveUTF8(name,'виски') > 0",
    'самая маленькая категория: сентябрь' => "SELECT category, round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$sept} GROUP BY category ORDER BY rev ASC LIMIT 3",
    'бакалея: маржа, 30 дней' => "SELECT round(sum(revenue-cost),2) AS margin, round(100*sum(revenue-cost)/sum(revenue),2) AS pct FROM analytics.sales WHERE {$d30} AND category = 'Бакалея'",
    'остатки: общая стоимость' => 'SELECT round(sum(quantity),0) AS units, uniqExact(sku) AS skus FROM analytics.stock',
    'остатки: позиций меньше 10' => 'SELECT count() AS rows, uniqExact(sku) AS skus FROM analytics.stock WHERE quantity < 10',
    'остатки: пиво' => "SELECT round(sum(quantity)) AS qty FROM analytics.stock WHERE match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])пив[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'остатки: склад с наибольшим' => 'SELECT warehouse, round(sum(quantity)) AS units FROM analytics.stock GROUP BY warehouse ORDER BY units DESC LIMIT 3',
    'заказы: сентябрь' => "SELECT count() AS orders, round(avg(total_amount),2) AS avg_amount, round(sum(total_amount),2) AS total FROM analytics.orders WHERE created_at >= toDateTime('2026-09-01 00:00:00')",
    'заказы: статусы' => 'SELECT status, count() AS n FROM analytics.orders GROUP BY status ORDER BY n DESC',
    'заказы: доля доставленных' => "SELECT round(100*countIf(status = 'Доставлен')/count(),2) AS share, count() AS total FROM analytics.orders",
    'заказы: топ клиентов' => 'SELECT customer_name, round(sum(total_amount),2) AS total FROM analytics.orders GROUP BY customer_name ORDER BY total DESC LIMIT 5',
    'заказы: новых' => "SELECT count() AS n FROM analytics.orders WHERE status = 'Новый'",
    'изменение: сентябрь против августа по категориям' => "SELECT category, round(sumIf(revenue, {$sept}),2) AS sept, round(sumIf(revenue, {$aug}),2) AS aug FROM analytics.sales WHERE date >= toDate('2026-08-01') GROUP BY category ORDER BY sept DESC LIMIT 6",
];

$report = ['last_day' => $last, 'first_day' => $first];

foreach ($queries as $label => $sql) {
    try {
        $report[$label] = $ch->query($sql);
    } catch (Throwable $e) {
        $report[$label] = ['ОШИБКА' => $e->getMessage()];
    }
}

file_put_contents(
    __DIR__.'/../storage/logs/truth260.json',
    json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
);

echo 'Готово: '.count($queries)." запросов, последний день {$last}\n";
