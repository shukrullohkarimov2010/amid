<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\Analytics\PivotSpec;
use App\DTO\ToolCallDefinition;
use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Agent\CatalogMatcher;
use App\Services\Agent\ProductGroups;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataChecks;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\SemanticLayer;
use App\Services\Analytics\SqlEscaper;
use App\Services\Analytics\SupplierGroups;
use App\Services\Analytics\VirtualStockRule;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Support\Currency;
use App\Support\Measures;
use App\Support\ProductPackage;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Универсальная сводная таблица — аналог сводной таблицы Power BI.
 *
 * Заменяет собой десяток узких инструментов: любой вопрос вида
 * «показатель X в разрезе Y с отбором Z за период P» решается одним
 * вызовом. Модель не пишет SQL, а заполняет структуру, которая целиком
 * проверяется по AnalyticsSchema (см. PivotSpec и QueryCompiler).
 *
 * Итоги и доли считаются здесь, в PHP: складывать колонку чисел —
 * не работа языковой модели.
 */
final class PivotQueryTool extends AnalyticsBaseTool
{
    /** Столько самых продаваемых объёмов называется по отдельности; остальные — одной строкой. */
    private const SIZES_SHOWN = 12;

    private const MONTH_NAMES = [
        1 => 'январь', 2 => 'февраль', 3 => 'март', 4 => 'апрель', 5 => 'май', 6 => 'июнь',
        7 => 'июль', 8 => 'август', 9 => 'сентябрь', 10 => 'октябрь', 11 => 'ноябрь', 12 => 'декабрь',
    ];

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'run_pivot_query',
            description: 'Универсальный аналитический запрос к витрине: любые показатели в любых разрезах '
                .'с фильтрами и периодом. Отвечает на вопросы вида «выручка по категориям за квартал», '
                .'«топ-10 товаров по марже», «средний чек по складам помесячно». '
                .'Перед фильтрацией по названию категории, склада или товара сначала вызови describe_data '
                .'или resolve_entity, чтобы узнать точные значения.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'table' => [
                        'type' => 'string',
                        'description' => 'Таблица витрины. По умолчанию sales.',
                        'enum' => $this->schema->tables(),
                    ],
                    'measures' => [
                        'type' => 'array',
                        'description' => 'Показатели. Для sales: revenue, cost, margin, margin_percent, quantity, '
                            .'orders_count, average_check, average_price, sku_count. '
                            .'Полный список по каждой таблице выдаёт describe_data.',
                        'items' => ['type' => 'string'],
                        'minItems' => 1,
                        'maxItems' => PivotSpec::MAX_MEASURES,
                    ],
                    'dimensions' => [
                        'type' => 'array',
                        'description' => 'Разрезы: колонки таблицы или разрезы по времени '
                            .'(day, week, month, quarter, year). Без разрезов вернётся один итог. '
                            .'Максимум 3.',
                        'items' => ['type' => 'string'],
                        'maxItems' => PivotSpec::MAX_DIMENSIONS,
                    ],
                    'filters' => [
                        'type' => 'array',
                        'description' => 'Условия отбора. Для числа чеков дороже X: table=sales, measures=["orders_count"], filters=[{"column":"check_total","operator":"gt","value":X}], без dimensions. Оператор gte включает равные порогу.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'column' => ['type' => 'string', 'description' => 'Колонка таблицы'],
                                'operator' => [
                                    'type' => 'string',
                                    'description' => 'Оператор сравнения',
                                    'enum' => AnalyticsFilter::OPERATORS,
                                ],
                                'value' => ['description' => 'Значение или список значений'],
                            ],
                            'required' => ['column', 'value'],
                        ],
                    ],
                    'period' => [
                        'type' => 'string',
                        'description' => 'Именованный период.',
                        'enum' => [
                            'today', 'yesterday', 'last_7_days', 'last_30_days', 'last_90_days',
                            'this_week', 'last_week', 'this_month', 'last_month',
                            'this_quarter', 'last_quarter', 'this_year', 'last_year', 'last_12_months',
                            // Всё загруженное время — для сравнения крупных отрезков
                            // между собой: внутри года сравнивать годы не из чего.
                            'all_time',
                        ],
                    ],
                    'period_start' => [
                        'type' => 'string',
                        'description' => 'Начало периода в формате ГГГГ-ММ-ДД (вместо period).',
                    ],
                    'period_end' => [
                        'type' => 'string',
                        'description' => 'Конец периода в формате ГГГГ-ММ-ДД (вместо period).',
                    ],
                    'order_by' => [
                        'type' => 'string',
                        'description' => 'Сортировка по одному из запрошенных показателей или разрезов.',
                    ],
                    'order_direction' => [
                        'type' => 'string',
                        'description' => 'Направление сортировки. По умолчанию desc — это ЛУЧШИЕ значения. '
                            .'Если спрашивают про худшие, низкие, минимальные или убыточные позиции, '
                            .'обязательно передай asc: иначе вернётся противоположный конец рейтинга.',
                        'enum' => ['asc', 'desc'],
                    ],
                    'absent_in' => [
                        'type' => 'string',
                        'description' => 'Только для table=stock с отбором по товару: вернуть склады, где такого товара НЕТ на остатке '
                            .'(вопрос «в каких магазинах нет сыра»). Разность списков считает приложение.',
                        'enum' => ['warehouse'],
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Количество строк, по умолчанию 50, максимум '.PivotSpec::MAX_LIMIT.'.',
                        'minimum' => 1,
                        'maximum' => PivotSpec::MAX_LIMIT,
                    ],
                    'share_of_whole' => [
                        'type' => 'boolean',
                        'description' => 'Вернуть долю выбранного (по filters) в общем итоге того же периода без отбора: '
                            .'«какую долю выручки сети составляет Москва». Долю считает инструмент (share_of_whole_percent), модель её не вычисляет. '
                            .'С разрезом (dimensions ["warehouse"]) это доля выбранного во всех продажах той же строки: «доля яблок в товарообороте каждого магазина».',
                    ],
                    'only_supplier_group' => [
                        'type' => 'string',
                        'description' => 'Для рейтинга по supplier, если просят объединить одно названное семейство: его первое слово. Остальные контрагенты будут показаны отдельно.',
                    ],
                    'rank_counterparties' => [
                        'type' => 'boolean',
                        'description' => 'Ранжировать отдельных контрагентов по их полному наименованию. Передай true для поиска конкретного поставщика или сравнения контрагентов по отдельности.',
                    ],
                    'order_by_share' => [
                        'type' => 'boolean',
                        'description' => 'Вместе с share_of_whole: упорядочить строки по этой доле (order_direction задаёт направление).',
                    ],
                    'explain_pair' => [
                        'type' => 'boolean',
                        'description' => 'Для двух строк: разложить разницу выручки на вклад числа чеков и среднего чека. Нужны показатели revenue, orders_count и average_check; арифметику делает инструмент.',
                    ],
                    'rank_among' => [
                        'type' => 'boolean',
                        'description' => 'Вернуть место каждой выбранной строки (по filters) среди ВСЕХ значений разреза за тот же период: '
                            .'«на каком месте поставщик Азизи», «входит ли магазин в топ 5». Нужен один разрез и один показатель. '
                            .'Место считает инструмент (rank в строке, всего позиций — ranking_total), модель его не вычисляет.',
                    ],
                    'within_top' => [
                        'type' => 'object',
                        'description' => 'Считать только по участникам рейтинга продаж: «из топ 50 по выручке за ноябрь — у кого нет остатка», '
                            .'«как эти же товары продавались в октябре». Итоги и счётчики тогда относятся только к ним.',
                        'properties' => [
                            'dimension' => ['type' => 'string', 'enum' => ['product_name', 'category', 'warehouse']],
                            'measure' => ['type' => 'string', 'description' => 'Показатель, по которому составлен рейтинг.'],
                            'limit' => ['type' => 'integer', 'description' => 'Сколько первых позиций, не больше 100.'],
                            'places' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Только места рейтинга с этими номерами: «первый и второй» — [1, 2]. Номера считает инструмент.'],
                            'order_direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                            'period' => ['type' => 'string'],
                            'period_start' => ['type' => 'string'],
                            'period_end' => ['type' => 'string'],
                            'filters' => ['type' => 'array', 'items' => ['type' => 'object']],
                        ],
                    ],
                    'materiality' => [
                        'type' => 'array',
                        'description' => 'Порог существенности: убирает позиции мельче заданной доли в показателе. '
                            .'Нужен, когда спрашивают про худшие позиции «при заметном обороте» — иначе внизу '
                            .'рейтинга по рентабельности окажутся товары с совсем маленьким оборотом. '
                            .'Показатель порога min_share_percent должен складываться (revenue, margin, quantity), а не быть отношением. '
                            .'Для вопросов «какие магазины продали больше 8 млн», «сколько дней выручка превышала 20 млн», «у кого маржинальность выше 25%» '
                            .'задай границу значения (min_value, max_value, at_least, at_most) или above_average: отбор делает запрос по всей выборке, '
                            .'а число подошедших позиций приходит в rows_matching_threshold.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'measure' => ['type' => 'string'],
                                'min_share_percent' => ['type' => 'number'],
                                'min_value' => ['type' => 'number', 'description' => 'Показатель строки строго больше числа.'],
                                'max_value' => ['type' => 'number', 'description' => 'Показатель строки строго меньше числа.'],
                                'at_least' => ['type' => 'number', 'description' => 'Показатель строки не меньше числа.'],
                                'at_most' => ['type' => 'number', 'description' => 'Показатель строки не больше числа.'],
                                'above_average' => ['type' => 'boolean', 'description' => 'Показатель строки выше среднего по выборке.'],
                            ],
                            'required' => ['measure'],
                        ],
                    ],
                ],
                'required' => ['measures'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    /**
     * Все запросы инструмента строятся через QueryCompiler, где ставится условие по закреплённым категориям,
     * а то, что обошло бы компилятор, останавливает проверка в ClickHouseService. Подтверждено тестом
     * CategoryScopeTest.
     */
    public function enforcesCategoryScope(): bool
    {
        return true;
    }

    /**
     * Все запросы инструмента строятся через QueryCompiler (условие по магазину ставится в compileWhere) либо несут
     * `AccessScope::andCondition`; подтверждено `AccessScopeStoresTest`.
     */
    public function enforcesStoreScope(): bool
    {
        return true;
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $access = AccessScope::forUser($user);
        $scope = $access->categories;

        // Ни одного доступного магазина (запись об области есть, а магазинов в справочнике по ней нет): данные не открыты.
        if ($access->stores === []) {
            return $this->error(
                'За пользователем не закреплено ни одного магазина (или закреплённых магазинов нет в справочнике), поэтому данные ему не доступны. '
                .'Это не отсутствие продаж: нужно, чтобы администратор уточнил доступные магазины.',
                'category_scope',
            );
        }

        // Ни одной закреплённой категории: запрос не выполняется. «Ноль продаж» здесь был бы ложью —
        // данные есть, пользователю они не открыты.
        if ($scope === []) {
            return $this->error(
                'За пользователем не закреплено ни одной категории, поэтому данные ему не доступны. Это не отсутствие продаж: '
                .'нужно, чтобы администратор закрепил за ним категории.',
                'no_categories',
            );
        }

        // Ограничение действует на весь вызов, откуда бы он ни пришёл: из чата, со страницы таблицы,
        // из пересчёта виджета по другому периоду.
        $result = AccessScope::run($access, fn (): array => $this->executeScoped($arguments));

        return $access->isRestricted() ? $this->withScopeNotice($result, $access) : $result;
    }

    /**
     * Приписать к ответу границы данных: ответ обязан сказать, что видит только закреплённые категории.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function withScopeNotice(array $result, AccessScope $access): array
    {
        if (($result['success'] ?? false) !== true || ! is_array($result['data'] ?? null)) {
            return $result;
        }

        $scope = $access->categories ?? [];
        $guidance = $access->categories === null
            ? ''
            : 'Данные ограничены категориями, закреплёнными за пользователем: «'.implode('», «', $scope).'». Скажи об этом в ответе.';

        if ($access->stores !== null) {
            $result['data']['store_scope'] = $access->stores;
            $guidance = trim($guidance.' Данные ограничены магазинами, доступными пользователю (store_scope): итог — по ним, а не по всей сети. '
                .'«По всей сети» и «доля в сети» не пиши: скажи «по доступным вам магазинам».');
        }

        if (($result['data']['rows'] ?? null) === [] && empty($result['data']['filter_value_not_found'])) {
            $guidance .= $access->categories === null
                ? ' Строк нет: скажи, что в доступных вам магазинах таких данных нет. Не называй это нулевыми продажами вообще — по остальным магазинам данные пользователю не доступны.'
                : ' Строк нет: скажи, что среди закреплённых категорий таких данных нет. Не называй это нулевыми продажами вообще — '
                    .'по остальным категориям данные пользователю не доступны.';
        }

        if ($access->categories !== null) {
            $result['data']['category_scope'] = $scope;
        }

        $result['data']['answer_guidance'] = trim(((string) ($result['data']['answer_guidance'] ?? '')).' '.$guidance);

        if (isset($result['data']['supplier_report']) && $access->categories !== null) {
            $result['data']['supplier_report'] .= "\n\nДанные по закреплённым за вами категориям: «".implode('», «', $scope).'».';
        }

        return $result;
    }

    /**
     * Рейтинг поставщиков со сведёнными семействами: «Таджеро (14 поставщиков)» вместо четырнадцати строк «Таджеро …».
     *
     * Сначала рассчитываются суммы групп, затем применяются порог и лимит рейтинга.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{rows: list<array<string, mixed>>, groups: array<string, array<string, mixed>>, total: int, before_threshold: int, matching_total: float|null, totals: array<string, float|null>, complete: bool}|null
     */
    private function groupedSupplierRows(PivotSpec $spec, array $arguments): ?array
    {
        if ($spec->dimensions !== ['supplier']
            || ! $this->schema->hasColumn($spec->table, 'supplier')
            || $spec->offset !== 0
            || $spec->orderBy === null
            || ! in_array($spec->orderBy, $spec->measures, true)
            || array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => $filter->column === 'supplier') !== []
            || array_filter(['share_of_whole', 'rank_among', 'within_top', 'absent_in', 'order_by_share', 'rank_counterparties'], static fn (string $key): bool => ! empty($arguments[$key])) !== []
        ) {
            return null;
        }

        foreach ($spec->measures as $measure) {
            if (! $this->isAdditive($spec->table, $measure)) {
                return null;
            }
        }

        foreach ($spec->materiality as $threshold) {
            if (isset($threshold['min_share_percent']) || ! empty($threshold['above_average'])
                || ! in_array($threshold['measure'], $spec->measures, true)) {
                return null;
            }
        }

        $wide = new PivotSpec($spec->table, $spec->measures, $spec->dimensions, $spec->filters, $spec->period, $spec->orderBy, $spec->orderDirection, 5_001);
        $rows = $this->fetch($this->compiler->compile($wide));

        if (count($rows) === $wide->limit) {
            return ['rows' => [], 'groups' => [], 'total' => 0, 'before_threshold' => 0, 'matching_total' => null, 'totals' => [], 'complete' => false];
        }

        $supplierAlias = $this->compiler->dimensionAlias('supplier');
        $folded = (new SupplierGroups)->fold(
            $rows,
            $supplierAlias,
            array_map(fn (string $measure): string => $this->compiler->measureAlias($measure), $spec->measures),
            $this->compiler->measureAlias($spec->orderBy),
            $spec->orderDirection,
            is_string($arguments['only_supplier_group'] ?? null) ? trim($arguments['only_supplier_group']) : null,
        );

        $excluded = is_string($arguments['exclude_supplier_group'] ?? null) ? mb_strtolower($arguments['exclude_supplier_group']) : '';
        $eligible = array_filter($folded['rows'], static function (array $row) use ($excluded, $folded, $supplierAlias): bool {
            $label = (string) ($row[$supplierAlias] ?? '');

            return $excluded === '' || mb_strtolower($folded['groups'][$label]['word'] ?? $label) !== $excluded;
        });

        $matching = array_values(array_filter($eligible, function (array $row) use ($spec): bool {
            foreach ($spec->materiality as $threshold) {
                $value = $row[$this->compiler->measureAlias($threshold['measure'])] ?? null;

                if ($value === null
                    || (isset($threshold['min_value']) && $value <= $threshold['min_value'])
                    || (isset($threshold['max_value']) && $value >= $threshold['max_value'])
                    || (isset($threshold['at_least']) && $value < $threshold['at_least'])
                    || (isset($threshold['at_most']) && $value > $threshold['at_most'])) {
                    return false;
                }
            }

            return true;
        }));

        $totals = [];

        foreach ($spec->measures as $measure) {
            $sum = array_sum(array_column($eligible, $this->compiler->measureAlias($measure)));
            $totals[$measure] = in_array($measure, Measures::MONEY, true) ? round($sum, 2) : (float) $sum;
        }

        return [
            'rows' => array_slice($matching, 0, $spec->limit),
            'groups' => $folded['groups'],
            'total' => count($matching),
            'before_threshold' => count($eligible),
            'matching_total' => $spec->materiality === [] ? null : array_sum(array_column($matching, $this->compiler->measureAlias($spec->materiality[0]['measure']))),
            'totals' => $totals,
            'complete' => true,
        ];
    }

    /**
     * Состав групп, попавших в показанные строки: участники с их суммами, самые крупные первыми.
     *
     * @param  array<string, array<string, mixed>>  $groups
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function groupsInRows(array $groups, array $rows, PivotSpec $spec): array
    {
        $supplierAlias = $this->compiler->dimensionAlias('supplier');
        $shown = [];

        foreach ($rows as $row) {
            $label = (string) ($row['supplier'] ?? '');

            if (! isset($groups[$label])) {
                continue;
            }

            $members = [];

            foreach ($groups[$label]['members'] as $member) {
                $entry = ['supplier' => (string) ($member[$supplierAlias] ?? '')];

                foreach ($spec->measures as $measure) {
                    $entry[$measure] = $this->nullableFloat($member[$this->compiler->measureAlias($measure)] ?? null);
                }

                $members[] = $entry;
            }

            $shown[] = [
                'group' => $label,
                'members_count' => count($members),
                'members' => $members,
            ];
        }

        return $shown;
    }

    private function supplierGroupsGuidance(): string
    {
        return 'Строки вида «Название (N поставщиков)» — группы: контрагенты с одинаковым первым словом названия сведены в одну строку, '
            .'их сумма — сумма всех участников (состав — в supplier_groups). Называй такую строку как есть, одной фразой скажи, что это группа '
            .'из N поставщиков, и не выдавай её сумму за сумму одного поставщика. Состав групп приложение допишет под ответом само.';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $filterCheck
     * @param  list<array<string, mixed>>  $rawRows
     * @return array<string, mixed>
     */
    private function withSupplierReport(array $payload, PivotSpec $spec, array $filterCheck, bool $grouped, array $rawRows, bool $showShare): array
    {
        $rows = $payload['rows'];
        $groups = array_column($payload['supplier_groups'] ?? [], 'members', 'group');
        $withoutPurchases = [];
        $missing = array_column($filterCheck['not_found'], 'requested');
        $requested = $filterCheck['supplier_matches'];
        $named = count($requested) + count($missing) > 1 || in_array('supplier', $filterCheck['expanded'], true);

        if ($named && ! $grouped) {
            $bySupplier = array_column($rows, null, 'supplier');
            $amounts = array_column($rawRows, $this->compiler->measureAlias('purchase_amount'), $this->compiler->dimensionAlias('supplier'));
            $rows = [];

            $breakdown = [];

            foreach ($requested as $name => $matches) {
                $members = array_values(array_intersect_key($bySupplier, array_fill_keys($matches, true)));
                $label = $this->supplierReportName((string) $name, $matches);

                if ($members === []) {
                    $withoutPurchases[] = $label;

                    continue;
                }

                $amount = array_sum(array_intersect_key($amounts, array_fill_keys($matches, true)));
                $rows[] = ['supplier' => $label, 'purchase_amount' => round($amount, 2)];

                if (count($matches) > 1) {
                    $groups[$label] = $members;
                    $breakdown[] = ['group' => $label, 'members_count' => count($members), 'members' => $members];
                }
            }

            usort($rows, static fn (array $left, array $right): int => $right['purchase_amount'] <=> $left['purchase_amount']);

            $payload['rows'] = $rows;
            $payload['row_count'] = count($rows);
            $payload['rows_in_selection'] = count($rows);
            $payload['truncated'] = false;
            $payload['supplier_groups'] = $breakdown;
            $payload['conclusion'] = $this->conclusion($spec, $rows, $payload['totals']);
        } elseif (! $grouped || $missing !== []) {
            return $payload;
        }

        $money = static fn (float $value): string => number_format($value, 2, ',', "\u{00A0}").Currency::suffix();
        $title = 'Закупки у поставщиков';

        if ($spec->period !== null) {
            $title .= ' за '.date('d.m.Y', strtotime($spec->period['start'])).'–'.date('d.m.Y', strtotime($spec->period['end']));
        }

        $lines = ['**'.$title.'**'];

        if (isset($payload['rows_matching_threshold'])) {
            $count = $payload['rows_matching_threshold'];
            $lines[] = $count === 0 ? 'Поставщиков с такой суммой закупок за период нет.' : 'Условию соответствуют: '.$count.'.';
        } elseif (! $named) {
            $scope = $spec->filters === [] ? 'за период' : 'по отбору';
            $lines[] = 'Общая сумма закупок '.$scope.' — '.$money((float) $payload['totals']['purchase_amount']).'.';
        }

        if ($named && count($rows) > 1 && $withoutPurchases === [] && $missing === []) {
            $lines[] = round($rows[0]['purchase_amount'], 2) === round($rows[1]['purchase_amount'], 2)
                ? 'У лидеров одинаковая сумма закупок.'
                : 'Больше всего закупок среди выбранных у «'.$rows[0]['supplier'].'».';
        }

        $overview = [];
        $details = [];

        foreach ($rows as $row) {
            $label = (string) $row['supplier'] ?: 'Поставщик не указан';
            $share = $showShare && isset($row['share_percent']) ? ' ('.number_format($row['share_percent'], 2, ',', ' ').' %)' : '';
            $overview[] = '- **'.$label.'** — '.$money((float) $row['purchase_amount']).$share;

            if (! isset($groups[$label])) {
                continue;
            }

            $members = array_map(
                static fn (array $member): string => '- '.$member['supplier'].' — '.$money((float) $member['purchase_amount']),
                $groups[$label],
            );
            $details[] = '**Контрагенты группы «'.$label.'»**'."\n\n".implode("\n", $members);
        }

        if ($overview !== []) {
            $lines[] = implode("\n", $overview);
        }

        if ($details !== []) {
            $lines = [...$lines, 'Группы собраны по общему началу названия контрагентов.', ...$details];
        }

        // Внутренние поставщики названы в слое (checks.internal_suppliers.names), а не в коде.
        $internal = array_map('strval', (array) $this->semanticLayer()->checkSetting('internal_suppliers', 'names', []));

        foreach (array_values(array_unique(array_intersect(array_column($rows, 'supplier'), $internal))) as $name) {
            $lines[] = '«'.$name.'» — внутренний распределительный центр.';
        }

        if ($withoutPurchases !== []) {
            $lines[] = 'За этот период закупок нет у «'.implode('», «', $withoutPurchases).'».';
        }

        if ($missing !== []) {
            $lines[] = 'В справочнике поставщиков не найдены «'.implode('», «', $missing).'».';
        }

        if (! $named && $payload['truncated']) {
            $lines[] = 'Показано '.count($rows).' из '.$payload['rows_in_selection'].'.';
        }

        $payload['supplier_report'] = implode("\n\n", $lines);

        return $payload;
    }

    /** @param list<string> $matches */
    private function supplierReportName(string $name, array $matches): string
    {
        if (count($matches) === 1) {
            return $matches[0];
        }

        $word = (new SupplierGroups)->groupWord($matches[0]);

        return $word !== null && mb_strtolower($word) === mb_strtolower($name) ? $word : mb_convert_case($name, MB_CASE_TITLE);
    }

    /**
     * Название, раскрытое до нескольких значений («Туркуаз» → девять поставщиков), выводится по каждому значению отдельно.
     *
     * Одна сумма на всё семейство прятала бы, что за ней стоит девять названий, и читалась бы как сумма одного поставщика.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $expandedColumns
     * @return array<string, mixed>
     */
    private function withBreakdownOfExpandedNames(array $arguments, array $expandedColumns): array
    {
        foreach (array_unique($expandedColumns) as $column) {
            // Предел строк задавался по числу НАЗВАННЫХ («Туркуаз» — одно), а раскрытых значений больше: без этого
            // «на каком месте Туркуаз» показывал место одного поставщика из девяти и выдавал его за место всех.
            $expandedTo = 0;

            foreach ($arguments['filters'] ?? [] as $filter) {
                if (($filter['column'] ?? null) === $column) {
                    $expandedTo += count((array) ($filter['value'] ?? $filter['values'] ?? []));
                }
            }

            if ((int) ($arguments['limit'] ?? PivotSpec::DEFAULT_LIMIT) < $expandedTo) {
                $arguments['limit'] = $expandedTo;
            }

            $dimensions = is_array($arguments['dimensions'] ?? null) ? array_values($arguments['dimensions']) : [];

            if (in_array($column, $dimensions, true)) {
                continue;
            }

            $arguments['dimensions'] = [...$dimensions, $column];

            if (! isset($arguments['order_by']) && is_array($arguments['measures'] ?? null) && is_string($arguments['measures'][0] ?? null)) {
                $arguments['order_by'] = $arguments['measures'][0];
                $arguments['order_direction'] = 'desc';
            }
        }

        return $arguments;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function executePivot(array $arguments): array
    {
        return $this->guarded(function () use ($arguments): array {
            $absentIn = ($arguments['absent_in'] ?? null) === 'warehouse';

            // Значения отбора по категории, складу и т. п. сверяются с данными до запроса: несуществующее
            // название («молочка») давало выручку 0 и долю 0, и ответ называл ноль настоящим.
            $filterCheck = (new FilterValueResolver($this->clickHouse, $this->schema))->check(
                $absentIn ? AnalyticsSchema::TABLE_STOCK : (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES),
                $arguments,
            );

            if ($filterCheck['blocked']) {
                return $this->filterValueNotFound($arguments, $filterCheck, $absentIn);
            }

            $expanded = $filterCheck['expanded'];

            if (count($filterCheck['supplier_matches']) > 1 && in_array($arguments['dimensions'] ?? [], [[], ['supplier']], true)) {
                $expanded[] = 'supplier';
            }

            $arguments = $this->withBreakdownOfExpandedNames($filterCheck['arguments'], $expanded);

            // Участники рейтинга добавляются после сверки значений: товар из рейтинга продаж может не иметь строки
            // в остатках, и это не повод объявить его ненайденным.
            $members = null;

            if (is_array($arguments['within_top'] ?? null)) {
                $members = $this->topMembers($arguments['within_top']);

                if ($members['names'] === []) {
                    return $this->error('Рейтинг, по участникам которого спрошено, пуст: за этот период строк нет.', 'empty_ranking');
                }

                $arguments['filters'] = [
                    ...array_values((array) ($arguments['filters'] ?? [])),
                    ['column' => $members['dimension'], 'operator' => 'in', 'value' => $members['names']],
                ];
            }

            if ($absentIn) {
                return $this->withFilterNotes($this->absentInWarehouses($arguments), $filterCheck);
            }

            // Таблица заказов ходит по своим датам, не по датам продаж.
            $periods = ($arguments['table'] ?? null) === AnalyticsSchema::TABLE_ORDERS
                ? $this->periods->forDataset('orders')
                : $this->periods;

            // Остатки по умолчанию без условных слоёв 1С (DATA-012): строки слоя не товар на полке и раздувают сумму остатка.
            [$arguments, $virtualIncluded] = $this->withoutVirtualStockLayers($arguments);

            $spec = PivotSpec::fromArray($arguments, $this->schema, $periods);

            // Период целиком за пределами загруженных данных.
            //
            // Живой вопрос «сколько выручка за этот месяц» 01.09.2026:
            // витрина загружена по 13 августа, сентябрьское окно пусто,
            // сумма выходила 0 — и ответ звучал «выручка за этот месяц
            // составляет 0 рублей». Предупреждение о пробеле рядом стояло
            // и было пересказано, но ноль модель назвала тоже: он лежал
            // в итогах как настоящее число.
            //
            // Ноль и отсутствие данных — разные утверждения, и различить
            // их читателю нечем. Поэтому нуля здесь не будет вовсе.
            $emptyPeriod = $this->answerForAnEmptyPeriod(
                $spec,
                is_string($arguments['period'] ?? null) ? $arguments['period'] : null,
            );

            if ($emptyPeriod !== null) {
                return $emptyPeriod;
            }

            $requestedWindow = $spec->period;
            if ($spec->table === AnalyticsSchema::TABLE_SALES && $requestedWindow !== null
                && isset($arguments['period_start'], $arguments['period_end']) && empty($arguments['missing_sales'])) {
                $coverage = $this->freshness->probe();
                $first = substr((string) ($coverage['sales_first_date'] ?? ''), 0, 10);
                $last = substr((string) ($coverage['sales_last_date'] ?? ''), 0, 10);
                if (($coverage['available'] ?? true) && $first !== '' && $last !== '') {
                    $start = max($requestedWindow['start'], $first);
                    $end = min($requestedWindow['end'], $last);
                    if ($start <= $end && ($start !== $requestedWindow['start'] || $end !== $requestedWindow['end'])) {
                        $arguments['period_start'] = $start;
                        $arguments['period_end'] = $end;
                        $spec = PivotSpec::fromArray($arguments, $this->schema, $periods);
                    }
                }
            }

            if (isset($arguments['product_ranking'])) {
                return $this->withFilterNotes($this->productRanking($spec, $arguments['product_ranking'], $requestedWindow), $filterCheck);
            }

            if (! empty($arguments['missing_sales'])) {
                return $this->withFilterNotes($this->warehousesWithoutSales($spec), $filterCheck);
            }

            // Рейтинг поставщиков складывает «Таджеро Микс», «Таджеро Нестле» и прочих «Таджеро» в одну строку.
            $grouped = $this->groupedSupplierRows($spec, $arguments);
            if ($grouped === null && ! empty($arguments['only_supplier_group'])) {
                return $this->error('Для объединения семейства выбери dimensions=["supplier"], один суммируемый показатель и order_by по нему. Убери отбор по поставщику и share_of_whole. Итог для расчёта доли запроси отдельно.', 'invalid_query');
            }

            if ($grouped !== null && ! $grouped['complete']) {
                return $this->error('За выбранный период слишком много поставщиков для полной группировки. Укажите более короткий период.', 'supplier_group_limit');
            }

            if ($grouped !== null) {
                $rows = $grouped['rows'];
                $unpriced = false;
            } else {
                [$spec, $rows, $unpriced] = $this->fetchPricedFirst($spec, $arguments, $periods);
            }

            // Пустой ответ тоже несёт пометки отбора: магазин, который есть в справочнике, но продаж по нему нет,
            // иначе читался как «данных за период нет вообще», а не «по этому магазину продаж нет».
            if (isset($rows[0]['source_row_count']) && (int) $rows[0]['source_row_count'] === 0) {
                return $this->withFilterNotes($this->diagnoseEmptySelection($spec), $filterCheck);
            }
            if ($rows === [] && $spec->materiality === [] && $spec->offset === 0 && $members === null && $grouped === null) {
                return $this->withFilterNotes($this->diagnoseEmptySelection($spec), $filterCheck);
            }

            $result = $this->mapRows($rows, $spec, $grouped['totals'] ?? null);
            $wholeShare = ! empty($arguments['share_of_whole']) ? $this->withShareOfWhole($spec, $result['rows']) : null;

            if ($wholeShare !== null) {
                $result['rows'] = $wholeShare['rows'];

                if (! empty($arguments['order_by_share'])) {
                    $direction = $spec->orderDirection === 'asc' ? 1 : -1;
                    $byShare = static fn (array $a, array $b): int => $direction * (($a['share_of_whole_percent'] ?? 0) <=> ($b['share_of_whole_percent'] ?? 0));
                    usort($result['rows'], $byShare);
                    usort($wholeShare['by_row'], $byShare);
                }
            }

            $place = ! empty($arguments['rank_among']) ? $this->withPlaceInRanking($spec, $result['rows']) : null;

            if ($place !== null) {
                $result['rows'] = $place['rows'];
            }

            $truncated = $grouped !== null ? $grouped['total'] > count($result['rows']) : ($spec->offset > 0 || count($result['rows']) >= $spec->limit);
            $thresholdFacts = $grouped !== null && $spec->materiality !== []
                ? ['matching' => $grouped['total'], 'total' => $grouped['before_threshold'], 'reference' => null]
                : $this->thresholdFacts($spec);

            // Позиций в отборе при пороге — те, что прошли порог, а не все значения разреза.
            $inSelection = $thresholdFacts !== null
                ? $thresholdFacts['matching']
                : ($grouped !== null ? $grouped['total'] : ($truncated ? $this->rowsInSelection($spec) : count($result['rows'])));

            // Отбор по признаку («убыточные», «с отрицательной маржой») вернул пустоту: данные есть,
            // а строк под признак нет. «Данных нет» читалось как отсутствие данных.
            $nothingBelow = $grouped === null && $result['rows'] === [] ? $this->nothingBelowThreshold($spec, $arguments, $periods) : null;

            $payload = [
                'table' => $spec->table,
                'measures' => $this->describeMeasures($spec),
                'dimensions' => $spec->dimensions,
                'order_by' => $spec->orderBy,
                'order_direction' => $spec->orderDirection,
                // Строк ПОКАЗАНО и позиций В ОТБОРЕ — разные числа, и раньше
                // здесь стояло только первое. Модель называла его итогом:
                // «всего найдено 8 позиций с названиями, начинающимися
                // на „молоко"» при 58 в справочнике, «найдено 20 товаров
                // с наименованием „Лимонад"» при 113. Предел выборки
                // становился утверждением о данных.
                //
                // Указание этого не исправляло: словами «перечень оборван»
                // модели уже сообщали. Не хватало не предупреждения, а числа,
                // которое можно назвать вместо неверного.
                'row_count' => count($result['rows']),
                'rows_in_selection' => $inSelection,
                'rows' => $result['rows'],
                'totals' => $result['totals'],
                'truncated' => $truncated,
                'conclusion' => $nothingBelow ?? $this->conclusion($spec, $result['rows'], $result['totals']),
                'answer_guidance' => $this->answerGuidance($spec, $result['rows'], $inSelection),
            ] + $this->sourceMeta($spec->period, $spec->table === AnalyticsSchema::TABLE_ORDERS ? 'orders' : 'sales', $spec->table);

            if ($requestedWindow !== null && $spec->period !== null && ($requestedWindow['start'] !== $spec->period['start']
                || $requestedWindow['end'] !== $spec->period['end'])) {
                $payload['requested_period'] = $requestedWindow;
                $payload['period_warning'] = trim(($payload['period_warning'] ?? '').sprintf(
                    ' Запрошенный период %s — %s загружен не полностью. Итог рассчитан только по доступной части %s — %s.',
                    $requestedWindow['start'], $requestedWindow['end'], $spec->period['start'], $spec->period['end'],
                ));
            }

            $primary = $spec->measures[0];
            if (is_array($arguments['summary_measures'] ?? null)) {
                foreach (array_intersect($spec->measures, $arguments['summary_measures']) as $metric) {
                    if (isset($result['totals'][$metric])) {
                        $payload['summary_totals'][$metric] = $result['totals'][$metric];
                        if ($metric !== $primary) {
                            $payload['conclusion'] .= ' '.$this->totalSentence($spec, $metric, (float) $result['totals'][$metric]);
                        }
                    }
                }
            }
            if (! empty($arguments['daily_mean']) && $spec->dimensions === [] && $this->isAdditive($spec->table, $primary)
                && isset($payload['rows'][0][$primary]) && ($payload['totals']['days_count'] ?? 0) > 0) {
                $days = (int) $payload['totals']['days_count'];
                $mean = Metrics::round((float) $rows[0][$this->compiler->measureAlias($primary)] / $days, 2);
                $payload['rows'][0][$primary.'_per_day'] = $mean;
                $payload['conclusion'] .= sprintf(' В среднем за день с продажами — %s. Дней с продажами — %d.', number_format($mean, 2, ',', ' '), $days);
            }
            $filter = $spec->filters[0] ?? null;
            if (! empty($arguments['ratio_in_order']) && $filter?->operator === 'in'
                && $spec->dimensions === [$filter->column] && count($filter->values) === 2) {
                [$left, $right] = $filter->values;
                $values = array_column($result['rows'], $primary, $filter->column);
                if (isset($values[$left], $values[$right]) && (float) $values[$right] !== 0.0) {
                    $ratio = Metrics::round($values[$left] / $values[$right], 2);
                    $payload['ratio_labels'] = [$left, $right];
                    $payload['ratio'] = $ratio;
                    $payload['conclusion'] .= sprintf(' Отношение «%s» к «%s» по показателю «%s» — %s.',
                        $left, $right, $payload['measures'][$primary]['label'], number_format($ratio, 2, ',', ' '));
                } else {
                    $payload['conclusion'] .= ' Отношение не определено из-за отсутствующего значения или нулевой базы.';
                }
            }
            if (! empty($arguments['list_measures']) && $spec->limit === 1 && count($result['rows']) === 1) {
                $leader = $result['rows'][0];
                foreach (array_slice($spec->measures, 1) as $key) {
                    if (isset($leader[$key])) {
                        $payload['conclusion'] .= sprintf(' %s у этой позиции — %s.', $payload['measures'][$key]['label'], number_format($leader[$key], 2, ',', ' '));
                    }
                }
            }

            if ($spec->dimensions === [] && isset($rows[0]['source_row_count'])) {
                $values = array_intersect_key($result['rows'][0], array_flip($spec->measures));
                if (array_filter($values, static fn ($v): bool => $v !== null) === []) {
                    $payload['status'] = 'insufficient_data';
                    $payload['totals'] = array_fill_keys($spec->measures, null);
                    $payload['conclusion'] = 'Строки есть, но показатель вычислить нельзя. Проверьте исходные значения и знаменатель.';
                } elseif (count(array_filter($values, static fn ($v): bool => $v === 0.0)) === count($values)) {
                    $payload['status'] = 'ok_zero';
                }
            }
            if ($spec->table === AnalyticsSchema::TABLE_CASH_SHIFTS
                && array_intersect($spec->measures, ['receipts', 'fiscal_documents', 'unsent_documents']) !== []) {
                $payload['conclusion'] .= ' Нулевые счётчики выгрузки смен не подтверждают отсутствие событий на кассах.';
            }

            if ($spec->dimensions === [] && in_array('average_line_price', $spec->measures, true)) {
                $raw = $rows[0] ?? [];
                $simple = $raw[$this->compiler->measureAlias('average_line_price')] ?? null;
                $weighted = $raw[$this->compiler->measureAlias('average_price')] ?? null;
                $quantity = $raw[$this->compiler->measureAlias('quantity')] ?? null;
                $revenue = $raw[$this->compiler->measureAlias('revenue')] ?? null;
                if ($weighted === null && is_numeric($revenue) && is_numeric($quantity) && (float) $quantity !== 0.0) {
                    $weighted = $revenue / $quantity;
                }
                if (is_numeric($weighted) && is_numeric($simple)) {
                    $payload['price_comparison'] = [
                        'weighted_unit_price' => round((float) $weighted, 6),
                        'mean_line_price' => round((float) $simple, 6),
                        'weighted_minus_mean_line_price' => round($weighted - $simple, 6),
                    ];
                }
            }

            if ($grouped !== null) {
                $payload['supplier_groups'] = $this->groupsInRows($grouped['groups'], $result['rows'], $spec);
                $payload['answer_guidance'] = trim($payload['answer_guidance'].' '.$this->supplierGroupsGuidance());
            }

            $goods = $this->goodsDetails($spec, $result['rows']);

            if ($goods !== null) {
                $payload = array_merge($payload, $goods['fields']);
                $payload['conclusion'] = trim($this->withoutMixedUnits($spec, $payload['conclusion'], $goods).' '.$goods['conclusion']);
                $payload['answer_guidance'] = trim($payload['answer_guidance'].' '.$goods['guidance']);
            }

            // «Какая доля топ-10 товаров в выручке»: доля каждой строки есть, а сумму долей модель складывать не вправе.
            // Без готового числа ответ приходил «определить нельзя» при посчитанных долях в самом результате.
            $shownShare = $truncated ? $this->shownShare($spec, $result['rows'], $result['totals']) : null;

            if ($shownShare !== null) {
                $payload['shown_share_percent'] = $shownShare;
                $payload['answer_guidance'] = trim($payload['answer_guidance'].' '.sprintf(
                    'Доля показанных %d строк в итоге всего отбора уже посчитана инструментом: %s%% (shown_share_percent). '
                        .'Называй её как есть, своих сложений не делай.',
                    count($result['rows']),
                    $shownShare,
                ));
            }

            if ($wholeShare !== null) {
                $payload['whole_totals'] = $wholeShare['whole'];
                $within = $this->sharesWithinRow($spec);

                if ($within) {
                    $payload['whole_by_row'] = $wholeShare['by_row'];

                    if ($wholeShare['network'] !== null) {
                        $payload['network_share_percent'] = $wholeShare['network'];
                    }
                }

                $payload['conclusion'] = $this->wholeShareConclusion($spec, $result['rows'], $wholeShare);
                $payload['answer_guidance'] = trim($payload['answer_guidance'].' '.($within
                    ? 'share_of_whole_percent в строке — доля выбранного во ВСЕХ продажах этой же строки разреза (например всех продажах этого магазина); '
                        .'выбранное и все продажи строки — в whole_by_row, доля по всему итогу — network_share_percent. Всё уже посчитано: не пиши, что общих '
                        .'продаж нет, и своих делений не делай.'
                    : 'Доля выбранного в общем итоге того же периода уже посчитана инструментом (share_of_whole_percent в каждой строке; '
                        .'общий итог без отбора — whole_totals). Называй её как есть, своих делений не делай.'));

                // «Общий итог» под ограничением по категориям — итог только доступных пользователю категорий: доля от него
                // не доля от сети, и без оговорки читается как она (QA-019: «100 % итога» при 0,69 % выручки сети).
                if (CategoryScope::active() !== null) {
                    $payload['whole_scope'] = 'allowed_categories';
                    $payload['conclusion'] = rtrim((string) $payload['conclusion']).' Доля — от итога доступных вам категорий, а не от всей сети.';
                    $payload['answer_guidance'] = trim($payload['answer_guidance'].' ВАЖНО: общий итог (whole_totals, network_share_percent) посчитан только по '
                        .'доступным пользователю категориям, а не по всей сети. Называй долю «от доступных вам категорий»; «от сети» и «от общей выручки сети» не пиши.');
                } elseif (StoreScope::active() !== null) {
                    $payload['whole_scope'] = 'allowed_stores';
                    $payload['conclusion'] = rtrim((string) $payload['conclusion']).' Доля — от итога доступных вам магазинов, а не от всей сети.';
                    $payload['answer_guidance'] = trim($payload['answer_guidance'].' ВАЖНО: общий итог (whole_totals, network_share_percent) посчитан только по '
                        .'доступным пользователю магазинам, а не по всей сети. Называй долю «от доступных вам магазинов»; «от сети» и «от общей выручки сети» не пиши.');
                }
            }

            // Место в рейтинге посчитано отдельным запросом по всему разрезу, а не по показанным строкам.
            if ($place !== null) {
                $payload['ranking_total'] = $place['total'];
                $payload['conclusion'] = trim($place['conclusion'].' '.$payload['conclusion']);
                $payload['answer_guidance'] = trim($payload['answer_guidance'].' '.sprintf(
                    'Место названного в рейтинге уже посчитано инструментом по ВСЕМУ разрезу за период (rank в каждой строке; всего позиций — ranking_total = %d). '
                        .'Называй место и число позиций как есть: сам не вычисляй и по показанным строкам не оценивай. Равные значения делят место.',
                    $place['total'],
                ));
            }

            // Порог по значению: число строк, прошедших его, посчитано по всей выборке отдельным запросом.
            // «Сколько магазинов продали меньше 10 млн» модель считала по показанным строкам и ошибалась на единицы.
            if ($thresholdFacts !== null) {
                $payload['rows_matching_threshold'] = $thresholdFacts['matching'];
                $payload['rows_before_threshold'] = $thresholdFacts['total'];
                $conclusion = $payload['conclusion'];
                $matched = '';

                // Итог всей выборки рядом с «убыточными» читался как их сумма: называется сумма по подошедшим.
                $measure = (string) ($spec->materiality[0]['measure'] ?? '');

                if ($thresholdFacts['matching'] > 0 && $this->isAdditive($spec->table, $measure)) {
                    $sum = $grouped['matching_total'] ?? $this->nullableFloat($this->fetch($this->compiler->compileMatchingTotal($spec, $measure))[0]['s'] ?? null);

                    if ($sum !== null) {
                        $payload['matching_total'] = Metrics::round($sum, 2);
                        $description = $this->schema->table($spec->table)['measures'][$measure];
                        $matched = sprintf(
                            'Сумма по ним (%s): %s%s. ',
                            mb_strtolower((string) $description['label']),
                            number_format($sum, 2, ',', ' '),
                            $this->isMoney($description['unit'] ?? '') ? Currency::suffix() : '',
                        );
                        // Доли «от итога» и «разрыв между крайними» посчитаны от всей выборки и у порога сбивают с толку.
                        $conclusion = (string) preg_replace(
                            ['/^Итог по показателю «[^»]*»: .*?(?:\.\.|\.(?=\s+[А-ЯЁ])|\.$)\s*/u', '/,\s*это\s+-?[\d.,]+\s*%\s+итога/u', '/\s*Разрыв между крайними:[^()]*\([^)]*\)\./u'],
                            '',
                            $conclusion,
                        );
                        $payload['answer_guidance'] = trim($payload['answer_guidance'].' totals посчитаны по всей выборке, включая не прошедшие порог: '
                            .'итогом подошедших служит matching_total, называй его.');

                        if ($this->isMoney($description['unit'] ?? '')) {
                            $payload['answer_appendix'] = sprintf(
                                'Всего таких позиций: %s. %s',
                                number_format($thresholdFacts['matching'], 0, ',', ' '),
                                trim($matched),
                            );
                        }
                    }
                }

                // Первой фразой вывода — число подошедших: итог по показателю в начале вывода отвечал на другой вопрос.
                $payload['conclusion'] = trim(sprintf(
                    'Условию отвечают %d из %d позиций разреза. %s%s',
                    $thresholdFacts['matching'],
                    $thresholdFacts['total'],
                    $matched,
                    $conclusion,
                ));

                if ($thresholdFacts['reference'] !== null) {
                    $payload['threshold_reference'] = $thresholdFacts['reference'];
                }

                $payload['answer_guidance'] = trim($payload['answer_guidance'].' '.sprintf(
                    'Порог применён ко всей выборке: условию отвечают %d из %d позиций разреза. Если спрошено «сколько» — '
                        .'назови %d, пересчитывать строки не нужно.%s',
                    $thresholdFacts['matching'],
                    $thresholdFacts['total'],
                    $thresholdFacts['matching'],
                    $thresholdFacts['reference'] === null
                        ? ''
                        : sprintf(' Среднее, с которым сравнивались строки (threshold_reference): %s.', $thresholdFacts['reference']),
                ));
            }

            if ($spec->dimensions === ['supplier'] && $spec->measures === ['purchase_amount'] && $place === null && $wholeShare === null && $members === null) {
                $payload = $this->withSupplierReport($payload, $spec, $filterCheck, $grouped !== null, $rows, ! empty($arguments['show_supplier_share']));
            }

            $silent = $this->storesWithoutAnySales($spec, $result['rows']);

            if ($silent !== null) {
                $payload['conclusion'] = $silent;
                $payload['answer_appendix'] = $silent;
                $payload['answer_guidance'] = trim($payload['answer_guidance'].' Это не нулевые продажи за период: у магазина нет ни одного чека в загруженных данных. Скажи именно так.');
            }

            if ($unpriced) {
                $note = 'Позиции, у которых цена в справочнике не заполнена, не показаны.';
                $payload['conclusion'] = trim($payload['conclusion'].' '.$note);
                $payload['answer_guidance'] = trim($payload['answer_guidance'].' '.$note);
            }

            $payload = $this->withUnsoldButStocked($payload, $spec);

            // Дописанное приложением: списания к выручке, разница двух строк, перечень всех показателей по строкам.
            $payload = $this->withAskedExtras($payload, $spec, $arguments);

            if ($members !== null) {
                $payload = $this->withMembership($payload, $spec, $arguments, $members, $periods);
            }

            if (! empty($arguments['disclose_unlisted']) && $spec->table === AnalyticsSchema::TABLE_STOCK) {
                $payload = $this->withUnlistedGoods($payload, $spec);
            }

            // Неполные периоды разреза идут в period_warning: его приложение дописывает к ответу само.
            // В conclusion та же фраза терялась — модель пересказывала числа и опускала оговорку.
            $incompleteNote = $this->incompleteNote($result['incomplete']);

            if ($incompleteNote !== '') {
                // Названия неполных шагов едут и отдельным полем: виджеты ряда исключают их из сравнений.
                $payload['partial_labels'] = array_map('strval', array_keys($result['incomplete']));
                $payload['period_warning'] = trim(((string) ($payload['period_warning'] ?? '')).' '.$incompleteNote);
            }

            if ($spec->dimensions === ['week'] && $spec->period !== null && $spec->orderBy === 'week') {
                $edges = [];
                foreach ($rows as $raw) {
                    $start = substr((string) ($raw[$this->compiler->dimensionAlias('week')] ?? ''), 0, 10);
                    if (! preg_match('/^\d{4}-\d\d-\d\d$/D', $start)) {
                        continue;
                    }
                    $end = date('Y-m-d', strtotime($start.' +6 days'));
                    if ($start < $spec->period['start'] || $end > $spec->period['end']) {
                        $edges[] = 'неделя с '.$this->dayText($start);
                    }
                }
                if ($edges !== []) {
                    $payload['partial_labels'] = $edges;
                    $payload['period_warning'] = trim(($payload['period_warning'] ?? '').' В период входят части недель ('.implode(', ', $edges).'). С полными неделями они не сравниваются.');
                }
            }
            $payload = $this->withDataChecks($payload, $spec, $virtualIncluded);

            return $this->withFilterNotes(
                $this->success($payload, $nothingBelow !== null ? 'Строк под признак нет' : $this->summarize($spec, count($result['rows']))),
                $filterCheck,
            );
        });
    }

    /**
     * Остатки без условных слоёв 1С, если не просили иное.
     *
     * Условный слой (VirtualStockRule) — не товар на полке: в сумме остатка он занимал до трёх четвертей стоимости. Условие
     * добавляется производным отбором `virtual_stock_layer = 0`; раскрытие того, что исключено, даёт проверка `virtual_stock`.
     * Названный в запросе отбор по этому признаку остаётся как есть: «только условные» (1) и «вместе с ними»
     * (`include_virtual_stock`) — прямые просьбы.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: array<string, mixed>, 1: bool} аргументы и признак «условные слои оставлены в расчёте»
     */
    private function withoutVirtualStockLayers(array $arguments): array
    {
        if (($arguments['table'] ?? null) !== AnalyticsSchema::TABLE_STOCK) {
            return [$arguments, false];
        }

        foreach ((array) ($arguments['filters'] ?? []) as $filter) {
            if (is_array($filter) && ($filter['column'] ?? null) === 'virtual_stock_layer') {
                return [$arguments, (string) ($filter['value'] ?? ($filter['values'][0] ?? '')) === '1'];
            }
        }

        if (! empty($arguments['include_virtual_stock'])) {
            return [$arguments, true];
        }

        if (! (new VirtualStockRule($this->schema))->enabled()) {
            return [$arguments, false];
        }

        $arguments['filters'] = [
            ...array_values((array) ($arguments['filters'] ?? [])),
            ['column' => 'virtual_stock_layer', 'operator' => 'eq', 'value' => 0],
        ];

        return [$arguments, false];
    }

    /**
     * Проверки качества данных результата (реестр слоя): `data_checks`, указание ответу и, когда проверка снимает статус факта, вывод.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withDataChecks(array $payload, PivotSpec $spec, bool $virtualIncluded): array
    {
        if (($payload['row_count'] ?? 0) === 0) {
            return $payload;
        }

        $filters = array_values(array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => $filter->column !== 'virtual_stock_layer'));
        $registry = new DataChecks($this->clickHouse, $this->schema, $this->compiler);
        $checks = $registry->run($spec->table, $spec->measures, $spec->dimensions, $spec->period, $filters, $virtualIncluded);

        if ($checks === []) {
            return $payload;
        }

        $payload['data_checks'] = $checks;
        $payload['answer_guidance'] = trim(((string) ($payload['answer_guidance'] ?? '')).' '.$registry->guidance($checks));

        if (DataChecks::blocking($checks) !== []) {
            // C7: проверка с blocks_conclusion не пройдена — вывод не подаётся как факт.
            $payload['conclusion_is_fact'] = false;
            $payload['conclusion'] = trim($registry->conclusionNotice($checks).' '.((string) ($payload['conclusion'] ?? '')));
        }

        return $payload;
    }

    /**
     * Участники рейтинга продаж, по которым затем идёт расчёт.
     *
     * @param  array<string, mixed>  $within  dimension, measure, limit, order_direction, период и filters рейтинга
     * @return array{dimension: string, names: list<string>, measure: string, period: string|null}
     */
    private function topMembers(array $within): array
    {
        $dimension = (string) ($within['dimension'] ?? 'product_name');
        $measure = (string) ($within['measure'] ?? 'revenue');
        $spec = PivotSpec::fromArray([
            'measures' => [$measure],
            'dimensions' => [$dimension],
            'order_by' => $measure,
            'order_direction' => ($within['order_direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
            'limit' => max(1, min(100, (int) ($within['limit'] ?? 10))),
        ] + array_intersect_key($within, ['period' => 0, 'period_start' => 0, 'period_end' => 0, 'filters' => 0]), $this->schema, $this->periods);

        $names = [];

        foreach ($this->fetch($this->compiler->compile($spec)) as $row) {
            $name = (string) ($row[$this->compiler->dimensionAlias($dimension)] ?? '');

            if ($name !== '') {
                $names[] = $name;
            }
        }

        // «Первый и второй»: из рейтинга берутся только названные места. Места считает инструмент по тому же рейтингу,
        // который человек видел, а не догадка о том, кто стоял первым.
        $places = array_values(array_unique(array_filter(array_map('intval', (array) ($within['places'] ?? [])), static fn (int $place): bool => $place >= 1)));

        if ($places !== []) {
            $names = array_values(array_filter($names, static fn (int $index): bool => in_array($index + 1, $places, true), ARRAY_FILTER_USE_KEY));
        }

        return [
            'dimension' => $dimension,
            'names' => $names,
            'measure' => (string) $this->schema->table($spec->table)['measures'][$measure]['label'],
            'period' => $spec->period === null ? null : date('d.m.Y', strtotime($spec->period['start'])).' – '.date('d.m.Y', strtotime($spec->period['end'])),
        ];
    }

    /**
     * Сказать, что расчёт только по участникам рейтинга, и назвать тех, о ком в расчёте нет ни одной записи.
     *
     * Без этого товар без строки в остатках молча выпадал из «у кого нулевой остаток», а итог по пяти товарам
     * читался как итог по всей сети.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $arguments
     * @param  array{dimension: string, names: list<string>, measure: string, period: string|null}  $members
     * @return array<string, mixed>
     */
    private function withMembership(array $payload, PivotSpec $spec, array $arguments, array $members, PeriodResolver $periods): array
    {
        $everyRow = PivotSpec::fromArray([
            'table' => $spec->table,
            'measures' => [$spec->measures[0]],
            'dimensions' => [$members['dimension']],
            'limit' => PivotSpec::MAX_LIMIT,
        ] + array_intersect_key($arguments, ['filters' => 0, 'period' => 0, 'period_start' => 0, 'period_end' => 0]), $this->schema, $periods);

        $present = array_map(
            fn (array $row): string => (string) ($row[$this->compiler->dimensionAlias($members['dimension'])] ?? ''),
            $this->fetch($this->compiler->compile($everyRow)),
        );
        $missing = array_values(array_diff($members['names'], $present));

        $note = sprintf(
            'Расчёт только по участникам рейтинга по показателю «%s»%s (%d): итоги и счётчики относятся к ним, а не ко всему ассортименту.',
            $members['measure'],
            $members['period'] === null ? '' : ' за '.$members['period'],
            count($members['names']),
        );

        if ($missing !== []) {
            $listed = implode('; ', array_slice($missing, 0, 10)).(count($missing) > 10 ? ' и ещё '.(count($missing) - 10) : '');
            $note .= ' '.($spec->table === AnalyticsSchema::TABLE_STOCK
                ? sprintf('У %d из них нет ни одной строки в остатках — их остаток неизвестен, это не ноль: %s.', count($missing), $listed)
                : sprintf('Без записей в этом расчёте %d из них: %s.', count($missing), $listed));
        }

        $payload['within_top'] = ['members' => count($members['names']), 'without_rows' => count($missing)];
        $payload['conclusion'] = trim($note.' '.($payload['conclusion'] ?? ''));
        $payload['answer_guidance'] = trim(($payload['answer_guidance'] ?? '').' '.$note.' Эту оговорку приложение допишет само — не повторяй её.');
        $payload['answer_appendix'] = trim(($payload['answer_appendix'] ?? '')."\n\n*".$note.'*');

        return $payload;
    }

    /**
     * Продаваемое без строки в остатках: «каких товаров нет в наличии» о нём молчал, хотя в перечень оно не входит.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withUnlistedGoods(array $payload, PivotSpec $spec): array
    {
        $stores = [];

        foreach ($spec->filters as $filter) {
            if ($filter->column === 'warehouse' && in_array($filter->operator, ['eq', 'in'], true)) {
                array_push($stores, ...array_map('strval', $filter->values));
            }
        }

        $inStores = $stores === [] ? '' : ' AND warehouse IN ('.implode(', ', array_map(SqlEscaper::literal(...), $stores)).')';
        $sales = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        $found = $this->fetch(sprintf(
            'SELECT uniqExact(sku) AS goods FROM %1$s WHERE date > (SELECT max(date) FROM %1$s WHERE 1%3$s) - 30%2$s%3$s '
            .'AND sku NOT IN (SELECT sku FROM %4$s WHERE 1%2$s%3$s)',
            $sales,
            $inStores,
            AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
        ));
        $goods = (int) ($found[0]['goods'] ?? 0);

        if ($goods === 0) {
            return $payload;
        }

        $note = sprintf(
            'Ещё %s товаров продавались%s за последние 30 дней данных, но не имеют ни одной строки в остатках: их остаток неизвестен, в перечень они не вошли.',
            number_format($goods, 0, ',', ' '),
            $stores === [] ? '' : ' в этом магазине',
        );

        $payload['sold_without_stock_row'] = $goods;
        $payload['conclusion'] = trim(($payload['conclusion'] ?? '').' '.$note);
        $payload['answer_guidance'] = trim(($payload['answer_guidance'] ?? '').' '.$note.' Эту оговорку приложение допишет само — не повторяй её.');
        $payload['answer_appendix'] = trim(($payload['answer_appendix'] ?? '').'

*'.$note.'*');

        return $payload;
    }

    /** Описание таблиц заменяет признак денег кодом валюты подключённой базы (или пустой строкой). */
    private function isMoney(string $unit): bool
    {
        return ! in_array($unit, ['%', 'ед.', 'шт', 'дн.'], true);
    }

    /**
     * Цены по справочнику: нулевая означает незаполненную. Акционные наборы без цены занимали начало перечня,
     * и «самая низкая цена» выходила 0,00.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: PivotSpec, 1: array<int, array<string, mixed>>, 2: bool}
     */
    private function fetchPricedFirst(PivotSpec $spec, array $arguments, PeriodResolver $periods): array
    {
        if ($spec->table === AnalyticsSchema::TABLE_NOMENCLATURE && $spec->dimensions === ['name']
            && in_array('average_price', $spec->measures, true)
            && array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => $filter->column === 'price') === []) {
            $arguments['filters'] = [...array_values((array) ($arguments['filters'] ?? [])), ['column' => 'price', 'operator' => 'gt', 'value' => 0]];
            $priced = PivotSpec::fromArray($arguments, $this->schema, $periods);
            $rows = $this->fetch($this->compiler->compile($priced));

            if ($rows !== []) {
                return [$priced, $rows, true];
            }
        }

        return [$spec, $this->fetch($this->compiler->compile($spec, includeSourceCount: true)), false];
    }

    /**
     * «Не продавались 30 дней» по всему справочнику — это и то, чего на складах нет вовсе: рядом называется то, что лежит.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withUnsoldButStocked(array $payload, PivotSpec $spec): array
    {
        $unsold = array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => $filter->column === 'unsold_in_period');

        if ($spec->table !== AnalyticsSchema::TABLE_NOMENCLATURE || $unsold === [] || $spec->dimensions !== []) {
            return $payload;
        }

        $row = $this->fetch(sprintf(
            'SELECT uniqExact(sku) AS stocked FROM %s WHERE %s AND sku IN (SELECT sku FROM %s WHERE quantity > 0%s)',
            $this->schema->qualifiedName($spec->table),
            $this->compiler->compileWhere($spec->table, $spec->period, $spec->filters),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            AccessScope::andCondition(AnalyticsSchema::TABLE_STOCK),
        ))[0] ?? null;

        if (! isset($row['stocked'])) {
            return $payload;
        }

        $note = sprintf(
            'Это все позиции справочника без продаж за период, включая те, которых нет на складах. Из них с положительным остатком сейчас: %s.',
            number_format((int) $row['stocked'], 0, ',', ' '),
        );
        $payload['unsold_with_stock'] = (int) $row['stocked'];
        $payload['conclusion'] = trim($payload['conclusion'].' '.$note);
        $payload['answer_appendix'] = $note;

        return $payload;
    }

    /**
     * Магазин из отбора, у которого нет ни одной продажи во всех загруженных данных («Амид- 9»).
     *
     * «Выручка 0» читалось как «открыт, но ничего не продал».
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function storesWithoutAnySales(PivotSpec $spec, array $rows): ?string
    {
        // У роли с закреплёнными категориями отсутствие строк говорит только о её категориях, а не о магазине.
        if ($spec->table !== AnalyticsSchema::TABLE_SALES || CategoryScope::active() !== null) {
            return null;
        }

        foreach ($rows as $row) {
            foreach ($spec->measures as $measure) {
                if ((float) ($row[$measure] ?? 0) !== 0.0) {
                    return null;
                }
            }
        }

        $stores = [];

        foreach ($spec->filters as $filter) {
            if ($filter->column === 'warehouse' && in_array($filter->operator, ['eq', 'in'], true)) {
                $stores = array_map('strval', $filter->values);
            }
        }

        if ($stores === []) {
            return null;
        }

        $range = $this->fetch(sprintf(
            'SELECT countIf(warehouse IN (%s)) AS own, toString(min(date)) AS first, toString(max(date)) AS last FROM %s WHERE %s',
            implode(', ', array_map(static fn (string $store): string => SqlEscaper::literal($store), $stores)),
            $this->schema->qualifiedName($spec->table),
            $this->compiler->compileWhere($spec->table, null, []),
        ))[0] ?? null;

        if ($range === null || ! isset($range['own']) || (int) $range['own'] !== 0 || empty($range['first'])) {
            return null;
        }

        return sprintf(
            'У «%s» нет ни одной продажи во всех загруженных данных (%s – %s). Это не нулевая выручка за период: чеков этого магазина в базе нет.',
            implode('», «', $stores),
            $this->dayText((string) $range['first']),
            $this->dayText((string) $range['last']),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function withAskedExtras(array $payload, PivotSpec $spec, array $arguments): array
    {
        $format = static fn (?float $value, int $decimals = 2): string => $value === null ? 'нет данных' : number_format($value, $decimals, ',', ' ');

        if (! empty($arguments['percent_of_revenue']) && $spec->table === AnalyticsSchema::TABLE_WRITEOFFS && count($spec->dimensions) === 1) {
            $payload = $this->withPercentOfRevenue($payload, $spec);
        } elseif (! empty($arguments['difference']) && count($payload['rows']) === 2) {
            [$first, $second] = $payload['rows'];
            $measure = $spec->measures[0];
            $dimension = $spec->dimensions[0];
            $difference = (float) $first[$measure] - (float) $second[$measure];
            $percent = (float) $second[$measure] == 0.0 ? null : Metrics::round($difference / (float) $second[$measure] * 100, 2);
            $unit = $this->isMoney($this->schema->table($spec->table)['measures'][$measure]['unit'] ?? '') ? Currency::suffix() : '';
            $text = sprintf(
                'Разница: %s%s — «%s» (%s) больше, чем «%s» (%s)%s.',
                $format($difference),
                $unit,
                $first[$dimension],
                $format((float) $first[$measure]),
                $second[$dimension],
                $format((float) $second[$measure]),
                $percent === null ? '' : ', на '.str_replace('.', ',', (string) $percent).'%',
            );
            $payload['difference'] = Metrics::round($difference, 2);
            $payload['conclusion'] = $text;
            $payload['answer_appendix'] = $text;
        } elseif ((! empty($arguments['list_measures']) || (count($spec->dimensions) > 1 && count($payload['rows']) <= 31))
            && $spec->dimensions !== [] && $payload['rows'] !== []) {
            $measures = $this->schema->table($spec->table)['measures'];
            $lines = [];

            foreach (array_slice($payload['rows'], 0, 31) as $position => $row) {
                $values = [];

                foreach ($spec->measures as $measure) {
                    // «Списано 781 635 ед.» складывает килограммы со штуками: рядом с суммой такое количество не называется.
                    if (! empty($measures[$measure]['mixed_units']) && $measure !== $spec->orderBy) {
                        continue;
                    }

                    $unit = $measures[$measure]['unit'] ?? '';
                    $whole = str_ends_with($measure, '_count');
                    $values[] = mb_strtolower((string) $measures[$measure]['label']).' '
                        .$format(isset($row[$measure]) ? (float) $row[$measure] : null, $whole ? 0 : 2)
                        .($unit === '%' ? ' %' : '');
                }

                $name = implode(' → ', array_map(static fn (string $dimension): string => (string) ($row[$dimension] ?? ''), $spec->dimensions));
                $lines[] = ($position + 1).'. '.($name === '' ? 'без названия' : $name).' — '.implode('; ', $values);
            }

            $details = implode("\n", ['*По строкам:*', ...$lines])
                .(count($payload['rows']) > 31 ? "\nи ещё ".(count($payload['rows']) - 31) : '');
            if ((count($spec->dimensions) > 1 || ($spec->table === AnalyticsSchema::TABLE_SALES && count($spec->measures) > 1)) && count($payload['rows']) <= 31) {
                $payload['conclusion'] = trim($payload['conclusion']."\n\n".$details);
            } else {
                $payload['answer_appendix'] = $details;
                $payload['appendix_lists_products'] = true;
            }

            if ($spec->table === AnalyticsSchema::TABLE_WRITEOFFS && $spec->dimensions === ['operation']) {
                $payload['answer_appendix'] .= "\nПричина в самих документах списания почти не заполнена: это разбивка по виду операции.";
            }
        }

        if (! empty($arguments['explain_pair']) && count($payload['rows']) === 2) {
            $payload = $this->withPairExplanation($payload, $spec);
        }

        return $payload;
    }

    /**
     * Разница выручки двух строк, разложенная на вклад числа чеков и среднего чека.
     *
     * «Почему у второго ниже, чем у первого» спрашивает о причине, а причину данные называют только через то, из чего
     * выручка состоит: выручка = чеки × средний чек. Вклад числа чеков — (N1 − N2) × A2, вклад среднего чека — N1 × (A1 − A2);
     * вместе они дают разницу без остатка. Это арифметика над числами строк, а не вывод о причинах за пределами данных.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withPairExplanation(array $payload, PivotSpec $spec): array
    {
        if (! in_array('revenue', $spec->measures, true) || ! in_array('orders_count', $spec->measures, true) || $spec->dimensions === []) {
            return $payload;
        }

        $rows = $payload['rows'];
        usort($rows, static fn (array $a, array $b): int => (float) ($b['revenue'] ?? 0) <=> (float) ($a['revenue'] ?? 0));
        [$high, $low] = $rows;
        $dimension = $spec->dimensions[0];
        $n1 = (float) ($high['orders_count'] ?? 0);
        $n2 = (float) ($low['orders_count'] ?? 0);
        $r1 = (float) ($high['revenue'] ?? 0);
        $r2 = (float) ($low['revenue'] ?? 0);

        if ($n1 <= 0.0 || $n2 <= 0.0) {
            return $payload;
        }

        $a1 = $r1 / $n1;
        $a2 = $r2 / $n2;
        $format = static fn (float $value, int $decimals = 2): string => number_format($value, $decimals, ',', ' ');
        $volume = ($n1 - $n2) * $a2;
        $price = $n1 * ($a1 - $a2);
        $larger = abs($volume) >= abs($price) ? 'числа чеков' : 'среднего чека';

        $text = sprintf(
            'Разница выручки между «%s» и «%s»: %s. Чеков: %s против %s, средний чек: %s против %s. '
            .'За счёт числа чеков — %s, за счёт среднего чека — %s; больший вклад даёт разница %s.',
            (string) $high[$dimension],
            (string) $low[$dimension],
            $format($r1 - $r2),
            $format($n1, 0),
            $format($n2, 0),
            $format($a1),
            $format($a2),
            $format($volume),
            $format($price),
            $larger,
        );

        $payload['pair_explanation'] = ['revenue_gap' => Metrics::round($r1 - $r2, 2), 'volume_effect' => Metrics::round($volume, 2), 'price_effect' => Metrics::round($price, 2)];
        $payload['conclusion'] = trim(((string) ($payload['conclusion'] ?? ''))."\n\n".$text);

        return $payload;
    }

    /**
     * Списания в процентах от выручки того же магазина (категории) за тот же период.
     *
     * Без этого ответ был «выручки в данных нет» — хотя она лежит в соседней таблице.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withPercentOfRevenue(array $payload, PivotSpec $spec): array
    {
        $dimension = $spec->dimensions[0];
        $sales = AnalyticsSchema::TABLE_SALES;
        $filters = array_values(array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => in_array($filter->column, ['warehouse', 'category'], true)));
        $rows = $this->fetch(sprintf(
            'SELECT %s AS item, sum(revenue) AS rev FROM %s WHERE %s GROUP BY item LIMIT 50000',
            $dimension,
            $this->schema->qualifiedName($sales),
            $this->compiler->compileWhere($sales, $spec->period, $filters),
        ));
        $revenue = [];

        foreach ($rows as $row) {
            $revenue[(string) ($row['item'] ?? '')] = (float) ($row['rev'] ?? 0);
        }

        $measure = $spec->measures[0];
        $listed = [];

        foreach ($payload['rows'] as $position => $row) {
            $name = (string) ($row[$dimension] ?? '');
            $total = $revenue[$name] ?? 0.0;
            $percent = $total > 0 ? Metrics::round((float) $row[$measure] / $total * 100, 3) : null;
            $payload['rows'][$position]['revenue'] = $total > 0 ? Metrics::round($total, 2) : null;
            $payload['rows'][$position]['percent_of_revenue'] = $percent;
            $listed[] = ['name' => $name, 'amount' => (float) $row[$measure], 'revenue' => $total, 'percent' => $percent];
        }

        usort($listed, static fn (array $a, array $b): int => ($b['percent'] ?? -1) <=> ($a['percent'] ?? -1));

        $lines = array_map(static fn (array $item): string => sprintf(
            '- %s: %s (списано %s, выручка %s)',
            $item['name'],
            $item['percent'] === null ? 'продаж нет, процент не считается' : number_format($item['percent'], 2, ',', ' ').' %',
            number_format($item['amount'], 2, ',', ' '),
            number_format($item['revenue'], 2, ',', ' '),
        ), array_slice($listed, 0, 31));

        $text = implode("\n", ['*Списания в процентах от выручки (от большего):*', ...$lines]);
        $payload['answer_appendix'] = $text;
        $payload['conclusion'] = $text;

        return $payload;
    }

    /**
     * Ответ, когда значение отбора не найдено в данных: запрос не выполняется, нулей нет.
     *
     * Строк и итогов здесь нет намеренно, как и в ответе о периоде без данных: ноль в этих полях
     * и есть та самая подмена. Общие поля (filters_not_found, указание) собирает FilterValueResolver.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{resolutions: list<array{column: string, requested: string, resolved: string}>, not_found: list<array<string, mixed>>}  $check
     * @return array<string, mixed>
     */
    private function filterValueNotFound(array $arguments, array $check, bool $absentIn): array
    {
        $table = $absentIn ? AnalyticsSchema::TABLE_STOCK : (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES);
        $spec = $absentIn ? null : PivotSpec::fromArray($arguments, $this->schema, $this->periods);

        $payload = [
            'table' => $table,
            'measures' => $spec === null ? array_values(array_filter((array) ($arguments['measures'] ?? []), 'is_string')) : $this->describeMeasures($spec),
            'dimensions' => $spec === null ? [] : $spec->dimensions,
            'row_count' => 0,
            'rows' => [],
        ] + (new FilterValueResolver($this->clickHouse, $this->schema))->notFoundFields($table, $check);

        $payload['answer_guidance'] .= ' Для отбора по части названия склада или категории используй оператор contains.';

        return $this->success(
            $payload + ($spec === null ? $this->sourceMeta(null) : $this->sourceMeta($spec->period, $spec->table === AnalyticsSchema::TABLE_ORDERS ? 'orders' : 'sales', $spec->table)),
            'Значение отбора не найдено в данных, расчёт не выполнялся.',
        );
    }

    /**
     * Дописать к ответу, как поняты названия отбора и какие из них в данных не найдены.
     *
     * @param  array<string, mixed>  $response  ответ success()
     * @param  array{resolutions: list<array{column: string, requested: string, resolved: string}>, not_found: list<array<string, mixed>>}  $check
     * @return array<string, mixed>
     */
    private function withFilterNotes(array $response, array $check): array
    {
        return (new FilterValueResolver($this->clickHouse, $this->schema))->withNotes($response, $check);
    }

    /**
     * One diagnostic read within the same role. Never substitute its values for the requested result.
     *
     * @return array<string,mixed>
     */
    private function diagnoseEmptySelection(PivotSpec $spec): array
    {
        [$reason, $message] = $this->emptySelectionReason($spec->table, $spec->period, $spec->filters);
        if ($reason === 'inconsistent') {
            return $this->error($message, 'tool_failed');
        }

        return $this->success([
            'table' => $spec->table, 'measures' => $this->describeMeasures($spec), 'dimensions' => $spec->dimensions,
            'status' => 'no_data', 'diagnosis' => $reason, 'row_count' => 0, 'rows' => [], 'totals' => [],
            'no_data_for_period' => $reason === 'no_rows_in_period', 'conclusion' => $message,
        ] + $this->sourceMeta($spec->period, $spec->table === AnalyticsSchema::TABLE_ORDERS ? 'orders' : 'sales', $spec->table), $message);
    }

    /**
     * Ответ на вопрос о периоде, которого в витрине нет.
     *
     * Возвращает null, если период данными покрыт хотя бы частично, —
     * тогда работает обычный путь.
     *
     * Пустого места ответ не оставляет: вместе с прямым «за этот период
     * данных нет» приходит тот же расчёт за последний загруженный месяц.
     * Это и есть ответ на вопрос владельца — он спрашивает про текущие
     * дела, а текущее в витрине заканчивается той датой, до которой
     * доехала выгрузка.
     *
     * @return array<string, mixed>|null
     */
    private function answerForAnEmptyPeriod(PivotSpec $spec, ?string $periodKey): ?array
    {
        if ($spec->period === null) {
            return null;
        }

        $beforeStart = $this->noDataBeforeStart(
            $spec->period,
            $spec->table === AnalyticsSchema::TABLE_ORDERS ? 'orders' : 'sales',
            ['table' => $spec->table, 'measures' => $this->describeMeasures($spec), 'dimensions' => $spec->dimensions],
        );

        if ($beforeStart !== null) {
            return $beforeStart;
        }

        $last = substr((string) ($this->ownCalendar($spec->table)['last'] ?? $this->freshness->probe()['sales_last_date'] ?? ''), 0, 10);

        if ($last === '' || $spec->period['start'] <= $last) {
            return null;
        }

        $end = new DateTimeImmutable($last);

        // Окно отката соразмерно спрошенному: на вопрос о неделе месячный
        // итог был бы ответом не о том. Календарные окна, выходящие за
        // данные целиком, — это «текущий месяц», «текущая неделя»
        // и «прошлая неделя»; остальные обрезаются до загруженных данных
        // ещё в резольвере периода.
        $weekly = $periodKey !== null && str_contains($periodKey, 'week');

        $start = $weekly
            ? $end->modify('-6 days')->format('Y-m-d')
            : $end->modify('first day of this month')->format('Y-m-d');

        $loaded = [
            'start' => $start,
            'end' => $last,
            'label' => sprintf(
                '%s: с %s по %s',
                $weekly ? 'последняя загруженная неделя' : 'последний загруженный месяц',
                $start,
                $last,
            ),
            'days' => (int) $end->diff(new DateTimeImmutable($start))->days + 1,
        ];

        $fallback = $this->mapRows(
            $this->fetch($this->compiler->compile(new PivotSpec(
                table: $spec->table,
                measures: $spec->measures,
                dimensions: $spec->dimensions,
                filters: $spec->filters,
                period: $loaded,
                orderBy: $spec->orderBy,
                orderDirection: $spec->orderDirection,
                limit: $spec->limit,
                materiality: $spec->materiality,
            ))),
            $spec,
        );

        return $this->success(
            [
                'table' => $spec->table,
                'measures' => $this->describeMeasures($spec),
                'dimensions' => $spec->dimensions,
                // Ни строк, ни итогов за запрошенный период здесь нет
                // намеренно: ноль в этих полях и есть та самая подмена.
                'no_data_for_period' => true,
                'requested_period' => $spec->period['label'],
                'answer_guidance' => sprintf(
                    'За %s данных в витрине нет: выгрузка из 1С доведена до %s. '
                        .'Не называй ноль — ноль означал бы, что %s не было, '
                        .'а их просто ещё не выгрузили. Скажи прямо, что данных '
                        .'за этот период нет, и приведи числа из latest_loaded_period, '
                        .'назвав его период словами.',
                    $spec->period['label'],
                    $last,
                    $this->eventsNoun($spec->table),
                ),
                'latest_loaded_period' => [
                    'label' => $loaded['label'],
                    'start' => $loaded['start'],
                    'end' => $loaded['end'],
                    'row_count' => count($fallback['rows']),
                    'rows' => $fallback['rows'],
                    'totals' => $fallback['totals'],
                ],
            ] + $this->sourceMeta($spec->period, $spec->table === AnalyticsSchema::TABLE_ORDERS ? 'orders' : 'sales', $spec->table),
            sprintf(
                'За %s данных нет — витрина загружена по %s. Ниже тот же расчёт '
                    .'за последний загруженный месяц (с %s по %s).',
                $spec->period['label'],
                $last,
                $start,
                $last,
            ),
        );
    }

    /**
     * Преобразовать строки ответа ClickHouse в понятную структуру
     * и посчитать итоги с долями.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, totals: array<string, float|null>, incomplete: array<string, string>}
     */
    private function mapRows(array $rows, PivotSpec $spec, ?array $knownTotals = null): array
    {
        $mapped = [];
        $sums = array_fill_keys($spec->measures, null);

        // Суммировать можно только аддитивные показатели. Складывать
        // средние чеки или проценты рентабельности по строкам нельзя:
        // сумма процентов не имеет смысла. Такие итоги пересчитываются
        // отдельным запросом ниже.
        foreach ($rows as $row) {
            $entry = [];

            foreach ($spec->dimensions as $dimension) {
                $entry[$dimension] = $row[$this->compiler->dimensionAlias($dimension)] ?? null;
            }

            foreach ($spec->measures as $measure) {
                $raw = $row[$this->compiler->measureAlias($measure)] ?? null;
                $value = $this->nullableFloat($raw);
                $entry[$measure] = $value;
                if ($value !== null) {
                    $sums[$measure] = ($sums[$measure] ?? 0.0) + (float) $raw;
                }
            }

            $mapped[] = $entry;
        }

        // Отбор мог оборваться на пределе строк. Тогда сумма показанных
        // строк итогом не является, и выдавать её за итог нельзя.
        $truncated = $spec->offset > 0 || count($rows) >= $spec->limit;
        $totals = $knownTotals ?? $this->totals($spec, $sums, $truncated);

        // Доля строки в итоге — то, ради чего в отчётах смотрят на проценты.
        // Считается только для аддитивных показателей и только когда есть
        // разрезы: без них строка и есть итог.
        if ($spec->dimensions !== [] && $spec->measures !== []) {
            $primary = $spec->measures[0];

            if ($this->isAdditive($spec->table, $primary) && ($totals[$primary] ?? null) !== null) {
                foreach ($mapped as $index => $entry) {
                    $mapped[$index]['share_percent'] = ! isset($entry[$primary]) ? null : Metrics::share(
                        (float) $entry[$primary],
                        (float) $totals[$primary],
                    );
                }
            }
        }

        $incomplete = $this->incompletePeriods($mapped, $spec);

        return [
            'rows' => $this->withReadablePeriods($this->withPerDay($mapped, $spec), $spec),
            'totals' => $totals,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * Сравнимое число — в самой строке.
     *
     * Строки разреза по дням недели сложены из разного числа дней, и их
     * итоги между собой несопоставимы. Вывод об этом предупреждает и
     * называет оба края в пересчёте на день, но живой прогон показал,
     * что этого мало: модель взяла МАКСИМУМ из строки (суббота,
     * 9 726 544,80 ₽ за два дня), а МИНИМУМ — из вывода (вторник,
     * 2 648 588,92 ₽ в день) и поставила их рядом как сравнение.
     * Оба числа настоящие, происхождение у обоих честное, а сопоставлять
     * их нельзя: у них разная база.
     *
     * Пока сравнимое число живёт только в тексте вывода, а несравнимое —
     * в строках, такая подмена будет повторяться. Поэтому пересчёт на день
     * встаёт отдельным полем КАЖДОЙ строки: что бы модель ни пересказала,
     * рядом с суммой стоит величина, которую сравнивать можно.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withPerDay(array $rows, PivotSpec $spec): array
    {
        if (! $this->daysDiffer($rows)) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            $days = (int) ($row['days_count'] ?? 0);

            if ($days <= 0) {
                continue;
            }

            foreach ($spec->measures as $measure) {
                // Пересчитывается только то, что складывается: делить
                // средний чек или процент на число дней бессмысленно.
                if ($measure === 'days_count' || ! $this->isAdditive($spec->table, $measure)) {
                    continue;
                }

                $value = $row[$measure] ?? null;

                if ($value === null) {
                    continue;
                }

                $rows[$index][$measure.'_per_day'] = Metrics::round((float) $value / $days, 2);
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function warehousesWithoutSales(PivotSpec $spec): array
    {
        $filter = $spec->filters[0] ?? null;
        if ($spec->table !== 'sales' || $spec->dimensions !== ['warehouse'] || $spec->measures !== ['orders_count']
            || count($spec->filters) !== 1 || $filter->column !== 'category' || $filter->operator !== 'eq'
            || count($filter->values) !== 1 || $spec->period === null || $spec->materiality !== []) {
            return $this->error('Для проверки отсутствия продаж нужны один период и одна категория.', 'invalid_query');
        }

        $name = (string) $filter->values[0];
        if (CategoryScope::active() !== null && ! in_array($name, CategoryScope::active(), true)) {
            return $this->error('Категория вне доступной области.', 'category_scope');
        }

        // Фильтр категории внутри countIf. Внешний WHERE сохраняет область доступа и все магазины с продажами.
        $stores = $this->fetch(sprintf(
            'SELECT warehouse, countIf(category = %s) AS matches_count FROM %s WHERE %s AND notEmpty(warehouse) GROUP BY warehouse ORDER BY warehouse',
            SqlEscaper::literal($name), $this->schema->qualifiedName($spec->table), $this->compiler->compileWhere($spec->table, $spec->period, []),
        ));
        if ($stores === []) {
            return $this->success(['table' => 'sales', 'status' => 'insufficient_data',
                'conclusion' => 'За этот период нет доступных строк продаж для определения списка магазинов.']
                + $this->sourceMeta($spec->period, 'sales', 'sales'));
        }
        $rows = [];
        foreach ($stores as $store) {
            if (isset($store['warehouse'], $store['matches_count']) && (int) $store['matches_count'] === 0) {
                $rows[] = ['warehouse' => $store['warehouse'], 'orders_count' => 0];
            }
        }
        $count = count($rows);
        $rows = array_slice($rows, 0, $spec->limit);
        $message = sprintf('Категорию «%s» не продавали %d из %d магазинов с доступными продажами за период.', $name, $count, count($stores));
        foreach ($rows as $row) {
            $message .= ' '.$row['warehouse'].' — 0 чеков.';
        }

        return $this->success(['table' => 'sales', 'measures' => $this->describeMeasures($spec), 'dimensions' => ['warehouse'],
            'row_count' => count($rows), 'rows_in_selection' => $count, 'rows' => $rows, 'truncated' => count($rows) < $count,
            'stores_checked' => count($stores), 'category' => $name, 'conclusion' => $message,
            'answer_guidance' => 'Учитываются только магазины с доступными продажами за период. Не делай выводов об остатках.']
            + $this->sourceMeta($spec->period, 'sales', 'sales'));
    }

    /**
     * Склады, на которых названного товара нет на остатке.
     *
     * «В каких магазинах нет сыра» — вопрос о ЧЕГО-ТО ОТСУТСТВИИ, и сводным запросом он не решается:
     * группировка возвращает только то, что есть. Отбор «остаток больше нуля» отвечал противоположным —
     * списком складов, где сыр лежит. Разность «все склады минус склады с остатком» считает приложение
     * двумя запросами к одной таблице, а не модель по двум спискам.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function absentInWarehouses(array $arguments): array
    {
        $filters = array_values(array_filter(
            (array) ($arguments['filters'] ?? []),
            static fn (mixed $filter): bool => is_array($filter) && in_array($filter['column'] ?? null, ['product_name', 'category', 'sku'], true),
        ));

        if ($filters === []) {
            throw InvalidAnalyticsQueryException::invalidFilter('нужно назвать товар или категорию, отсутствие которых проверяется');
        }

        $stock = AnalyticsSchema::TABLE_STOCK;
        $warehouseAlias = $this->compiler->dimensionAlias('warehouse');
        $base = ['table' => $stock, 'measures' => ['quantity'], 'dimensions' => ['warehouse'], 'limit' => PivotSpec::MAX_LIMIT];

        $inStock = $this->fetch($this->compiler->compile(PivotSpec::fromArray(
            [...$base, 'filters' => [...$filters, ['column' => 'quantity', 'operator' => 'gt', 'value' => 0]]],
            $this->schema,
            $this->periods,
        )));
        $anywhere = $this->fetch($this->compiler->compile(PivotSpec::fromArray(
            [...$base, 'filters' => $filters],
            $this->schema,
            $this->periods,
        )));

        $names = static fn (array $rows): array => array_values(array_unique(array_filter(
            array_map(static fn (array $row): string => (string) ($row[$warehouseAlias] ?? ''), $rows),
            static fn (string $name): bool => $name !== '',
        )));

        $all = array_values(array_unique(array_filter(array_map(
            static fn (array $row): string => (string) ($row['name'] ?? ''),
            $this->fetch(sprintf(
                'SELECT DISTINCT warehouse AS name FROM %s WHERE warehouse != %s ORDER BY name',
                $this->schema->qualifiedName($stock),
                SqlEscaper::literal(''),
            )),
        ), static fn (string $name): bool => $name !== '')));

        $with = $names($inStock);
        $missing = array_values(array_diff($all, $with));
        $known = $names($anywhere) !== [];

        $value = $filters[0]['value'] ?? 'товар';
        $label = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;

        // Отбор по основам слов («хмельной пив двор») читается плохо: рядом называются настоящие
        // наименования, по которым он сработал.
        $examples = [];
        $products = [];

        if ($known) {
            $sample = $this->fetch($this->compiler->compile(PivotSpec::fromArray(
                ['table' => $stock, 'measures' => ['quantity'], 'dimensions' => ['product_name'], 'filters' => $filters, 'order_by' => 'quantity', 'limit' => 6],
                $this->schema,
                $this->periods,
            )));
            $productAlias = $this->compiler->dimensionAlias('product_name');
            $products = array_values(array_filter(array_map(static fn (array $row): string => (string) ($row[$productAlias] ?? ''), $sample)));
            $examples = array_slice($products, 0, 3);
        }

        $subject = '«'.$label.'»'.($examples === [] ? '' : ' (например, «'.implode('», «', $examples).'»)');

        // Отбор совпал с несколькими наименованиями («щербет карамелька» — три фасовки): склад без
        // ЕДИНОГО из них — одно, склад без конкретной фасовки — другое, и спрашивающему нужно обычно
        // второе. Поэтому для небольшого числа наименований отсутствие считается по каждому отдельно.
        $byProduct = [];
        $missingSome = [];

        if ($known && count($products) > 1 && count($products) <= 5) {
            $productAlias = $this->compiler->dimensionAlias('product_name');
            $pairs = $this->fetch($this->compiler->compile(PivotSpec::fromArray(
                ['table' => $stock, 'measures' => ['quantity'], 'dimensions' => ['product_name', 'warehouse'], 'limit' => PivotSpec::MAX_LIMIT,
                    'filters' => [...$filters, ['column' => 'quantity', 'operator' => 'gt', 'value' => 0]]],
                $this->schema,
                $this->periods,
            )));
            $presentAt = [];

            foreach ($pairs as $pair) {
                $presentAt[(string) ($pair[$productAlias] ?? '')][(string) ($pair[$warehouseAlias] ?? '')] = true;
            }

            foreach ($products as $product) {
                $absent = array_values(array_filter($all, static fn (string $name): bool => ! isset($presentAt[$product][$name])));
                $missingSome = [...$missingSome, ...$absent];
                $byProduct[] = ['product' => $product, 'warehouses_without_stock' => count($absent), 'warehouses' => array_slice($absent, 0, 10)];
            }
        }

        $missingSome = array_values(array_unique($missingSome));
        sort($missingSome);

        $perProduct = $byProduct === [] ? '' : ' По отдельным наименованиям: '.implode('; ', array_map(
            static fn (array $item): string => sprintf(
                '«%s» — нет на %d складах%s',
                $item['product'],
                $item['warehouses_without_stock'],
                $item['warehouses'] === [] ? '' : ' ('.implode(', ', $item['warehouses']).($item['warehouses_without_stock'] > count($item['warehouses']) ? ' и др.' : '').')',
            ),
            $byProduct,
        )).sprintf('. Складов, где нет хотя бы одного из этих наименований: %d из %d (это число складов, а не сумма по наименованиям).', count($missingSome), count($all));

        $conclusion = match (true) {
            $all === [] => 'В остатках нет ни одного склада — отвечать не на чем.',
            ! $known => sprintf('Товара по отбору %s нет в остатках ни на одном складе.', $subject),
            $missing === [] => sprintf('Складов без остатка нет: товар по отбору %s есть на остатке на всех %d складах.', $subject, count($all)),
            default => sprintf(
                'Товара по отбору %s нет на остатке на %d из %d складов: %s.',
                $subject,
                count($missing),
                count($all),
                implode(', ', array_slice($missing, 0, 40)).(count($missing) > 40 ? ' и ещё '.(count($missing) - 40) : ''),
            ),
        };

        return $this->success([
            'table' => $stock,
            'rows' => array_map(static fn (string $name): array => ['warehouse' => $name], array_slice($byProduct === [] ? $missing : $missingSome, 0, 100)),
            'row_count' => min(count($byProduct === [] ? $missing : $missingSome), 100),
            'warehouses_total' => count($all),
            'warehouses_with_stock' => count($with),
            'warehouses_without_stock' => count($missing),
            'by_product' => $byProduct,
            'conclusion' => $conclusion.$perProduct,
            'answer_guidance' => 'Склады — это магазины и распределительные центры вместе: в остатках они не разделены. '
                .'Называй число складов без остатка и перечень из вывода, свой список не составляй.',
        ] + $this->sourceMeta(null), 'Склады без остатка найдены');
    }

    /**
     * Какие периоды временного разреза покрыты данными не целиком.
     *
     * «Какой год был лучшим» отвечалось «2025», и это верно, но 2024-й в витрине
     * идёт с 29 сентября, а 2026-й — по 28 сентября: сравнивать их итоги с целым
     * годом нельзя, и читатель об этом не узнавал. Неполноту определяет код по
     * границам загруженных данных и запрошенного периода, а не модель по догадке.
     *
     * Возвращаются готовые фразы «2024 — данные с 29.09.2024 по 31.12.2024».
     *
     * @param  list<array<string, mixed>>  $rows  строки до замены дат на читаемую запись
     * @return array<string, string> подпись шага => фраза о границах данных
     */
    private function incompletePeriods(array $rows, PivotSpec $spec): array
    {
        $dimension = null;

        foreach (['year', 'quarter', 'month'] as $candidate) {
            if (in_array($candidate, $spec->dimensions, true)) {
                $dimension = $candidate;

                break;
            }
        }

        if ($dimension === null || $spec->period === null) {
            return [];
        }

        $freshness = $this->freshness->probe();
        $first = substr((string) ($freshness['sales_first_date'] ?? ''), 0, 10);
        $last = substr((string) ($freshness['sales_last_date'] ?? ''), 0, 10);

        if ($spec->table === AnalyticsSchema::TABLE_ORDERS) {
            $range = $this->freshness->ordersRange();
            $first = (string) ($range['first'] ?? '');
            $last = (string) ($range['last'] ?? '');
        }

        if ($first === '' || $last === '') {
            return [];
        }

        $notes = [];

        foreach ($rows as $row) {
            $value = $row[$dimension] ?? null;

            if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) !== 1) {
                continue;
            }

            $from = substr($value, 0, 10);
            $step = match ($dimension) {
                'year' => '+1 year',
                'quarter' => '+3 months',
                default => '+1 month',
            };
            $to = date('Y-m-d', strtotime($from.' '.$step.' -1 day'));

            // Неполным считается период, обрезанный границами ДАННЫХ: окно доходит до их края
            // («все годы» упирается в первую загруженную дату). Если период обрезал сам вопрос
            // («с марта по июнь»), это выбор спрашивающего, а не пробел в витрине.
            $cutAtStart = $first > $from && (string) $spec->period['start'] <= $first;
            $cutAtEnd = $last < $to && (string) $spec->period['end'] >= $last;

            if (! $cutAtStart && ! $cutAtEnd) {
                continue;
            }
            $coveredFrom = max($from, $first);
            $coveredTo = min($to, $last);

            $label = match ($dimension) {
                'year' => $m[1],
                'quarter' => (string) (intdiv((int) $m[2] - 1, 3) + 1).' кв. '.$m[1],
                default => self::MONTH_NAMES[(int) $m[2]].' '.$m[1],
            };

            $notes[$label] = sprintf('%s — данные с %s по %s', $label, $this->dayText($coveredFrom), $this->dayText($coveredTo));
        }

        return $notes;
    }

    private function dayText(string $date): string
    {
        return date('d.m.Y', (int) strtotime($date));
    }

    /**
     * Фраза о неполных периодах для вывода инструмента.
     *
     * @param  array<string, string>  $incomplete
     */
    private function incompleteNote(array $incomplete): string
    {
        if ($incomplete === []) {
            return '';
        }

        return 'Не весь период покрыт данными: '.implode('; ', array_values($incomplete)).'. '
            .'Итоги этих периодов меньше целых из-за границ данных, а не из-за продаж, '
            .'и с полными напрямую не сопоставимы.';
    }

    /**
     * Заменить даты временного разреза на понятную запись.
     *
     * Разрез по месяцу возвращает первое число месяца, по году — первое
     * января. Модель переписывает это как есть, и живой ответ звучал
     * «лучшим годом оказался 2025-01-01». Число верное, запись —
     * машинная, и читатель видит в ответе служебную дату вместо года.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withReadablePeriods(array $rows, PivotSpec $spec): array
    {
        $months = [
            1 => 'январь', 2 => 'февраль', 3 => 'март', 4 => 'апрель', 5 => 'май', 6 => 'июнь',
            7 => 'июль', 8 => 'август', 9 => 'сентябрь', 10 => 'октябрь', 11 => 'ноябрь', 12 => 'декабрь',
        ];

        $genitive = [
            1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля', 5 => 'мая', 6 => 'июня',
            7 => 'июля', 8 => 'августа', 9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
        ];

        foreach (['month', 'quarter', 'year', 'week', 'day'] as $dimension) {
            if (! in_array($dimension, $spec->dimensions, true)) {
                continue;
            }

            foreach ($rows as $index => $row) {
                $value = $row[$dimension] ?? null;

                if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) !== 1) {
                    continue;
                }

                $rows[$index][$dimension] = match ($dimension) {
                    'year' => $m[1],
                    'month' => $months[(int) $m[2]].' '.$m[1],
                    'quarter' => (string) (intdiv((int) $m[2] - 1, 3) + 1).' кв. '.$m[1],
                    'day' => (int) $m[3].' '.$genitive[(int) $m[2]].' '.$m[1],
                    default => 'неделя с '.$m[3].'.'.$m[2].'.'.$m[1],
                };
            }
        }

        return $rows;
    }

    /**
     * Сколько всего позиций в отборе, когда перечень оборван пределом строк.
     *
     * Считается отдельным запросом без группировки — по той же причине,
     * по какой отдельным запросом считаются итоги: из показанных строк
     * это число не выводится никак, а модель, не имея его, называла итогом
     * длину перечня.
     *
     * Разрезы по времени сюда не попадают: у них число делений задано
     * периодом, а не данными, и вопрос «сколько всего» о них не задают.
     * Возврат null означает «неизвестно» — и указание тогда прямо запрещает
     * называть число строк, вместо того чтобы подсовывать другое неверное.
     */
    /**
     * Литры, мл и упаковка для жидких товаров; килограммы для овощей и фруктов.
     *
     * Считается по названиям всех товаров отбора: объёма и упаковки колонками в витрине нет, а «продано
     * 121 580 штук» сока разного объёма само по себе ничего не говорит.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{kind: string, fields: array<string, mixed>, conclusion: string, guidance: string}|null
     */
    private function goodsDetails(PivotSpec $spec, array $rows): ?array
    {
        if (! in_array($spec->table, [AnalyticsSchema::TABLE_SALES, AnalyticsSchema::TABLE_STOCK], true)) {
            return null;
        }

        $categories = [];

        foreach ($spec->filters as $filter) {
            if ($filter->column === 'category' && in_array($filter->operator, ['eq', 'in'], true)) {
                $categories = array_map('strval', $filter->values);
            }
        }

        $kind = ProductGroups::kindOf($categories);

        if ($kind === null) {
            return null;
        }

        try {
            $products = $this->fetch(sprintf(
                'SELECT product_name AS goods_name, category AS goods_category, sum(quantity) AS goods_quantity, countIf(quantity != floor(quantity)) AS goods_fractions%s FROM %s WHERE %s GROUP BY goods_name, goods_category LIMIT 50000',
                $spec->table === AnalyticsSchema::TABLE_SALES ? ', sum(revenue) AS goods_revenue' : '',
                $this->schema->qualifiedName($spec->table),
                $this->compiler->compileWhere($spec->table, $spec->period, $spec->filters),
            ));
        } catch (DataSourceUnavailableException) {
            return null;
        }

        $products = array_values(array_filter($products, static fn (array $row): bool => isset($row['goods_name'], $row['goods_quantity'])));

        if ($products === []) {
            return null;
        }

        $details = match ($kind) {
            'liquid' => $this->liquidDetails($spec, $products, $rows),
            'produce' => $this->weightDetails($spec, $products, $rows),
            default => $this->pieceDetails($spec, $products),
        };
        $details['fields']['appendix_title'] = $kind === 'pieces' ? (string) ProductGroups::titleOf($categories) : implode(', ', array_slice($categories, 0, 4)).(count($categories) > 4 ? ' и ещё '.(count($categories) - 4) : '');

        return ['kind' => $kind] + $details;
    }

    /**
     * «Итог: 319 328 ед.» у овощей и фруктов складывает килограммы со штуками: такой итог не называется.
     *
     * @param  array{kind: string}  $goods
     */
    private function withoutMixedUnits(PivotSpec $spec, string $conclusion, array $goods): string
    {
        // Перечень по видам уже всё сказал: «разрыв между крайними 323 000%» к нему ничего не добавлял.
        if ($goods['kind'] === 'pieces' && ($spec->measures[0] ?? null) === 'quantity' && in_array($spec->dimensions, [[], ['category']], true)) {
            return '';
        }

        // У яиц штуки и упаковки по 10–30 штук вместе не складываются.
        $mixed = $goods['kind'] === 'produce' || ($goods['fields']['mixed_packs'] ?? false);

        if (! $mixed || ($spec->measures[0] ?? null) !== 'quantity') {
            return $conclusion;
        }

        // Разрезы по видам и по товарам целиком пересказаны в килограммах.
        if (in_array($spec->dimensions, [[], ['category'], ['product_name']], true)) {
            return '';
        }

        return (string) preg_replace('/^Итог по показателю «(?:Количество|Остаток)»: .*?ед\.\.?\s*/u', '', $conclusion);
    }

    /**
     * Яйца, пакеты, хлеб, лепёшки, шоколад: количество и выручка по каждому виду.
     *
     * Перечень дописывает приложение: из семи видов модель называла два, а «упаковок по 30 штук» складывала
     * со штучными яйцами в одно «количество».
     *
     * @param  list<array<string, mixed>>  $products
     * @return array{fields: array<string, mixed>, conclusion: string, guidance: string}
     */
    private function pieceDetails(PivotSpec $spec, array $products): array
    {
        $kinds = [];

        foreach ($products as $product) {
            // «Батоны» и «Батоны.» — одно название с опечаткой в справочнике.
            $name = rtrim((string) ($product['goods_category'] ?? ''), '. ');
            $kinds[$name]['quantity'] = ($kinds[$name]['quantity'] ?? 0.0) + (float) $product['goods_quantity'];
            $kinds[$name]['revenue'] = ($kinds[$name]['revenue'] ?? 0.0) + (float) ($product['goods_revenue'] ?? 0);
        }

        uasort($kinds, static fn (array $a, array $b): int => $b['quantity'] <=> $a['quantity']);

        $stock = $spec->table === AnalyticsSchema::TABLE_STOCK;
        $format = static fn (float $value, int $decimals): string => number_format($value, $decimals, ',', ' ');
        $lines = [];
        $mixedPacks = false;

        foreach ($kinds as $name => $sums) {
            $pack = preg_match('/по\s+\d+\s*шт|в\s+других\s+упаковк/u', $name) === 1;
            $mixedPacks = $mixedPacks || $pack;
            $whole = abs($sums['quantity'] - round($sums['quantity'])) < 0.0005;

            $lines[] = sprintf(
                '- %s — %s %s%s',
                $name,
                $format($sums['quantity'], $whole ? 0 : 2),
                $pack ? 'уп.' : ($whole ? 'шт' : 'ед.'),
                $stock ? '' : ', выручка '.$format($sums['revenue'], 2).Currency::suffix(),
            );
        }

        $total = array_sum(array_column($kinds, 'quantity'));
        $whole = abs($total - round($total)) < 0.0005;
        $summary = ($mixedPacks
            ? 'Упаковки и штучные позиции в одно количество не складываются.'
            : sprintf('Всего %s %s %s', $stock ? 'в остатке' : 'продано', $format($total, $whole ? 0 : 2), $whole ? 'шт.' : 'ед.'))
            .($stock ? '' : ' Выручка всего: '.$format(array_sum(array_column($kinds, 'revenue')), 2).Currency::suffix().'.');

        return [
            'fields' => [
                'category_summary' => $lines,
                'mixed_packs' => $mixedPacks,
                'answer_appendix' => '*'.($stock ? 'Остаток' : 'Продажи')." по видам:*\n".implode("\n", $lines)."\n".$summary,
            ],
            'conclusion' => 'По видам: '.implode('; ', array_map(static fn (string $line): string => mb_substr($line, 2), $lines)).'. '.$summary,
            'guidance' => 'Количество и выручку называй по каждому виду (category_summary). '
                .($mixedPacks ? 'Упаковки (уп.) со штуками не складывай и общего количества не называй. ' : ''),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @param  list<array<string, mixed>>  $rows
     * @return array{fields: array<string, mixed>, conclusion: string, guidance: string}
     */
    private function liquidDetails(PivotSpec $spec, array $products, array $rows): array
    {
        $litres = $kilograms = $pieces = $unknown = $sized = 0.0;
        $byPackaging = [];
        $bySize = [];
        $byName = [];
        $packagingByName = [];

        foreach ($products as $product) {
            $name = (string) $product['goods_name'];
            $quantity = (float) $product['goods_quantity'];
            $millilitres = ProductPackage::millilitres($name);
            $grams = $millilitres === null ? ProductPackage::grams($name) : null;
            $packaging = ProductPackage::packaging($name, (string) ($product['goods_category'] ?? '')) ?? 'упаковка не указана';
            $pieces += $quantity;
            $byName[$name] = ($byName[$name] ?? 0) + $quantity;
            $packagingByName[$name] = $packaging;
            $byPackaging[$packaging] ??= ['packaging' => $packaging, 'pieces' => 0.0, 'litres' => 0.0, 'kilograms' => 0.0];
            $byPackaging[$packaging]['pieces'] += $quantity;
            $size = ProductPackage::size($name) ?? 'объём не указан';
            $bySize[$size] ??= ['size' => $size, 'pieces' => 0.0, 'packaging' => []];
            $bySize[$size]['pieces'] += $quantity;
            $bySize[$size]['packaging'][$packaging] = ($bySize[$size]['packaging'][$packaging] ?? 0.0) + $quantity;

            if ($millilitres !== null) {
                $litres += $quantity * $millilitres / 1000;
                $sized += $quantity;
                $byPackaging[$packaging]['litres'] += $quantity * $millilitres / 1000;
            } elseif ($grams !== null) {
                $kilograms += $quantity * $grams / 1000;
                $byPackaging[$packaging]['kilograms'] += $quantity * $grams / 1000;
            } else {
                $unknown += $quantity;
            }
        }

        usort($byPackaging, static fn (array $a, array $b): int => $b['pieces'] <=> $a['pieces']);
        $byPackaging = array_map(static fn (array $item): array => [
            'packaging' => $item['packaging'],
            'pieces' => Metrics::round($item['pieces'], 2),
            'litres' => Metrics::round($item['litres'], 2),
            'kilograms' => Metrics::round($item['kilograms'], 2),
        ], $byPackaging);

        // Каждый объём отдельно, от самого продаваемого: общий литраж не говорит, что именно берут — 1 л или 500 мл.
        usort($bySize, static fn (array $a, array $b): int => $b['pieces'] <=> $a['pieces']);
        $shownSizes = array_slice($bySize, 0, self::SIZES_SHOWN);
        $otherSizes = array_slice($bySize, self::SIZES_SHOWN);
        $otherPieces = array_sum(array_column($otherSizes, 'pieces'));

        $summary = [
            'by_size' => array_map(static function (array $item): array {
                arsort($item['packaging']);

                return ['size' => $item['size'], 'pieces' => Metrics::round($item['pieces'], 2), 'packaging' => $item['packaging']];
            }, $shownSizes),
            'other_sizes' => ['count' => count($otherSizes), 'pieces' => Metrics::round($otherPieces, 2)],
            'total_pieces' => Metrics::round($pieces, 2),
            'total_litres' => Metrics::round($litres, 2),
            'total_kilograms_of_items_sold_by_weight_of_pack' => Metrics::round($kilograms, 2),
            'pieces_with_volume_in_name' => Metrics::round($sized, 2),
            'pieces_without_exact_size_in_name' => Metrics::round($unknown, 2),
            'by_packaging' => $byPackaging,
        ];

        $packageRows = [];

        if ($spec->dimensions === ['product_name']) {
            foreach (array_slice($rows, 0, 15) as $row) {
                $name = (string) ($row['product_name'] ?? '');

                if (! isset($byName[$name])) {
                    continue;
                }

                $millilitres = ProductPackage::millilitres($name);
                $packageRows[] = [
                    'product_name' => $name,
                    'size' => ProductPackage::size($name) ?? 'объём в названии не указан',
                    'packaging' => $packagingByName[$name],
                    'pieces' => Metrics::round($byName[$name], 2),
                    'litres' => $millilitres === null ? null : Metrics::round($byName[$name] * $millilitres / 1000, 2),
                ];
            }
        }

        $format = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
        $sizeLines = array_map(static function (array $item) use ($format): string {
            $packaging = $item['packaging'];
            arsort($packaging);
            $parts = count($packaging) === 1
                ? (string) array_key_first($packaging)
                : implode(', ', array_map(static fn (string $name, float $count): string => $name.' '.$format($count), array_keys($packaging), $packaging));

            return $item['size'].' — '.$format($item['pieces']).' шт ('.$parts.')';
        }, $shownSizes);

        if ($otherSizes !== []) {
            $sizeLines[] = sprintf('другие объёмы (%d) — %s шт', count($otherSizes), $format($otherPieces));
        }

        $conclusion = sprintf('%s %s шт. По объёмам: %s.', $spec->table === AnalyticsSchema::TABLE_STOCK ? 'В остатке' : 'Продано', $format($pieces), implode('; ', $sizeLines));

        if ($litres > 0) {
            $conclusion .= sprintf(' Общий объём — %s л%s.', $format($litres), abs($pieces - $sized) < 0.005 ? '' : sprintf(' (по %s шт с мл или литрами в названии)', $format($sized)));
        }

        if ($packageRows !== []) {
            $conclusion .= ' Товары: '.implode('; ', array_map(
                static fn (array $item): string => sprintf('«%s» — %s, %s, %s шт%s', $item['product_name'], $item['size'], $item['packaging'], $format((float) $item['pieces']), $item['litres'] === null ? '' : ' = '.$format((float) $item['litres']).' л'),
                array_slice($packageRows, 0, 10),
            )).'.';
        }

        // Объём и упаковку модель называет не всегда, поэтому этот блок приложение дописывает к ответу само.
        // В перечне товаров объём стоит у каждого; в остальных ответах — разбивка всей выборки по объёмам.
        if ($packageRows !== []) {
            $lines = ['*Товары, объём и упаковка:*'];
            $revenueByName = array_column($rows, 'revenue', 'product_name');

            foreach (array_slice($packageRows, 0, min(10, max(1, $spec->limit))) as $position => $item) {
                $lines[] = sprintf(
                    '%d. %s — %s, %s: %s шт%s',
                    $position + 1,
                    $item['product_name'],
                    $item['size'],
                    $item['packaging'],
                    $format((float) $item['pieces']),
                    ($spec->measures[0] ?? null) === 'revenue' && isset($revenueByName[$item['product_name']]) ? ', выручка '.$format((float) $revenueByName[$item['product_name']]).' сомони' : '',
                );
            }
        } else {
            $lines = ['*По объёмам и упаковке:*', ...array_map(static fn (string $line): string => '- '.$line, $sizeLines)];
        }

        return [
            'fields' => ['package_summary' => $summary, 'answer_appendix' => implode("\n", $lines), 'appendix_lists_products' => $packageRows !== []]
                + ($packageRows === [] ? [] : ['package_rows' => $packageRows]),
            'conclusion' => $conclusion,
            'guidance' => 'Общий объём в литрах называй, только если спрашивали литры. Разбивку по объёмам и упаковке (answer_appendix) приложение допишет к ответу само — не повторяй её. '
                .'Литры посчитаны по названиям товаров, упаковка — по пометке в названии или категории: где их нет, так и скажи, не додумывай.',
        ];
    }

    /**
     * Килограммы: у весового товара это само количество, у фасованного («Картофель 3кг») — вес упаковки на штуки.
     *
     * @param  list<array<string, mixed>>  $products
     * @param  list<array<string, mixed>>  $rows
     * @return array{fields: array<string, mixed>, conclusion: string, guidance: string}
     */
    private function weightDetails(PivotSpec $spec, array $products, array $rows): array
    {
        $byCategory = [];
        $byName = [];

        foreach ($products as $product) {
            $name = (string) $product['goods_name'];
            $category = (string) ($product['goods_category'] ?? '');
            $quantity = (float) $product['goods_quantity'];
            // Дробное количество бывает только у весового, даже без «кг» в названии («Чеснок 934 нав»).
            $weighed = ProductPackage::soldByKilogram($name) || (int) ($product['goods_fractions'] ?? 0) > 0;
            $grams = $weighed ? null : ProductPackage::grams($name);
            $kilograms = $weighed ? $quantity : ($grams === null ? 0.0 : $quantity * $grams / 1000);
            $pieces = $weighed || $grams !== null ? 0.0 : $quantity;

            $byCategory[$category] ??= ['category' => $category, 'kilograms' => 0.0, 'pieces' => 0.0];
            $byCategory[$category]['kilograms'] += $kilograms;
            $byCategory[$category]['pieces'] += $pieces;
            $byName[$name] ??= ['product_name' => $name, 'kilograms' => 0.0, 'pieces' => 0.0];
            $byName[$name]['kilograms'] += $kilograms;
            $byName[$name]['pieces'] += $pieces;
        }

        $totalKilograms = Metrics::round(array_sum(array_column($byCategory, 'kilograms')), 2);
        $totalPieces = Metrics::round(array_sum(array_column($byCategory, 'pieces')), 2);
        $ascending = $spec->orderDirection === 'asc';
        usort($byCategory, static fn (array $a, array $b): int => ($ascending ? -1 : 1) * ([$b['kilograms'], $b['pieces']] <=> [$a['kilograms'], $a['pieces']]));
        $round = static fn (array $item): array => ['kilograms' => Metrics::round($item['kilograms'], 2), 'pieces' => Metrics::round($item['pieces'], 2)] + $item;
        $byCategory = array_map($round, $byCategory);
        $format = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
        $amount = static fn (array $item): string => implode(' и ', array_filter([
            $item['kilograms'] > 0 ? $format((float) $item['kilograms']).' кг' : null,
            $item['pieces'] > 0 ? $format((float) $item['pieces']).' шт' : null,
        ]));

        $conclusion = sprintf('Вес: всего %s кг.', $format($totalKilograms));

        if ($totalPieces > 0) {
            $conclusion .= sprintf(' Ещё %s шт — поштучные упаковки без веса в названии, в килограммы они не переведены.', $format($totalPieces));
        }

        if (count($byCategory) > 1) {
            $conclusion .= ' По видам: '.implode('; ', array_map(
                static fn (array $item): string => $item['category'].' — '.$amount($item),
                array_slice($byCategory, 0, 12),
            )).'.';
        }

        $productRows = [];

        if ($spec->dimensions === ['product_name']) {
            usort($byName, static fn (array $a, array $b): int => ($ascending ? -1 : 1) * ([$b['kilograms'], $b['pieces']] <=> [$a['kilograms'], $a['pieces']]));
            $productRows = array_map($round, array_slice($byName, 0, min(15, max(1, $spec->limit))));
            $conclusion .= ' По товарам: '.implode('; ', array_map(
                static fn (array $item): string => '«'.$item['product_name'].'» — '.$amount($item),
                $productRows,
            )).'.';
        }

        $options = [];

        if (count($byCategory) > 1) {
            $options[] = 'конкретный вид (например, «'.implode('», «', array_slice(array_column($byCategory, 'category'), 0, 3)).'»)';
        } elseif ($spec->dimensions !== ['product_name']) {
            $options[] = 'разбивку по сортам';
        }

        $oneStore = array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => $filter->column === 'warehouse' && count($filter->values) === 1) !== [];

        if (! $oneStore && ! in_array('warehouse', $spec->dimensions, true)) {
            $options[] = 'разбивку по магазинам';
        }

        // У остатков нет ни выручки, ни недель: предлагается только то, что можно посчитать.
        if ($spec->table === AnalyticsSchema::TABLE_STOCK) {
            // ничего сверх сортов и магазинов
        } elseif (($spec->measures[0] ?? null) === 'quantity') {
            $options[] = 'выручку в сомони';
        } elseif (! in_array('week', $spec->dimensions, true)) {
            $options[] = 'динамику по неделям';
        }

        $last = array_pop($options);
        $question = match (true) {
            $last === null => '',
            $options === [] => 'Если нужно подробнее, напишите: «'.$last.'».',
            default => 'Уточните, что показать подробнее: '.implode(', ', $options).' или '.$last.'?',
        };

        $listed = $productRows !== [] ? $productRows : (count($byCategory) > 1 && $spec->dimensions === ['category'] ? $byCategory : []);
        $revenue = [];
        $title = '*В килограммах:*';

        // Спрошено о деньгах — перечень идёт в том же порядке, что и ответ, и называет выручку рядом с весом.
        if ($listed !== [] && ($spec->measures[0] ?? null) === 'revenue') {
            $key = $spec->dimensions[0];
            $revenue = array_column($rows, 'revenue', $key);
            $all = array_column(array_map($round, array_values($key === 'product_name' ? $byName : $byCategory)), null, $key);
            $listed = array_values(array_filter(array_map(static fn (int|string $name): ?array => $all[$name] ?? null, array_keys($revenue))));
            $title = '*Выручка и вес:*';
        }

        $lines = $listed === [] ? [] : [$title];

        foreach (array_slice($listed, 0, 12) as $position => $item) {
            $name = $item['product_name'] ?? $item['category'];
            $money = isset($revenue[$name]) ? $format((float) $revenue[$name]).' сомони, ' : '';
            $lines[] = sprintf('%d. %s — %s%s', $position + 1, $name, $money, $amount($item));
        }

        if (count($listed) > 12) {
            $lines[] = sprintf('…и ещё %d.', count($listed) - 12);
        }

        $lines[] = sprintf('*Всего по весу:* %s кг%s.', $format($totalKilograms), $totalPieces > 0 ? sprintf('; ещё %s шт упаковок без веса в названии', $format($totalPieces)) : '');

        return [
            'fields' => [
                'weight_summary' => ['total_kilograms' => $totalKilograms, 'total_pieces_without_weight' => $totalPieces, 'by_category' => $byCategory]
                    + ($productRows === [] ? [] : ['by_product' => $productRows]),
                'clarify_question' => $question,
                'answer_appendix' => implode("\n", $lines),
                'appendix_lists_products' => $listed !== [],
            ],
            'conclusion' => $conclusion,
            'guidance' => 'Овощи и фрукты называй в килограммах из weight_summary; quantity у весовых товаров — это килограммы, не штуки и не «ед.». '
                .'После каждого веса пиши «кг». Килограммы и штуки не складывай. Перечень (answer_appendix) и уточняющий вопрос приложение допишет само — не повторяй их.',
        ];
    }

    /**
     * Доля каждой строки в общем итоге того же периода без отбора.
     *
     * «Какую долю выручки сети составляет Москва»: числитель — выручка отбора, знаменатель — выручка сети за тот же
     * период (и в том же разрезе по месяцам, если он есть). Модель обеих величин не делит: делит инструмент.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, whole: array<string, float|null>, by_row: list<array<string, mixed>>, network: float|null}|null
     */
    private function withShareOfWhole(PivotSpec $spec, array $rows): ?array
    {
        $measures = array_values(array_filter(
            $spec->measures,
            fn (string $measure): bool => $this->isAdditive($spec->table, $measure),
        ));

        if ($spec->filters === [] || $measures === []) {
            return null;
        }

        // Отбор только по самому разрезу («доля Амид-4» в разрезе по магазинам): делить строку на неё же бессмысленно,
        // знаменатель тогда — общий итог.
        $dimensions = $this->sharesWithinRow($spec) ? $spec->dimensions : array_values(array_diff(
            $spec->dimensions,
            array_map(static fn (AnalyticsFilter $filter): string => $filter->column, $spec->filters),
        ));

        $whole = new PivotSpec(
            table: $spec->table,
            measures: $measures,
            dimensions: $dimensions,
            filters: [],
            period: $spec->period,
            orderBy: null,
            orderDirection: 'desc',
            limit: 1000,
        );

        $mapped = $this->mapRows($this->fetch($this->compiler->compile($whole)), $whole);
        $key = static fn (array $row, array $dimensions): string => json_encode(array_map(static fn (string $d): mixed => $row[$d] ?? null, $dimensions));
        $index = [];

        foreach ($mapped['rows'] as $row) {
            $index[$key($row, $dimensions)] = $row;
        }

        $primary = $measures[0];
        $byRow = [];
        $selected = 0.0;

        foreach ($rows as $position => $row) {
            $denominator = $dimensions === [] ? ($mapped['totals'][$primary] ?? null) : ($index[$key($row, $dimensions)][$primary] ?? null);
            $selected += (float) ($row[$primary] ?? 0);

            // Доля строки в итоге самого отбора здесь только мешает: рядом с долей в общем итоге она читается второй долей.
            unset($rows[$position]['share_percent']);

            if ($denominator !== null && (float) $denominator != 0.0 && ($row[$primary] ?? null) !== null) {
                $rows[$position]['share_of_whole_percent'] = Metrics::share((float) $row[$primary], (float) $denominator);
                $byRow[] = array_intersect_key($row, array_flip($spec->dimensions)) + [
                    'selected' => $row[$primary],
                    'whole' => $denominator,
                    'share_of_whole_percent' => $rows[$position]['share_of_whole_percent'],
                ];
            }
        }

        // Доля по всему итогу сравнима с долями строк, только когда отбор не сужает сам разрез и показаны все строки.
        $narrowsDimension = array_intersect($spec->dimensions, array_map(static fn (AnalyticsFilter $filter): string => $filter->column, $spec->filters)) !== [];
        $total = (float) ($mapped['totals'][$primary] ?? 0);
        $network = $narrowsDimension || $spec->offset > 0 || count($rows) >= $spec->limit || $total == 0.0 ? null : Metrics::share($selected, $total);

        return ['rows' => $rows, 'whole' => $mapped['totals'], 'by_row' => $byRow, 'network' => $network];
    }

    /**
     * Есть ли разрез не по времени и отбор не только по нему: тогда доля берётся внутри каждой строки разреза.
     */
    private function sharesWithinRow(PivotSpec $spec): bool
    {
        $entities = array_diff($spec->dimensions, ['date', 'day', 'week', 'month', 'quarter', 'year']);

        return $entities !== [] && array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => ! in_array($filter->column, $spec->dimensions, true)) !== [];
    }

    /**
     * Место каждой выбранной строки среди всех значений разреза за тот же период.
     *
     * «На каком месте поставщик Азизи», «входит ли магазин в топ 5»: рейтинг по умолчанию обрезан пределом строк, и место
     * за его границей по показанным строкам не определить. Место = число значений разреза с показателем строго лучше + 1,
     * считается отдельным запросом по всему разрезу с теми же отборами, кроме отбора самого названного. Равные значения делят место.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, total: int, conclusion: string}|null
     */
    private function withPlaceInRanking(PivotSpec $spec, array $rows): ?array
    {
        if (count($spec->dimensions) !== 1 || $spec->measures === [] || $rows === [] || count($rows) > 10) {
            return null;
        }

        $dimension = $spec->dimensions[0];
        $measure = $spec->measures[0];

        $ranking = new PivotSpec(
            table: $spec->table,
            measures: [$measure],
            dimensions: [$dimension],
            filters: array_values(array_filter($spec->filters, static fn (AnalyticsFilter $filter): bool => $filter->column !== $dimension)),
            period: $spec->period,
            orderBy: null,
            orderDirection: 'desc',
            limit: 1_000_000,
        );

        $inner = $this->compiler->compile($ranking);
        $dimensionAlias = $this->compiler->dimensionAlias($dimension);
        $measureAlias = $this->compiler->measureAlias($measure);
        $better = $spec->orderDirection === 'asc' ? '<' : '>';

        $total = null;
        $parts = [];

        try {
            foreach ($rows as $position => $row) {
                $name = $row[$dimension] ?? null;

                if (! is_string($name) || $name === '' || ! is_numeric($row[$measure] ?? null)) {
                    continue;
                }

                $found = $this->fetch(sprintf(
                    'SELECT (SELECT count() FROM (%1$s)) AS total, count() AS better FROM (%1$s) WHERE %2$s %3$s (SELECT any(%2$s) FROM (%1$s) WHERE %4$s = %5$s)',
                    $inner,
                    $measureAlias,
                    $better,
                    $dimensionAlias,
                    SqlEscaper::literal($name),
                ));

                if (! isset($found[0]['total'], $found[0]['better'])) {
                    continue;
                }

                $total = (int) $found[0]['total'];
                $place = (int) $found[0]['better'] + 1;
                $rows[$position]['rank'] = $place;
                $parts[] = sprintf('«%s» — место %d из %d', $name, $place, $total);
            }
        } catch (\Throwable $e) {
            // Место в рейтинге — дополнение к ответу; без него ответ верен, но сбой не должен пропасть без следа.
            Log::warning('Pivot ranking position unavailable', [
                'reason' => $e instanceof DataSourceUnavailableException ? $e->reason() : 'unknown',
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($total === null || $parts === []) {
            return null;
        }

        $title = Measures::TITLES[$measure] ?? $measure;

        return [
            'rows' => $rows,
            'total' => $total,
            'conclusion' => 'Место в рейтинге по показателю «'.mb_strtolower($title).'» '.($spec->orderDirection === 'asc' ? '(от меньшего к большему)' : '(от большего к меньшему)').': '.implode('; ', $parts).'.',
        ];
    }

    /**
     * Вывод о доле выбранного в общем итоге — вместо вывода об итоге самого отбора.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{by_row: list<array<string, mixed>>, network: float|null}  $share
     */
    private function wholeShareConclusion(PivotSpec $spec, array $rows, array $share): string
    {
        $parts = [];
        $within = $this->sharesWithinRow($spec);
        $byLabel = [];

        foreach ($share['by_row'] as $item) {
            $byLabel[implode(' / ', array_map(static fn (string $d): string => (string) ($item[$d] ?? ''), $spec->dimensions))] = $item;
        }

        foreach ($rows as $row) {
            if (! isset($row['share_of_whole_percent'])) {
                continue;
            }

            $label = implode(' / ', array_map(static fn (string $d): string => (string) ($row[$d] ?? ''), $spec->dimensions));
            $part = ($label === '' ? 'за период' : $label).': '.str_replace('.', ',', (string) $row['share_of_whole_percent']).' %';

            if ($within && isset($byLabel[$label])) {
                $part .= sprintf(
                    ' (%s из %s)',
                    number_format((float) $byLabel[$label]['selected'], 2, ',', ' '),
                    number_format((float) $byLabel[$label]['whole'], 2, ',', ' '),
                );
            }

            $parts[] = $part;
        }

        if ($parts === []) {
            return 'Долю в общем итоге посчитать не удалось: общий итог за период равен нулю или не найден.';
        }

        if (! $within) {
            return 'Доля выбранного в общем итоге того же периода — '.implode('; ', $parts).'.';
        }

        return 'Доля выбранного во всех продажах каждой строки разреза (знаменатель — всё, что продано этой же строкой за период) — '
            .implode('; ', $parts).'.'
            .($share['network'] === null ? '' : ' По всему итогу эта доля — '.str_replace('.', ',', (string) $share['network']).' %.');
    }

    /**
     * Факты о пороге по значению: сколько строк разреза его прошли, сколько их всего и с каким средним сравнивали.
     *
     * @return array{matching: int, total: int, reference: float|null}|null null — порога по значению нет
     */
    private function thresholdFacts(PivotSpec $spec): ?array
    {
        $bounds = ['max_value', 'min_value', 'at_least', 'at_most', 'above_average'];
        $conditional = array_values(array_filter(
            $spec->materiality,
            static fn (array $threshold): bool => array_intersect_key($threshold, array_flip($bounds)) !== [],
        ));

        if ($conditional === [] || $spec->dimensions === []) {
            return null;
        }

        $reference = null;

        foreach ($conditional as $threshold) {
            if (empty($threshold['above_average'])) {
                continue;
            }

            $row = $this->fetch($this->compiler->averageReference($spec, $threshold['measure']))[0] ?? [];
            $value = $this->nullableFloat($row === [] ? null : array_values($row)[0]);
            $reference = $value === null ? null : Metrics::round($value, 2);
        }

        return [
            'matching' => (int) ($this->fetch($this->compiler->compileCount($spec))[0]['n'] ?? 0),
            'total' => (int) ($this->fetch($this->compiler->compileCount($spec, false))[0]['n'] ?? 0),
            'reference' => $reference,
        ];
    }

    private function rowsInSelection(PivotSpec $spec): ?int
    {
        if (count($spec->dimensions) !== 1) {
            return null;
        }

        $dimension = $spec->dimensions[0];

        if (! $this->schema->hasColumn($spec->table, $dimension)) {
            return null;
        }

        $sql = sprintf(
            'SELECT uniqExact(%s) AS n FROM %s WHERE %s',
            $dimension,
            $this->schema->qualifiedName($spec->table),
            $this->compiler->compileWhere($spec->table, $spec->period, $spec->filters),
        );

        $rows = $this->fetch($sql);

        return isset($rows[0]['n']) ? (int) $rows[0]['n'] : null;
    }

    /**
     * Итоги по всем показателям.
     *
     * Аддитивные складываются из уже полученных строк, неаддитивные
     * (проценты, средние, счётчики уникальных) запрашиваются отдельно
     * без группировки — иначе итог был бы арифметически неверным.
     *
     * Отдельный случай — оборванный на пределе отбор. Сумма показанных
     * строк тогда равна итогу верхушки списка, а не итогу выборки: на
     * вопрос «что там с напитками» приходило 7,7 млн вместо 19,3 — сумма
     * пятнадцати позиций, названная выручкой категории. Число выглядит
     * достоверным, происходит из данных и проверку происхождения проходит,
     * поэтому поймать такую ошибку в ответе нечем — считать итог обязан
     * сам инструмент, отдельным запросом без разрезов.
     *
     * @param  array<string, float|null>  $sums
     * @return array<string, float|null>
     */
    private function totals(PivotSpec $spec, array $sums, bool $truncated = false): array
    {
        $nonAdditive = array_values(array_filter(
            $spec->measures,
            fn (string $measure): bool => ! $this->isAdditive($spec->table, $measure),
        ));

        $totals = [];

        foreach ($spec->measures as $measure) {
            if ($this->isAdditive($spec->table, $measure)) {
                $totals[$measure] = $sums[$measure] === null ? null : Metrics::round($sums[$measure], 2);
            }
        }

        // При обрыве отбора пересчитываются и аддитивные показатели.
        $recount = $truncated ? $spec->measures : $nonAdditive;

        if ($recount === []) {
            return $totals;
        }

        $nonAdditive = $recount;

        // Отдельный запрос без разрезов: средний чек по всей выборке
        // не равен среднему из средних по строкам.
        $totalSpec = new PivotSpec(
            table: $spec->table,
            measures: $nonAdditive,
            dimensions: [],
            filters: $spec->filters,
            period: $spec->period,
            orderBy: null,
            orderDirection: $spec->orderDirection,
            limit: 1,
        );

        $rows = $this->fetch($this->compiler->compile($totalSpec));

        foreach ($nonAdditive as $measure) {
            $value = $this->nullableFloat(
                $rows[0][$this->compiler->measureAlias($measure)] ?? null,
            );

            // Деньги — до копеек. Четвёртый знак у рубля не значит ничего,
            // а в ответ попадал дословно: живой ответ про цены сыра сообщал
            // «средняя стоимость по всем позициям равна 504,7537 руб».
            // Аддитивные показатели округляются выше тем же правилом.
            $totals[$measure] = $value !== null && in_array($measure, Measures::MONEY, true)
                ? round($value, 2)
                : $value;
        }

        return $totals;
    }

    /**
     * Можно ли получить итог простым суммированием строк.
     *
     * Признак берётся из SQL-выражения показателя: sum() аддитивен,
     * uniqExact(), avg() и любое деление — нет. Решение о сложении по строкам разреза принимает
     * семантический слой (`SemanticLayer::isAdditive`): он же отвечает графикам и таблицам
     * (`Measures::isAdditive`), поэтому итог в ответе и итог на экране не расходятся (DATA-016).
     * Итог, который сложить нельзя, запрашивается отдельным запросом без разрезов (`totals()`).
     */
    private function isAdditive(string $table, string $measure): bool
    {
        $expression = $this->schema->measureExpression($table, $measure);

        if (str_contains($expression, '/') || str_contains($expression, 'uniq') || str_contains($expression, 'avg')) {
            return false;
        }

        return str_contains($expression, 'sum(') && $this->semanticLayer()->isAdditive($table, $measure);
    }

    private ?SemanticLayer $semanticLayer = null;

    private function semanticLayer(): SemanticLayer
    {
        return $this->semanticLayer ??= new SemanticLayer($this->schema);
    }

    /**
     * @return array<string, array{label: string, unit: string, additive: bool}>
     */
    private function describeMeasures(PivotSpec $spec): array
    {
        $described = [];

        foreach ($spec->measures as $measure) {
            $meta = $this->schema->measure($spec->table, $measure);

            $described[$measure] = [
                'label' => $meta['label'],
                'unit' => $meta['unit'],
                'additive' => $this->isAdditive($spec->table, $measure),
            ] + array_intersect_key($meta, ['price_basis' => true]);
        }

        return $described;
    }

    /**
     * Готовый вывод: какая строка главная и каков итог.
     *
     * Отбор по категориям — это восемнадцать строк, и на вопрос «как напитки
     * влияют на магазин» живая qwen3.5:9b брала первую строку перечня и
     * называла выручку алкоголя выручкой напитков. Число при этом честно
     * происходило из данных, и ни один рубеж подмену не ловил: неверна была
     * не величина, а то, к чему она отнесена.
     *
     * Поэтому главную строку называет приложение. Модели остаётся изложить
     * готовое утверждение, а не выбирать строку из таблицы — выбор строки
     * и есть то, чего она не делает надёжно.
     *
     * Показатель назван словом рядом с числом по той же причине: в живом
     * ответе доля выручки однажды стала «долей рынка», а сама выручка —
     * «прибылью».
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, float|null>  $totals
     */
    private function conclusion(PivotSpec $spec, array $rows, array $totals): string
    {
        if ($rows === [] && $spec->offset > 0) {
            return 'На этой странице больше нет строк.';
        }
        if ($rows === [] || $spec->measures === []) {
            return 'По заданным условиям данных нет.';
        }

        $measure = $spec->measures[0];
        $label = $this->schema->measure($spec->table, $measure)['label'];
        $unit = $this->schema->measure($spec->table, $measure)['unit'];
        $total = $totals[$measure] ?? null;

        $parts = [];

        if ($total !== null) {
            $parts[] = $this->totalSentence($spec, $measure, (float) $total);
        }

        if (($spec->dimensions === [] && in_array($spec->table, [AnalyticsSchema::TABLE_RECOUNTS, AnalyticsSchema::TABLE_INVENTORY_COUNTS], true))
            || in_array($spec->dimensions, [['week'], ['month'], ['day']], true)) {
            foreach (array_slice($spec->measures, 1) as $extra) {
                $definition = $this->schema->measure($spec->table, $extra);
                if (isset($totals[$extra])) {
                    $parts[] = sprintf('%s — %s %s.', $definition['label'], number_format((float) $totals[$extra], 2, ',', ' '), $definition['unit']);
                }
            }
        }

        // Все строки названы, когда их немного: предел плана (рейтинг без названного размера идёт с пределом 100) ни о чём
        // не говорит, важно, сколько строк вернулось. Двадцать магазинов в тексте только крайними значениями читались как
        // «остальных нет», а числа, видные на панели, в ответе не назывались.
        if (count($spec->dimensions) === 1 && count($rows) > 1 && ($spec->limit <= 10 || count($rows) <= 30)
            && $spec->orderBy === $measure && ! $this->daysDiffer($rows)) {
            foreach ($rows as $row) {
                if (isset($row[$measure], $row[$spec->dimensions[0]])) {
                    $parts[] = sprintf('«%s» — %s %s.', $row[$spec->dimensions[0]], number_format((float) $row[$measure], 2, ',', ' '), $unit);
                }
            }
        }

        if ($spec->dimensions === ['week'] && $spec->orderBy === 'week' && $spec->period !== null
            && (date('N', strtotime($spec->period['start'])) !== '1' || date('N', strtotime($spec->period['end'])) !== '7')) {
            return implode(' ', $parts);
        }

        if ($spec->dimensions !== []) {
            // Ряд, упорядоченный по самому разрезу (по неделям), краёв по величине в первой и последней строках не имеет:
            // «наименьшее значение» называло первую неделю, хотя её число было наибольшим.
            if (count($spec->dimensions) > 1 || $spec->offset > 0 || ($spec->orderBy !== $measure && count($rows) >= $spec->limit)) {
                return implode(' ', $parts);
            }
            foreach ($spec->filters as $filter) {
                if ($filter->column === $spec->dimensions[0] && $filter->operator === 'eq' && count($rows) === 1) {
                    return implode(' ', $parts);
                }
            }
            $byDimension = $spec->orderBy !== $measure;
            $ranked = $rows;

            if ($byDimension && ! $this->daysDiffer($rows)) {
                usort($ranked, static fn (array $a, array $b): int => ($b[$measure] ?? 0) <=> ($a[$measure] ?? 0));
            }

            $ascending = ! $byDimension && $spec->orderDirection === 'asc' && $spec->orderBy !== null;
            $leader = $ranked[0];
            $dimension = $spec->dimensions[0];
            $value = $leader[$measure] ?? null;

            // Строки сложены из разного числа дней — тогда фразы про
            // «наибольшее» и «противоположный край» не строятся вовсе.
            //
            // Оговорки рядом с ними оказалось мало: живой прогон показал,
            // что модель пересказывает первую фразу вывода и объявляет
            // худшим днём недели тот, которого в периоде было вдвое
            // меньше. Убрать нечего пересказывать — надёжнее, чем просить
            // не пересказывать. Итоги строк при этом никуда не делись,
            // они в самих строках.
            if ($this->daysDiffer($rows)) {
                $parts[] = $this->unequalDays($rows, $measure, $dimension, $unit);

                return implode(' ', array_filter($parts));
            }

            if ($value !== null && isset($leader[$dimension])) {
                // Первая строка — крайняя с того конца, с которого спросили.
                // При сортировке снизу назвать её «наибольшим значением»
                // значит утверждать обратное тому, что посчитано.
                $parts[] = sprintf(
                    '%s значение — «%s»: %s%s%s.',
                    $ascending ? 'Наименьшее' : 'Наибольшее',
                    (string) $leader[$dimension],
                    number_format((float) $value, 2, ',', ' '),
                    $unit === '' ? '' : ' '.$unit,
                    isset($leader['share_percent'])
                        ? sprintf(', это %s%% итога', $leader['share_percent'])
                        : '',
                );
            }

            $parts[] = $this->spread($spec, $ranked, $measure, $dimension, $unit, $ascending);
        }

        return implode(' ', array_filter($parts));
    }

    /**
     * Оговорка о строках, сложенных из разного числа дней.
     *
     * Разрез по дням недели собирает строки из РАЗНОГО числа дней: за
     * 1–13 августа суббот две, а пятница одна. Итог пятницы выходил
     * наименьшим просто поэтому, и ответ называл её худшим днём недели —
     * вывод, которого в данных нет.
     *
     * Оговорка стоит в conclusion, а не в указании модели, намеренно.
     * Указание было — «если число дней у строк разное, так и скажи», —
     * и живой прогон показал, что оно не соблюдается: модель пересказывает
     * conclusion и игнорирует наставления. Поэтому здесь считаются
     * и называются готовые числа в пересчёте на день: назвать их можно,
     * а вывести из них «худший день» уже нельзя.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function unequalDays(array $rows, string $measure, string $dimension, string $unit): string
    {
        $days = [];

        foreach ($rows as $row) {
            if (! isset($row['days_count'], $row[$measure], $row[$dimension])) {
                return '';
            }

            $days[] = (int) $row['days_count'];
        }

        if ($days === [] || min($days) === max($days) || min($days) <= 0) {
            return '';
        }

        $perDay = [];

        foreach ($rows as $row) {
            $count = (int) $row['days_count'];
            $perDay[(string) $row[$dimension]] = (float) $row[$measure] / $count;
        }

        arsort($perDay);
        $names = array_keys($perDay);
        $best = $names[0];
        $worst = $names[count($names) - 1];

        return sprintf(
            'Строки сложены из разного числа дней (от %d до %d), поэтому их итоги между собой '
                .'несопоставимы. В пересчёте на один день больше всего даёт «%s» (%s%s в день), '
                .'меньше всего — «%s» (%s%s в день).',
            min($days),
            max($days),
            $best,
            number_format($perDay[$best], 2, ',', ' '),
            $unit === '' ? '' : ' '.$unit,
            $worst,
            number_format($perDay[$worst], 2, ',', ' '),
            $unit === '' ? '' : ' '.$unit,
        );
    }

    /**
     * Есть ли в строках разное число дней.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function daysDiffer(array $rows): bool
    {
        $days = [];

        foreach ($rows as $row) {
            if (! isset($row['days_count'])) {
                return false;
            }

            $days[] = (int) $row['days_count'];
        }

        return $days !== [] && min($days) !== max($days);
    }

    /**
     * Второй край рейтинга и расстояние до первого — посчитанные здесь.
     *
     * Вопрос «сравни подразделения и объясни разрыв между лучшим и худшим»
     * требует вычитания. Модель его и делала: 3330,14 − 3268,15 и «разрыв
     * около 62 рублей». Рубеж проверки чисел такой ответ блокировал целиком —
     * числа 62 в результатах инструмента нет, а отличить арифметику над
     * своими же числами от выдумки рубеж не может и не должен.
     *
     * Правильный выход не в ослаблении рубежа, а в том, чтобы разность
     * посчитало приложение: тогда у числа есть источник. Вычитание — ровно
     * та работа, которую здесь делают вместо модели, как и выбор главной
     * строки этажом выше.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function spread(PivotSpec $spec, array $rows, string $measure, string $dimension, string $unit, bool $ascending): string
    {
        if (count($rows) < 2) {
            return '';
        }

        $first = $rows[0];
        $last = $rows[count($rows) - 1];

        if (! isset($first[$measure], $last[$measure], $first[$dimension], $last[$dimension])) {
            return '';
        }

        $high = (float) $first[$measure];
        $low = (float) $last[$measure];
        $gap = abs($high - $low);
        $base = min(abs($high), abs($low));

        // Перечень оборван — значит второй край не край выборки, а край
        // показанного. Назвать его «худшим» было бы утверждением о данных,
        // которых в ответе нет.
        $bounded = count($rows) >= $spec->limit;

        // Край называется по величине, а не по положению: «противоположный» при сортировке
        // снизу — это наибольшее значение, и модель читала его как «худший результат».
        $extreme = $ascending ? 'Наибольшее значение' : 'Наименьшее значение';

        return sprintf(
            '%s — «%s»: %s%s. Разрыв между крайними: %s%s%s.',
            $bounded ? $extreme.' в показанном перечне' : $extreme,
            (string) $last[$dimension],
            number_format($low, 2, ',', ' '),
            $unit === '' ? '' : ' '.$unit,
            number_format($gap, 2, ',', ' '),
            $unit === '' ? '' : ' '.$unit,
            $base > 0 ? sprintf(' (%s%%)', Metrics::round(100 * $gap / $base, 1)) : '',
        );
    }

    /**
     * Доля показанных строк в итоге всего отбора, процентов; null, если её нет смысла называть.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $totals
     */
    private function shownShare(PivotSpec $spec, array $rows, array $totals): ?float
    {
        if ($spec->dimensions === [] || $spec->measures === [] || count($rows) < 2) {
            return null;
        }

        $primary = $spec->measures[0];
        $whole = $totals[$primary] ?? null;

        if (! $this->isAdditive($spec->table, $primary) || $whole === null || (float) $whole <= 0.0) {
            return null;
        }

        $shown = 0.0;

        foreach ($rows as $row) {
            $shown += (float) ($row[$primary] ?? 0.0);
        }

        return round(100 * $shown / (float) $whole, 2);
    }

    /**
     * Указания модели — отдельно от текста, который она пересказывает.
     *
     * Раньше эти фразы стояли в conclusion вперемешку с фактами, и живой
     * ответ уехал пользователю вместе с ними: «Считался показатель
     * «Количество чеков» — им и называй его, другими показателями
     * не подменяй. Перечень оборван на пределе строк». Модель не различает,
     * что в присланном ей абзаце адресовано ей, а что читателю, — значит,
     * различать обязано приложение, и снимается это потом дословно тем же
     * текстом, который был отправлен.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function answerGuidance(PivotSpec $spec, array $rows, ?int $inSelection = null): string
    {
        if ($rows === [] || $spec->measures === []) {
            return '';
        }

        $parts = [];

        if ($spec->dimensions !== []) {
            $parts[] = 'Доля в строках — доля строки в итоге всего отбора, который задан в запросе (отбор без условий — доля в сети), а не доля рынка: '
                .'данных о рынке в системе нет. Не пиши, что доли считаны «не от всей сети», если отбора по сети не было.';
        }

        $labels = array_map(
            fn (string $measure): string => $this->schema->measure($spec->table, $measure)['label'],
            $spec->measures,
        );

        // Спросили о нескольких показателях сразу («цена и остаток») — называть надо каждый.
        // Указание про один показатель запрещало модели говорить об остальных, и цена пропадала.
        $parts[] = count($labels) === 1
            ? sprintf('Считался показатель «%s» — им и называй его, другими показателями не подменяй.', $labels[0])
            : sprintf(
                'Считались показатели: «%s». Ответь по каждому из них, названием из этого списка, и другими не подменяй.',
                implode('», «', $labels),
            );

        // Указание — здесь, а не в conclusion: conclusion модель
        // пересказывает читателю дословно, и наставление уехало бы
        // пользователю вместе с фактами.
        if ($this->daysDiffer($rows)) {
            $parts[] = 'Сравнивай строки по величине в пересчёте на день, названной в выводе. '
                .'Итог строки с меньшим числом дней худшим значением не объявляй.';
        }

        if ($spec->offset > 0) {
            $parts[] = sprintf('Пропущено строк в начале списка — %d. Итог относится ко всей выборке.', $spec->offset);
        } elseif (count($rows) >= $spec->limit) {
            $parts[] = 'Перечень оборван на пределе строк, но итог посчитан по всей выборке.';

            // Число строк перечня — не число позиций отбора. Пока второго
            // числа не было, модель называла итогом первое.
            $parts[] = $inSelection !== null && $inSelection > count($rows)
                ? sprintf(
                    'Показано строк: %d, а всего позиций в отборе: %d — если называешь их число, '
                    .'называй второе, число показанных строк итогом не является.',
                    count($rows),
                    $inSelection,
                )
                : 'Сколько всего позиций в отборе — неизвестно; числа показанных строк как итога не называй.';
        }

        return implode(' ', $parts);
    }

    private function summarize(PivotSpec $spec, int $rowCount): string
    {
        if ($rowCount === 0) {
            return 'По заданным условиям данных нет. Это достоверный результат: '
                .'сообщи пользователю, что записей не найдено, и не подставляй приблизительные цифры.';
        }

        return sprintf(
            'Получено строк: %d. Показатели: %s. Разрезы: %s.',
            $rowCount,
            implode(', ', $spec->measures),
            $spec->dimensions === [] ? 'без разрезов (общий итог)' : implode(', ', $spec->dimensions),
        );
    }

    /**
     * Ответ на пустой отбор по порогу значения: данные есть, под признак не попала ни одна строка.
     *
     * Называется ближайшее к порогу значение (наименьшее, если порог сверху) — иначе «убыточных
     * нет» выглядит голословно, — и проверяется более мелкий уровень: у товара в целом убытка
     * может не быть, а в паре «товар × магазин» он бывает. Оба уровня называются в одном выводе.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function nothingBelowThreshold(PivotSpec $spec, array $arguments, PeriodResolver $periods): ?string
    {
        $bound = null;

        foreach ($spec->materiality as $threshold) {
            if (isset($threshold['max_value'])) {
                $bound = $threshold;

                break;
            }
        }

        if ($bound === null || $spec->dimensions === []) {
            return null;
        }

        $measure = $bound['measure'];
        $title = $this->describeMeasures($spec)[$measure]['label'] ?? $measure;
        $dimension = $spec->dimensions[0];
        $dimensionTitle = ['product_name' => 'товарам', 'warehouse' => 'магазинам', 'category' => 'категориям', 'sku' => 'артикулам'][$dimension] ?? $dimension;
        $dimensionTitleOf = ['product_name' => 'товар', 'category' => 'категория', 'sku' => 'артикул'][$dimension] ?? $dimension;

        $nearestArguments = $arguments;
        unset($nearestArguments['materiality']);
        $nearestArguments['limit'] = 1;
        $nearestArguments['order_by'] = $measure;
        $nearestArguments['order_direction'] = 'asc';

        $nearest = $this->mapRows(
            $this->fetch($this->compiler->compile(PivotSpec::fromArray($nearestArguments, $this->schema, $periods))),
            PivotSpec::fromArray($nearestArguments, $this->schema, $periods),
        )['rows'][0] ?? null;

        $text = sprintf(
            'Данные за период есть, но строк с показателем «%s» ниже нуля по %s нет — это достоверный результат, '
                .'а не отсутствие данных.',
            $title,
            $dimensionTitle,
        );

        if ($nearest !== null) {
            $text .= sprintf(
                ' Ближе всего к нулю — «%s»: %s.',
                (string) ($nearest[$dimension] ?? ''),
                number_format((float) ($nearest[$measure] ?? 0), 2, ',', ' '),
            );
        }

        if (count($spec->dimensions) === 1 && $dimension !== 'warehouse'
            && $spec->table === AnalyticsSchema::TABLE_SALES
            && $this->isAdditive($spec->table, $measure)) {
            $finerArguments = $arguments;
            $finerArguments['dimensions'] = [$dimension, 'warehouse'];
            $finerArguments['limit'] = 5;
            $finerSpec = PivotSpec::fromArray($finerArguments, $this->schema, $periods);
            $finer = $this->mapRows($this->fetch($this->compiler->compile($finerSpec)), $finerSpec)['rows'];

            if ($finer !== []) {
                $count = $this->fetch(sprintf(
                    'SELECT count() AS n, sum(v) AS total FROM (SELECT %s AS v FROM %s WHERE %s GROUP BY %s, warehouse HAVING v < 0)',
                    $this->schema->measureExpression($spec->table, $measure),
                    $this->schema->qualifiedName($spec->table),
                    $this->compiler->compileWhere($spec->table, $spec->period, $spec->filters),
                    $dimension,
                ))[0] ?? [];

                $worst = $finer[0];
                $text .= sprintf(
                    ' На более мелком уровне (%s × магазин) такие строки есть: %d на сумму %s; самая большая — «%s» в «%s»: %s. '
                        .'Скажи оба уровня: в целом по %s убытка нет, но в отдельных магазинах он бывает.',
                    $dimensionTitleOf,
                    (int) ($count['n'] ?? count($finer)),
                    number_format((float) ($count['total'] ?? 0), 2, ',', ' '),
                    (string) ($worst[$dimension] ?? ''),
                    (string) ($worst['warehouse'] ?? ''),
                    number_format((float) ($worst[$measure] ?? 0), 2, ',', ' '),
                    $dimensionTitle,
                );
            }
        }

        return $text;
    }

    private function totalSentence(PivotSpec $spec, string $measure, float $total): string
    {
        $definition = $this->schema->measure($spec->table, $measure);
        $label = $definition['label'];
        $unit = $definition['unit'] ?? '';
        $primary = $measure === $spec->measures[0];
        $translated = $spec->dimensions === [] && app()->getLocale() !== 'ru';
        $count = str_ends_with($measure, '_count') && ($translated || ! $primary);
        if ($translated && $count && rtrim($unit, '.') === 'шт') {
            $unit = '';
        }
        $template = match (true) {
            $translated => '%s — %s%s.',
            $primary => 'Итог по показателю «%s»: %s%s.',
            default => '%s за весь период — %s%s.',
        };

        return sprintf($template, $translated ? __($label) : $label, number_format($total, $count ? 0 : 2, ',', ' '), $unit === '' ? '' : ' '.$unit);
    }

    /** @param array<string,mixed> $arguments
     * @return array<string,mixed> */
    private function executeScoped(array $arguments): array
    {
        if (! isset($arguments['catalog_request'])) {
            return $this->executePivot($arguments);
        }

        return $this->guarded(function () use ($arguments): array {
            $request = $arguments['catalog_request'];
            $name = $request['name'] ?? null;
            $table = $arguments['table'] ?? 'sales';
            $product = ($request['kind'] ?? '') === 'product';
            if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 90 || ! is_string($table)
                || ! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, $product ? 'product_name' : 'category')) {
                return $this->error('Уточните название отдела или категории.', 'invalid_arguments');
            }
            if ($product) {
                return $this->namedProduct($arguments, $table, $name);
            }
            $department = ($request['kind'] ?? null) === 'department';
            $resolver = new FilterValueResolver($this->clickHouse, $this->schema);
            $categories = $resolver->categoriesFor($table);
            $map = [];
            if ($department) {
                $sql = sprintf("SELECT DISTINCT department, category FROM %s.departments WHERE department != '' AND category != ''%s ORDER BY department, category",
                    config('services.clickhouse.database', 'analytics'), CategoryScope::andCondition('category'));
                foreach ($this->fetch($sql) as $row) {
                    $map[$row['department']][] = $row['category'];
                }
            }
            $match = CatalogMatcher::match($name, array_keys($map), false);
            if ($match['type'] === 'missing') {
                $match = CatalogMatcher::match($name, $categories);
                if ($match['type'] === 'missing') {
                    $categories = $resolver->categoriesFor($table, true);
                    $match = CatalogMatcher::match($name, $categories);
                }
                if (! $department && $match['type'] !== 'exact' && $table !== AnalyticsSchema::TABLE_NOMENCLATURE) {
                    $catalog = $resolver->categoriesFor(AnalyticsSchema::TABLE_NOMENCLATURE);
                    $official = CatalogMatcher::match($name, $catalog, false);
                    if ($official['type'] === 'exact') {
                        $categories = $resolver->categoriesFor($table, true);
                        if (! in_array($official['names'][0], $categories, true)) {
                            $message = 'Категория «'.$official['names'][0].'» есть в номенклатуре. В выбранном источнике по ней нет доступных строк за всю историю.';

                            return $this->success(['table' => $table, 'catalog_answer' => true, 'status' => 'no_data',
                                'rows' => [], 'row_count' => 0, 'conclusion' => $message], $message);
                        }
                        $match = $official;
                    }
                }
                $selected = $match['names'];
                $source = 'category';
            } else {
                $selected = array_values(array_intersect($map[$match['names'][0]], $categories));
                $source = 'department';
            }
            if ($match['type'] === 'missing' && AccessScope::active()->isRestricted()) {
                return $this->error('Не удалось подтвердить название в пределах вашего доступа. Проверьте название и доступ к данным.', 'category_scope');
            }
            if (! $department && $match['type'] === 'family' && count($selected) > 1) {
                $match['type'] = 'ambiguous';
            }
            if ($match['type'] === 'ambiguous' || $selected === []) {
                $reason = match (true) {
                    $match['type'] === 'ambiguous' => 'Подходит несколько названий. Какое выбрать — '.implode(', ', array_slice($match['names'], 0, 6)).'?',
                    $source === 'department' => 'Для отдела не удалось подтвердить категории в доступных данных. Уточните категорию товара.',
                    default => 'Не удалось однозначно сопоставить «'.$name.'» с доступными отделами и категориями. Уточните название или укажите пример товара.',
                };

                return $this->success(['catalog_answer' => true, 'status' => 'needs_clarification', 'conclusion' => $reason], $reason);
            }

            $alreadyFiltered = count($selected) === 1 && in_array(['column' => 'category', 'operator' => 'eq', 'value' => $selected[0]], $arguments['filters'] ?? [], true);
            if (! $alreadyFiltered) {
                $arguments['filters'][] = ['column' => 'category', 'operator' => 'in', 'value' => $selected];
            }
            $result = $this->executePivot($arguments);
            if (! ($result['success'] ?? false) || ! isset($result['data']['conclusion']) || ! empty($result['data']['filter_value_not_found'])) {
                return $result;
            }
            $scope = match (true) {
                $source === 'department' => 'Отдел «'.$match['names'][0].'» по справочнику.',
                $department => 'Состав отдела «'.$name.'» не подтверждён. Использованы близкие по смыслу категории.',
                $match['type'] === 'family' => 'По запросу «'.$name.'» найдены близкие категории. Расчёт охватывает только их.',
                $match['type'] === 'variant' => 'Запрос «'.$name.'» сопоставлен с названием в справочнике.',
                default => '',
            };
            $list = implode(', ', array_map(static fn (string $item): string => '«'.$item.'»', array_slice($selected, 0, 5)));
            $note = trim($scope.' '.(count($selected) === 1 ? 'Категория' : 'Категории').' в расчёте — '.$list
                .(count($selected) > 5 ? ' и ещё '.(count($selected) - 5) : '').'.');
            $result['data']['catalog_answer'] = true;
            if (($match['type'] === 'family' || ($department && $source !== 'department')) && ! empty($result['data']['rows'])) {
                $result['data']['status'] = 'partial';
            }
            $result['data']['catalog_selection'] = ['requested' => $name, 'source' => $source, 'categories' => $selected,
                'count' => count($selected), 'remaining' => max(0, count($selected) - 5)];
            $result['data']['conclusion'] = $note."\n\n".$result['data']['conclusion'];

            return $result;
        });
    }

    /**
     * @param  array<string,bool>  $options
     * @param  array<string,mixed>|null  $requested
     * @return array<string,mixed>
     */
    private function productRanking(PivotSpec $spec, array $options, ?array $requested): array
    {
        $primary = $spec->measures[0];
        if ($spec->table !== 'sales' || $spec->dimensions !== ['sku'] || $spec->period === null
            || ! in_array($primary, ['orders_count', 'margin', 'revenue'], true)
            || array_diff($spec->measures, ['orders_count', 'revenue', 'margin']) !== []
            || array_diff(['orders_count', 'revenue'], $spec->measures) !== [] || $spec->materiality !== []) {
            return $this->error('Уточните показатель и группировку рейтинга.', 'invalid_arguments');
        }

        $direction = $spec->orderDirection === 'asc' ? 'ASC' : 'DESC';
        $limit = $spec->limit;
        $columns = implode(', ', array_map(fn (string $key): string => $this->schema->measureExpression('sales', $key).' AS m_'.$key, $spec->measures));
        $table = $this->schema->qualifiedName('sales');
        $where = $this->compiler->compileWhere('sales', $spec->period, $spec->filters);
        $other = ! empty($options['both']) ? " OR place > population - toInt64($limit)" : '';
        $cap = $limit * ($other === '' ? 1 : 2);
        $sql = "SELECT * FROM (
                    SELECT *, row_number() OVER (ORDER BY m_$primary $direction, sku, item_name) AS place,
                        toInt64(count() OVER ()) AS population, count() OVER (PARTITION BY m_$primary) AS tied
                    FROM (
                        SELECT sku, argMax(product_name, tuple(date, product_name)) AS item_name, $columns
                        FROM $table WHERE $where GROUP BY sku, if(sku = '', product_name, '')
                    )
                ) WHERE place <= $limit$other ORDER BY place LIMIT $cap";
        $result = $this->fetch($sql);
        if ($result === []) {
            return $this->diagnoseEmptySelection($spec);
        }
        $quality = $this->withDataChecks(['row_count' => count($result)], $spec, false);
        $warnings = array_filter($quality['data_checks'] ?? [], static fn (array $check): bool => $check['status'] !== DataChecks::PASS);
        $total = (int) $result[0]['population'];
        $format = static fn (float $n): string => number_format($n, 2, ',', ' ').Currency::suffix();
        $rows = [];
        $lines = [];
        $both = $other !== '';
        $low = null;
        $extreme = $result[array_key_last($result)];
        if ($both && count($result) > $limit) {
            $result = [...array_slice($result, 0, $limit), ...array_reverse(array_slice($result, $limit))];
        }
        foreach ($result as $item) {
            $position = (int) $item['place'];
            $tail = $position > $limit;
            if ($position === 1 || ($tail && $low === null)) {
                $lines[] = $tail === ($direction === 'DESC') ? '**Нижняя часть рейтинга**' : '**Лидеры**';
            }
            $label = trim((string) $item['item_name']) ?: 'Без названия';
            if ((string) $item['sku'] !== '') {
                $label .= ' ('.$item['sku'].')';
            }
            $row = ['product_name' => $label, 'sku' => (string) $item['sku']];
            foreach ($spec->measures as $key) {
                $row[$key] = $key === 'orders_count' ? (int) $item['m_'.$key] : Metrics::round((float) $item['m_'.$key], 2);
            }
            $rows[] = $row;
            if ($low === null && ($tail || $direction === 'ASC')) {
                $low = $row;
            }
            $lines[] = '• '.$label.' — чеков '.number_format($row['orders_count'], 0, ',', ' ').', выручка '.$format($row['revenue'])
                .(isset($row['margin']) ? ', маржа '.$format($row['margin']) : '').'.';
        }
        $criterion = match ($primary) {
            'revenue' => 'по выручке',
            'margin' => 'по марже',
            default => 'по частоте покупок (числу разных чеков с товаром)',
        };
        $text = "Сравнение $criterion. Товаров с продажами за период — $total. При равенстве показателя порядок определяется артикулом и названием.";
        $text .= "\n\n".implode("\n", $lines);
        $gap = Metrics::round(abs((float) $result[0]['m_'.$primary] - (float) $extreme['m_'.$primary]), 2);
        if ($both && $total > 1) {
            $text .= "\n\nРазница между крайними позициями — ".($primary === 'orders_count' ? number_format($gap, 0, ',', ' ').' чеков' : $format($gap)).'.';
        }
        $ties = (int) $extreme['tied'];
        if ($ties > 1) {
            $text .= " Число товаров с тем же значением, что у нижней границы выборки, — $ties.";
        }
        if ($warnings !== []) {
            $notices = array_map(static fn (array $check): string => ! empty($check['facts']['unverified'])
                ? 'Источник не ответил при проверке качества данных.'
                : $check['detail'], $warnings);
            $text = 'Рейтинг предварительный. '.implode(' ', $notices)."\n\n".$text;
            if (! empty($options['advice'])) {
                $text .= "\n\nДо проверки исходных данных использовать этот рейтинг для изменения цен или ассортимента нельзя.";
            }
        } elseif (! empty($options['advice'])) {
            $text .= "\n\n**Что проверить**\n";
            if ($low !== null && $gap > 0) {
                $text .= 'Для «'.$low['product_name'].'» проверьте наличие на полке и дни поставок. Если товар был доступен, сравните цену и выкладку с лидером в той же категории. Протестируйте изменение выкладки в сопоставимых магазинах и сравните число чеков и выручку за равные периоды.';
            } else {
                $text .= 'Проверьте наличие и выкладку перед изменением цены. Для проверки эффекта сравните число чеков и выручку за равные периоды.';
            }
            $text .= ' По одним продажам нельзя установить причину слабого спроса. Товары без продаж в этот рейтинг не входят.';
        }

        $data = ['table' => 'sales', 'dimensions' => ['product_name', 'sku'], 'label_column' => 'product_name', 'measures' => $this->describeMeasures($spec),
            'rows' => $rows, 'row_count' => count($rows), 'rows_in_selection' => $total, 'truncated' => $total > count($rows),
            'order_by' => $primary, 'order_direction' => $spec->orderDirection, 'catalog_answer' => true, 'difference' => $gap,
            'tied_count' => $ties, 'conclusion' => $text] + $quality + $this->sourceMeta($spec->period);
        if ($warnings !== []) {
            $data['status'] = 'partial';
            $data['conclusion_is_fact'] = false;
        }
        if ($requested !== null && ($requested['start'] !== $spec->period['start'] || $requested['end'] !== $spec->period['end'])) {
            $data['requested_period'] = $requested;
            $data['period_warning'] = 'Период загружен частично. Рейтинг рассчитан за доступные даты.';
        }

        return $this->success($data, 'Сравнение товаров с продажами');
    }

    /**
     * @param  array<string,mixed>  $arguments
     * @return array<string,mixed>
     */
    private function namedProduct(array $arguments, string $table, string $name): array
    {
        $from = $this->schema->qualifiedName($table);
        $scope = AccessScope::andCondition($table);
        $literal = SqlEscaper::literal(str_replace('ё', 'е', mb_strtolower(trim($name))));
        $normalized = "replaceAll(lowerUTF8(trim(product_name)), 'ё', 'е')";
        $rows = $this->fetch("SELECT DISTINCT product_name AS value FROM $from WHERE $normalized = $literal$scope ORDER BY value LIMIT 32");
        $exact = $rows !== [];
        if (! $exact && mb_strlen($name) >= 6) {
            $rows = $this->fetch("SELECT DISTINCT product_name AS value FROM $from WHERE abs(toInt64(lengthUTF8(product_name)) - toInt64(lengthUTF8($literal))) <= 1$scope
                AND editDistanceUTF8($normalized, $literal) <= 2 ORDER BY value LIMIT 32");
        }
        $candidates = array_column($rows, 'value');
        $chosen = $exact ? $candidates : array_values(array_filter($candidates, static function (string $candidate) use ($name): bool {
            return CatalogMatcher::spellingVariant($name, $candidate);
        }));
        if ((! $exact && count($chosen) !== 1) || count($rows) >= 32) {
            $message = $candidates === []
                ? 'Не удалось подтвердить полное название товара «'.$name.'». Уточните артикул или название с упаковкой.'
                : 'Нужен точный товар. Какой артикул или вариант упаковки выбрать? Близкие названия — '.implode(', ', array_slice($candidates, 0, 4)).'.';

            return $this->success(['catalog_answer' => true, 'status' => 'needs_clarification', 'conclusion' => $message], $message);
        }
        $arguments['filters'][] = ['column' => 'product_name', 'operator' => 'in', 'value' => $chosen];
        $result = $this->executePivot($arguments);
        if (($result['success'] ?? false) && isset($result['data']['conclusion'])) {
            $result['data']['catalog_answer'] = true;
            $result['data']['catalog_selection'] = ['source' => 'product', 'requested' => $name, 'products' => $chosen];
            $note = $exact ? 'Товар по справочнику' : 'Исправлено написание «'.$name.'». Найден товар';
            $result['data']['conclusion'] = $note.' — «'.implode('», «', $chosen).'».'."\n\n".$result['data']['conclusion'];
        }

        return $result;
    }
}
