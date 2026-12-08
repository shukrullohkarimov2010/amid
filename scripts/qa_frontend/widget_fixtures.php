<?php

// Генерация панелей виджетов реальным WidgetBuilder.
// Источник: MySQL-схема тестовых данных Агента A (distributor_warehouse_test, учётка только чтения) + синтетические крайние случаи.
// Пишет fixtures.json: [{id, title, tools, widgets, expect}] — expect считается НЕЗАВИСИМЫМ SQL.
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
chdir($root);
$app = require_once $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\DTO\ToolCall;
use App\Services\Charts\WidgetBuilder;
use Illuminate\Contracts\Console\Kernel;

$env = [];
foreach (file($root.'/storage/app/qa/_creds.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
    if ($l[0] === '#') {
        continue;
    }
    [$k, $v] = explode('=', $l, 2);
    $env[$k] = $v;
}
$pdo = new PDO("mysql:host={$env['QA_DB_HOST']};port={$env['QA_DB_PORT']};dbname={$env['QA_DW_SCHEMA']};charset=utf8mb4", $env['QA_DW_READER_USER'], $env['QA_DW_READER_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$q = fn (string $sql): array => $pdo->query($sql)->fetchAll();
$num = fn (array $rows, array $cols): array => array_map(function ($r) use ($cols) {
    foreach ($cols as $c) {
        $r[$c] = (float) $r[$c];
    }

return $r;
}, $rows);

$out = [];
$add = function (string $id, string $title, string $tool, array $rows, array $extra = [], ?string $question = null, array $expect = []) use (&$out) {
    $call = new ToolCall('t_'.$id, $tool, [], ['success' => true, 'data' => ['rows' => $rows] + $extra]);
    $widgets = (new WidgetBuilder)->build([$call], $question);
    $out[] = ['id' => $id, 'title' => $title, 'tool' => $tool, 'rows' => $rows, 'extra' => $extra, 'widgets' => $widgets, 'expect' => $expect];
};

// R1 выручка по категориям (аналог «сотрудники по отделам»)
$rows = $num($q('SELECT Category AS department, ROUND(SUM(Amount),2) AS revenue, ROUND(SUM(Amount-Cost),2) AS profit FROM Document_SalesLines GROUP BY Category ORDER BY revenue DESC'), ['revenue', 'profit']);
$add('R01', 'Выручка и прибыль по категориям (18)', 'get_sales', $rows, [], 'выручка по категориям', ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R2 выручка по магазинам
$rows = $num($q('SELECT Warehouse AS warehouse, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines GROUP BY Warehouse ORDER BY revenue DESC'), ['revenue']);
$add('R02', 'Выручка по магазинам (36)', 'get_sales', $rows, [], 'выручка по магазинам', ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R3 динамика по дням
$rows = $num($q('SELECT DATE(Period) AS date, ROUND(SUM(Amount),2) AS revenue, ROUND(SUM(Amount-Cost),2) AS profit FROM Document_SalesLines GROUP BY DATE(Period) ORDER BY date'), ['revenue', 'profit']);
$add('R03', 'Динамика выручки по дням (60)', 'get_sales', $rows, [], 'динамика выручки по дням', ['sum_revenue' => array_sum(array_column($rows, 'revenue')), 'n' => count($rows)]);

// R4 по месяцам (3 точки)
$rows = $num($q("SELECT DATE_FORMAT(Period,'%Y-%m') AS month, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines GROUP BY 1 ORDER BY 1"), ['revenue']);
$add('R04', 'Динамика по месяцам (3 точки)', 'get_sales', $rows, [], 'динамика по месяцам', ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R5 топ-10 товаров
$rows = $num($q('SELECT Code AS sku, Description AS name, ROUND(SUM(Amount),2) AS revenue, ROUND(SUM(Quantity),3) AS quantity FROM Document_SalesLines GROUP BY Code, Description ORDER BY revenue DESC LIMIT 10'), ['revenue', 'quantity']);
$add('R05', 'Топ-10 товаров по выручке', 'get_top_products', $rows, [], 'топ 10 товаров', ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R6 остатки по складам
$rows = $num($q('SELECT Warehouse AS warehouse, ROUND(SUM(Quantity),3) AS total_stock FROM Register_StockBalances GROUP BY Warehouse ORDER BY total_stock DESC'), ['total_stock']);
$add('R06', 'Остатки по складам', 'get_inventory', $rows, [], 'остатки по складам', ['sum_stock' => array_sum(array_column($rows, 'total_stock'))]);

// R7 две категории (пирог/кольцо)
$rows = $num($q('SELECT Category AS department, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines GROUP BY Category ORDER BY revenue DESC LIMIT 2'), ['revenue']);
$add('R07', 'Две категории (доли)', 'get_sales', $rows, [], null, ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R8 пять категорий (кольцо)
$rows = $num($q('SELECT Category AS department, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines GROUP BY Category ORDER BY revenue DESC LIMIT 5'), ['revenue']);
$add('R08', 'Пять категорий (кольцо)', 'get_sales', $rows, [], null, ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R9 категории: выручка + количество + прибыль (несколько показателей, разные шкалы)
$rows = $num($q('SELECT Category AS department, ROUND(SUM(Amount),2) AS revenue, ROUND(SUM(Quantity),3) AS quantity, ROUND(SUM(Amount-Cost),2) AS profit FROM Document_SalesLines GROUP BY Category ORDER BY revenue DESC LIMIT 8'), ['revenue', 'quantity', 'profit']);
$add('R09', 'Категории: выручка/количество/прибыль', 'get_sales', $rows, [], 'подробно разбери выручку по категориям', ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R10 одна строка
$rows = $num($q('SELECT Category AS department, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines GROUP BY Category ORDER BY revenue DESC LIMIT 1'), ['revenue']);
$add('R10', 'Одна строка (не график, а число)', 'get_sales', $rows, [], null, []);

// R11 пустой результат
$add('R11', 'Пустой результат (данных нет)', 'get_sales', [], [], 'выручка по отделам в 2019 году', []);

// R12 все нули
$add('R12', 'Все значения нулевые', 'get_sales', [['department' => 'Молочка', 'revenue' => 0.0], ['department' => 'Хлеб', 'revenue' => 0.0], ['department' => 'Овощи', 'revenue' => 0.0]], [], null, ['sum_revenue' => 0]);

// R13 огромные числа
$add('R13', 'Огромные значения (1.2e12)', 'get_sales', [['department' => 'A', 'revenue' => 1.2e12], ['department' => 'B', 'revenue' => 8.5e11], ['department' => 'C', 'revenue' => 3.1e9]], [], null, ['sum_revenue' => 1.2e12 + 8.5e11 + 3.1e9]);

// R14 отрицательные (возвраты)
$add('R14', 'Отрицательные значения (возвраты)', 'get_sales', [['department' => 'A', 'revenue' => 5000.0, 'profit' => -300.0], ['department' => 'B', 'revenue' => -1200.5, 'profit' => -1200.5], ['department' => 'C', 'revenue' => 900.0, 'profit' => 100.0]], [], null, []);

// R15 NULL-значение показателя
$add('R15', 'NULL в показателе (нет данных за день)', 'get_sales', [['date' => '2026-11-01', 'revenue' => 100.0], ['date' => '2026-11-02', 'revenue' => null], ['date' => '2026-11-03', 'revenue' => 150.0]], [], null, []);

// R16 XSS в названиях из «данных»
$evil = '<img src=x onerror="window.__xss=1">';
$add('R16', 'XSS в подписях/названиях из данных', 'get_sales', [['department' => $evil, 'revenue' => 300.0], ['department' => '"><script>window.__xss=2</script>', 'revenue' => 200.0], ['department' => "'; alert(3);//", 'revenue' => 100.0]], [], null, []);

// R17 длинные подписи и таджикский текст
$add('R17', 'Длинные подписи, таджикский текст', 'get_sales', [
    ['department' => 'Маҳсулоти ширинӣ ва қаннодӣ барои кӯдакон ва ҷавонон — ғизои ҳаррӯза', 'revenue' => 1234.5],
    ['department' => 'Нон ва маҳсулоти орд (ҳамаи навъҳо) • Хлеб и мучные изделия высшего сорта очень длинное название категории товара', 'revenue' => 987.1],
    ['department' => 'Қаҳва ва чой', 'revenue' => 400.0], ], [], null, []);

// R18 200 строк
$rows = [];
mt_srand(5);
for ($i = 1; $i <= 200; $i++) {
    $rows[] = ['sku' => sprintf('SKU-%03d', $i), 'revenue' => round(mt_rand(1000, 900000) / 7, 2)];
}
$add('R18', '200 строк (синтетика, seed 5)', 'get_top_products', $rows, [], null, ['sum_revenue' => array_sum(array_column($rows, 'revenue'))]);

// R19 несколько месяцев с пропуском
$add('R19', 'Ряд по месяцам с пропуском', 'get_sales', [['month' => '2026-01', 'revenue' => 100.0], ['month' => '2026-02', 'revenue' => 120.0], ['month' => '2026-04', 'revenue' => 90.0], ['month' => '2026-05', 'revenue' => 130.0]], [], null, []);

// R20 дроби/малые значения
$add('R20', 'Малые дробные значения', 'get_sales', [['department' => 'A', 'revenue' => 0.004], ['department' => 'B', 'revenue' => 0.0031], ['department' => 'C', 'revenue' => 0.0001]], [], null, []);

// R21 сравнение периодов (форма результата — без rows)
$cmp = new ToolCall('t_cmp', 'compare_periods', [], ['success' => true, 'data' => [
    'comparison' => true,
]]);
// форма сравнения берётся из тестов InsightWidgets — проверяем отдельно в Pest.

file_put_contents(__DIR__.'/fixtures.json', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR));
foreach ($out as $o) {
    printf("%s %-48s widgets=%d types=%s\n", $o['id'], $o['title'], count($o['widgets']), implode(',', array_column($o['widgets'], 'type')));
}
echo 'json_last_error: ', json_last_error_msg(), "\n";
