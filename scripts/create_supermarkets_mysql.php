<?php

/**
 * Большая обменная база «1С» в MySQL: сеть из 40 супермаркетов и двух РЦ.
 *
 * База создаётся в том формате, который читает `etl:mysql-to-clickhouse`
 * (config/one-c-exchange.php): справочник номенклатуры, регистр остатков и
 * построчные продажи. Сверх этого лежат справочники подразделений и магазинов
 * (город, формат, площадь) — их выгрузка не читает, но человеку, который
 * открыл базу в SQLyog, без них не разобраться, что за склад «S17».
 *
 * Данные вычисляются из seed: тот же запуск даёт ту же базу до копейки.
 * Существующие базы (amid-ai, one_c_probe) скрипт не трогает и не пересоздаёт
 * ничего, что уже есть под этим именем, без явного --fresh.
 *
 * Запуск: php scripts/create_supermarkets_mysql.php [--stores=40] [--days=365]
 *         [--skus=9000] [--lines=650] [--db=one_c_supermarkets] [--seed=20260929] [--fresh]
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\TestData\StoreCatalogData;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$options = ['stores' => 40, 'days' => 365, 'skus' => 9000, 'lines' => 650, 'db' => 'one_c_supermarkets', 'seed' => 20260929, 'fresh' => false];

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--fresh') {
        $options['fresh'] = true;

        continue;
    }

    if (preg_match('/^--(\w+)=(.+)$/', $argument, $m) === 1 && array_key_exists($m[1], $options)) {
        $options[$m[1]] = is_int($options[$m[1]]) ? (int) $m[2] : $m[2];
    }
}

if (preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $options['db']) !== 1) {
    fwrite(STDERR, "Имя базы допускает только буквы, цифры и подчёркивание.\n");
    exit(1);
}

$database = (string) $options['db'];
$storeCount = max(36, (int) $options['stores']);
$days = max(30, (int) $options['days']);
$skuTarget = max(500, (int) $options['skus']);
$baseLines = max(50, (int) $options['lines']);
$seed = (int) $options['seed'];

$connection = config('database.connections.mysql');
$host = (string) $connection['host'];
$port = (int) $connection['port'];

$pdo = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    (string) $connection['username'],
    (string) $connection['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_LOCAL_INFILE => false],
);

$exists = (int) $pdo->query('SELECT count(*) FROM information_schema.schemata WHERE schema_name = '.$pdo->quote($database))->fetchColumn() > 0;

if ($exists && ! $options['fresh']) {
    fwrite(STDERR, "База «{$database}» уже есть. Добавьте --fresh, чтобы пересоздать именно её.\n");
    exit(1);
}

if (in_array($database, ['amid-ai', 'one_c_probe', 'mysql', 'sys', 'information_schema', 'performance_schema'], true)) {
    fwrite(STDERR, "Базу «{$database}» пересоздавать нельзя.\n");
    exit(1);
}

mt_srand($seed);

$started = microtime(true);
$log = static function (string $message) use ($started): void {
    printf("[%6.1f c] %s\n", microtime(true) - $started, $message);
};

// --- Магазины ---------------------------------------------------------------

/** город => [вес спроса, часовой пояс не нужен — только масштаб] */
$cities = [
    ['Москва', 1.50], ['Москва', 1.40], ['Москва', 1.30], ['Москва', 1.20], ['Москва', 1.10],
    ['Санкт-Петербург', 1.30], ['Санкт-Петербург', 1.15], ['Санкт-Петербург', 1.00],
    ['Химки', 0.95], ['Подольск', 0.85], ['Мытищи', 0.85], ['Балашиха', 0.80],
    ['Казань', 1.00], ['Казань', 0.85], ['Екатеринбург', 1.00], ['Екатеринбург', 0.85],
    ['Новосибирск', 0.95], ['Новосибирск', 0.80], ['Нижний Новгород', 0.90], ['Самара', 0.85],
    ['Омск', 0.75], ['Челябинск', 0.80], ['Ростов-на-Дону', 0.90], ['Уфа', 0.80],
    ['Красноярск', 0.80], ['Воронеж', 0.75], ['Пермь', 0.75], ['Волгоград', 0.70],
    ['Краснодар', 1.00], ['Краснодар', 0.85], ['Саратов', 0.65], ['Тюмень', 0.80],
    ['Тольятти', 0.65], ['Ижевск', 0.65], ['Барнаул', 0.65], ['Ульяновск', 0.60],
    ['Иркутск', 0.65], ['Хабаровск', 0.70], ['Ярославль', 0.65], ['Владивосток', 0.70],
    ['Махачкала', 0.60], ['Томск', 0.60], ['Оренбург', 0.60], ['Кемерово', 0.60],
];

