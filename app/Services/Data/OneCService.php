<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\ProvidesStockRows;
use App\Exceptions\OneCUnavailableException;
use App\Exceptions\ReadOnlyViolationException;
use App\Models\OneCSetting;
use App\Rules\SecureUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Сервис интеграции с 1С через HTTP-сервисы и OData.
 *
 * ТЗ v2.1 — Раздел 6.3: 1С остаётся на стороне Заказчика,
 * взаимодействует через HTTP API и ночную выгрузку в ClickHouse.
 *
 * Два режима работы:
 * 1. HTTP-сервисы (реалтайм) — прямые за  просы к 1С через опубликованные HTTP-сервисы
 * 2. OData (стандартный протокол) — чтение справочников и документов через OData
 *
 * Настройки хранятся в БД (one_c_settings) и редактируются через веб-интерфейс.
 * Пароль шифруется. Если настройки не найдены — fallback на config/services.php.
 */
class OneCService
{
    private string $baseUrl;

    private string $username;

    private string $password;

    private string $testPath;

    private string $testMethod;

    private string|bool $verifyOption;

    private string $odataUrl;

    private string $departmentsEndpoint;

    private string $stockEndpoint;

    private string $salesEndpoint;

    private string $documentsEndpoint;

    private string $employeesEndpoint;

    public function __construct()
    {
        $this->loadSettings();
    }

    /**
     * Загрузить настройки: сначала из БД, при ошибке — из config.
     */
    private function loadSettings(): void
    {
        try {
            $settings = OneCSetting::getActive();

            if ($settings) {
                $this->baseUrl = $settings->base_url;
                $this->username = $settings->username;
                $this->password = $settings->password ?? '';
                $this->testPath = $settings->test_path;
                $this->testMethod = $settings->test_method;
                $this->verifyOption = $settings->getVerifyOption();
                $this->odataUrl = $settings->odata_url;
                $this->departmentsEndpoint = $settings->departments_endpoint;
                $this->stockEndpoint = $settings->stock_endpoint;
                $this->salesEndpoint = $settings->sales_endpoint;
                $this->documentsEndpoint = $settings->documents_endpoint;
                $this->employeesEndpoint = $settings->employees_endpoint;

                return;
            }
        } catch (Throwable $e) {
            // Таблица one_c_settings может не существовать (миграция не выполнена)
            // Продолжаем с загрузкой из конфига
        }

        $this->baseUrl = config('services.one_c.base_url', 'http://localhost/1c/hs');
        $this->username = config('services.one_c.username', 'exchange');
        $this->password = config('services.one_c.password', '');
        $this->testPath = config('services.one_c.test_path', '');
        $this->testMethod = config('services.one_c.test_method', 'GET');
        $this->verifyOption = true;
        $this->odataUrl = config('services.one_c.odata_url', 'http://localhost/1c/odata/standard.odata');
        $this->departmentsEndpoint = config('services.one_c.departments_endpoint', 'Catalog_Departments');
        $this->stockEndpoint = config('services.one_c.entity_endpoints.stock', 'Register_StockBalances');
        $this->salesEndpoint = config('services.one_c.entity_endpoints.sales', 'Document_Sales');
        $this->documentsEndpoint = config('services.one_c.entity_endpoints.documents', 'Document_Invoices');
        $this->employeesEndpoint = config('services.one_c.entity_endpoints.employees', 'Catalog_Employees');
    }

    /**
     * Поиск номенклатуры через HTTP-сервис 1С.
     *
     * Возвращает пустой массив ТОЛЬКО если 1С ответила успешно, но не нашла
     * совпадений (валидный ответ "нет данных"). Если 1С недоступна или вернула
     * ошибку — бросает OneCUnavailableException, чтобы вызывающий код мог
     * отличить "нет данных" от "источник недоступен".
     *
     * @param  string  $query  Поисковый запрос
     * @param  int  $limit  Максимум результатов
     * @return array<int, array<string, mixed>>
     *
     * @throws OneCUnavailableException
     */
    public function searchNomenclature(string $query, int $limit = 10, array $extraQuery = []): array
    {
        $queryParams = array_merge(['query' => $query, 'limit' => $limit], $extraQuery);

        try {
            $response = $this->callHttpService('nomenclature', 'search', $queryParams);
        } catch (ConnectionException $e) {
            Log::warning('1C nomenclature search connection failed', [
                'query' => $query,
                'error' => $e->getMessage(),
            ]);

            throw new OneCUnavailableException('1C is unavailable.', previous: $e);
        }

        if (! $response['success']) {
            Log::warning('1C nomenclature search failed', [
                'query' => $query,
                'error' => $response['error'] ?? 'unknown',
            ]);

            throw new OneCUnavailableException('1C returned an unsuccessful response.');
        }

        // 1С возвращает список в data.products; ключ items оставлен для
        // совместимости с прежними публикациями HTTP-сервиса.
        $data = $response['data'];
        if (isset($data['data'])) {
            $data = $data['data'];
        }

        return $data['products'] ?? $data['items'] ?? [];
    }

