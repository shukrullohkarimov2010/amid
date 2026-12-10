<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\Analytics\PivotSpec;
use App\DTO\ToolCallDefinition;
use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Agent\ProductGroups;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\CategoryScope;
use App\Support\Currency;
use App\Support\Measures;
use App\Support\ProductPackage;
use DateTimeImmutable;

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
                        'enum' => [
                            AnalyticsSchema::TABLE_SALES,
                            AnalyticsSchema::TABLE_STOCK,
                            AnalyticsSchema::TABLE_NOMENCLATURE,
                            AnalyticsSchema::TABLE_ORDERS,
                        ],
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
                        'description' => 'Условия отбора.',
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
                    'order_by_share' => [
                        'type' => 'boolean',
                        'description' => 'Вместе с share_of_whole: упорядочить строки по этой доле (order_direction задаёт направление).',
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

    public function execute(array $arguments, ?User $user = null): array
    {
        $scope = CategoryScope::forUser($user);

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
        $result = CategoryScope::run($scope, fn (): array => $this->executeScoped($arguments));

        return $scope === null ? $result : $this->withScopeNotice($result, $scope);
    }

    /**
     * Приписать к ответу границы данных: ответ обязан сказать, что видит только закреплённые категории.
     *
     * @param  array<string, mixed>  $result
     * @param  list<string>  $scope
     * @return array<string, mixed>
     */
    private function withScopeNotice(array $result, array $scope): array
    {
        if (($result['success'] ?? false) !== true || ! is_array($result['data'] ?? null)) {
            return $result;
        }

        $guidance = 'Данные ограничены категориями, закреплёнными за пользователем: «'.implode('», «', $scope).'». Скажи об этом в ответе.';

        if (($result['data']['rows'] ?? null) === [] && empty($result['data']['filter_value_not_found'])) {
            $guidance .= ' Строк нет: скажи, что среди закреплённых категорий таких данных нет. Не называй это нулевыми продажами вообще — '
                .'по остальным категориям данные пользователю не доступны.';
        }

        $result['data']['category_scope'] = $scope;
        $result['data']['answer_guidance'] = trim(((string) ($result['data']['answer_guidance'] ?? '')).' '.$guidance);

        return $result;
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

            if (isset($arguments['limit']) && (int) $arguments['limit'] < $expandedTo) {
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
    private function executeScoped(array $arguments): array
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

            $arguments = $this->withBreakdownOfExpandedNames($filterCheck['arguments'], $filterCheck['expanded'] ?? []);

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

            [$spec, $rows, $unpriced] = $this->fetchPricedFirst($spec, $arguments, $periods);
            $result = $this->mapRows($rows, $spec);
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

            $truncated = count($result['rows']) >= $spec->limit;
            $thresholdFacts = $this->thresholdFacts($spec);

            // Позиций в отборе при пороге — те, что прошли порог, а не все значения разреза.
            $inSelection = $thresholdFacts !== null
                ? $thresholdFacts['matching']
                : ($truncated ? $this->rowsInSelection($spec) : count($result['rows']));

            // Отбор по признаку («убыточные», «с отрицательной маржой») вернул пустоту: данные есть,
            // а строк под признак нет. «Данных нет» читалось как отсутствие данных.
            $nothingBelow = $result['rows'] === [] ? $this->nothingBelowThreshold($spec, $arguments, $periods) : null;

            $payload = [
                'table' => $spec->table,
                'measures' => $this->describeMeasures($spec),
                'dimensions' => $spec->dimensions,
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
                    $sum = $this->nullableFloat($this->fetch($this->compiler->compileMatchingTotal($spec, $measure))[0]['s'] ?? null);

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

            return $this->withFilterNotes(
                $this->success($payload, $nothingBelow !== null ? 'Строк под признак нет' : $this->summarize($spec, count($result['rows']))),
                $filterCheck,
            );
        });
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
            'SELECT uniqExact(sku) AS goods FROM %1$s WHERE date > (SELECT max(date) FROM %1$s) - 30%2$s%3$s '
            .'AND sku NOT IN (SELECT sku FROM %4$s WHERE 1%2$s%3$s)',
            $sales,
            $inStores,
            CategoryScope::andCondition('category'),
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

        return [$spec, $this->fetch($this->compiler->compile($spec)), false];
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
            'SELECT uniqExact(sku) AS stocked FROM %s WHERE %s AND sku IN (SELECT sku FROM %s WHERE quantity > 0)',
            $this->schema->qualifiedName($spec->table),
            $this->compiler->compileWhere($spec->table, $spec->period, $spec->filters),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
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
        } elseif (! empty($arguments['list_measures']) && $spec->dimensions !== [] && $payload['rows'] !== []) {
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

            $payload['answer_appendix'] = implode("\n", ['*По строкам:*', ...$lines])
                .(count($payload['rows']) > 31 ? "\nи ещё ".(count($payload['rows']) - 31) : '');
            $payload['appendix_lists_products'] = true;

            if ($spec->table === AnalyticsSchema::TABLE_WRITEOFFS && $spec->dimensions === ['operation']) {
                $payload['answer_appendix'] .= "\nПричина в самих документах списания почти не заполнена: это разбивка по виду операции.";
            }
        }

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
    private function mapRows(array $rows, PivotSpec $spec): array
    {
        $mapped = [];
        $sums = array_fill_keys($spec->measures, 0.0);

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
                $value = $this->nullableFloat($row[$this->compiler->measureAlias($measure)] ?? null);
                $entry[$measure] = $value;
                $sums[$measure] += $value ?? 0.0;
            }

            $mapped[] = $entry;
        }

        // Отбор мог оборваться на пределе строк. Тогда сумма показанных
        // строк итогом не является, и выдавать её за итог нельзя.
        $truncated = count($rows) >= $spec->limit;
        $totals = $this->totals($spec, $sums, $truncated);

        // Доля строки в итоге — то, ради чего в отчётах смотрят на проценты.
        // Считается только для аддитивных показателей и только когда есть
        // разрезы: без них строка и есть итог.
        if ($spec->dimensions !== [] && $spec->measures !== []) {
            $primary = $spec->measures[0];

            if ($this->isAdditive($spec->table, $primary) && ($totals[$primary] ?? null) !== null) {
                foreach ($mapped as $index => $entry) {
                    $mapped[$index]['share_percent'] = Metrics::share(
                        (float) ($entry[$primary] ?? 0.0),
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
        $network = $narrowsDimension || count($rows) >= $spec->limit || $total == 0.0 ? null : Metrics::share($selected, $total);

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
        } catch (\Throwable) {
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
     * @param  array<string, float>  $sums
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
                $totals[$measure] = Metrics::round($sums[$measure], 2);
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
     * uniqExact(), avg() и любое деление — нет.
     */
    private function isAdditive(string $table, string $measure): bool
    {
        $expression = $this->schema->measureExpression($table, $measure);

        if (str_contains($expression, '/') || str_contains($expression, 'uniq') || str_contains($expression, 'avg')) {
            return false;
        }

        return str_contains($expression, 'sum(');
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
            ];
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
        if ($rows === [] || $spec->measures === []) {
            return 'По заданным условиям данных нет.';
        }

        $measure = $spec->measures[0];
        $label = $this->schema->measure($spec->table, $measure)['label'];
        $unit = $this->schema->measure($spec->table, $measure)['unit'];
        $total = $totals[$measure] ?? null;

        $parts = [];

        if ($total !== null) {
            $parts[] = sprintf(
                'Итог по показателю «%s»: %s%s.',
                $label,
                number_format((float) $total, 2, ',', ' '),
                $unit === '' ? '' : ' '.$unit,
            );
        }

        if ($spec->dimensions !== []) {
            // Ряд, упорядоченный по самому разрезу (по неделям), краёв по величине в первой и последней строках не имеет:
            // «наименьшее значение» называло первую неделю, хотя её число было наибольшим.
            $byDimension = $spec->orderBy !== null && in_array($spec->orderBy, $spec->dimensions, true);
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

        if (count($rows) >= $spec->limit) {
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
}
