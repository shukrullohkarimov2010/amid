<?php

declare(strict_types=1);

/**
 * Эмулятор 1С:Предприятие для локального тестирования.
 *
 * Отдаёт данные сети продуктовых гипермаркетов в тех же двух протоколах,
 * что и настоящая 1С: HTTP-сервисы (реалтайм) и OData (справочники и
 * регистры). Приложение не отличает этот сервер от боевого — адреса, имена
 * методов, имена полей и формат ответов совпадают.
 *
 * Данные не хранятся, а вычисляются из seed: см. StoreDataGenerator.
 * Поэтому любой период можно запросить сколько угодно раз и получить
 * одни и те же строки.
 *
 * Запуск:
 *   php -S 127.0.0.1:8180 mock_1c/index.php
 *
 * Диагностика: GET / выводит список поддерживаемых методов.
 *
 * Маршрутизация нарочно не привязана к префиксу пути: у каждой публикации 1С
 * он свой («/storeai/hs/storeapi», «/1c/hs», …), и сервер должен работать
 * с тем адресом, который прописан в настройках приложения, а не наоборот.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\TestData\StoreCatalogData;
use App\Services\TestData\StoreDataGenerator;
use App\Services\TestData\TestDataConfig;

const PROJECT_ROOT = __DIR__.'/..';

/** Сущности OData, которые публикует «наша» конфигурация. */
const ODATA_ENTITIES = [
    'Catalog_Номенклатура',
    'Catalog_Departments',
    'Catalog_Склады',
    'Catalog_Employees',
    'Register_ОстаткиТоваров',
    'Register_StockBalances',
    'Document_Sales',
    'Document_Invoices',
];

header('Content-Type: application/json; charset=utf-8');

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$segments = array_values(array_filter(array_map('rawurldecode', explode('/', $path)), static fn (string $s): bool => $s !== ''));

// Флаги имитации сбоев остались от прежней заглушки: на них проверяется,
// как приложение отличает «источник недоступен» от «данных нет».
$simulate = $_GET['simulate'] ?? null;

if ($simulate === 'error') {
    respond(['error' => 'Simulated server error'], 500);
}

if ($simulate === 'timeout') {
    sleep(30);
}

if ($segments === []) {
    respond(describeApi());
}

$generator = TestDataConfig::generator(PROJECT_ROOT);
$entity = end($segments);

if (in_array($entity, ODATA_ENTITIES, true)) {
    handleOData($generator, (string) $entity);
    exit;
}

$operation = array_pop($segments);
$service = array_pop($segments);

handleHttpService($generator, (string) $service, (string) $operation);

// ---------------------------------------------------------------------
// HTTP-сервисы
// ---------------------------------------------------------------------