$formats = [['Гипермаркет', 1.35, [6500, 9000]], ['Супермаркет', 1.0, [2200, 3800]], ['Экспресс', 0.6, [700, 1200]]];
$districts = ['Центральный', 'Северный', 'Южный', 'Восточный', 'Западный', 'Заречный', 'Новый', 'Парковый', 'Речной', 'Октябрьский'];

$stores = [];
$cityUsage = [];

for ($i = 0; $i < $storeCount; $i++) {
    [$city, $cityWeight] = $cities[$i % count($cities)];
    $format = $formats[$i % 5 === 0 ? 0 : ($i % 5 === 4 ? 2 : 1)];
    $cityUsage[$city] = ($cityUsage[$city] ?? 0) + 1;
    $district = $districts[($i * 3 + $cityUsage[$city]) % count($districts)];
    $code = sprintf('S%02d', $i + 1);

    $stores[] = [
        'code' => $code,
        'name' => "{$format[0]} {$city} {$district}",
        'city' => $city,
        'format' => $format[0],
        'area' => mt_rand($format[2][0], $format[2][1]),
        'opened' => date('Y-m-d', strtotime('2014-01-01 +'.mt_rand(0, 3800).' days')),
        'factor' => round($cityWeight * $format[1] * (mt_rand(90, 110) / 100), 4),
        'selling' => true,
    ];
}

// Имена обязаны быть уникальными: склад в регистре опознаётся по имени.
$seen = [];

foreach ($stores as $index => &$store) {
    if (isset($seen[$store['name']])) {
        $store['name'] .= ' '.($seen[$store['name']] + 1);
    }

    $seen[$store['name']] = ($seen[$store['name']] ?? 0) + 1;
}
unset($store);

$stores[] = ['code' => 'DC1', 'name' => 'РЦ Центральный', 'city' => 'Домодедово', 'format' => 'Распределительный центр', 'area' => 42000, 'opened' => '2012-05-01', 'factor' => 0.0, 'selling' => false];
$stores[] = ['code' => 'DC2', 'name' => 'РЦ Сибирский', 'city' => 'Новосибирск', 'format' => 'Распределительный центр', 'area' => 28000, 'opened' => '2016-03-15', 'factor' => 0.0, 'selling' => false];

$sellingStores = array_values(array_filter($stores, static fn (array $s): bool => $s['selling']));

// --- Номенклатура -----------------------------------------------------------

$categories = StoreCatalogData::CATEGORIES;
$shareTotal = array_sum(array_column($categories, 'share'));
$products = [];
$byCategory = [];

foreach ($categories as $categoryIndex => $category) {
    $wanted = max(20, (int) round($skuTarget * $category['share'] / $shareTotal));
    $combos = [];

    foreach ($category['items'] as $item) {
        foreach ($category['brands'] as $brand) {
            foreach ($category['variants'] as $variant) {
                $combos[] = [$item, $brand, $variant];
            }
        }
    }

    // Перемешивание своим генератором: shuffle() у PHP ходит по общему.
    for ($i = count($combos) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$combos[$i], $combos[$j]] = [$combos[$j], $combos[$i]];
    }

    foreach (array_slice($combos, 0, $wanted) as [$item, $brand, $variant]) {
        [$low, $high] = $category['price'];
        $raw = exp(log($low) + (log($high) - log($low)) * (mt_rand(0, 10000) / 10000) ** 1.4);
        $price = max($low, floor($raw) - 0.10);
        $margin = $category['margin'][0] + ($category['margin'][1] - $category['margin'][0]) * (mt_rand(0, 1000) / 1000);
        $number = count($products) + 1;

        $products[] = [
            // Артикул вида MILK-00011, как в основной витрине: категория и номер внутри неё.
            'code' => sprintf('%s-%05d', $category['code'], count($byCategory[$categoryIndex] ?? []) + 1),
            'ref' => sprintf('%08x-0000-4000-8000-%012x', $number, $seed + $number),
            'name' => "{$item} «{$brand}» {$variant}",
            'category' => $category['name'],
            'unit' => $category['unit'],
            'price' => round($price, 2),
            'cost' => round($price * (1 - $margin), 2),
            'category_index' => $categoryIndex,
        ];
        $byCategory[$categoryIndex][] = count($products) - 1;
    }
}

$log(sprintf('Магазинов: %d + 2 РЦ, товаров: %d, категорий: %d', count($sellingStores), count($products), count($categories)));

// --- База и таблицы ---------------------------------------------------------

