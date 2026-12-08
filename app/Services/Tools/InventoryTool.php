<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\KnowsTheDepartments;
use App\Contracts\ProvidesStockRows;
use App\Contracts\RequiresDataSource;
use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\OneCService;
use App\Support\Currency;
use App\Support\WordStart;
use Illuminate\Support\Facades\Log;

/**
 * Tool for inventory and logistics queries.
 *
 * ТЗ v2.1 — Section 4.3: Module "Остатки и логистика"
 * F3.1: Current stock by SKU across all warehouses
 * F3.2: Customer order statuses
 * F3.3: Item movement history (receipts, issues, transfers)
 *
 * All data is retrieved from 1C via OneCService. If 1C is unavailable,
 * the tool returns an explicit error — it NEVER fabricates data.
 */
final class InventoryTool extends BaseTool implements RequiresDataSource, RequiresGroundedText
{
    protected string $permission = 'module.warehouse';

    private const AVAILABILITY_CACHE_KEY = 'one-c:stock-service-available';

    private const AVAILABILITY_TTL_SECONDS = 60;

    /**
     * Опубликован ли сервис остатков в 1С.
     *
     * Инструмент читает 1С, но источника не объявлял — и предлагался модели
     * даже при мёртвой 1С. Модель его вызывала, получала отказ и обрывала
     * ответ уже посреди работы, тогда как соседний инструмент продаж
     * в такой же ситуации просто не показывался.
     *
     * Сбой самой проверки означает недоступность, а не аварию ответа:
     * оборванное соединение поднималось исключением при составлении списка
     * инструментов и роняло ответ целиком.
     */
    public function dataSourceAvailable(): bool
    {
        return $this->rememberAvailability(
            self::AVAILABILITY_CACHE_KEY,
            self::AVAILABILITY_TTL_SECONDS,
            function (): bool {
                try {
                    return app(OneCService::class)->stockServiceAvailable();
                } catch (\Throwable $e) {
                    Log::warning('1C stock service availability check failed', [
                        'error' => $e->getMessage(),
                    ]);

                    return false;
                }
            },
        );
    }

    /**
     * Артикул, магазин, отдел и номер заказа обязаны происходить из разговора.
     * Режим работы (action) и объём выдачи проверке не подлежат — их выбирает
     * модель, и в вопросе их быть не может.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['sku', 'warehouse', 'department', 'order_id'];
    }

    /** Сколько закончившихся позиций показать примером. Ответ на вопрос — счётчик. */
    private const OUT_OF_STOCK_EXAMPLES = 5;

    /**
     * Готовая фраза-ответ по счётчикам магазина.
     *
     * Числа берутся из результата 1С и нигде не пересчитываются: фраза лишь
     * складывает их в предложение. Если счётчик не пришёл, он в фразу
     * не попадает — «0 позиций» вместо «неизвестно» читалось бы как факт
     * о пустом магазине.
     */
    private function warehouseSummary(string $warehouse, mixed $total, mixed $inStock, mixed $outOfStock): ?string
    {
        if (! is_numeric($total)) {
            return null;
        }

        $summary = sprintf('В магазине «%s» всего позиций: %d', $warehouse, (int) $total);

        if (is_numeric($inStock)) {
            $summary .= sprintf(', в наличии: %d', (int) $inStock);
        }

        if (is_numeric($outOfStock)) {
            $summary .= sprintf(', закончилось (остаток 0): %d', (int) $outOfStock);
        }

        return $summary.'.';
    }

    /**
     * Готовая фраза с итогом по отделу.
     *
     * Итог назван словами и цифрами сразу, потому что именно его и спрашивают:
     * «сколько осталось остатков по напиткам» — вопрос не о двадцати
     * показанных позициях, а об отделе целиком. Пока фразы не было, модель
     * складывала выборку сама, и ответ блокировался проверкой происхождения:
     * получившейся суммы не было ни в одном источнике.
     *
     * @param  array<string, float|int>  $totals
     */
    private function departmentSummary(string $department, mixed $total, array $totals): ?string
    {
        if (! is_numeric($total)) {
            return null;
        }

        $summary = sprintf('В отделе «%s» всего позиций: %d', $department, (int) $total);

        if (is_numeric($totals['total_stock'] ?? null)) {
            $summary .= sprintf(
                ', суммарный остаток по всем складам: %s',
                $this->plainNumber($totals['total_stock']),
            );
        }

        if (is_numeric($totals['total_available'] ?? null)) {
            $summary .= sprintf(', из них доступно: %s', $this->plainNumber($totals['total_available']));
        }

        if (is_numeric($totals['out_of_stock_positions'] ?? null)) {
            $summary .= sprintf(', закончилось позиций: %d', (int) $totals['out_of_stock_positions']);
        }

        $summary .= '.';

        // Стоимость запаса приводится вместе с числом позиций, по которым она
        // посчитана: без этого сумма по части отдела читалась бы как итог.
        if (is_numeric($totals['stock_value'] ?? null) && is_numeric($totals['stock_value_positions'] ?? null)) {
            $summary .= sprintf(
                ' Стоимость запаса по цене: %s%s (учтено позиций с ценой: %d из %d).',
                $this->plainNumber($totals['stock_value']),
                // Знак валюты — у подключённой базы; нет валюты — число без единицы.
                Currency::suffix(),
                (int) $totals['stock_value_positions'],
                (int) $total,
            );
        }

        return $summary;
    }

