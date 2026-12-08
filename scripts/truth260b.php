<?php

/** Дополнительная сверка спорных ответов sweep260 (то, что не вошло в truth260). */
require __DIR__.'/../vendor/autoload.php';
use App\Services\Data\ClickHouseService;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$ch = app(ClickHouseService::class);
$last = '2026-09-28';
$sept = "date >= toDate('2026-09-01') AND date <= toDate('{$last}')";
$d90 = "date >= toDate('2026-07-01') AND date <= toDate('{$last}')";
$d30 = "date > toDate('{$last}') - 30 AND date <= toDate('{$last}')";
$q = [
    'магазины: названия (Подольск, Север, Юг, Луна)' => "SELECT DISTINCT warehouse FROM analytics.sales WHERE positionCaseInsensitiveUTF8(warehouse,'Подольск')>0 OR positionCaseInsensitiveUTF8(warehouse,'Север')>0 OR positionCaseInsensitiveUTF8(warehouse,'Юг')>0 OR positionCaseInsensitiveUTF8(warehouse,'Луна')>0 ORDER BY warehouse",
    'Подольск: 30 дней' => "SELECT round(sum(quantity),2) q, round(sum(revenue),2) r FROM analytics.sales WHERE {$d30} AND positionCaseInsensitiveUTF8(warehouse,'Подольск')>0",
    'число объектов/магазинов' => "SELECT uniqExact(warehouse) w, uniqExactIf(warehouse, warehouse NOT LIKE 'РЦ%') stores FROM analytics.sales",
    'номенклатура: самый дорогой' => 'SELECT name, price FROM analytics.nomenclature WHERE is_active=1 ORDER BY price DESC LIMIT 3',
    'номенклатура: самый дешёвый' => 'SELECT name, price FROM analytics.nomenclature WHERE is_active=1 ORDER BY price ASC LIMIT 3',
    'молоко: цены номенклатуры' => "SELECT round(min(price),2) lo, round(max(price),2) hi, count() n FROM analytics.nomenclature WHERE is_active=1 AND match(lowerUTF8(name), '(^|[^0-9a-zа-яё])молок[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'хлеб: цены номенклатуры' => "SELECT round(min(price),2) lo, round(max(price),2) hi, count() n FROM analytics.nomenclature WHERE is_active=1 AND match(lowerUTF8(name), '(^|[^0-9a-zа-яё])хлеб[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'остаток молока' => "SELECT round(sum(quantity)) q FROM analytics.stock WHERE match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])молок[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'остаток лимонада' => "SELECT round(sum(quantity)) q FROM analytics.stock WHERE match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])лимонад[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'остаток сыра' => "SELECT round(sum(quantity)) q FROM analytics.stock WHERE match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])сыр[a-zа-яё]{0,2}($|[^0-9a-zа-яё])')",
    'остатки: нулевые позиции' => 'SELECT count() rows, uniqExact(sku) skus FROM analytics.stock WHERE quantity <= 0',
    'остаток кока-кола' => "SELECT count() n FROM analytics.stock WHERE positionCaseInsensitiveUTF8(product_name,'кола')>0 AND positionCaseInsensitiveUTF8(product_name,'кока')>0",
    'чеков 28.09' => "SELECT uniqExact(document_id) c FROM analytics.sales WHERE date = toDate('{$last}')",
    'отдел «Свежие продукты» 90д (6 категорий)' => "SELECT groupArray(DISTINCT category) cats FROM analytics.departments WHERE department = 'Свежие продукты'",
    'виноградник: все позиции номенклатуры' => "SELECT count() n, round(min(price),2) lo, round(max(price),2) hi FROM analytics.nomenclature WHERE positionCaseInsensitiveUTF8(name,'виноградник')>0",
    'виски виноградник: продажи 12 мес.' => "SELECT product_name, round(sum(revenue),2) r FROM analytics.sales WHERE positionCaseInsensitiveUTF8(product_name,'виски')>0 AND positionCaseInsensitiveUTF8(product_name,'виноградник')>0 GROUP BY product_name ORDER BY r DESC LIMIT 5",
    'выручка предыдущие 28 дней (4–31 авг)' => "SELECT round(sum(revenue),2) r FROM analytics.sales WHERE date >= toDate('2026-08-04') AND date <= toDate('2026-08-31')",
    'выручка 1–28 сентября vs 1–28 августа' => "SELECT round(sumIf(revenue, date>=toDate('2026-09-01')),2) sep, round(sumIf(revenue, date<toDate('2026-09-01')),2) aug FROM analytics.sales WHERE (date>=toDate('2026-09-01') AND date<=toDate('2026-09-28')) OR (date>=toDate('2026-08-01') AND date<=toDate('2026-08-28'))",
    'выручка 14 дней' => "SELECT round(sum(revenue),2) r FROM analytics.sales WHERE date > toDate('{$last}') - 14",
    'бакалея и заморозка: Sept' => "SELECT round(sum(revenue),2) r FROM analytics.sales WHERE {$sept} AND category IN ('Бакалея','Замороженные продукты','Кондитерские изделия','Чай и кофе','Корма для животных')",
    'число категорий' => 'SELECT uniqExact(category) c FROM analytics.sales',
    'ABC: 80% выручки за 90 дней (число позиций)' => "SELECT countIf(cum <= 0.8) n_to_80, count() total, round(max(tot)) revenue FROM (SELECT product_name, r, sum(r) OVER (ORDER BY r DESC) / (SELECT sum(revenue) FROM analytics.sales WHERE {$d90}) cum, (SELECT sum(revenue) FROM analytics.sales WHERE {$d90}) tot FROM (SELECT product_name, sum(revenue) r FROM analytics.sales WHERE {$d90} GROUP BY product_name))",
    'сентябрь: средний чек за 30 дн (сумма/чеки)' => "SELECT round(sum(revenue)/uniqExact(document_id),2) a, uniqExact(document_id) c FROM analytics.sales WHERE {$d30}",
    'чеков в день за 30 дн' => "SELECT round(uniqExact(document_id)/uniqExact(date),2) a FROM analytics.sales WHERE {$d30}",
    'заказы: максимум даты' => 'SELECT toString(max(created_at)) mx, count() n FROM analytics.orders',
    'выходные: сб и вс отдельно' => "SELECT toDayOfWeek(date) dow, round(sum(revenue),2) r FROM analytics.sales WHERE {$sept} AND toDayOfWeek(date) IN (6,7) GROUP BY dow ORDER BY dow",
    'пиво: остатки по складам топ-3' => "SELECT warehouse, round(sum(quantity)) q FROM analytics.stock WHERE match(lowerUTF8(product_name), '(^|[^0-9a-zа-яё])пив[a-zа-яё]{0,2}($|[^0-9a-zа-яё])') GROUP BY warehouse ORDER BY q DESC LIMIT 3",
    'залежавшиеся магазины: остаток нулевых продаж 90д (сумма)' => 'SELECT 1 x',
];
$out = [];
foreach ($q as $k => $sql) {
    try {
        $out[$k] = $ch->query($sql);
    } catch (Throwable $e) {
        $out[$k] = 'ОШИБКА: '.mb_substr($e->getMessage(), 0, 160);
    }
}
file_put_contents(__DIR__.'/../storage/logs/truth260b.json', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
foreach ($out as $k => $v) {
    echo "== $k: ", mb_substr(json_encode($v, JSON_UNESCAPED_UNICODE), 0, 330), "\n";
}
