<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Models\User;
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

    public function execute(array $arguments, ?User $user = null): array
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
            limit: min($limit * 3, 150),
            extra: $extra,
        );

        $items = array_slice(
            $this->keepWordStartMatches($resultsWrap['items'] ?? [], $query),
            0,
            $limit,
        );
        $source = $resultsWrap['source'] ?? 'unavailable';
        $unavailable = $resultsWrap['unavailable'] ?? false;

        // 1C is unavailable — return an explicit error so the verification layer
        // does NOT treat this as "no data" (which would block the response).
        if ($unavailable) {
            return $this->error('Источник данных 1С временно недоступен. Повторите попытку позже.');
        }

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
                ],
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
            ],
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