    /**
     * Получить остатки по номенклатуре.
     *
     * 1С публикует только метод stock/all, поэтому получаем все остатки
     * и фильтруем по артикулу на стороне приложения.
     *
     * @param  string  $sku  Артикул товара
     * @return array<string, mixed>
     */
    public function getStockBySku(string $sku): array
    {
        $all = $this->stockItems();
        if (! $all['success']) {
            return $all;
        }

        $items = $all['data']['items'] ?? [];
        $filtered = array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['sku'] ?? '') === $sku
        ));

        return [
            'success' => true,
            'data' => [
                'sku' => $sku,
                'product_name' => $filtered[0]['name'] ?? null,
                'warehouses' => array_map(static fn (array $item): array => [
                    'warehouse' => $item['warehouse'] ?? null,
                    'quantity' => $item['stock'] ?? 0,
                    'available' => $item['available'] ?? 0,
                    'reserved' => $item['reserved'] ?? 0,
                    'in_transit' => $item['in_transit'] ?? 0,
                    'price' => $item['price'] ?? null,
                ], $filtered),
                'total_quantity' => array_sum(array_column($filtered, 'stock')),
                'total_available' => array_sum(array_column($filtered, 'available')),
            ],
        ];
    }

    /**
     * Получить остатки по складу.
     *
     * 1С публикует только метод stock/all, поэтому получаем все остатки
     * и фильтруем по складу на стороне приложения.
     *
     * Название склада приходит от модели в том виде, в каком его назвал
     * пользователь («Казань»), а в данных лежит «Гипермаркет Казань».
     * Строгое сравнение давало ноль строк, и ответ «на складе 0 позиций»
     * уходил пользователю как факт. Поэтому несовпавшее название — отказ
     * со списком реальных складов, а не пустая выдача; частичное совпадение
     * принимается только тогда, когда склад определяется однозначно.
     *
     * @param  string  $warehouse  Наименование склада
     * @return array<string, mixed>
     */
    public function getStockByWarehouse(string $warehouse): array
    {
        $all = $this->stockItems();
        if (! $all['success']) {
            return $all;
        }

        $items = $all['data']['items'] ?? [];

        $available = array_values(array_unique(array_filter(
            array_column($items, 'warehouse'),
            static fn (?string $name): bool => $name !== null && $name !== '',
        )));
        sort($available);

        $matches = $this->matchByName($warehouse, $available);

        if (count($matches) !== 1) {
            return [
                'success' => false,
                'reason' => $matches === [] ? 'unknown_warehouse' : 'ambiguous_warehouse',
                'available_warehouses' => $available,
                'candidates' => $matches,
            ];
        }

        $matched = $matches[0];
        $filtered = array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['warehouse'] ?? '') === $matched
        ));

        // Позиция считается закончившейся по нулевому остатку, а не по
        // «меньше единицы»: весовой товар живёт долями (0,4 кг сыра — это
        // товар в наличии), и порог в единицу приписал бы складу дефицит,
        // которого нет.
        $outOfStock = array_values(array_filter(
            $filtered,
            static fn (array $item): bool => (float) ($item['stock'] ?? 0) <= 0.0,
        ));

        // Счётчики считаются здесь, а не моделью: строк по складу тысячи,
        // в контекст они не помещаются и урезаются, а сложение урезанной
        // выдачи дало бы уверенное и неверное число.
        return [
            'success' => true,
            'data' => [
                'warehouse' => $matched,
                'total_skus' => count(array_unique(array_column($filtered, 'sku'))),
                'out_of_stock' => count($outOfStock),
                'in_stock' => count($filtered) - count($outOfStock),
                'items' => $filtered,
                'out_of_stock_items' => $outOfStock,
            ],
        ];
    }

    /**
     * Сопоставить название из вопроса со списком реальных названий.
     *
     * Точное совпадение (без учёта регистра и лишних пробелов) выигрывает
     * всегда: «Гипермаркет Юг» не должен превращаться в неоднозначность из-за
     * того, что он вложен в другое название. Частичное совпадение возвращается
     * целиком — решение о том, что делать с несколькими кандидатами,
     * принимает вызывающая сторона, и молча брать первый нельзя.
     *
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function matchByName(string $needle, array $candidates): array
    {
        $normalize = static fn (string $value): string => preg_replace(
            '/\s+/u',
            ' ',
            str_replace('ё', 'е', mb_strtolower(trim($value))),
        ) ?? '';

        $needle = $normalize($needle);
        if ($needle === '') {
            return [];
        }

        $partial = [];
        foreach ($candidates as $candidate) {
            $normalized = $normalize($candidate);

            if ($normalized === $needle) {
                return [$candidate];
            }

            if (str_contains($normalized, $needle) || str_contains($needle, $normalized)) {
                $partial[] = $candidate;
            }
        }

        return $partial;
    }

    /**
     * Перечень отделов с числом позиций в каждом.
     *
     * Отвечать на «какие есть отделы» было нечем: перечень существовал
     * только как текст отказа при несовпавшем отделе. Модель бралась за
     * ассортимент, отдела в явном виде там не находила и досочиняла итоги —
     * «~3 670 единиц», «5000 позиций», — после чего проверка происхождения
     * чисел отвергала ответ целиком, и пользователь видел «у меня нет данных»
     * при полностью доступном источнике.
     *
     * Число позиций считается здесь по той же причине, по которой считаются
     * все прочие итоги: посчитанное моделью число в данных инструмента
     * отсутствует и до пользователя не доходит.
     *
     * Перечень берётся из остатков, а не из справочника отделов OData
     * (getDepartments): по этим же значениям работает фильтр
     * getStockByDepartment, и список, выданный модели, обязан совпадать со
     * списком, по которому она потом сможет отфильтровать. Справочник живёт
     * отдельной публикацией 1С и может с остатками разойтись.
     *
     * @return array<string, mixed>
     */
    public function getDepartmentSummary(): array
    {
        $all = $this->getStockAll();
        if (! $all['success']) {
            return $all;
        }

        $items = $all['data']['items'] ?? [];
        $departments = [];

        foreach ($this->departmentNames($items) as $name) {
            $skus = [];
            foreach ($items as $item) {
                if (($item['department'] ?? '') === $name) {
                    $skus[$item['sku'] ?? ''] = true;
                }
            }

            $departments[] = [
                'department' => $name,
                'total_skus' => count($skus),
            ];
        }

        return [
            'success' => true,
            'data' => [
                'total_departments' => count($departments),
                'departments' => $departments,
            ],
        ];
    }

    /**
     * Названия отделов, встречающиеся в остатках.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return list<string>
     */
    private function departmentNames(array $items): array
    {
        $names = array_values(array_unique(array_filter(
            array_column($items, 'department'),
            static fn (?string $name): bool => $name !== null && $name !== '',
        )));

        sort($names);

        return $names;
    }

    /**
     * Получить остатки по отделу, сведённые по товарам.
     *
     * 1С отдаёт отдел кодом (CHEM, FOOD, …) в каждой строке остатков, но
     * отдельного метода фильтрации не публикует, поэтому разбираем stock/all.
     *
     * Название отдела приходит от модели в свободной форме, и подставлять
     * его в фильтр напрямую нельзя: несовпадение дало бы пустой результат,
     * неотличимый от «в отделе ничего нет». Поэтому несовпавший отдел —
     * это отказ со списком существующих кодов, а не пустой ответ.
     *
     * Строки сводятся по товару: вопрос «какие товары в отделе» ждёт список
     * позиций, а не по одной строке на каждый склад.
     *
     * @param  string  $department  Код отдела
     * @return array<string, mixed>
     */
    public function getStockByDepartment(string $department): array
    {
        $all = $this->stockItems();
        if (! $all['success']) {
            return $all;
        }

        $items = $all['data']['items'] ?? [];
        $available = $this->departmentNames($items);

        // Отдел разрешается так же, как склад: пользователь говорит «свежие»,
        // а в данных лежит «Свежие продукты». Несколько кандидатов — тоже
        // отказ: взять первый значило бы ответить про другой отдел, и ответ
        // выглядел бы достоверным.
        $matches = $this->matchByName($department, $available);

        if (count($matches) !== 1) {
            return [
                'success' => false,
                'reason' => $matches === [] ? 'unknown_department' : 'ambiguous_department',
                'available_departments' => $available,
                'candidates' => $matches,
            ];
        }

        $matched = $matches[0];

        $products = [];
        foreach ($items as $item) {
            if (($item['department'] ?? '') !== $matched) {
                continue;
            }

            $sku = $item['sku'] ?? '';
            if (! isset($products[$sku])) {
                $products[$sku] = [
                    'sku' => $sku,
                    'name' => $item['name'] ?? null,
                    'price' => $item['price'] ?? null,
                    'total_stock' => 0.0,
                    'total_available' => 0.0,
                    'warehouses' => [],
                ];
            }

            $products[$sku]['total_stock'] += (float) ($item['stock'] ?? 0);
            $products[$sku]['total_available'] += (float) ($item['available'] ?? 0);
            $products[$sku]['warehouses'][] = [
                'warehouse' => $item['warehouse'] ?? null,
                'stock' => $item['stock'] ?? 0,
                'available' => $item['available'] ?? 0,
            ];
        }

        ksort($products);

        return [
            'success' => true,
            'data' => [
                'department' => $matched,
                'total_skus' => count($products),
                'totals' => $this->departmentTotals($products),
                'products' => array_values($products),
            ],
        ];
    }

    /**
     * Итог по отделу, посчитанный по всем его позициям.
     *
     * Считается здесь, где лежит весь отдел, а не в инструменте, который
     * отдаёт модели лишь два десятка строк. Без этого итога вопрос «сколько
     * осталось остатков по напиткам» отвечать было нечем: модель складывала
     * показанную выборку и получала величину, которой нет ни в одном
     * источнике. Рубеж происхождения такой ответ блокировал — и правильно
     * делал, но пользователь при полной витрине видел «у меня нет данных».
     *
     * Стоимость запаса считается только по позициям с известной ценой, и их
     * число возвращается рядом: сумма по половине отдела, выданная за итог,
     * ошибается молча.
     *
     * @param  array<string, array<string, mixed>>  $products
     * @return array<string, float|int>
     */
    private function departmentTotals(array $products): array
    {
        $stock = 0.0;
        $available = 0.0;
        $value = 0.0;
        $priced = 0;
        $inStock = 0;

        foreach ($products as $product) {
            $productStock = (float) ($product['total_stock'] ?? 0);
            $stock += $productStock;
            $available += (float) ($product['total_available'] ?? 0);

            if ($productStock > 0) {
                $inStock++;
            }

            if (is_numeric($product['price'] ?? null)) {
                $priced++;
                $value += (float) $product['price'] * $productStock;
            }
        }

        return [
            'positions' => count($products),
            'in_stock_positions' => $inStock,
            'out_of_stock_positions' => count($products) - $inStock,
            'total_stock' => round($stock, 2),
            'total_available' => round($available, 2),
            'total_reserved' => round($stock - $available, 2),
            'stock_value' => round($value, 2),
            'stock_value_positions' => $priced,
        ];
    }

    /**
     * Весь ассортимент, сведённый по товарам.
     *
     * Нужен для вопросов обо всей номенклатуре сразу — «самый дорогой товар»,
     * «что заканчивается». Раньше ответить на них было нечем: остатки
     * отдавались только в разрезе склада или отдела, а перебрать все разрезы
     * модель не могла, и корректным ответом оказывалось «данные не найдены»
     * при полностью доступных данных.
     *
     * Разбивка по складам здесь намеренно опущена: 64 позиции с полной
     * детализацией не оставляют модели контекста на сам ответ.
     *
     * @return array<string, mixed>
     */
    public function getAllProducts(?string $sortBy = null, ?int $limit = null): array
    {
        $all = $this->stockItems();
        if (! $all['success']) {
            return $all;
        }

        $products = [];
        foreach ($all['data']['items'] ?? [] as $item) {
            $sku = $item['sku'] ?? '';
            if ($sku === '') {
                continue;
            }

            if (! isset($products[$sku])) {
                $products[$sku] = [
                    'sku' => $sku,
                    'name' => $item['name'] ?? null,
                    'department' => $item['department'] ?? null,
                    // Цена у одного артикула разная по складам: у виски
                    // «Гвардейский» их шесть, от 10 368,57 до 11 594,96.
                    // Прежде бралась цена первой попавшейся строки, и
                    // «самый дорогой товар» зависел от порядка выдачи
                    // источника: смена источника на витрину изменила ответ
                    // с 10 368,57 на 11 260,49, не тронув ни одного числа
                    // в данных. Край обязан быть определён, а не случаен.
                    'price' => null,
                    'price_min' => null,
                    'price_max' => null,
                    'total_stock' => 0.0,
                    'total_available' => 0.0,
                ];
            }

            $price = $item['price'] ?? null;

            if (is_numeric($price)) {
                $price = (float) $price;
                $current = $products[$sku];

                $products[$sku]['price_min'] = $current['price_min'] === null
                    ? $price
                    : min((float) $current['price_min'], $price);
                $products[$sku]['price_max'] = $current['price_max'] === null
                    ? $price
                    : max((float) $current['price_max'], $price);
            }

            $products[$sku]['total_stock'] += (float) ($item['stock'] ?? 0);
            $products[$sku]['total_available'] += (float) ($item['available'] ?? 0);
        }

        ksort($products);
        $products = array_values($products);
        $totalSkus = count($products);

        // Сортировка и урезание делаются здесь, а не моделью. Получив весь
        // ассортимент, она принималась сводить его в таблицу с собственными
        // итогами, а посчитанные ею числа отсутствуют в данных инструмента и
        // отклоняются проверкой происхождения — верный по сути ответ
        // пропадал целиком. Когда в выдаче ровно то, о чём спросили,
        // складывать нечего.
        // Дорогой товар ищется по наибольшей его цене, дешёвый — по
        // наименьшей: спрашивают о крае, и край обязан быть тем же, по
        // которому идёт отбор. Показанная цена подставляется та же самая,
        // иначе строка перечня противоречила бы его порядку.
        foreach ($products as $index => $product) {
            $products[$index]['price'] = match ($sortBy) {
                'price_asc' => $product['price_min'],
                default => $product['price_max'],
            };
        }

        $sorters = [
            'price_desc' => static fn (array $a, array $b): int => ($b['price_max'] ?? 0) <=> ($a['price_max'] ?? 0),
            'price_asc' => static fn (array $a, array $b): int => ($a['price_min'] ?? 0) <=> ($b['price_min'] ?? 0),
            'stock_desc' => static fn (array $a, array $b): int => ($b['total_stock'] ?? 0) <=> ($a['total_stock'] ?? 0),
            'stock_asc' => static fn (array $a, array $b): int => ($a['total_stock'] ?? 0) <=> ($b['total_stock'] ?? 0),
        ];

        if ($sortBy !== null && isset($sorters[$sortBy])) {
            usort($products, $sorters[$sortBy]);
        }

        if ($limit !== null && $limit > 0) {
            $products = array_slice($products, 0, $limit);
        }

        return [
            'success' => true,
            'data' => [
                'total_skus' => $totalSkus,
                'returned' => count($products),
                'sorted_by' => $sortBy,
                'products' => $products,
            ],
        ];
    }

    /**
     * Получить все остатки из 1С (метод stock/all).
     *
     * 1С возвращает данные в формате:
     *   { "items": [ { "id": "...", "code": "...", "data": "магазин=S02;отдел=CHEM;товар=CHEM001;..." } ] }
     *
     * Этот метод парсит строку data в структурированный массив.
     *
     * @return array<string, mixed>
     */
    /**
     * Строки остатков для разбора — из витрины, с откатом на 1С.
     *
     * 1С публикует только stock/all, и разбор тянул ВЕСЬ склад на каждый
     * вопрос: 80 342 строки и 37,4 МБ за 1,4 секунды, после чего фильтровал
     * в PHP. При росте в десять раз это 370 МБ и пятнадцать секунд, при
     * сотне — невозможно вовсе.
     *
     * Те же строки лежат в витрине и отдаются одним запросом. Перед
     * подменой сверены все 80 342 пары «артикул × склад»: ни одного
     * расхождения по количеству, ни одного по цене.
     *
     * Пустая витрина откатывает разбор на 1С: пустой ответ и «остатков нет»
     * различить нельзя, и молча отвечать по пустоте нельзя тем более.
     *
     * getStockAll() остаётся нетронутым: по нему строится карта отделов,
     * и подмена источника там замкнула бы круг.
     *
     * @return array<string, mixed>
     */
    private function stockItems(): array
    {
        $source = app(ProvidesStockRows::class);
        $rows = $source->rows();

        if ($rows === []) {
            return $this->getStockAll();
        }

        return [
            'success' => true,
            'data' => [
                'items' => $rows,
                'total_found' => count($rows),
                'stock_source' => 'витрина (наполняется выгрузкой из 1С)',
                'stock_as_of' => $source->asOf(),
            ],
        ];
    }

    public function getStockAll(): array
    {
        // stock/all returns all 256+ records, so we need a longer timeout
        $response = $this->callHttpService('stock', 'all', [], timeout: 30);

        if (! $response['success']) {
            return $response;
        }

        // 1C wraps the response in {"success": true, "data": {...}}
        $rawData = $response['data'];
        if (isset($rawData['data'])) {
            $rawData = $rawData['data'];
        }

        $rawItems = $rawData['items'] ?? [];
        $items = [];

        foreach ($rawItems as $raw) {
            $parsed = $this->parseStockDataString($raw['data'] ?? '');
            if ($parsed !== []) {
                $items[] = $parsed;
            }
        }

        return [
            'success' => true,
            'data' => [
                'items' => $items,
                'total_found' => count($items),
            ],
        ];
    }

    /**
     * Разобрать строку данных остатков формата "ключ=значение;ключ=значение;...".
     *
     * @return array<string, mixed>
     */
    private function parseStockDataString(string $data): array
    {
        if ($data === '') {
            return [];
        }

        $result = [];
        $parts = explode(';', $data);

        foreach ($parts as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) === 2) {
                $key = trim($kv[0]);
                $value = trim($kv[1]);

                // Map Russian keys to English
                $keyMap = [
                    'магазин' => 'warehouse',
                    'отдел' => 'department',
                    'товар' => 'sku',
                    'название' => 'name',
                    'остаток' => 'stock',
                    'резерв' => 'reserved',
                    'доступно' => 'available',
                    'впути' => 'in_transit',
                    'цена' => 'price',
                    // Продажи. Ключи живут в той же карте, потому что 1С
                    // отдаёт оба сервиса одной и той же строкой «ключ=значение»,
                    // и два разных разбора разошлись бы при первой правке.
                    'дата' => 'date',
                    'количество' => 'quantity',
                    'выручка' => 'revenue',
                    'себестоимость' => 'cost',
                    // Номер документа продажи — единственное, что связывает
                    // строки одного чека. Без него анализ корзины невозможен:
                    // все продажи сливаются в одну покупку.
                    'документ' => 'document_id',
                    'чек' => 'document_id',
                    'номердокумента' => 'document_id',
                ];

                $mappedKey = $keyMap[$key] ?? $key;

                // Convert numeric values
                if (in_array($mappedKey, ['stock', 'reserved', 'available', 'in_transit'], true)) {
                    // Остаток бывает дробным: весовой товар 1С отдаёт как
                    // «0,4». Приведение к int обнуляло его, и позиция в
                    // наличии попадала в закончившиеся. Целые остатки
                    // остаются целыми — дробная часть появляется в выдаче
                    // только тогда, когда она есть в источнике.
                    $number = (float) str_replace(',', '.', $value);
                    $result[$mappedKey] = $number === floor($number) ? (int) $number : $number;
                } elseif (in_array($mappedKey, ['price', 'quantity', 'revenue', 'cost'], true)) {
                    // 1С пишет дробную часть через запятую.
                    $result[$mappedKey] = (float) str_replace(',', '.', $value);
                } else {
                    $result[$mappedKey] = $value;
                }
            }
        }

        return $result;
    }

    /**
     * Факты продаж за период.
     *
     * Возвращает строки как есть, без сведения: группировку и арифметику
     * делает инструмент, здесь только чтение и разбор формата.
     *
     * Различаются три исхода, и путать их нельзя:
     *  - сервис не опубликован или недоступен → reason=unavailable;
     *  - продаж за период не было             → success с пустым списком,
     *                                           это достоверный ответ;
     *  - строки есть                          → success со строками.
     * Пустой список, выданный за недоступность, заставил бы отвечать
     * «повторите позже» там, где верный ответ — «продаж не было».
     *
     * @return array<string, mixed>
     */
    public function getSalesFacts(string $dateFrom, string $dateTo): array
    {
        $response = $this->callHttpService('analytics', 'sales', [
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ], timeout: 30);

        if (! ($response['success'] ?? false)) {
            return ['success' => false, 'reason' => 'unavailable'];
        }

        $raw = $response['data'];
        if (isset($raw['data'])) {
            $raw = $raw['data'];
        }

        $rows = $raw['sales'] ?? $raw['items'] ?? [];
        $facts = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            // Сервис может отдавать строку «ключ=значение», как stock/all,
            // либо обычные поля JSON. Поддержаны оба вида: навязывать 1С
            // единственный формат нельзя, а гадать по факту — тем более.
            $fact = isset($row['data']) && is_string($row['data'])
                ? $this->parseStockDataString($row['data'])
                : $this->normalizeSalesRow($row);

            if (($fact['sku'] ?? '') !== '') {
                $facts[] = $fact;
            }
        }

        return ['success' => true, 'facts' => $facts];
    }

    /**
     * Привести строку продажи из JSON к внутренним именам полей.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeSalesRow(array $row): array
    {
        $number = static fn (mixed $value): float => (float) str_replace(',', '.', (string) ($value ?? 0));

        return [
            'date' => (string) ($row['date'] ?? $row['дата'] ?? ''),
            'warehouse' => (string) ($row['warehouse'] ?? $row['shop'] ?? $row['магазин'] ?? ''),
            'department' => (string) ($row['department'] ?? $row['отдел'] ?? ''),
            'sku' => (string) ($row['sku'] ?? $row['товар'] ?? ''),
            'name' => (string) ($row['name'] ?? $row['product_name'] ?? $row['название'] ?? ''),
            'quantity' => $number($row['quantity'] ?? $row['количество'] ?? 0),
            'revenue' => $number($row['revenue'] ?? $row['выручка'] ?? 0),
            'cost' => $number($row['cost'] ?? $row['себестоимость'] ?? 0),
            // Номер документа связывает строки одного чека. Раньше он здесь
            // терялся: 1С его отдавала, ETL ждал под этим же именем, а
            // нормализация до него не доносила — в витрину уходила пустая
            // строка. Анализ корзины на таких данных невозможен в принципе,
            // причём молча: все продажи выглядят одной покупкой.
            'document_id' => (string) ($row['document_id']
                ?? $row['document']
                ?? $row['документ']
                ?? $row['чек']
                ?? $row['Number']
                ?? ''),
        ];
    }

    /**
     * Опубликован ли в 1С сервис продаж.
     *
     * Проверка нужна, чтобы инструмент выручки не предлагался модели, пока
     * сервиса нет: иначе она вызовет его, получит отказ и оборвёт ответ.
     */
    public function salesServiceAvailable(): bool
    {
        $today = now()->format('Y-m-d');

        return ($this->getSalesFacts($today, $today)['success'] ?? false) === true;
    }

    /**
     * Опубликован ли в 1С сервис остатков.
     *
     * Нужна ровно затем же, зачем проверка сервиса продаж: инструмент
     * с мёртвым источником не должен предлагаться модели. Без этой проверки
     * инструмент остатков предлагался всегда, модель его вызывала и получала
     * отказ уже посреди ответа.
     *
     * Спрашивается перечень складов — самый дешёвый запрос из доступных:
     * он не требует ни артикула, ни названия магазина.
     */
    public function stockServiceAvailable(): bool
    {
        return ($this->getAllWarehouses()['success'] ?? false) === true;
    }

    /**
     * Отвечает ли OData 1С — тот путь, которым читаются документы
     * и сотрудники подразделения.
     *
     * Пустой справочник доступностью не считается: источник работает,
     * данных в нём нет, и это разные вещи.
     */
    public function odataAvailable(): bool
    {
        return ($this->getDepartmentEntity('employees', '', 1)['success'] ?? false) === true;
    }

    /**
     * Получить статус заказа клиента.
     *
     * @param  string  $orderId  Номер заказа
     * @return array<string, mixed>
     */
    public function getOrderStatus(string $orderId): array
    {
        return $this->callHttpService('orders', 'status', [
            'orderId' => $orderId,
        ]);
    }

    /**
     * Получить историю движения товара.
     *
     * @param  string  $sku  Артикул товара
     * @param  string|null  $dateFrom  Дата с (Y-m-d)
     * @param  string|null  $dateTo  Дата по (Y-m-d)
     * @return array<string, mixed>
     */
    public function getMovementHistory(string $sku, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        return $this->callHttpService('stock', 'movementHistory', array_filter([
            'sku' => $sku,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Получить список всех складов.
     *
     * 1С публикует только метод stock/all, поэтому получаем все остатки
     * и извлекаем уникальные склады на стороне приложения.
     *
     * @return array<string, mixed>
     */
    public function getAllWarehouses(): array
    {
        $all = $this->getStockAll();
        if (! $all['success']) {
            return $all;
        }

        $items = $all['data']['items'] ?? [];
        $warehouses = array_values(array_unique(array_filter(
            array_map(static fn (array $item): string => $item['warehouse'] ?? '', $items)
        )));

        return [
            'success' => true,
            'data' => [
                'warehouses' => array_map(static fn (string $w): array => ['name' => $w], $warehouses),
            ],
        ];
    }

    /**
     * Получить продажи за период.
     *
     * @param  string  $dateFrom  Дата с (Y-m-d)
     * @param  string  $dateTo  Дата по (Y-m-d)
     * @return array<int, array<string, mixed>>
     */
    public function getSales(string $dateFrom, string $dateTo): array
    {
        $response = $this->callHttpService('analytics', 'sales', [
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);

        return $response['data']['sales'] ?? [];
    }

    /**
     * Получить справочник номенклатуры через OData.
     *
     * @param  int  $top  Количество записей
     * @param  int  $skip  Смещение
     * @return array<int, array<string, mixed>>
     */
    public function getNomenclatureCatalogOData(int $top = 100, int $skip = 0): array
    {
        try {
            $url = "{$this->odataUrl}/Catalog_Номенклатура?\$top={$top}&\$skip={$skip}&\$format=json";

            $response = $this->odataRead($url);

            if (! $response->successful()) {
                Log::error('1C OData error', [
                    'status' => $response->status(),
                ]);

                return [];
            }

            return $response->json('value', []);
        } catch (ConnectionException $e) {
            Log::error('1C OData connection error', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Получить остатки через OData.
     *
     * Постраничность необязательна, но без неё выгрузка сети магазинов не
     * читается: десятки тысяч строк в одном ответе не помещаются в память
     * ни на стороне 1С, ни на стороне ETL.
     *
     * @param  string|null  $sku  Фильтр по артикулу
     * @param  int  $top  Размер страницы (0 — без ограничения)
     * @param  int  $skip  Смещение
     * @return array<int, array<string, mixed>>
     */
    public function getStockOData(?string $sku = null, int $top = 0, int $skip = 0): array
    {
        try {
            $url = "{$this->odataUrl}/Register_ОстаткиТоваров?\$format=json";

            if ($top > 0) {
                $url .= "&\$top={$top}&\$skip={$skip}";
            }

            if ($sku) {
                $url .= "&\$filter=Номенклатура/Артикул eq '{$sku}'";
            }

            $response = $this->odataRead($url);

            if (! $response->successful()) {
                return [];
            }

            return $response->json('value', []);
        } catch (ConnectionException $e) {
            Log::error('1C OData stock error', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDepartments(): array
    {
        return $this->getODataCollection($this->departmentsEndpoint, null, 500);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDepartmentEntity(string $entity, string $externalDepartmentId, int $limit = 50): array
    {
        $endpoint = match ($entity) {
            'stock' => $this->stockEndpoint,
            'sales' => $this->salesEndpoint,
            'documents' => $this->documentsEndpoint,
            'employees' => $this->employeesEndpoint,
            default => null,
        };
        $departmentField = config("services.one_c.entity_department_fields.{$entity}", 'Department');

        if (! is_string($endpoint) || $endpoint === '') {
            throw new OneCUnavailableException("1C endpoint for {$entity} is not configured.");
        }

        return $this->getODataCollection(
            $endpoint,
            sprintf("%s eq guid'%s'", $departmentField, str_replace("'", "''", $externalDepartmentId)),
            min($limit, 50),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getODataCollection(?string $endpoint, ?string $filter, int $limit): array
    {
        if (! is_string($endpoint) || $endpoint === '') {
            throw new OneCUnavailableException('1C OData endpoint is not configured.');
        }

        try {
            $query = ['$format' => 'json', '$top' => $limit];
            if ($filter !== null) {
                $query['$filter'] = $filter;
            }

            $response = $this->odataRead(rtrim($this->odataUrl, '/').'/'.$endpoint, $query);

            if (! $response->successful()) {
                Log::error('1C OData request failed', ['endpoint' => $endpoint, 'status' => $response->status()]);

                throw new OneCUnavailableException('1C returned an unsuccessful response.');
            }

            return $response->json('value', []);
        } catch (ConnectionException $exception) {
            Log::error('1C OData connection failed', ['endpoint' => $endpoint, 'error' => $exception->getMessage()]);

            throw new OneCUnavailableException('1C is unavailable.', previous: $exception);
        }
    }

    /**
     * Проверить подключение к 1С.
     *
     * @return array{connected: bool, message: string, status: int|null}
     */
    public function read(string $url, string $method = 'GET', array $query = [], int|string|null $userId = null): Response
    {
        $method = strtolower($method);
        if (! in_array($method, ['get', 'head'], true)) {
            throw new ReadOnlyViolationException;
        }

        if (Validator::make(['url' => $url], ['url' => [new SecureUrl]])->fails()) {
            throw new \InvalidArgumentException('The 1C URL failed security validation.');
        }

        try {
            $request = Http::withBasicAuth($this->username, $this->password)
                ->acceptJson()
                ->timeout((int) config('one-c.timeout', 5))
                ->retry(
                    (int) config('one-c.retry_times', 2),
                    (int) config('one-c.retry_sleep_ms', 200),
                    when: static fn (Throwable $exception): bool => $exception instanceof ConnectionException,
                    throw: false,
                )
                ->withOptions(['verify' => $this->verificationOption()]);

            return $method === 'head'
                ? $request->head($url, $query)
                : $request->get($url, $query);
        } catch (ConnectionException $exception) {
            Log::error('1C read request failed', [
                'url' => $url,
                'error' => $exception->getMessage(),
                'status' => null,
                'user_id' => $userId,
                'timestamp' => now()->toIso8601String(),
            ]);

            throw $exception;
        }
    }

    public function odataRead(string $url, array $query = []): Response
    {
        return $this->read($url, 'get', $query);
    }

    private function callHttpService(string $service, string $operation, array $params = [], int $timeout = 0): array
    {
        $url = "{$this->baseUrl}/{$service}/{$operation}";

        if ($timeout > 0) {
            $response = $this->readWithTimeout($url, 'get', $params, $timeout);
        } else {
            $response = $this->read(
                $url,
                'get',
                $params,
            );
        }

        if (! $response->successful()) {
            return [
                'success' => false,
                'error' => '1C returned an unsuccessful response.',
            ];
        }

        return [
            'success' => true,
            'data' => $response->json() ?? [],
        ];
    }

    private function verificationOption(): string|bool
    {
        return $this->verifyOption ?: true;
    }

    /**
     * Read from 1C with a custom timeout (for large responses like stock/all).
     */
    private function readWithTimeout(string $url, string $method, array $query = [], int $timeout = 30): Response
    {
        $method = strtolower($method);
        if (! in_array($method, ['get', 'head'], true)) {
            throw new ReadOnlyViolationException;
        }

        if (Validator::make(['url' => $url], ['url' => [new SecureUrl]])->fails()) {
            throw new \InvalidArgumentException('The 1C URL failed security validation.');
        }

        try {
            $request = Http::timeout($timeout);

            // Only add Basic Auth if username is configured
            if ($this->username !== '') {
                $request = $request->withBasicAuth($this->username, $this->password);
            }

            return $method === 'head'
                ? $request->head($url, $query)
                : $request->get($url, $query);
        } catch (ConnectionException $exception) {
            Log::error('1C read request failed (custom timeout)', [
                'url' => $url,
                'error' => $exception->getMessage(),
                'timeout' => $timeout,
            ]);

            throw $exception;
        }
    }
}