function handleHttpService(StoreDataGenerator $generator, string $service, string $operation): void
{
    // Проверку доступности 1С публикуют в каждом сервисе отдельно
    // («nomenclature/ping», «stock/ping»), и какой из них указан в настройках
    // приложения — дело установки, а не наше.
    if ($operation === 'ping') {
        respond(['status' => 'ok', 'version' => 'mock-1c-2', 'service' => $service]);
    }

    switch ("{$service}/{$operation}") {
        case 'health/check':
        case 'health/ping':
        case 'storeapi/ping':
        case 'hs/ping':
            respond(['status' => 'ok', 'version' => 'mock-1c-2', 'source' => 'StoreDataGenerator']);

            // no break

        case 'nomenclature/search':
            respond(['success' => true, 'data' => ['products' => searchNomenclature($generator)]]);

            // no break

        case 'nomenclature/catalog':
            respond(['success' => true, 'data' => ['products' => catalogPage($generator)]]);

            // no break

        case 'stock/all':
            streamStockAll($generator);

            return;

        case 'stock/bySku':
            respond(['success' => true, 'data' => ['items' => stockRowsFiltered($generator, sku: query('sku'))]]);

            // no break

        case 'stock/byWarehouse':
            respond(['success' => true, 'data' => ['items' => stockRowsFiltered($generator, warehouse: query('warehouse'))]]);

            // no break

        case 'stock/movementHistory':
            respond(['success' => true, 'data' => ['movements' => movementHistory($generator)]]);

            // no break

        case 'analytics/sales':
            streamSales($generator);

            return;

        case 'analytics/topProducts':
            respond(['success' => true, 'data' => ['products' => topProducts($generator)]]);

            // no break

        case 'orders/list':
            respond(['success' => true, 'data' => ['orders' => ordersList($generator)]]);

            // no break

        case 'orders/status':
            respond(orderStatus($generator));

            // no break
    }

    // Проверка подключения ходит на корень публикации, а он у каждой
    // установки свой: «/storeai/hs/storeapi», «/1c/hs», просто «/». Отвечать
    // на такой запрос 404-м значило бы, что настроенное соединение считается
    // нерабочим, хотя сервер отвечает. Ошибку возвращаем только там, где
    // сервис узнан, а метод — нет.
    if (! in_array($service, ['nomenclature', 'stock', 'analytics', 'orders', 'health'], true)) {
        respond([
            'status' => 'ok',
            'version' => 'mock-1c-2',
            'path' => (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH),
        ]);
    }

    respond(['error' => 'Method not found', 'service' => $service, 'operation' => $operation] + describeApi(), 404);
}

/**
 * Поиск номенклатуры по наименованию, артикулу или категории.
 *
 * @return list<array<string, mixed>>
 */
function searchNomenclature(StoreDataGenerator $generator): array
{
    $needle = mb_strtolower(trim((string) query('query', '')));
    $category = mb_strtolower(trim((string) query('category', '')));
    $limit = max(1, min(200, (int) query('limit', 10)));

    $stockBySku = stockTotals($generator);
    $found = [];

    foreach ($generator->products() as $product) {
        if ($category !== '' && ! str_contains(mb_strtolower($product['category']), $category)) {
            continue;
        }

        if ($needle !== ''
            && ! str_contains(mb_strtolower($product['name']), $needle)
            && ! str_contains(mb_strtolower($product['sku']), $needle)
            && ! str_contains($product['article'], $needle)) {
            continue;
        }

        $found[] = presentProduct($product, $stockBySku[$product['sku']] ?? []);

        if (count($found) >= $limit) {
            break;
        }
    }

    return $found;
}

/**
 * Постраничная выгрузка каталога.
 *
 * @return list<array<string, mixed>>
 */
function catalogPage(StoreDataGenerator $generator): array
{
    $top = max(1, min(1000, (int) query('top', query('limit', 500))));
    $skip = max(0, (int) query('skip', 0));
    $stockBySku = stockTotals($generator);

    $page = array_slice($generator->products(), $skip, $top);

    return array_map(
        static fn (array $product): array => presentProduct($product, $stockBySku[$product['sku']] ?? []),
        $page,
    );
}

/**
 * @param  array<string, mixed>  $product
 * @param  array<string, float>  $stockByWarehouse
 * @return array<string, mixed>
 */
function presentProduct(array $product, array $stockByWarehouse): array
{
    $stock = [];
    $total = 0.0;

    foreach ($stockByWarehouse as $warehouse => $quantity) {
        $stock[] = ['warehouse' => $warehouse, 'quantity' => $quantity];
        $total += $quantity;
    }

    return [
        'id' => $product['sku'],
        'sku' => $product['sku'],
        'article' => $product['article'],
        'name' => $product['name'],
        'category' => $product['category'],
        'department' => $product['department_name'],
        'unit' => $product['unit'],
        'price' => $product['price'],
        'is_active' => $product['is_active'],
        'stock' => $stock,
        'total_stock' => round($total, 3),
    ];
}

/**
 * Суммарные остатки по складам для каждого артикула.
 *
 * @return array<string, array<string, float>>
 */
function stockTotals(StoreDataGenerator $generator): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $cache = [];

    foreach ($generator->stockRows() as $row) {
        $cache[$row['sku']][$row['warehouse']] = $row['quantity'];
    }

    return $cache;
}

