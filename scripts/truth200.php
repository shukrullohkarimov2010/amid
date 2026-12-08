<?php

/**
 * Эталон для сверки ответов из sweep200 — отдельными запросами в витрину.
 * Дополняет truth100 и truth120: здесь только новые вопросы набора.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\Data\ClickHouseService;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$ch = app(ClickHouseService::class);

$d7 = "date >= toDate('2026-08-07') AND date <= toDate('2026-08-13')";
$d30 = "date >= toDate('2026-07-15') AND date <= toDate('2026-08-13')";
$d90 = "date >= toDate('2026-05-16') AND date <= toDate('2026-08-13')";

$queries = [
    'выручка за 7 дней' => "SELECT round(sum(revenue),2) AS rev, uniqExact(document_id) AS checks FROM analytics.sales WHERE {$d7}",
    'себестоимость за 90 дней' => "SELECT round(sum(cost),2) AS cst FROM analytics.sales WHERE {$d90}",
    'самый дешёвый товар' => 'SELECT name, price FROM analytics.nomenclature WHERE is_active = 1 ORDER BY price ASC LIMIT 3',
    'лимонад в остатках' => "SELECT round(sum(quantity),2) AS qty, uniqExact(sku) AS skus FROM analytics.stock WHERE match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])лимонад[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'позиции с нулём на складах' => 'SELECT count() AS rows, uniqExact(sku) AS skus FROM analytics.stock WHERE quantity = 0',
    'клиентов всего' => 'SELECT uniqExact(customer_name) AS clients, count() AS orders FROM analytics.orders',
    'доля отменённых 30д' => "SELECT countIf(status = 'Отменён') AS cancelled, count() AS total, round(100*countIf(status = 'Отменён')/count(),2) AS share FROM analytics.orders WHERE created_at >= toDateTime('2026-07-15 00:00:00')",
    'сборка заказов, часы' => "SELECT status, round(avg(dateDiff('hour', created_at, updated_at)),2) AS avg_hours, quantileExact(0.5)(dateDiff('hour', created_at, updated_at)) AS median_hours FROM analytics.orders WHERE created_at >= toDateTime('2026-07-15 00:00:00') AND updated_at >= created_at GROUP BY status ORDER BY avg_hours DESC LIMIT 3",
    'отдел бакалея и заморозка' => "SELECT round(sum(revenue),2) AS rev FROM analytics.sales WHERE {$d90} AND category IN ('Бакалея','Замороженные продукты','Кондитерские изделия','Чай и кофе','Корма для животных')",
    'хлеб: цена' => "SELECT round(min(price),2) AS lo, round(max(price),2) AS hi, count() AS positions FROM analytics.nomenclature WHERE is_active = 1 AND match(lowerUTF8(name), '(^|[^0-9a-zа-яё])хлеб[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'молоко: продажи по месяцам' => "SELECT toStartOfMonth(date) AS m, round(sum(revenue),2) AS rev FROM analytics.sales WHERE date >= toDate('2026-03-01') AND match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])молок[a-zа-яё]{0,2}($|[^0-9a-zа-яё])') GROUP BY m ORDER BY m",
    'изменение выручки месяц к месяцу' => "SELECT round(sum(if(date >= toDate('2026-08-01'), revenue, 0)),2) AS aug, round(sum(if(date >= toDate('2026-07-19') AND date < toDate('2026-08-01'), revenue, 0)),2) AS prev FROM analytics.sales WHERE date >= toDate('2026-07-19') AND date <= toDate('2026-08-13')",
    'торт сладкий мир' => "SELECT product_name, round(sum(revenue),2) AS rev, round(sum(quantity)) AS qty FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'сладкий мир') > 0 GROUP BY product_name ORDER BY rev DESC LIMIT 3",
    'пиво хмельной двор' => "SELECT product_name, round(sum(revenue),2) AS rev FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'хмельной двор') > 0 GROUP BY product_name ORDER BY rev DESC LIMIT 3",
    'чеков в день, 30д' => "SELECT round(uniqExact(document_id)/count(DISTINCT date),2) AS per_day FROM analytics.sales WHERE {$d30}",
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

    foreach (array_slice($rows, 0, 8) as $row) {
        echo '   '.json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
    }
}

file_put_contents(
    __DIR__.'/../storage/logs/truth200.json',
    json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
);
