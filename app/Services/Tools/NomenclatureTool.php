<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCService;
use App\Support\Measures;
use App\Support\WordStart;
use Illuminate\Support\Facades\Log;

/**
 * Tool for searching nomenclature (products) from 1C.
 *
 * ТЗ v2.1 — Section 4.1: Module "Номенклатура 1С"
 * F1.1: Semantic search across 20,000+ SKUs
 * F1.2: Mapping colloquial names to official 1C names
 * F1.3: Product cards with current stock
 */
final class NomenclatureTool extends BaseTool implements RequiresGroundedText
{
    protected string $permission = 'module.nomenclature';

    /**
     * Сколько позиций запрашивается у 1С под ограничением по категориям — с запасом на отсев.
     */
    private const SOURCE_CEILING = 150;

    /**
     * Искомый товар, категория и магазин обязаны происходить из разговора:
     * поиск товара, о котором не спрашивали, возвращает честное «не найдено»
     * и подменяет собой ответ на заданный вопрос.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['query', 'category', 'warehouse'];
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'search_nomenclature',
            // Примеров с готовыми значениями аргументов здесь больше нет.
            // Строка «"Шампунь 400мл" → query: "шампунь 400"» стоила
            // пользователю ответа: модель приняла пример за задание, трижды
            // искала шампунь вместо остатков в Казани, истратила круги вызовов
            // и завершила ответом «данные не найдены» — при том что нужные
            // цифры пришли ещё первым вызовом другого инструмента.
            // Описание говорит, ЧТО передавать, а не показывает готовый запрос.
            description: 'Поиск товаров в справочнике номенклатуры 1С: карточка товара, артикул, '
                .'категория, цена и остатки по складам. Нечёткое сопоставление разговорного названия '
                .'с официальным. Отвечает на вопросы «какой артикул у этого товара», «есть ли такой '
                .'товар в справочнике», «покажи товары категории с остатком меньше N». '
                .'В query передавай ровно то, что назвал пользователь — часть наименования или артикул; '
                .'никогда не подставляй товар, о котором он не спрашивал.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Название товара или его часть — ровно так, как назвал пользователь. '
                            .'Товар, о котором не спрашивали, сюда подставлять нельзя.',
                    ],
                    // Перечень категорий отсюда убран: он был от строительного
                    // магазина («Электрика», «Крепёж», «Инструменты») и к этому
                    // ассортименту отношения не имел. Модель читала его как
                    // описание торговли и уходила искать молоток на вопрос
                    // об остатках гипермаркета. Реальные категории отдаёт
                    // describe_data, а сам инструмент сопоставляет название
                    // нечётко и возвращает список существующих при промахе.
                    'category' => [
                        'type' => 'string',
                        'description' => 'Категория товара, как её назвал пользователь. Не угадывай: '
                            .'точный список категорий отдаёт describe_data.',
                    ],
                    'min_stock' => [
                        'type' => 'integer',
                        'description' => 'Нижняя граница остатка.',
                        'minimum' => 0,
                    ],
                    'max_stock' => [
                        'type' => 'integer',
                        'description' => 'Верхняя граница остатка.',
                        'minimum' => 0,
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Магазин, как его назвал пользователь. Список магазинов отдаёт '
                            .'get_inventory с action=all_warehouses.',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Maximum number of results to return (default 10, max 50)',
                        'minimum' => 1,
                        'maximum' => 50,
                    ],
                ],
                'required' => ['query'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.nomenclature'],
        );
    }

    /**
     * Справочник читается у 1С, а у ответа 1С категории товара нет, поэтому пользователю с ограничением по категориям
     * отдаются только позиции, артикул которых найден в справочнике витрины среди его категорий (keepItemsOfAllowedCategories).
     * Подтверждено тестом StockCategoryScopeTest.
     */
    public function enforcesCategoryScope(): bool
    {
        return true;
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $scope = $this->allowedCategories($user);

        // Ни одной категории: поиск не выполняется. «Товар не найден» здесь было бы ложью — справочник не открыт.
        if ($scope === []) {
            return $this->noCategoriesRefusal();
        }

        if ($scope === null) {
            return $this->search($arguments, $user, null);
        }

        return $this->withCategoryScopeNotice(
            CategoryScope::run($scope, fn (): array => $this->search($arguments, $user, $scope)),
            $scope,
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>|null  $scope  категории, которыми ограничен пользователь; null — без ограничения
     * @return array<string, mixed>
     */
    private function search(array $arguments, ?User $user, ?array $scope): array
    {
        $query = $arguments['query'] ?? '';
        $category = $arguments['category'] ?? null;
        $minStock = $arguments['min_stock'] ?? null;
        $maxStock = $arguments['max_stock'] ?? null;
        $warehouse = $arguments['warehouse'] ?? null;
        // Администратору выдача урезается слабее, но не бесконечно: строки
        // уходят в контекст модели, и весь каталог туда не помещается.
        $limit = $this->rowLimit($user, $arguments['limit'] ?? null, default: 10, max: 50);
        $extra = $arguments['extra'] ?? [];
        if (isset($arguments['simulate'])) {
            $extra['simulate'] = $arguments['simulate'];
        }

        if (empty(trim($query))) {
            // Промах модели, а не отказ источника. Код обязателен: без него
            // пустой аргумент неотличим от упавшей 1С, и одна неудачная
            // попытка подменяет собой весь ответ.
            return $this->error('Не указана строка поиска (query).', 'invalid_query');
        }

        // Execute via ClickHouse or 1C HTTP API (data source abstraction)
        // У источника берётся запас: отбор по началу слова отсеивает
        // часть выдачи, и режь мы до него — «хлеб» с пределом в одну строку
        // возвращал бы пусто, потому что первой пришла булочка марки
        // «Хлебный Двор». Предел применяется после отбора.
        $resultsWrap = $this->searchFromDataSource(
            query: $query,
            category: $category,
            minStock: $minStock,
            maxStock: $maxStock,
            warehouse: $warehouse,
            // Под ограничением по категориям запас берётся максимальный: часть выдачи отсеется по категориям.
            limit: $scope === null ? min($limit * 3, 150) : self::SOURCE_CEILING,
            extra: $extra,
        );

        $unavailable = $resultsWrap['unavailable'] ?? false;

        // 1C is unavailable — return an explicit error so the verification layer
        // does NOT treat this as "no data" (which would block the response).
        if ($unavailable) {
            return $this->error('Источник данных 1С временно недоступен. Повторите попытку позже.');
        }

        $sourceItems = $resultsWrap['items'] ?? [];
        $cappedBySource = false;

        if ($scope !== null) {
            $cappedBySource = count($sourceItems) >= self::SOURCE_CEILING;
            $sourceItems = $this->keepItemsOfAllowedCategories($sourceItems);

            if ($sourceItems === null) {
                return $this->error(
                    'Не удалось проверить категории товаров в витрине, поэтому справочник сейчас недоступен. Повторите попытку позже.',
                    'data_source_unavailable',
                );
            }
        }

        $items = array_slice(
            $this->keepWordStartMatches($sourceItems, $query),
            0,
            $limit,
        );

        // Empty results from a live 1C source is a VALID "no data" answer,
        // not an untrusted/stale source. Do NOT mark it as stale.
        if (empty($items)) {
            return $this->success(
                data: [
                    'products' => [],
                    'total_found' => 0,
                    'search_query' => $query,
                    'data_source' => 'one-c',
                    'stale' => false,
                ] + $this->cappedNotice($cappedBySource),
                message: __('No products found matching ":query". Try a different search term.', ['query' => $query]),
            );
        }

        return $this->success(
            data: [
                'products' => $items,
                'total_found' => count($items),
                'search_query' => $query,
                // Итог обязан приходить посчитанным. Складывать модели
                // запрещено, и без этой строки на вопрос «сколько всего
                // доступно шампуней» она перечисляла товары по одному,
                // а сам итог назвать не могла.
                'totals' => $this->totalsFor($items),
                'data_source' => 'one-c',
                'stale' => false,
            ] + $this->cappedNotice($cappedBySource),
            message: __('Found :count product(s) matching ":query"', [
                'count' => count($items),
                'query' => $query,
            ]),
        );
    }

    /**
     * Search the nomenclature data source (1C API).
     *
     * @return array{items: array<int, array<string, mixed>>, source: string, unavailable: bool}
     */
    /**
     * Оставить товары, где искомое начинает слово.
     *
     * 1С ищет вхождением подстроки и границ слова не знает. На запрос
     * «кола» она возвращала шоколад — четыре нужные буквы стоят внутри
     * этого слова, — и живой вопрос «есть ли в наличии кока-кола» получал
     * ответ «колы нет; поиск вернул 10 позиций, например шоколад и халва,
     * общий остаток 2007 штук»: сам себе противоречащий и не о том товаре.
     *
     * Правило то же, которым отбирает витрина: пока источников два, а
     * правило одно, ответы обоих сходятся.
     *
     * Требуется совпадение по КАЖДОМУ слову запроса. Составное название
     * ищется целиком: «родник плюс» находит «Родник Плюс», а «кока-кола»
     * при отсутствии колы этой марки не находит ничего — и это честный
     * ответ, а не перечень шоколада.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function keepWordStartMatches(array $items, string $query): array
    {
        $words = preg_split('/[^\p{L}\d]+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_values(array_filter(
            $words === false ? [] : $words,
            static fn (string $word): bool => mb_strlen($word) >= 3,
        ));

        // Артикул, штрихкод, слишком короткий запрос — правило неприменимо,
        // и выдача источника остаётся как есть. Молча пустой ответ здесь
        // был бы хуже лишних строк.
        if ($words === []) {
            return $items;
        }

        $kept = array_values(array_filter($items, static function (array $item) use ($words): bool {
            $name = mb_strtolower((string) ($item['name'] ?? $item['Наименование'] ?? ''));

            if ($name === '') {
                return true;
            }

            foreach ($words as $word) {
                if (preg_match('/'.str_replace('/', '\/', WordStart::pattern($word)).'/u', $name) !== 1) {
                    return false;
                }
            }

            return true;
        }));

        // Отсеялось всё — значит найденное к запросу отношения не имело,
        // и «не найдено» здесь вернее перечня чужих товаров.
        return $kept;
    }

    /**
     * Итоги по найденному набору товаров.
     *
     * Имена полей берутся у источника без переименования: 1С называет эту
     * величину total_stock, и переименовать её здесь значило бы показать
     * пользователю то, чего в 1С не написано.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function totalsFor(array $items): array
    {
        $totals = [];
        $byWarehouse = [];

        foreach ($items as $item) {
            foreach ($this->numericFields($item) as $field => $value) {
                $totals[$field] = ($totals[$field] ?? 0.0) + $value;
            }

            // 1С уже дважды меняла разрез по складам: сначала это был ключ
            // `warehouses` с полями code/stock, теперь `stock` с полями
            // warehouse/quantity. Поддержаны оба, и название склада берётся
            // тем из полей, которое пришло, — иначе итоги по магазинам молча
            // обнуляются при следующей правке на стороне 1С.
            $breakdown = $item['warehouses'] ?? $item['stock'] ?? [];

            if (! is_array($breakdown)) {
                continue;
            }

            foreach ($breakdown as $warehouse) {
                if (! is_array($warehouse)) {
                    continue;
                }

                $name = (string) ($warehouse['code'] ?? $warehouse['warehouse'] ?? '');

                if ($name === '') {
                    continue;
                }

                foreach ($this->numericFields($warehouse) as $field => $value) {
                    $byWarehouse[$name][$field] = ($byWarehouse[$name][$field] ?? 0.0) + $value;
                }
            }
        }

        ksort($byWarehouse);

        return [
            'products' => count($items),
            'sums' => array_map(static fn (float $sum): float => round($sum, 3), $totals),
            'sums_by_warehouse' => array_map(
                static fn (array $sums): array => array_map(static fn (float $sum): float => round($sum, 3), $sums),
                $byWarehouse,
            ),
        ];
    }

    /**
     * Числовые поля записи — те, что имеет смысл складывать.
     *
     * Поля не перечислены заранее намеренно. 1С уже дважды меняла состав
     * ответа: сначала присылала одно количество, потом добавила отдельно
     * остаток, доступное, резерв и товар в пути. С жёстким списком итог
     * молча оставался бы неполным ровно по тем полям, которые появились
     * последними, — а спросили как раз про доступное.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, float>
     */
    private function numericFields(array $record): array
    {
        $numeric = [];

        foreach ($record as $field => $value) {
            // Опознавательные поля не величины, а неаддитивные — величины,
            // но складывать их нельзя: сумма цен по ассортименту растёт от
            // одного добавления товара в справочник и деньгами не является.
            if (! Measures::isMeasure($field, $value) || ! Measures::isAdditive($field)) {
                continue;
            }

            $numeric[$field] = (float) $value;
        }

        return $numeric;
    }

    /**
     * Предупреждение о том, что выдача 1С дошла до потолка и позиции ограниченных категорий могли в неё не попасть.
     *
     * @return array<string, mixed>
     */
    private function cappedNotice(bool $cappedBySource): array
    {
        if (! $cappedBySource) {
            return [];
        }

        return [
            'incomplete_for_category_scope' => true,
            'answer_guidance' => 'Поиск дошёл до предела выдачи справочника ('.self::SOURCE_CEILING.' позиций): в закреплённых '
                .'категориях могут быть и другие подходящие товары. Скажи об этом и предложи уточнить запрос.',
        ];
    }

    /**
     * Оставить позиции, чей артикул есть в справочнике витрины среди разрешённых категорий.
     *
     * У ответа 1С категории товара нет, поэтому принадлежность проверяется по витрине. Позиция без артикула, как и
     * не найденная в витрине, не показывается: по ней нельзя доказать, что категория разрешена. Запрос идёт под
     * CategoryScope::run вызывающего: условие по категории стоит в нём явно, а проверка ClickHouseService убедится,
     * что оно есть у каждого обращения к таблице.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>|null null — витрина не ответила; позиции не отдаются
     */
    private function keepItemsOfAllowedCategories(array $items): ?array
    {
        $skus = [];

        foreach ($items as $item) {
            $sku = (string) ($item['sku'] ?? $item['id'] ?? $item['article'] ?? '');

            if ($sku !== '') {
                $skus[$sku] = true;
            }
        }

        if ($skus === []) {
            return [];
        }

        $sql = sprintf(
            'SELECT DISTINCT sku FROM %s WHERE sku IN (%s)%s',
            app(AnalyticsSchema::class)->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            implode(', ', array_map(SqlEscaper::literal(...), array_map('strval', array_keys($skus)))),
            CategoryScope::andCondition('category'),
        );

        try {
            $rows = app(ClickHouseService::class)->readQuery($sql);
        } catch (\Throwable $e) {
            Log::warning('NomenclatureTool: категории товаров в витрине проверить не удалось', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $allowed = [];

        foreach ($rows as $row) {
            $allowed[(string) ($row['sku'] ?? '')] = true;
        }

        return array_values(array_filter(
            $items,
            static fn (array $item): bool => isset($allowed[(string) ($item['sku'] ?? $item['id'] ?? $item['article'] ?? '')]),
        ));
    }

    private function searchFromDataSource(
        string $query,
        ?string $category,
        ?int $minStock,
        ?int $maxStock,
        ?string $warehouse,
        int $limit,
        array $extra = [],
    ): array {
        try {
            $oneC = app(OneCService::class);
            $items = $oneC->searchNomenclature($query, $limit, $extra);

            // 1C responded successfully (even with zero results) — this is a
            // trusted "no data" answer, NOT an unavailable source.
            if (is_array($items)) {
                return ['items' => $items, 'source' => 'one-c', 'unavailable' => false];
            }

            Log::warning('NomenclatureTool: 1C search returned no results', [
                'query' => $query,
            ]);
        } catch (\Throwable $e) {
            Log::warning('NomenclatureTool: 1C search failed', [
                'error' => $e->getMessage(),
                'query' => $query,
            ]);
        }

        // 1C is unavailable — signal an explicit error so the caller can
        // respond with "source unavailable" instead of fabricating data.
        return ['items' => [], 'source' => 'unavailable', 'unavailable' => true];
    }
}