/**
 * Полная выгрузка остатков в «родном» формате 1С: строка «ключ=значение».
 *
 * Ответ отдаётся потоком. Восемьдесят тысяч строк, собранные в массив перед
 * кодированием, — это сотня мегабайт в памяти процесса на ровном месте.
 */
function streamStockAll(StoreDataGenerator $generator): void
{
    echo '{"success":true,"data":{"items":[';

    $first = true;
    $count = 0;

    foreach ($generator->stockRows() as $row) {
        if (! $first) {
            echo ',';
        }
        $first = false;
        $count++;

        echo json_encode([
            'id' => $row['sku'].'|'.$row['warehouse_code'],
            'code' => $row['sku'],
            'data' => stockDataString($row),
        ], JSON_UNESCAPED_UNICODE);
    }

    echo '],"total_found":'.$count.'}}';
}

/**
 * @param  array<string, mixed>  $row
 */
function stockDataString(array $row): string
{
    $available = max(0.0, $row['quantity'] - $row['reserved']);

    return sprintf(
        'магазин=%s;отдел=%s;товар=%s;название=%s;остаток=%s;резерв=%s;доступно=%s;цена=%s',
        $row['warehouse'],
        $row['department_name'],
        $row['sku'],
        $row['product_name'],
        formatNumber($row['quantity']),
        formatNumber($row['reserved']),
        formatNumber($available),
        formatNumber($row['price']),
    );
}

/**
 * Остатки с фильтром по артикулу или складу.
 *
 * @return list<array<string, mixed>>
 */
function stockRowsFiltered(StoreDataGenerator $generator, ?string $sku = null, ?string $warehouse = null): array
{
    $sku = $sku !== null ? mb_strtolower(trim($sku)) : null;
    $warehouse = $warehouse !== null ? mb_strtolower(trim($warehouse)) : null;
    $limit = max(1, min(5000, (int) query('limit', 1000)));

    $items = [];

    foreach ($generator->stockRows() as $row) {
        if ($sku !== null && $sku !== '' && mb_strtolower($row['sku']) !== $sku) {
            continue;
        }

        if ($warehouse !== null && $warehouse !== ''
            && ! str_contains(mb_strtolower($row['warehouse']), $warehouse)
            && mb_strtolower($row['warehouse_code']) !== $warehouse) {
            continue;
        }

        $items[] = ['data' => stockDataString($row)];

        if (count($items) >= $limit) {
            break;
        }
    }

    return $items;
}

/**
 * История движения товара: продажи по дням за период.
 *
 * @return list<array<string, mixed>>
 */
function movementHistory(StoreDataGenerator $generator): array
{
    $sku = trim((string) query('sku', ''));

    if ($sku === '') {
        return [];
    }

    $dateTo = (string) query('dateTo', $generator->dateTo());
    $dateFrom = (string) query('dateFrom', (new DateTimeImmutable($dateTo))->modify('-30 days')->format('Y-m-d'));

    $byDate = [];

    foreach ($generator->salesRowsBetween($dateFrom, $dateTo) as $row) {
        if ($row['sku'] !== $sku) {
            continue;
        }

        $key = $row['date'].'|'.$row['warehouse'];
        $byDate[$key] ??= [
            'date' => $row['date'],
            'warehouse' => $row['warehouse'],
            'sku' => $row['sku'],
            'quantity' => 0.0,
            'revenue' => 0.0,
        ];
        $byDate[$key]['quantity'] += $row['quantity'];
        $byDate[$key]['revenue'] += $row['revenue'];
    }

    return array_values(array_map(static function (array $row): array {
        $row['quantity'] = round($row['quantity'], 3);
        $row['revenue'] = round($row['revenue'], 2);

        return $row;
    }, $byDate));
}

/**
 * Факты продаж за период — самый объёмный метод, отдаётся потоком.
 */