    /**
     * Число без разделителей разрядов.
     *
     * Пробел внутри числа модель воспроизводит как попало — «1 234» уезжает
     * в ответ как «1234» либо как «1 234,00», и проверка происхождения ищет
     * потом два разных литерала. Формат один на все готовые фразы.
     */
    private function plainNumber(mixed $value): string
    {
        $number = (float) $value;

        return $number == floor($number)
            ? number_format($number, 0, '.', '')
            : number_format($number, 2, '.', '');
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'get_inventory',
            description: 'Get inventory stock levels, order statuses, and item movement history. '
                .'Use this to answer questions like "Какие остатки на складе по артикулу X?" or '
                .'"Статус заказа клиента N" or "История движения товара за период". '
                .'For "какие есть отделы", "сколько отделов", "перечисли отделы" use action=all_departments — '
                .'it returns every department with its product count. Never derive the list of departments '
                .'from a product listing and never estimate those counts yourself. '
                .'For "какие товары в отделе X" or any question about a department (отдел) use '
                .'action=stock_by_department — it returns every product of that department with '
                .'price and stock across all shops. '
                // Итог отдела приходит готовым числом, и это надо сказать
                // прямо: не найдя итога, модель складывала показанную выборку
                // и получала сумму, которой нет ни в одном источнике.
                .'For "сколько осталось остатков по отделу" the answer is the ready-made totals block '
                .'(positions, total_stock, total_available, total_reserved, stock_value) and the summary '
                .'sentence next to it — computed over the WHOLE department. Retell those figures as they '
                .'are: the products list is truncated, so never add it up yourself. '
                .'For a question about the whole assortment with no department or warehouse given — '
                .'"самый дорогой товар", "что заканчивается", "сколько всего товаров" — use '
                .'action=all_products, which returns every product with its department, price and stock. '
                .'For a superlative ("самый дорогой", "самый дешёвый", "что заканчивается") always pass '
                .'sort_by together with limit=1 — the tool does the ordering, you never sort or compare yourself. '
                .'For a question about one shop — "сколько позиций в Казани", "сколько из них закончилось" — use '
                .'action=stock_by_warehouse: it returns total_skus, in_stock and out_of_stock for that shop. '
                .'Answer with those counters as they are. The items list is truncated to the limit and '
                .'out_of_stock_examples holds a few sample SKUs — neither is the full picture, so never count, '
                .'sum or describe them as if they were the whole shop. '
                .'Note that action=all_warehouses returns only shop codes, never products or prices. '
                // Отдел выводится из категории, и соединение делает инструмент.
                // Имея категорию и состав отделов двумя отдельными ответами,
                // модель соединяла их неверно: «хлеб лежит в отделе „Бакалея
                // и заморозка“» при настоящем «Свежие продукты».
                .'For "в каком отделе лежит X", "к какому отделу относится X" use action=department_of '
                .'with product=X (or category=X when the question names a category). It returns the '
                .'product, its category and its department already resolved — never work out the '
                .'department yourself by matching a category against a department listing.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'The inventory action to perform',
                        'enum' => ['stock_by_sku', 'stock_by_warehouse', 'stock_by_department', 'all_products', 'order_status', 'movement_history', 'all_warehouses', 'all_departments', 'department_of'],
                    ],
                    'sort_by' => [
                        'type' => 'string',
                        'description' => 'Ordering for action=all_products. Use price_desc for "самый дорогой", '
                            .'price_asc for "самый дешёвый", stock_asc for "что заканчивается". '
                            .'Combine with a small limit so the answer needs no arithmetic from you.',
                        'enum' => ['price_desc', 'price_asc', 'stock_desc', 'stock_asc'],
                    ],
                    // Названия отделов и магазинов приводились здесь примерами
                    // («свежие продукты», «Казань») — и модель отправляла их
                    // в поиск на вопросы, где никаких отделов не упоминалось.
                    // Пример в схеме читается как задание тем охотнее, чем
                    // слабее модель, поэтому в схеме остаётся только правило.
                    'department' => [
                        'type' => 'string',
                        'description' => 'Отдел для action=stock_by_department — ровно так, как его назвал '
                            .'пользователь. Инструмент сам сопоставит название с существующими и вернёт '
                            .'их перечень, если не найдёт. Отдел, о котором не спрашивали, сюда '
                            .'подставлять нельзя.',
                    ],
                    'sku' => [
                        'type' => 'string',
                        'description' => 'Артикул товара из вопроса пользователя или из результата '
                            .'предыдущего вызова.',
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Магазин — так, как его назвал пользователь (достаточно части '
                            .'названия). Инструмент сопоставит его с существующими и вернёт их перечень, '
                            .'если не найдёт; пустой магазин вместо ответа он не вернёт никогда.',
                    ],
                    'order_id' => [
                        'type' => 'string',
                        'description' => 'Customer order ID or number',
                    ],
                    'period_start' => [
                        'type' => 'string',
                        'description' => 'Start date for movement history (YYYY-MM-DD)',
                    ],
                    'period_end' => [
                        'type' => 'string',
                        'description' => 'End date for movement history (YYYY-MM-DD)',
                    ],
                    'status' => [
                        'type' => 'string',
                        'description' => 'Filter by order status',
                        'enum' => ['new', 'processing', 'shipped', 'delivered', 'cancelled', 'returned'],
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Maximum results (default 20, max 100)',
                        'minimum' => 1,
                        'maximum' => 100,
                    ],
                ],
                'required' => ['action'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.warehouse'],
        );
    }

    /**
     * Остатки читаются из витрины под ограничением по категориям (CategoryScope), а то, что витрина не делит по
     * категориям, пользователю с ограничением закрыто. Подтверждено тестом StockCategoryScopeTest.
     */
    public function enforcesCategoryScope(): bool
    {
        return true;
    }

    /**
     * Действия, которые отвечают по строкам остатков витрины и потому делятся по категориям.
     *
     * @var list<string>
     */
    private const STOCK_ACTIONS = [
        'stock_by_sku', 'stock_by_warehouse', 'stock_by_department', 'all_products',
        'movement_history', 'all_departments', 'department_of',
    ];

    public function execute(array $arguments, ?User $user = null): array
    {
        $scope = $this->allowedCategories($user);

        // Ни одной категории: запрос не выполняется. «Остатков нет» здесь было бы ложью — данные есть, но не открыты.
        if ($scope === []) {
            return $this->noCategoriesRefusal();
        }

        if ($scope === null) {
            return $this->perform($arguments, $user);
        }

        // Ограничение действует на весь вызов: строки остатков из витрины приходят уже отобранными по категориям,
        // а всё прочее либо выводится из них, либо закрыто.
        return $this->withCategoryScopeNotice(
            CategoryScope::run($scope, fn (): array => $this->performForCategories($arguments, $user, $scope)),
            $scope,
        );
    }

    /**
     * Ответ пользователю, чьи данные ограничены категориями.
     *
     * Остатки идут только из витрины: откат на 1С (stock/all) отдал бы склад целиком, без разбивки по категориям,
     * поэтому пустая витрина здесь отказ, а не повод спросить 1С. Всё, что 1С отдаёт без категории (заказы клиентов),
     * закрыто. Перечень отделов считается по строкам, а не берётся у 1С готовым: в нём были бы и чужие отделы.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $scope
     * @return array<string, mixed>
     */
    private function performForCategories(array $arguments, ?User $user, array $scope): array
    {
        $action = (string) ($arguments['action'] ?? '');

        if ($action === 'order_status') {
            return $this->error(
                'Заказ клиента не делится по категориям товара, поэтому пользователю, чьи данные ограничены закреплёнными категориями, он не доступен.',
                'category_scope',
            );
        }

        if (! in_array($action, self::STOCK_ACTIONS, true)) {
            return $this->perform($arguments, $user);
        }

        $rows = app(ProvidesStockRows::class)->rows();

        if ($rows === []) {
            return $this->error(
                'В витрине нет остатков по закреплённым за пользователем категориям, либо витрина сейчас недоступна. Остатки из 1С '
                .'без разбивки по категориям ему не отдаются, поэтому ответить нельзя. Это не значит, что остатков нет.',
                'category_scope',
            );
        }

        return match ($action) {
            'all_departments' => $this->departmentsOfRows($rows),
            'department_of' => $this->departmentOfInCategories($arguments['product'] ?? null, $arguments['category'] ?? null, $rows, $scope),
            'stock_by_sku', 'movement_history' => $this->skuIsInRows((string) ($arguments['sku'] ?? ''), $rows)
                ? $this->perform($arguments, $user)
                : $this->skuNotInCategories((string) ($arguments['sku'] ?? ''), $action),
            default => $this->perform($arguments, $user),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function skuIsInRows(string $sku, array $rows): bool
    {
        // Пустой артикул проходит дальше: действие само ответит, что артикул не указан.
        return trim($sku) === '' || in_array($sku, array_column($rows, 'sku'), true);
    }

    /**
     * Артикула нет среди товаров закреплённых категорий: ответ — «такого нет у вас», а не нулевой остаток.
     *
     * @return array<string, mixed>
     */
    private function skuNotInCategories(string $sku, string $action): array
    {
        return $this->success(
            data: [
                'sku' => $sku,
                'found' => false,
                'total_quantity' => null,
                'warehouses' => [],
                'conclusion' => sprintf(
                    'Артикула «%s» нет среди товаров закреплённых категорий. Это не нулевой остаток: данные по этому артикулу пользователю не доступны. Так и скажи.',
                    $sku,
                ),
                'data_source' => $this->stockSource(),
                'stock_as_of' => app(ProvidesStockRows::class)->asOf(),
            ],
            message: sprintf('Артикул «%s» не найден среди закреплённых категорий (%s).', $sku, $action),
        );
    }

    /**
     * Перечень отделов по строкам остатков закреплённых категорий: отдел, число позиций и категории в нём.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function departmentsOfRows(array $rows): array
    {
        $byDepartment = [];

        foreach ($rows as $row) {
            $department = (string) ($row['department'] ?? '');

            if ($department === '') {
                continue;
            }

            $byDepartment[$department]['skus'][(string) ($row['sku'] ?? '')] = true;

            if (($row['category'] ?? '') !== '') {
                $byDepartment[$department]['categories'][(string) $row['category']] = true;
            }
        }

        ksort($byDepartment);

        $departments = [];
        $totalSkus = 0;

        foreach ($byDepartment as $name => $found) {
            $categories = array_keys($found['categories'] ?? []);
            sort($categories);
            $totalSkus += count($found['skus']);

            $departments[] = ['department' => $name, 'total_skus' => count($found['skus']), 'categories' => $categories];
        }

        return $this->success([
            'total_departments' => count($departments),
            'total_skus' => $totalSkus,
            'summary' => sprintf(
                'Отделов с товарами закреплённых категорий: %d, товарных позиций в них: %d.',
                count($departments),
                $totalSkus,
            ),
            'departments' => $departments,
            'data_source' => $this->stockSource(),
            'stock_as_of' => app(ProvidesStockRows::class)->asOf(),
        ]);
    }

    /**
     * Отдел товара или категории среди закреплённых категорий.
     *
     * Категория ищется только по строкам остатков закреплённых категорий: общий справочник ответил бы и про чужие.
     * Сопоставление категории с отделом — справочник устройства сети, а не данные о товарах, поэтому идёт без ограничения.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $scope
     * @return array<string, mixed>
     */
    private function departmentOfInCategories(mixed $product, mixed $knownCategory, array $rows, array $scope): array
    {
        $needle = is_string($product) ? trim($product) : '';
        $given = is_string($knownCategory) ? trim($knownCategory) : '';

        if ($needle === '' && $given === '') {
            return $this->error('Не указан товар (product) или категория (category).', 'invalid_query');
        }

        $category = $given !== ''
            ? (in_array($given, $scope, true) ? $given : null)
            : $this->categoryOfProductAmongRows($needle, $rows);

        if ($category === null) {
            return $this->success(
                data: [
                    'product' => $needle,
                    'category' => null,
                    'department' => null,
                    'data_source' => $this->stockSource(),
                ],
                message: $given !== ''
                    ? sprintf('Категории «%s» нет среди закреплённых за пользователем.', $given)
                    : sprintf('Товара «%s» нет среди закреплённых за пользователем категорий.', $needle),
            );
        }

        return CategoryScope::withoutScope(fn (): array => $this->getDepartmentOf($needle !== '' ? $needle : null, $category));
    }

    /**
     * Категория товара по строкам остатков: одна с заметным отрывом, иначе null (как у справочника ассортимента).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function categoryOfProductAmongRows(string $needle, array $rows): ?string
    {
        $pattern = '/'.str_replace('/', '\/', WordStart::pattern(mb_strtolower($needle))).'/u';
        $articlesByCategory = [];

        foreach ($rows as $row) {
            if (preg_match($pattern, mb_strtolower((string) ($row['name'] ?? ''))) === 1) {
                $articlesByCategory[(string) ($row['category'] ?? '')][(string) ($row['sku'] ?? '')] = true;
            }
        }

        $counts = array_map(count(...), $articlesByCategory);
        arsort($counts);

        if ($counts === []) {
            return null;
        }

        $names = array_keys($counts);
        $first = (int) $counts[$names[0]];
        $second = isset($names[1]) ? (int) $counts[$names[1]] : 0;

        return $second * 2 > $first ? null : (string) $names[0];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function perform(array $arguments, ?User $user): array
    {
        $action = $arguments['action'] ?? '';
        $sku = $arguments['sku'] ?? null;
        $warehouse = $arguments['warehouse'] ?? null;
        $department = $arguments['department'] ?? null;
        $orderId = $arguments['order_id'] ?? null;
        $periodStart = $arguments['period_start'] ?? null;
        $periodEnd = $arguments['period_end'] ?? null;
        // Администратору выдача урезается вдвое слабее, но не бесконечно:
        // без потолка «сколько позиций в Казани» отдавало модели шесть тысяч
        // строк, и она пересказывала их вместо ответа по счётчикам.
        $limit = $this->rowLimit($user, $arguments['limit'] ?? null);

        return match ($action) {
            'stock_by_sku' => $this->getStockBySku($sku),
            'stock_by_warehouse' => $this->getStockByWarehouse($warehouse, $limit),
            'stock_by_department' => $this->getStockByDepartment($department, $limit),
            'all_products' => $this->getAllProducts($arguments['sort_by'] ?? null, $arguments['limit'] ?? null),
            'order_status' => $this->getOrderStatus($orderId),
            'movement_history' => $this->getMovementHistory($sku, $periodStart, $periodEnd, $limit),
            'all_warehouses' => $this->getAllWarehouses(),
            'all_departments' => $this->getAllDepartments(),
            'department_of' => $this->getDepartmentOf($arguments['product'] ?? null, $arguments['category'] ?? null),
            // Неизвестное действие придумала модель, а не сломался источник:
            // это ошибка запроса, и она обязана давать шанс повторить вызов
            // правильно, а не приводить к «повторите попытку позже».
            default => $this->error(
                "Неизвестное действие «{$action}». Допустимые: stock_by_sku, stock_by_warehouse, "
                .'stock_by_department, all_products, order_status, movement_history, all_warehouses, '
                .'all_departments, department_of.',
                'invalid_query',
            ),
        };
    }

    /**
     * Чем на самом деле отвечен вопрос об остатках.
     *
     * Подпись обязана называть источник верно. Остатки читаются из витрины —
     * 1С публикует только stock/all и отдаёт весь склад целиком на каждый
     * вопрос, — а витрина наполняется выгрузкой, то есть отстаёт. Оставить
     * здесь «1С» значило бы обещать первоисточник и показать копию.
     *
     * Пустая витрина откатывает разбор на 1С, и подпись тогда честно
     * называет 1С.
     */
    private function stockSource(): string
    {
        return app(ProvidesStockRows::class)->rows() === []
            ? 'one-c'
            : 'витрина (наполняется выгрузкой из 1С)';
    }

    private function getStockBySku(?string $sku): array
    {
        if (empty($sku)) {
            return $this->error('Не указан артикул (sku).', 'invalid_query');
        }

        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getStockBySku($sku);

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];

                return $this->success([
                    'sku' => $sku,
                    'product_name' => $data['product_name'] ?? null,
                    'warehouses' => $data['warehouses'] ?? [],
                    'total_quantity' => $data['total_quantity'] ?? null,
                    'total_available' => $data['total_available'] ?? null,
                    'data_source' => $this->stockSource(),
                    'stock_as_of' => app(ProvidesStockRows::class)->asOf(),
                ]);
            }

            Log::warning('1C stock_by_sku returned failure', [
                'sku' => $sku,
                'error' => $response['error'] ?? 'unknown',
            ]);
        } catch (\Throwable $e) {
            Log::warning('1C stock_by_sku failed', [
                'sku' => $sku,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }

    /**
     * Остатки отдела, сведённые по товарам.
     *
     * Несовпавший код отдела возвращается как ошибка построения запроса
     * со списком существующих кодов, а не как пустой результат: пустота
     * читалась бы моделью как «в отделе ничего нет», и она сообщила бы
     * об этом пользователю с чистой совестью.
     *
     * @return array<string, mixed>
     */
    private function getStockByDepartment(?string $department, int $limit): array
    {
        if (empty(trim((string) $department))) {
            return $this->error('Не указан отдел (department).', 'invalid_query');
        }

        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getStockByDepartment((string) $department);

            $reason = $response['reason'] ?? null;

            if ($reason === 'unknown_department') {
                $available = implode(', ', $response['available_departments'] ?? []);

                return $this->error(
                    "Отдел «{$department}» в данных не найден. Существующие отделы: {$available}. "
                    .'Повтори вызов с одним из этих названий.',
                    'invalid_query',
                );
            }

            if ($reason === 'ambiguous_department') {
                $candidates = implode(', ', $response['candidates'] ?? []);

                return $this->error(
                    "Названию «{$department}» соответствует несколько отделов: {$candidates}. "
                    .'Повтори вызов с одним из них или уточни у пользователя, какой из них нужен.',
                    'invalid_query',
                );
            }

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];
                $products = array_slice($data['products'] ?? [], 0, $limit);

                $total = $data['total_skus'] ?? null;
                $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];

                return $this->success([
                    'department' => $data['department'] ?? $department,
                    'total_skus' => $total,
                    // Итог по всему отделу, а не по показанной выборке.
                    //
                    // Вопрос «сколько осталось остатков по отделу» — это вопрос
                    // об итоге, и до появления этих полей ответить на него было
                    // нечем: модель складывала двадцать показанных строк и
                    // получала сумму, которой нет ни в одном источнике.
                    'totals' => $totals !== [] ? $totals : null,
                    // Готовая фраза с теми же числами: пересказать предложение
                    // модели по силам, а собрать его из полей — не всегда.
                    'summary' => $this->departmentSummary(
                        (string) ($data['department'] ?? $department),
                        $total,
                        $totals,
                    ),
                    'products' => $products,
                    'returned' => count($products),
                    // Прямая пометка о том, что перечень урезан.
                    //
                    // Без неё двадцать показанных строк принимались за весь
                    // отдел: в ответе появлялось «доступно для продажи 2422
                    // бублика и 1113 булочек» — остатки двух товаров, выданные
                    // за итог по отделу из трёх тысяч позиций.
                    'products_note' => is_numeric($total) && count($products) < (int) $total
                        ? sprintf(
                            'Показано %d позиций из %d — это выборка, а не весь отдел. Не описывай отдел '
                            .'по ней, не складывай её значения и не выдавай остатки отдельных товаров '
                            .'за итог отдела.',
                            count($products),
                            (int) $total,
                        )
                        : null,
                    'data_source' => $this->stockSource(),
                    'stock_as_of' => app(ProvidesStockRows::class)->asOf(),
                ]);
            }

            Log::warning('1C stock_by_department returned failure', [
                'department' => $department,
                'error' => $response['error'] ?? 'unknown',
            ]);
        } catch (\Throwable $e) {
            Log::warning('1C stock_by_department failed', [
                'department' => $department,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }

    /**
     * Весь ассортимент с ценами и остатками.
     *
     * Ограничение limit сюда намеренно не передаётся: вопросы вида «самый
     * дорогой товар» требуют полного перечня, а урезанный список дал бы
     * уверенный и неверный ответ по случайной части ассортимента.
     *
     * @return array<string, mixed>
     */
    private function getAllProducts(?string $sortBy, ?int $limit): array
    {
        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getAllProducts($sortBy, $limit);

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];

                return $this->success([
                    'total_skus' => $data['total_skus'] ?? null,
                    // Сколько строк реально отдано: без этого модель приняла бы
                    // урезанную выдачу за весь ассортимент.
                    'returned' => $data['returned'] ?? null,
                    'sorted_by' => $data['sorted_by'] ?? null,
                    'products' => $data['products'] ?? [],
                    'data_source' => $this->stockSource(),
                    'stock_as_of' => app(ProvidesStockRows::class)->asOf(),
                ]);
            }

            Log::warning('1C all_products returned failure', [
                'error' => $response['error'] ?? 'unknown',
            ]);
        } catch (\Throwable $e) {
            Log::warning('1C all_products failed', [
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }

    /**
     * Остатки склада со счётчиками наличия.
     *
     * Несовпавшее название склада возвращается как ошибка построения запроса
     * со списком реальных складов — по той же причине, что и у отдела: пустая
     * выдача читается моделью как «на складе ничего нет». Именно так вопрос
     * «сколько позиций в Казани» получил ответ «0 позиций»: в данных склад
     * называется «Гипермаркет Казань».
     *
     * @return array<string, mixed>
     */
    private function getStockByWarehouse(?string $warehouse, int $limit): array
    {
        if (empty(trim((string) $warehouse))) {
            return $this->error('Не указан склад (warehouse).', 'invalid_query');
        }

        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getStockByWarehouse((string) $warehouse);

            $reason = $response['reason'] ?? null;

            if ($reason === 'unknown_warehouse') {
                $available = implode(', ', $response['available_warehouses'] ?? []);

                return $this->error(
                    "Склад «{$warehouse}» в данных не найден. Существующие склады: {$available}. "
                    .'Повтори вызов с одним из этих названий.',
                    'invalid_query',
                );
            }

            if ($reason === 'ambiguous_warehouse') {
                $candidates = implode(', ', $response['candidates'] ?? []);

                return $this->error(
                    "Названию «{$warehouse}» соответствует несколько складов: {$candidates}. "
                    .'Повтори вызов с одним из них или уточни у пользователя, какой из них нужен.',
                    'invalid_query',
                );
            }

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];
                $items = array_slice($data['items'] ?? [], 0, $limit);

                return $this->success([
                    // Готовая фраза с теми же числами, что и в полях ниже.
                    //
                    // Собирается здесь, а не оставляется модели: девятимиллиардная
                    // модель, получив счётчики вперемешку с двумя десятками строк
                    // товаров, уходила разбирать строки и отвечала про отдел
                    // вместо магазина. Пересказать готовое предложение ей по силам,
                    // а числа в нём — те же, что прошли проверку происхождения.
                    'summary' => $this->warehouseSummary(
                        (string) ($data['warehouse'] ?? $warehouse),
                        $data['total_skus'] ?? null,
                        $data['in_stock'] ?? null,
                        $data['out_of_stock'] ?? null,
                    ),
                    'warehouse' => $data['warehouse'] ?? $warehouse,
                    'total_skus' => $data['total_skus'] ?? null,
                    // Ответ на «сколько закончилось» — это счётчик инструмента.
                    // Пересчитать его по выдаче нельзя: она урезана.
                    'out_of_stock' => $data['out_of_stock'] ?? null,
                    'in_stock' => $data['in_stock'] ?? null,
                    'items' => $items,
                    // Сколько строк реально отдано: без этого модель приняла бы
                    // урезанную выдачу за весь склад.
                    'returned' => count($items),
                    // Именно примеры, а не список закончившегося. Двадцать
                    // нулевых строк рядом с полной выдачей модель приняла за
                    // весь склад и заявила, что закончилось всё: два списка
                    // одинаковой формы в одном ответе неразличимы, если не
                    // назвать их разными словами и не сделать разными по длине.
                    'out_of_stock_examples' => array_slice($data['out_of_stock_items'] ?? [], 0, self::OUT_OF_STOCK_EXAMPLES),
                    'data_source' => $this->stockSource(),
                    'stock_as_of' => app(ProvidesStockRows::class)->asOf(),
                ]);
            }

            Log::warning('1C stock_by_warehouse returned failure', [
                'warehouse' => $warehouse,
                'error' => $response['error'] ?? 'unknown',
            ]);
            // Отсюда управление уходит к общему отказу ниже: пустой ответ
            // вместо счётчиков модель приняла бы за «в магазине ничего нет».
        } catch (\Throwable $e) {
            Log::warning('1C stock_by_warehouse failed', [
                'warehouse' => $warehouse,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }

    private function getOrderStatus(?string $orderId): array
    {
        if (empty($orderId)) {
            return $this->error('Не указан номер заказа (order_id).', 'invalid_query');
        }

        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getOrderStatus($orderId);

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];

                return $this->success([
                    'order_id' => $orderId,
                    'status' => $data['status'] ?? null,
                    'customer' => $data['customer'] ?? null,
                    'created_at' => $data['created_at'] ?? null,
                    'items_count' => $data['items_count'] ?? null,
                    'total_amount' => $data['total_amount'] ?? null,
                    'warehouse' => $data['warehouse'] ?? null,
                    'tracking' => $data['tracking'] ?? [],
                    'data_source' => 'one-c',
                ]);
            }

            Log::warning('1C order_status returned failure', [
                'order_id' => $orderId,
                'error' => $response['error'] ?? 'unknown',
            ]);
        } catch (\Throwable $e) {
            Log::warning('1C order_status failed', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }

    private function getMovementHistory(?string $sku, ?string $periodStart, ?string $periodEnd, int $limit): array
    {
        if (empty($sku)) {
            return $this->error('Не указан артикул (sku) для истории движения.', 'invalid_query');
        }

        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getMovementHistory($sku, $periodStart, $periodEnd);

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];

                return $this->success([
                    'sku' => $sku,
                    'product_name' => $data['product_name'] ?? null,
                    'period' => [
                        'start' => $data['period']['start'] ?? $periodStart ?? now()->subMonth()->format('Y-m-d'),
                        'end' => $data['period']['end'] ?? $periodEnd ?? now()->format('Y-m-d'),
                    ],
                    'movements' => array_slice($data['movements'] ?? [], 0, $limit),
                    'data_source' => 'one-c',
                ]);
            }

            Log::warning('1C movement_history returned failure', [
                'sku' => $sku,
                'error' => $response['error'] ?? 'unknown',
            ]);
        } catch (\Throwable $e) {
            Log::warning('1C movement_history failed', [
                'sku' => $sku,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }

    private function getAllWarehouses(): array
    {
        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getAllWarehouses();

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];

                return $this->success([
                    'warehouses' => $data['warehouses'] ?? [],
                    'data_source' => 'one-c',
                ]);
            }

            Log::warning('1C all_warehouses returned failure', [
                'error' => $response['error'] ?? 'unknown',
            ]);
        } catch (\Throwable $e) {
            Log::warning('1C all_warehouses failed', [
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }

    /**
     * Перечень отделов с числом позиций в каждом.
     *
     * Отвечать на «какие есть отделы» было нечем: для складов такое действие
     * есть, для отделов его не было. Модель бралась за ассортимент, перечня
     * отделов там не находила и досочиняла итоги, после чего проверка чисел
     * отвергала ответ целиком — при полностью доступном источнике.
     *
     * @return array<string, mixed>
     */
    /**
     * Отдел, в котором лежит названный товар.
     *
     * Соединение делает код, а не модель. Получив отдельно категорию
     * товара и отдельно состав отделов, модель отвечала «хлеб лежит
     * в отделе „Бакалея и заморозка“» при настоящем «Свежие продукты»:
     * обе строки стояли перед ней, и сопоставила она их неверно.
     *
     * Здесь ответ приходит готовым — отдел, категория и число позиций
     * отдела, — и пересказывать в нём нечего.
     */
    private function getDepartmentOf(mixed $product, mixed $knownCategory = null): array
    {
        $needle = is_string($product) ? trim($product) : '';
        $given = is_string($knownCategory) ? trim($knownCategory) : '';

        if ($needle === '' && $given === '') {
            return $this->error('Не указан товар (product) или категория (category).', 'invalid_query');
        }

        try {
            // Готовая категория по наименованию не ищется: «Хлеб и выпечка» —
            // значение справочника категорий, а не название товара.
            $category = $given !== ''
                ? $given
                : app(KnowsTheAssortment::class)->categoryOfNameStem($needle);

            if ($category === null) {
                return $this->success(
                    data: [
                        'product' => $needle,
                        'category' => null,
                        'department' => null,
                        'data_source' => 'one-c',
                    ],
                    message: sprintf('Товара с наименованием «%s» в номенклатуре нет.', $needle),
                );
            }

            $departments = app(KnowsTheDepartments::class);
            $department = $departments->departmentOfCategory($category);

            return $this->success(
                data: [
                    'product' => $needle,
                    'category' => $category,
                    'department' => $department,
                    'data_source' => 'one-c',
                ],
                message: $department === null
                    ? sprintf('Категория «%s» не относится ровно к одному отделу.', $category)
                    : sprintf('%s: категория «%s», отдел — «%s».', $needle !== '' ? 'Товар «'.$needle.'»' : 'Категория', $category, $department),
            );
        } catch (\Throwable $e) {
            Log::warning('1C department_of failed', ['error' => $e->getMessage(), 'product' => $needle]);

            return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
        }
    }

    private function getAllDepartments(): array
    {
        try {
            $oneC = app(OneCService::class);
            $response = $oneC->getDepartmentSummary();

            if (($response['success'] ?? false) === true) {
                $data = $response['data'] ?? [];
                $departments = $data['departments'] ?? [];

                // Итог по всей номенклатуре считается здесь.
                //
                // «Сколько всего товаров и сколько отделов» — один вопрос,
                // и оба числа лежат в одном ответе. Складывать перечень
                // модели нельзя: сумма, которой нет в результате инструмента,
                // блокируется проверкой происхождения, и половина ответа
                // превращалась в «точное количество товаров отсутствует».
                $totalSkus = array_sum(array_map(
                    static fn (array $row): int => (int) ($row['total_skus'] ?? 0),
                    $departments,
                ));

                // Состав отдела приписывается здесь.
                //
                // Отдел и категория — разные сущности, и без их связи вопрос
                // «в каком отделе лежит хлеб» ответить нечем: справочник
                // называл только имена отделов и число позиций. Ответ выходил
                // «хлеб находится в отделе „Хлеб и выпечка“» — это категория,
                // выданная за отдел, при настоящем отделе «Свежие продукты».
                //
                // Недоступность 1С здесь ответ не отменяет: имена отделов уже
                // получены, и потерять их из-за необязательного уточнения
                // значило бы ответить «источник недоступен» на вопрос,
                // на который ответ есть.
                $departments = array_map(function (array $row): array {
                    $name = (string) ($row['department'] ?? '');

                    try {
                        $found = $name === '' ? null : app(KnowsTheDepartments::class)->categoriesOf($name);
                    } catch (\Throwable) {
                        $found = null;
                    }

                    return $found === null
                        ? $row
                        : $row + ['categories' => $found['categories']];
                }, $departments);

                return $this->success([
                    'total_departments' => $data['total_departments'] ?? null,
                    'total_skus' => $totalSkus,
                    'summary' => sprintf(
                        'Всего отделов: %d, всего товарных позиций в номенклатуре: %d.',
                        (int) ($data['total_departments'] ?? count($departments)),
                        $totalSkus,
                    ),
                    'departments' => $departments,
                    'data_source' => 'one-c',
                ]);
            }

            Log::warning('1C all_departments returned failure', [
                'error' => $response['error'] ?? 'unknown',
            ]);
        } catch (\Throwable $e) {
            Log::warning('1C all_departments failed', [
                'error' => $e->getMessage(),
            ]);
        }

        return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
    }
}