if ($exists) {
    $pdo->exec("DROP DATABASE `{$database}`");
}

$pdo->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$database}`");

$pdo->exec('CREATE TABLE `Catalog_Nomenclature` (
    `Ref_Key` CHAR(36) NOT NULL PRIMARY KEY,
    `Code` VARCHAR(32) NOT NULL,
    `Description` VARCHAR(255) NOT NULL,
    `Category` VARCHAR(128) NOT NULL,
    `Unit` VARCHAR(16) NOT NULL,
    `Price` DECIMAL(12,2) NOT NULL,
    `IsFolder` TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY `uq_code` (`Code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$pdo->exec('CREATE TABLE `Catalog_Departments` (
    `Ref_Key` CHAR(36) NOT NULL PRIMARY KEY,
    `Code` VARCHAR(32) NOT NULL,
    `Description` VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$pdo->exec('CREATE TABLE `Catalog_Stores` (
    `Ref_Key` CHAR(36) NOT NULL PRIMARY KEY,
    `Code` VARCHAR(16) NOT NULL,
    `Description` VARCHAR(255) NOT NULL,
    `City` VARCHAR(128) NOT NULL,
    `Format` VARCHAR(64) NOT NULL,
    `Area_M2` INT NOT NULL,
    `Opened` DATE NOT NULL,
    `IsDistributionCenter` TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY `uq_store_name` (`Description`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$pdo->exec('CREATE TABLE `Register_StockBalances` (
    `Id` INT AUTO_INCREMENT PRIMARY KEY,
    `Nomenclature_Key` CHAR(36) NOT NULL,
    `Warehouse` VARCHAR(128) NOT NULL,
    `Quantity` DECIMAL(12,3) NOT NULL,
    `Period` DATE NOT NULL,
    KEY `idx_nomenclature` (`Nomenclature_Key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

// Индексы продаж добавляются ПОСЛЕ загрузки: так вставка десятков миллионов
// строк идёт в разы быстрее, чем с живыми вторичными индексами.
$pdo->exec('CREATE TABLE `Document_SalesLines` (
    `Id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `Period` DATE NOT NULL,
    `Code` VARCHAR(32) NOT NULL,
    `Description` VARCHAR(255) NOT NULL,
    `Category` VARCHAR(128) NOT NULL,
    `Warehouse` VARCHAR(128) NOT NULL,
    `Document_Number` VARCHAR(48) NOT NULL,
    `Quantity` DECIMAL(12,3) NOT NULL,
    `Amount` DECIMAL(14,2) NOT NULL,
    `Cost` DECIMAL(14,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$pdo->exec('SET unique_checks = 0, foreign_key_checks = 0');

$insertRows = static function (PDO $pdo, string $table, string $columns, array $tuples): void {
    foreach (array_chunk($tuples, 3000) as $chunk) {
        $pdo->exec("INSERT INTO `{$table}` ({$columns}) VALUES ".implode(',', $chunk));
    }
};

// Справочники.
$tuples = [];

foreach ($products as $p) {
    $tuples[] = sprintf(
        '(%s,%s,%s,%s,%s,%s)',
        $pdo->quote($p['ref']),
        $pdo->quote($p['code']),
        $pdo->quote($p['name']),
        $pdo->quote($p['category']),
        $pdo->quote($p['unit']),
        $p['price'],
    );
}
$insertRows($pdo, 'Catalog_Nomenclature', '`Ref_Key`,`Code`,`Description`,`Category`,`Unit`,`Price`', $tuples);

$tuples = [];

foreach (StoreCatalogData::DEPARTMENTS as $code => $name) {
    $tuples[] = sprintf('(%s,%s,%s)', $pdo->quote(sprintf('%08x-0000-4000-9000-%012x', crc32($code), crc32($name))), $pdo->quote($code), $pdo->quote($name));
}
$insertRows($pdo, 'Catalog_Departments', '`Ref_Key`,`Code`,`Description`', $tuples);

$tuples = [];

foreach ($stores as $s) {
    $tuples[] = sprintf(
        '(%s,%s,%s,%s,%s,%d,%s,%d)',
        $pdo->quote(sprintf('%08x-0000-4000-a000-%012x', crc32($s['code']), crc32($s['name']))),
        $pdo->quote($s['code']),
        $pdo->quote($s['name']),
        $pdo->quote($s['city']),
        $pdo->quote($s['format']),
        $s['area'],
        $pdo->quote($s['opened']),
        $s['selling'] ? 0 : 1,
    );
}
$insertRows($pdo, 'Catalog_Stores', '`Ref_Key`,`Code`,`Description`,`City`,`Format`,`Area_M2`,`Opened`,`IsDistributionCenter`', $tuples);

// --- Продажи ----------------------------------------------------------------

$lastDay = new DateTimeImmutable('yesterday');
$firstDay = $lastDay->modify('-'.($days - 1).' days');

$quotedProduct = [];

foreach ($products as $index => $p) {
    $quotedProduct[$index] = $pdo->quote($p['code']).','.$pdo->quote($p['name']).','.$pdo->quote($p['category']);
}

$quotedWarehouse = [];

foreach ($stores as $s) {
    $quotedWarehouse[$s['code']] = $pdo->quote($s['name']);
}

/** Взвешенный выбор категории по месяцам: сезонность и праздники. */
$monthlyCumulative = [];

for ($month = 1; $month <= 12; $month++) {
    $weights = [];

    foreach ($categories as $index => $category) {
        $season = 1 + $category['amplitude'] * cos(2 * M_PI * ($month - $category['peak_month']) / 12);
        $weights[$index] = $category['share'] * $season;
    }

    $sum = array_sum($weights);
    $running = 0.0;

    foreach ($weights as $index => $weight) {
        $running += $weight / $sum;
        $monthlyCumulative[$month][$index] = $running;
    }
}

$weekdayFactor = [1 => 0.92, 2 => 0.90, 3 => 0.94, 4 => 0.98, 5 => 1.12, 6 => 1.28, 7 => 1.20];
$holidayFactor = ['12-28' => 1.55, '12-29' => 1.7, '12-30' => 1.85, '12-31' => 1.9, '03-07' => 1.25, '02-22' => 1.2, '05-08' => 1.2];

$salesColumns = '`Period`,`Code`,`Description`,`Category`,`Warehouse`,`Document_Number`,`Quantity`,`Amount`,`Cost`';
$totalLines = 0;
$totalRevenue = 0.0;
$storeTotals = array_fill_keys(array_column($sellingStores, 'code'), 0);

// Магазины открывались не одновременно: до открытия строк нет.
$dayCursor = $firstDay;
$dayNumber = 0;

while ($dayCursor <= $lastDay) {
    $dateSql = $pdo->quote($dayCursor->format('Y-m-d'));
    $monthKey = (int) $dayCursor->format('n');
    $dateKey = $dayCursor->format('m-d');
    $cumulative = $monthlyCumulative[$monthKey];
    $dayFactor = ($weekdayFactor[(int) $dayCursor->format('N')]) * ($holidayFactor[$dateKey] ?? 1.0)
        * (1 + 0.12 * ($dayNumber / max(1, $days - 1)));
    $stamp = $dayCursor->format('Ymd');

    $pdo->beginTransaction();
    $buffer = [];

    foreach ($sellingStores as $store) {
        if ($store['opened'] > $dayCursor->format('Y-m-d')) {
            continue;
        }

        $lines = (int) round($baseLines * $store['factor'] * $dayFactor * (mt_rand(88, 112) / 100));
        $warehouse = $quotedWarehouse[$store['code']];
        $receipt = 0;

        while ($lines > 0) {
            $receipt++;
            $size = min($lines, 1 + (int) (mt_rand(0, 100) ** 2 / 1000) + mt_rand(0, 3));
            $lines -= $size;
            $document = $pdo->quote(sprintf('R-%s-%s-%04d', $store['code'], $stamp, $receipt));

            for ($n = 0; $n < $size; $n++) {
                $pick = mt_rand() / mt_getrandmax();
                $categoryIndex = array_key_last($cumulative);

                foreach ($cumulative as $index => $bound) {
                    if ($pick <= $bound) {
                        $categoryIndex = $index;
                        break;
                    }
                }

                $list = $byCategory[$categoryIndex];
                $productIndex = $list[(int) (count($list) * (mt_rand() / (mt_getrandmax() + 1)) ** 2)];
                $product = $products[$productIndex];

                if ($product['unit'] === 'кг') {
                    $quantity = mt_rand(30, 250) / 100;
                } else {
                    $roll = mt_rand(1, 100);
                    $quantity = $roll <= 62 ? 1 : ($roll <= 87 ? 2 : ($roll <= 96 ? 3 : mt_rand(4, 8)));
                }

                $discount = mt_rand(1, 100) <= 9 ? mt_rand(80, 92) / 100 : 1.0;
                $amount = round($quantity * $product['price'] * $discount, 2);
                $cost = round($quantity * $product['cost'], 2);

                $buffer[] = "({$dateSql},{$quotedProduct[$productIndex]},{$warehouse},{$document},{$quantity},{$amount},{$cost})";
                $totalRevenue += $amount;
                $storeTotals[$store['code']]++;
            }

            if (count($buffer) >= 3000) {
                $pdo->exec("INSERT INTO `Document_SalesLines` ({$salesColumns}) VALUES ".implode(',', $buffer));
                $totalLines += count($buffer);
                $buffer = [];
            }
        }
    }

    if ($buffer !== []) {
        $pdo->exec("INSERT INTO `Document_SalesLines` ({$salesColumns}) VALUES ".implode(',', $buffer));
        $totalLines += count($buffer);
    }

    $pdo->commit();
    $dayNumber++;

    if ($dayNumber % 30 === 0 || $dayCursor == $lastDay) {
        $log(sprintf('День %d из %d (%s): %s строк продаж', $dayNumber, $days, $dayCursor->format('Y-m-d'), number_format($totalLines, 0, ',', ' ')));
    }

    $dayCursor = $dayCursor->modify('+1 day');
}

// --- Остатки на последнюю дату ---------------------------------------------

$log('Остатки...');
$stockDate = $pdo->quote($lastDay->format('Y-m-d'));
$pdo->beginTransaction();
$buffer = [];
$stockRows = 0;

foreach ($stores as $store) {
    $warehouse = $quotedWarehouse[$store['code']];
    $isDc = ! $store['selling'];

    foreach ($products as $index => $product) {
        // Магазин держит около 85 % ассортимента, РЦ — весь.
        if (! $isDc && mt_rand(1, 100) > 85) {
            continue;
        }

        $turnover = $categories[$product['category_index']]['turnover'];
        $base = $isDc ? mt_rand(400, 4000) : mt_rand(6, 90) * max(0.5, $store['factor']) * $turnover / 1.5;
        $quantity = $product['unit'] === 'кг' ? round($base * 0.6, 3) : (float) max(0, (int) round($base));
        $buffer[] = sprintf("('%s',%s,%s,%s)", $product['ref'], $warehouse, $quantity, $stockDate);
        $stockRows++;

        if (count($buffer) >= 3000) {
            $pdo->exec('INSERT INTO `Register_StockBalances` (`Nomenclature_Key`,`Warehouse`,`Quantity`,`Period`) VALUES '.implode(',', $buffer));
            $buffer = [];
        }
    }
}

if ($buffer !== []) {
    $pdo->exec('INSERT INTO `Register_StockBalances` (`Nomenclature_Key`,`Warehouse`,`Quantity`,`Period`) VALUES '.implode(',', $buffer));
}

$pdo->commit();
$pdo->exec('SET unique_checks = 1, foreign_key_checks = 1');

// --- Индексы и права --------------------------------------------------------

$log('Строю индексы продаж...');
$pdo->exec('ALTER TABLE `Document_SalesLines` ADD KEY `idx_period` (`Period`), ADD KEY `idx_warehouse_period` (`Warehouse`,`Period`), ADD KEY `idx_code` (`Code`)');
$pdo->exec('ALTER TABLE `Register_StockBalances` ADD KEY `idx_warehouse` (`Warehouse`)');
$pdo->query('ANALYZE TABLE `Document_SalesLines`, `Register_StockBalances`, `Catalog_Nomenclature`')->fetchAll();

// Тот же читатель только на чтение, что и у пробной базы.
$pdo->exec("CREATE USER IF NOT EXISTS 'one_c_reader'@'%' IDENTIFIED BY 'probe-only-read'");
$pdo->exec("GRANT SELECT ON `{$database}`.* TO 'one_c_reader'@'%'");
$pdo->exec('FLUSH PRIVILEGES');

// --- Отчёт ------------------------------------------------------------------

$log('Готово.');
echo "\nБаза «{$database}» на {$host}:{$port}\n";

foreach (['Catalog_Nomenclature', 'Catalog_Departments', 'Catalog_Stores', 'Register_StockBalances', 'Document_SalesLines'] as $table) {
    printf("  %-26s %s строк\n", $table, number_format((int) $pdo->query("SELECT count(*) FROM `{$table}`")->fetchColumn(), 0, ',', ' '));
}

$range = $pdo->query('SELECT min(Period), max(Period), round(sum(Amount),2), round(sum(Cost),2), count(DISTINCT Warehouse) FROM Document_SalesLines')->fetch(PDO::FETCH_NUM);
printf("  Период продаж: %s — %s, выручка %s ₽, себестоимость %s ₽, складов с продажами: %d\n", $range[0], $range[1], number_format((float) $range[2], 2, ',', ' '), number_format((float) $range[3], 2, ',', ' '), $range[4]);
echo "  Читатель: one_c_reader / probe-only-read (только SELECT)\n";