function streamSales(StoreDataGenerator $generator): void
{
    $dateFrom = (string) query('dateFrom', $generator->dateTo());
    $dateTo = (string) query('dateTo', $dateFrom);
    $warehouse = trim((string) query('warehouse', ''));
    $limit = (int) query('limit', 0);

    echo '{"success":true,"sales":[';

    $first = true;
    $count = 0;

    foreach ($generator->salesRowsBetween($dateFrom, $dateTo) as $row) {
        if ($warehouse !== '' && $row['warehouse'] !== $warehouse && $row['warehouse_code'] !== $warehouse) {
            continue;
        }

        if (! $first) {
            echo ',';
        }
        $first = false;
        $count++;

        echo json_encode([
            'date' => $row['date'],
            'sku' => $row['sku'],
            'name' => $row['product_name'],
            'product_name' => $row['product_name'],
            'category' => $row['category'],
            'department' => $row['department_name'],
            'warehouse' => $row['warehouse'],
            'quantity' => $row['quantity'],
            'revenue' => $row['revenue'],
            'cost' => $row['cost'],
            'margin' => $row['margin'],
            'document_id' => $row['document_id'],
        ], JSON_UNESCAPED_UNICODE);

        if ($limit > 0 && $count >= $limit) {
            break;
        }
    }

    echo '],"total_found":'.$count.'}';
}

/**
 * Топ товаров по выручке за период.
 *
 * @return list<array<string, mixed>>
 */
function topProducts(StoreDataGenerator $generator): array
{
    $dateTo = (string) query('dateTo', $generator->dateTo());
    $dateFrom = (string) query('dateFrom', (new DateTimeImmutable($dateTo))->modify('-7 days')->format('Y-m-d'));
    $limit = max(1, min(200, (int) query('limit', 20)));

    $totals = [];

    foreach ($generator->salesRowsBetween($dateFrom, $dateTo) as $row) {
        $sku = $row['sku'];
        $totals[$sku] ??= [
            'sku' => $sku,
            'name' => $row['product_name'],
            'category' => $row['category'],
            'quantity' => 0.0,
            'revenue' => 0.0,
            'margin' => 0.0,
        ];
        $totals[$sku]['quantity'] += $row['quantity'];
        $totals[$sku]['revenue'] += $row['revenue'];
        $totals[$sku]['margin'] += $row['margin'];
    }

    usort($totals, static fn (array $a, array $b): int => $b['revenue'] <=> $a['revenue']);

    return array_map(static function (array $row): array {
        $row['quantity'] = round($row['quantity'], 3);
        $row['revenue'] = round($row['revenue'], 2);
        $row['margin'] = round($row['margin'], 2);

        return $row;
    }, array_slice($totals, 0, $limit));
}

/**
 * Список заказов за период.
 *
 * @return list<array<string, mixed>>
 */
function ordersList(StoreDataGenerator $generator): array
{
    $dateTo = (string) query('dateTo', $generator->dateTo());
    $dateFrom = (string) query('dateFrom', (new DateTimeImmutable($dateTo))->modify('-7 days')->format('Y-m-d'));
    $status = trim((string) query('status', ''));
    $limit = max(1, min(5000, (int) query('limit', 200)));

    $orders = [];

    foreach ($generator->orderRowsBetween($dateFrom, $dateTo) as $order) {
        if ($status !== '' && $order['status'] !== $status) {
            continue;
        }

        $orders[] = $order;

        if (count($orders) >= $limit) {
            break;
        }
    }

    return $orders;
}

/**
 * Статус одного заказа.
 *
 * Номер заказа содержит дату, поэтому пересчитывается ровно один день,
 * а не весь период.
 *
 * @return array<string, mixed>
 */
function orderStatus(StoreDataGenerator $generator): array
{
    $orderId = trim((string) query('orderId', query('order_id', '')));

    if (! preg_match('/^З-[A-Z0-9]+-(\d{8})-\d+$/u', $orderId, $matches)) {
        return ['success' => false, 'error' => 'Неверный формат номера заказа', 'order_id' => $orderId];
    }

    $date = DateTimeImmutable::createFromFormat('Ymd', $matches[1]);

    if ($date === false) {
        return ['success' => false, 'error' => 'Неверная дата в номере заказа', 'order_id' => $orderId];
    }

    foreach ($generator->orderRowsForDate($date->format('Y-m-d')) as $order) {
        if ($order['order_id'] === $orderId) {
            return ['success' => true, 'data' => $order];
        }
    }

    return ['success' => false, 'error' => 'Заказ не найден', 'order_id' => $orderId];
}

// ---------------------------------------------------------------------
// OData
// ---------------------------------------------------------------------

function handleOData(StoreDataGenerator $generator, string $entity): void
{
    $top = max(1, min(5000, (int) query('$top', 1000)));
    $skip = max(0, (int) query('$skip', 0));
    $filter = (string) query('$filter', '');

    $value = match ($entity) {
        'Catalog_Номенклатура' => odataNomenclature($generator, $top, $skip),
        'Catalog_Departments' => odataDepartments($generator),
        'Catalog_Склады' => odataWarehouses($generator),
        'Catalog_Employees' => odataEmployees($generator, $filter, $top),
        'Register_ОстаткиТоваров', 'Register_StockBalances' => odataStock($generator, $filter, $top, $skip),
        'Document_Sales' => odataSales($generator, $filter, $top),
        'Document_Invoices' => odataInvoices($generator, $filter, $top),
        default => [],
    };

    respond(['odata.metadata' => 'mock/$metadata#'.$entity, 'value' => $value]);
}

/**
 * @return list<array<string, mixed>>
 */
function odataNomenclature(StoreDataGenerator $generator, int $top, int $skip): array
{
    $page = array_slice($generator->products(), $skip, $top);
    $rows = [];

    foreach ($page as $product) {
        $rows[] = [
            'Ref_Key' => odataGuid('nomenclature|'.$product['sku']),
            'DataVersion' => 'AAAA',
            'DeletionMark' => $product['is_active'] === 0,
            // ПометкаУдаления дублирует DeletionMark: приложение читает
            // русское имя, а стандартная выгрузка 1С отдаёт английское.
            'ПометкаУдаления' => $product['is_active'] === 0,
            'Code' => $product['sku'],
            'Description' => $product['name'],
            'Артикул' => $product['sku'],
            'АртикулПоставщика' => $product['article'],
            'Наименование' => $product['name'],
            'Категория' => $product['category'],
            'Подразделение' => $product['department_name'],
            'ЕдиницаИзмерения' => $product['unit'],
            'Цена' => $product['price'],
        ];
    }

    return $rows;
}

/**
 * @return list<array<string, mixed>>
 */
function odataDepartments(StoreDataGenerator $generator): array
{
    $rows = [];

    foreach ($generator->departments() as $department) {
        $rows[] = [
            'Ref_Key' => $department['ref_key'],
            'DeletionMark' => false,
            'Code' => $department['code'],
            'Description' => $department['name'],
        ];
    }

    return $rows;
}

/**
 * @return list<array<string, mixed>>
 */
function odataWarehouses(StoreDataGenerator $generator): array
{
    $rows = [];

    foreach ($generator->warehouses() as $warehouse) {
        $rows[] = [
            'Ref_Key' => $warehouse['ref_key'],
            'DeletionMark' => false,
            'Code' => $warehouse['code'],
            'Description' => $warehouse['name'],
            'Город' => $warehouse['city'],
        ];
    }

    return $rows;
}

/**
 * @return list<array<string, mixed>>
 */
function odataStock(StoreDataGenerator $generator, string $filter, int $top, int $skip): array
{
    $departmentCode = departmentCodeFromFilter($generator, $filter);
    $skuFilter = skuFromFilter($filter);

    $rows = [];
    $seen = 0;

    foreach ($generator->stockRows() as $row) {
        if ($departmentCode !== null && $row['department'] !== $departmentCode) {
            continue;
        }

        if ($skuFilter !== null && $row['sku'] !== $skuFilter) {
            continue;
        }

        if ($seen++ < $skip) {
            continue;
        }

        $rows[] = [
            'Recorder' => odataGuid('stock|'.$row['sku'].'|'.$row['warehouse_code']),
            'Номенклатура_Key' => odataGuid('nomenclature|'.$row['sku']),
            'Артикул' => $row['sku'],
            'Номенклатура' => $row['product_name'],
            'Категория' => $row['category'],
            'Склад' => $row['warehouse'],
            'Подразделение' => $row['department_name'],
            'Количество' => $row['quantity'],
            'Зарезервировано' => $row['reserved'],
            'Цена' => $row['price'],
            'Период' => $row['updated_at'],
        ];

        if (count($rows) >= $top) {
            break;
        }
    }

    return $rows;
}

/**
 * @return list<array<string, mixed>>
 */
function odataSales(StoreDataGenerator $generator, string $filter, int $top): array
{
    $departmentCode = departmentCodeFromFilter($generator, $filter);
    $dateTo = (string) query('dateTo', $generator->dateTo());
    $dateFrom = (string) query('dateFrom', $dateTo);

    $rows = [];

    foreach ($generator->salesRowsBetween($dateFrom, $dateTo) as $row) {
        if ($departmentCode !== null && $row['department'] !== $departmentCode) {
            continue;
        }

        $rows[] = [
            'Ref_Key' => odataGuid('sale|'.$row['document_id'].'|'.$row['sku']),
            'Number' => $row['document_id'],
            'Date' => $row['date'].'T12:00:00',
            'Склад' => $row['warehouse'],
            'Подразделение' => $row['department_name'],
            'Артикул' => $row['sku'],
            'Номенклатура' => $row['product_name'],
            'Категория' => $row['category'],
            'Количество' => $row['quantity'],
            'Сумма' => $row['revenue'],
            'Себестоимость' => $row['cost'],
        ];

        if (count($rows) >= $top) {
            break;
        }
    }

    return $rows;
}

/**
 * @return list<array<string, mixed>>
 */
function odataInvoices(StoreDataGenerator $generator, string $filter, int $top): array
{
    $dateTo = (string) query('dateTo', $generator->dateTo());
    $dateFrom = (string) query('dateFrom', (new DateTimeImmutable($dateTo))->modify('-7 days')->format('Y-m-d'));

    $rows = [];

    foreach ($generator->orderRowsBetween($dateFrom, $dateTo) as $order) {
        $rows[] = [
            'Ref_Key' => odataGuid('invoice|'.$order['order_id']),
            'Number' => $order['order_id'],
            'Date' => $order['created_at'],
            'Контрагент' => $order['customer_name'],
            'Статус' => $order['status'],
            'Склад' => $order['warehouse'],
            'СуммаДокумента' => $order['total_amount'],
            'КоличествоПозиций' => $order['items_count'],
        ];

        if (count($rows) >= $top) {
            break;
        }
    }

    return $rows;
}

/**
 * Сотрудники: справочник целиком синтетический, нужен только для проверки
 * разграничения доступа по подразделениям.
 *
 * @return list<array<string, mixed>>
 */
function odataEmployees(StoreDataGenerator $generator, string $filter, int $top): array
{
    $departmentCode = departmentCodeFromFilter($generator, $filter);
    $rows = [];
    $n = 0;

    foreach ($generator->warehouses() as $warehouse) {
        foreach ($generator->departments() as $department) {
            if ($departmentCode !== null && $department['code'] !== $departmentCode) {
                continue;
            }

            for ($i = 1; $i <= 3; $i++) {
                $n++;
                $first = StoreCatalogData::FIRST_NAMES[($n * 7) % count(StoreCatalogData::FIRST_NAMES)];
                $last = StoreCatalogData::LAST_NAMES[($n * 13) % count(StoreCatalogData::LAST_NAMES)];

                $rows[] = [
                    'Ref_Key' => odataGuid("employee|{$warehouse['code']}|{$department['code']}|{$i}"),
                    'Code' => sprintf('%s-%s-%02d', $warehouse['code'], $department['code'], $i),
                    'Description' => "{$last} {$first}",
                    'Подразделение' => $department['name'],
                    'Department_Key' => $department['ref_key'],
                    'Склад' => $warehouse['name'],
                    'Должность' => ['Продавец-консультант', 'Старший смены', 'Товаровед'][$i - 1],
                ];

                if (count($rows) >= $top) {
                    return $rows;
                }
            }
        }
    }

    return $rows;
}

/**
 * Код отдела из фильтра вида «Department eq guid'…'».
 */
function departmentCodeFromFilter(StoreDataGenerator $generator, string $filter): ?string
{
    if ($filter === '' || ! preg_match("/guid'([^']+)'/", $filter, $matches)) {
        return null;
    }

    foreach ($generator->departments() as $department) {
        if ($department['ref_key'] === $matches[1]) {
            return $department['code'];
        }
    }

    // Фильтр по неизвестному подразделению обязан давать пустой ответ,
    // а не весь набор: иначе разграничение доступа «протекало» бы молча.
    return '__unknown__';
}

function skuFromFilter(string $filter): ?string
{
    if ($filter !== '' && preg_match("/Артикул\s+eq\s+'([^']+)'/u", $filter, $matches)) {
        return $matches[1];
    }

    return null;
}

function odataGuid(string $key): string
{
    $hash = md5('mock1c|'.$key);

    return sprintf(
        '%s-%s-4%s-a%s-%s',
        substr($hash, 0, 8),
        substr($hash, 8, 4),
        substr($hash, 13, 3),
        substr($hash, 17, 3),
        substr($hash, 20, 12),
    );
}

// ---------------------------------------------------------------------
// Вспомогательное
// ---------------------------------------------------------------------

function query(string $key, string|int|null $default = null): string|int|null
{
    $value = $_GET[$key] ?? null;

    return is_scalar($value) && (string) $value !== '' ? (string) $value : $default;
}

/**
 * 1С пишет дробную часть через запятую — приложение это учитывает,
 * и повторять здесь «правильный» формат значило бы не проверить разбор.
 */
function formatNumber(float $value): string
{
    return str_replace('.', ',', (string) round($value, 3));
}

/**
 * @param  array<string, mixed>  $payload
 */
function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

/**
 * @return array<string, mixed>
 */
function describeApi(): array
{
    return [
        'name' => 'Mock 1C — сеть продуктовых гипермаркетов',
        'note' => 'Префикс пути значения не имеет: маршрут определяется двумя последними сегментами.',
        'http_services' => [
            'GET {base}/health/check' => 'проверка доступности',
            'GET {base}/nomenclature/search?query=&category=&limit=' => 'поиск номенклатуры',
            'GET {base}/nomenclature/catalog?top=&skip=' => 'постраничная выгрузка каталога',
            'GET {base}/stock/all' => 'все остатки (формат «ключ=значение»)',
            'GET {base}/stock/bySku?sku=' => 'остатки по артикулу',
            'GET {base}/stock/byWarehouse?warehouse=' => 'остатки по складу',
            'GET {base}/stock/movementHistory?sku=&dateFrom=&dateTo=' => 'движение товара',
            'GET {base}/analytics/sales?dateFrom=&dateTo=&warehouse=&limit=' => 'строки продаж за период',
            'GET {base}/analytics/topProducts?dateFrom=&dateTo=&limit=' => 'топ товаров по выручке',
            'GET {base}/orders/list?dateFrom=&dateTo=&status=&limit=' => 'заказы за период',
            'GET {base}/orders/status?orderId=' => 'статус заказа',
        ],
        'odata_entities' => ODATA_ENTITIES,
        'simulate' => 'добавьте ?simulate=error или ?simulate=timeout, чтобы проверить обработку сбоев',
    ];
}
