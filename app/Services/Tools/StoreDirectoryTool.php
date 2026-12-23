<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\CostRule;
use App\Services\Analytics\SqlEscaper;
use App\Support\DistributionCenterName;
use App\Support\PlaceMatcher;

/**
 * Справочник магазинов и отделов: площадь, город, формат, дата открытия — и то,
 * что из них следует вместе с продажами.
 *
 * Справочник приходит из обменной базы 1С вместе с продажами и до сих пор
 * лежал в витрине без дела: «сколько у нас магазинов» отвечалось числом
 * различных названий складов (42), в которое входили два распределительных
 * центра, а площади, города и форматы не мог назвать никто.
 *
 * Считает приложение, а не модель. Справочник мал (десятки строк), поэтому
 * отбор, группировка и порядок выполняются здесь, а в витрину уходят два
 * простых запроса: справочник целиком и продажи по складам за период.
 * Это же снимает вопрос о соединении таблиц: название склада в продажах
 * совпадает с названием магазина в справочнике, и всё, что не совпало,
 * называется в ответе, а не пропадает молча.
 *
 * Город и формат берутся из текста вопроса, а не из аргументов модели:
 * падежи («в Москве», «в гипермаркетах») разбираются здесь по настоящему
 * списку городов, и выдуманного города не бывает.
 */
final class StoreDirectoryTool extends AnalyticsBaseTool
{
    private const ACTIONS = ['list', 'performance', 'departments'];

    private const KINDS = ['stores', 'distribution_centers', 'all'];

    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 100;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'store_directory',
            description: 'Справочник магазинов и отделов 1С: сколько магазинов, их города, форматы '
                .'(гипермаркет, супермаркет, экспресс, распределительный центр), площадь, дата открытия, '
                .'самый большой, самый старый; продажи магазинов в расчёте на квадратный метр '
                .'(action=performance) и список отделов (action=departments). Вызывай на вопросы «сколько '
                .'у нас магазинов», «магазины в Казани», «какая площадь у гипермаркетов», «какой магазин '
                .'самый большой», «когда открыт магазин», «выручка на квадратный метр». Город и формат '
                .'бери из вопроса и передай его целиком в question — инструмент разберёт падежи сам. '
                .'Распределительные центры в число магазинов не входят: инструмент называет их отдельно.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'list — перечень и итоги по справочнику; performance — продажи '
                            .'магазинов с пересчётом на площадь; departments — справочник отделов.',
                        'enum' => self::ACTIONS,
                    ],
                    'question' => [
                        'type' => 'string',
                        'description' => 'Вопрос пользователя дословно: из него берутся город и формат.',
                    ],
                    'kind' => [
                        'type' => 'string',
                        'description' => 'Что считать: stores — магазины (по умолчанию), '
                            .'distribution_centers — распределительные центры, all — всё вместе.',
                        'enum' => self::KINDS,
                    ],
                    'group_by' => [
                        'type' => 'string',
                        'description' => 'Для performance: store (по умолчанию), city или format.',
                        'enum' => ['store', 'city', 'format'],
                    ],
                    'order_by' => [
                        'type' => 'string',
                        'description' => 'list: area, opened, name. performance: revenue, revenue_per_m2, margin.',
                        'enum' => ['area', 'opened', 'name', 'revenue', 'revenue_per_m2', 'margin'],
                    ],
                    'order_direction' => [
                        'type' => 'string',
                        'description' => 'desc — от большего (по умолчанию), asc — от меньшего. Для «самый '
                            .'маленький», «самый старый», «худший» передай asc.',
                        'enum' => ['asc', 'desc'],
                    ],
                    'opened_from' => [
                        'type' => 'string',
                        'description' => 'Необязательно. Открыты не раньше этой даты, ГГГГ-ММ-ДД, включительно '
                            .'(«открытые с 2020 года» — 2020-01-01). Точки без даты открытия в такую выборку не попадают.',
                    ],
                    'opened_to' => [
                        'type' => 'string',
                        'description' => 'Необязательно. Открыты не позже этой даты, ГГГГ-ММ-ДД, включительно '
                            .'(«открытые до 2015 года» — 2014-12-31). Точки без даты открытия в такую выборку не попадают.',
                    ],
                    'period' => ['type' => 'string', 'description' => 'Для performance. По умолчанию last_30_days.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько строк показать (по умолчанию '.self::DEFAULT_LIMIT.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_LIMIT,
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments, $user): array {
            $action = in_array($arguments['action'] ?? null, self::ACTIONS, true) ? $arguments['action'] : 'list';

            return match ($action) {
                'departments' => $this->departments(),
                'performance' => $this->performance($arguments, $user),
                default => $this->directory($arguments, $user),
            };
        });
    }

    /* ------------------------------------------------------------------ */
    /* Справочник */
    /* ------------------------------------------------------------------ */

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function directory(array $arguments, ?User $user): array
    {
        $all = $this->stores();

        if ($all === []) {
            return $this->notLoaded();
        }

        $scope = $this->scope($all, $arguments);
        $inScope = $scope['stores'];
        $totals = $this->directoryTotals($all);

        if ($inScope === []) {
            return $this->success(
                [
                    'found' => false,
                    'scope' => $scope['description'],
                    'directory_totals' => $totals,
                    'conclusion' => 'В справочнике нет магазинов с такими условиями. Это достоверный '
                        .'результат: так и скажи, ничего не придумывай. '.$this->totalsSentence($totals),
                    'available_cities' => $this->distinct($all, 'city'),
                    'available_formats' => $this->distinct($all, 'format'),
                ],
                'Магазинов по условиям нет',
            );
        }

        $order = $this->stringOrNull($arguments['order_by'] ?? null) ?? 'name';
        $descending = ($arguments['order_direction'] ?? 'desc') !== 'asc';
        $limit = $this->rowLimit($user, $arguments['limit'] ?? null, self::DEFAULT_LIMIT, self::MAX_LIMIT);

        $areas = array_column($inScope, 'area');
        $listed = $this->ordered($inScope, $order, $descending);

        $data = [
            'found' => true,
            'scope' => $scope['description'],
            'count' => count($inScope),
            // Общая выборка справочника, а не отобранная: «сколько магазинов и сколько РЦ» держится
            // на двух числах, и фильтр по городу или формату не должен их менять.
            'directory_totals' => $totals,
            'total_area_m2' => round(array_sum($areas), 2),
            'average_area_m2' => round(array_sum($areas) / count($inScope), 2),
            'largest' => $this->brief($this->ordered($inScope, 'area', true)[0]),
            'smallest' => $this->brief($this->ordered($inScope, 'area', false)[0]),
            'oldest' => $this->opening($inScope, true),
            'newest' => $this->opening($inScope, false),
            'by_format' => $this->grouped($inScope, 'format'),
            'by_city' => $this->grouped($inScope, 'city'),
            // Города перечислены и посчитаны здесь, а не угадываются по числу магазинов: «40 городов»
            // вместо тридцати — это число магазинов, названное числом городов.
            'cities' => $this->distinct($inScope, 'city'),
            'cities_count' => count($this->distinct($inScope, 'city')),
            'stores' => array_map($this->row(...), array_slice($listed, 0, $limit)),
            'stores_shown' => min($limit, count($listed)),
            // Готовая фраза: города названы все до одного. Пересказывая поле cities, маленькая модель
            // обрывала перечень («и ещё трёх городах, список на графике»).
            'conclusion' => sprintf(
                'Найдено: %d (%s). Городов: %d — %s. Общая площадь %s м², средняя %s м². Назови города все до одного.',
                count($inScope),
                implode(', ', array_map(
                    static fn (array $group): string => sprintf('%s — %d', $group['format'], $group['count']),
                    $this->grouped($inScope, 'format'),
                )),
                count($this->distinct($inScope, 'city')),
                implode(', ', $this->distinct($inScope, 'city')),
                number_format(array_sum($areas), 0, ',', ' '),
                number_format(array_sum($areas) / count($inScope), 1, ',', ' '),
            ).' '.$this->totalsSentence($totals),
            'caveats' => [
                'Площадь и дата открытия — данные справочника 1С, а не расчёт: называй их как есть.',
            ],
        ];

        // Что в число не вошло — называется: «42 склада» и «40 магазинов» —
        // разные ответы, и расхождение должно быть видно.
        $description = $scope['description'];

        if ($description['kind'] === 'stores' && $description['cities'] === [] && $description['formats'] === []) {
            $data['distribution_centers_not_counted'] = array_map(
                $this->brief(...),
                array_values(array_filter($all, static fn (array $store): bool => $store['is_distribution_center'])),
            );
        }

        return $this->success($data, 'Справочник магазинов');
    }

    /* ------------------------------------------------------------------ */
    /* Продажи магазинов на площадь */
    /* ------------------------------------------------------------------ */

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function performance(array $arguments, ?User $user): array
    {
        $all = $this->stores();

        if ($all === []) {
            return $this->notLoaded();
        }

        $scope = $this->scope($all, $arguments);
        $period = $this->stringOrNull($arguments['period'] ?? null) === null && $this->stringOrNull($arguments['period_start'] ?? null) === null
            ? $this->periods->resolve('last_30_days')
            : $this->resolvePeriod($arguments);

        $sales = $this->fetch(sprintf(
            'SELECT warehouse, sum(revenue) AS revenue, '.CostRule::MARGIN.' AS margin, '.CostRule::REVENUE.' AS revenue_with_cost, sum(quantity) AS quantity '
                .'FROM %s WHERE date >= %s AND date <= %s GROUP BY warehouse',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            SqlEscaper::literal(SqlEscaper::date($period['start'])),
            SqlEscaper::literal(SqlEscaper::date($period['end'])),
        ));

        $byName = [];

        foreach ($scope['stores'] as $store) {
            $byName[$store['name']] = $store;
        }

        $knownAnywhere = array_column($all, 'name');
        $rows = [];
        $unmatched = [];

        foreach ($sales as $line) {
            $name = (string) ($line['warehouse'] ?? '');

            if (isset($byName[$name])) {
                $rows[] = [
                    'store' => $name,
                    'city' => $byName[$name]['city'],
                    'format' => $byName[$name]['format'],
                    'area_m2' => $byName[$name]['area'],
                    'revenue' => (float) $line['revenue'],
                    'margin' => (float) ($line['margin'] ?? 0),
                    'revenue_with_cost' => (float) ($line['revenue_with_cost'] ?? 0),
                ];
            } elseif (! in_array($name, $knownAnywhere, true)) {
                // Продажи склада, которого нет в справочнике, не пропадают.
                $unmatched[] = ['warehouse' => $name, 'revenue' => round((float) $line['revenue'], 2)];
            }
        }

        if ($rows === []) {
            return $this->success(
                [
                    'found' => false,
                    'scope' => $scope['description'],
                    'conclusion' => 'За выбранный период по этим магазинам продаж нет. Это достоверный '
                        .'результат: так и скажи, не называй цифр по памяти.',
                ] + $this->sourceMeta($period),
                'Продаж магазинов за период нет',
            );
        }

        $groupBy = in_array($arguments['group_by'] ?? null, ['store', 'city', 'format'], true) ? $arguments['group_by'] : 'store';
        $groups = $this->groupSales($rows, $groupBy);

        $order = in_array($arguments['order_by'] ?? null, ['revenue', 'revenue_per_m2', 'margin'], true) ? $arguments['order_by'] : 'revenue_per_m2';
        $descending = ($arguments['order_direction'] ?? 'desc') !== 'asc';

        usort($groups, static fn (array $a, array $b): int => $descending ? $b[$order] <=> $a[$order] : $a[$order] <=> $b[$order]);

        foreach ($groups as $index => &$group) {
            $group['rank'] = $index + 1;
        }

        unset($group);

        $limit = $this->rowLimit($user, $arguments['limit'] ?? null, self::DEFAULT_LIMIT, self::MAX_LIMIT);
        $revenue = array_sum(array_column($rows, 'revenue'));
        $area = array_sum(array_column($rows, 'area_m2'));
        $sold = array_column($rows, 'store');
        $withoutSales = array_values(array_map(
            static fn (array $store): string => $store['name'],
            array_filter($scope['stores'], static fn (array $store): bool => ! in_array($store['name'], $sold, true)),
        ));

        return $this->success(
            [
                'found' => true,
                'scope' => $scope['description'],
                'group_by' => $groupBy,
                'order_by' => $order,
                'stores_with_sales' => count($rows),
                'total_revenue' => round($revenue, 2),
                'total_margin' => round(array_sum(array_column($rows, 'margin')), 2),
                'total_area_m2' => round($area, 2),
                'revenue_per_m2' => $area > 0 ? round($revenue / $area, 2) : null,
                'groups' => array_slice($groups, 0, $limit),
                'groups_shown' => min($limit, count($groups)),
                'stores_without_sales' => $withoutSales,
                'warehouses_not_in_directory' => $unmatched,
                'caveats' => [
                    'Выручка на метр — за выбранный период, а не за год: сравнивать её можно только '
                        .'с такой же по длине.',
                    'Площадь берётся из справочника 1С и считается одной на весь период.',
                    'Маржа и рентабельность — по строкам продаж с известной себестоимостью.',
                ],
            ] + $this->sourceMeta($period),
            'Продажи магазинов в расчёте на площадь',
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function groupSales(array $rows, string $groupBy): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $name = (string) $row[$groupBy];
            $groups[$name] ??= ['name' => $name, 'stores' => 0, 'area_m2' => 0.0, 'revenue' => 0.0, 'margin' => 0.0, 'revenue_with_cost' => 0.0];
            $groups[$name]['stores']++;
            $groups[$name]['area_m2'] += (float) $row['area_m2'];
            $groups[$name]['revenue'] += (float) $row['revenue'];
            $groups[$name]['margin'] += (float) $row['margin'];
            $groups[$name]['revenue_with_cost'] += (float) $row['revenue_with_cost'];
        }

        return array_values(array_map(static fn (array $group): array => [
            $groupBy => $group['name'],
            'stores' => $group['stores'],
            'area_m2' => round($group['area_m2'], 2),
            'revenue' => round($group['revenue'], 2),
            'margin' => round($group['margin'], 2),
            'margin_percent' => $group['revenue_with_cost'] > 0 ? round(100 * $group['margin'] / $group['revenue_with_cost'], 2) : null,
            'revenue_per_m2' => $group['area_m2'] > 0 ? round($group['revenue'] / $group['area_m2'], 2) : null,
        ], $groups));
    }

    /* ------------------------------------------------------------------ */
    /* Отделы */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>
     */
    private function departments(): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT code, name, ref_key FROM %s.department_list ORDER BY code',
            config('services.clickhouse.database', 'analytics'),
        ));

        // Состав отделов — карта «отдел → категория», собранная выгрузкой. Её может не быть:
        // тогда отделы называются без состава, и об этом сказано прямо.
        $composition = [];

        try {
            foreach ($this->fetch(sprintf(
                'SELECT department, category FROM %s.departments ORDER BY department, category',
                config('services.clickhouse.database', 'analytics'),
            )) as $row) {
                $composition[(string) $row['department']][] = (string) $row['category'];
            }
        } catch (\Throwable $exception) {
            if ($rows === []) {
                throw $exception;
            }
            $composition = [];
        }

        if ($rows === []) {
            $names = array_values(array_filter(array_keys($composition), static fn (string $name): bool => trim($name) !== ''));
            $message = $names === []
                ? 'В витрине не заполнены справочник отделов и связи отделов с категориями. Точное число отделов магазина определить нельзя. Могу показать категории, по которым есть продажи.'
                : 'В карте категорий встречается отделов — '.count($names).'. Это число по всей доступной карте. Состав конкретного магазина по ней определить нельзя.';

            return $this->success(['catalog_answer' => true, 'status' => $names === [] ? 'data_gap' : 'partial',
                'mapped_count' => $names === [] ? null : count($names), 'conclusion' => $message], $message);
        }

        return $this->success(
            [
                'found' => true,
                'count' => count($rows),
                'departments' => array_map(static fn (array $row): array => [
                    'code' => (string) $row['code'],
                    'name' => (string) $row['name'],
                    'categories' => $composition[(string) $row['name']] ?? [],
                    'categories_count' => count($composition[(string) $row['name']] ?? []),
                ], $rows),
                'caveats' => $composition === []
                    ? ['Состав отделов (какие категории входят) в витрине не загружен — не выдумывай его.']
                    : ['Состав отдела — перечень его товарных категорий из карты «отдел → категория»: называй его как есть.'],
            ],
            'Справочник отделов',
        );
    }

    /* ------------------------------------------------------------------ */
    /* Отбор по вопросу */
    /* ------------------------------------------------------------------ */

    /**
     * @param  list<array<string, mixed>>  $all
     * @param  array<string, mixed>  $arguments
     * @return array{stores: list<array<string, mixed>>, description: array{kind: string, cities: list<string>, formats: list<string>, names?: list<string>, opened_from?: string, opened_to?: string}}
     */
    private function scope(array $all, array $arguments): array
    {
        $tokens = PlaceMatcher::tokens((string) ($arguments['question'] ?? ''));

        $cities = [];
        $formats = [];

        foreach ($this->distinct($all, 'city') as $city) {
            if (PlaceMatcher::mentions($tokens, $city)) {
                $cities[] = $city;
            }
        }

        foreach ($this->distinct($all, 'format') as $format) {
            if (PlaceMatcher::mentions($tokens, $format)) {
                $formats[] = $format;
            }
        }

        // Магазин назван целиком («гипермаркет Омск Северный»): спрашивают о нём,
        // а не обо всех магазинах города и формата, которые в вопросе тоже упомянуты.
        $named = array_values(array_filter($all, fn (array $store): bool => PlaceMatcher::mentions($tokens, $store['name'])));

        if ($named !== []) {
            return [
                'stores' => $named,
                'description' => ['kind' => 'named', 'cities' => [], 'formats' => [], 'names' => array_column($named, 'name')],
            ];
        }

        $explicit = in_array($arguments['kind'] ?? null, self::KINDS, true);
        $kind = $explicit ? $arguments['kind'] : 'stores';

        // Тип назван явно и это не распределительные центры: формат «Распределительный центр»,
        // попавший в текст («сколько магазинов и сколько распределительных центров»), не фильтр.
        // Иначе kind=all сводился к двум центрам вместо всех точек справочника.
        if ($explicit && $kind !== 'distribution_centers') {
            $centerFormats = array_column(array_filter($all, static fn (array $store): bool => $store['is_distribution_center']), 'format');
            $formats = array_values(array_diff($formats, $centerFormats));
        }

        $openedFrom = $this->dateOrNull($arguments['opened_from'] ?? null);
        $openedTo = $this->dateOrNull($arguments['opened_to'] ?? null);

        if (! $explicit) {
            // «РЦ» называет сами центры; формат центра, названный целиком, — тоже.
            $namesCenters = array_filter($all, static fn (array $store): bool => $store['is_distribution_center'] && in_array($store['format'], $formats, true)) !== [];

            if (in_array('рц', $tokens, true) || $namesCenters) {
                $kind = 'distribution_centers';
            }
        }

        $stores = array_values(array_filter($all, static function (array $store) use ($kind, $cities, $formats, $openedFrom, $openedTo): bool {
            if ($kind === 'stores' && $store['is_distribution_center']) {
                return false;
            }

            if ($kind === 'distribution_centers' && ! $store['is_distribution_center']) {
                return false;
            }

            // Дата открытия — Nullable(Date): точка без даты в выборку по дате не попадает.
            if (($openedFrom !== null || $openedTo !== null) && $store['opened'] === null) {
                return false;
            }

            return ($cities === [] || in_array($store['city'], $cities, true))
                && ($formats === [] || in_array($store['format'], $formats, true))
                && ($openedFrom === null || $store['opened'] >= $openedFrom)
                && ($openedTo === null || $store['opened'] <= $openedTo);
        }));

        $description = ['kind' => $kind, 'cities' => $cities, 'formats' => $formats];

        if ($openedFrom !== null) {
            $description['opened_from'] = $openedFrom;
        }

        if ($openedTo !== null) {
            $description['opened_to'] = $openedTo;
        }

        return ['stores' => $stores, 'description' => $description];
    }

    /**
     * Дата Y-m-d из аргумента или null, если её нет либо она не календарная.
     */
    private function dateOrNull(mixed $value): ?string
    {
        $text = $this->stringOrNull($value);

        if ($text === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $text : null;
    }

    /**
     * Итоги справочника целиком: магазины (без распределительных центров), центры и всего точек.
     *
     * @param  list<array<string, mixed>>  $all
     * @return array{stores: int, distribution_centers: int, total: int}
     */
    private function directoryTotals(array $all): array
    {
        $centers = count(array_filter($all, static fn (array $store): bool => $store['is_distribution_center']));

        return ['stores' => count($all) - $centers, 'distribution_centers' => $centers, 'total' => count($all)];
    }

    /**
     * @param  array{stores: int, distribution_centers: int, total: int}  $totals
     */
    private function totalsSentence(array $totals): string
    {
        return sprintf(
            'В справочнике всего %d точек: %d магазинов и %d распределительных центров (РЦ), РЦ в число магазинов не входят. '
                .'На вопрос «сколько магазинов и сколько РЦ» назови оба числа.',
            $totals['total'],
            $totals['stores'],
            $totals['distribution_centers'],
        );
    }

    /* ------------------------------------------------------------------ */
    /* Данные */
    /* ------------------------------------------------------------------ */

    /**
     * Справочник целиком: он мал, и всё остальное делается над ним в PHP.
     *
     * @return list<array<string, mixed>>
     */
    private function stores(): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT code, name, city, `format`, area_m2, opened, is_distribution_center FROM %s.stores ORDER BY code',
            config('services.clickhouse.database', 'analytics'),
        ));

        return array_map(static function (array $row): array {
            $opened = $row['opened'] ?? null;

            return [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'city' => (string) $row['city'],
                'format' => (string) $row['format'],
                'area' => (float) $row['area_m2'],
                'opened' => is_string($opened) && $opened !== '' && ! str_starts_with($opened, '1970') ? substr($opened, 0, 10) : null,
                'is_distribution_center' => (int) $row['is_distribution_center'] === 1 || DistributionCenterName::matches((string) $row['name']),
            ];
        }, $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function notLoaded(): array
    {
        return $this->success(
            [
                'found' => false,
                'conclusion' => 'Справочник магазинов в витрине не загружен (его нет в обменной базе или '
                    .'выгрузка его не принесла). Это отсутствие данных, а не ноль магазинов: так и скажи.',
            ],
            'Справочник магазинов пуст',
        );
    }

    /**
     * @param  list<array<string, mixed>>  $stores
     * @return list<string>
     */
    private function distinct(array $stores, string $key): array
    {
        $values = array_values(array_unique(array_map(static fn (array $store): string => (string) $store[$key], $stores)));
        sort($values);

        return $values;
    }

    /**
     * @param  list<array<string, mixed>>  $stores
     * @return list<array<string, mixed>>
     */
    private function ordered(array $stores, string $by, bool $descending): array
    {
        $key = match ($by) {
            'area' => 'area',
            'opened' => 'opened',
            default => 'name',
        };

        // Магазины без даты открытия уходят в конец при любом порядке: пустое
        // значение не «самое старое» и не «самое новое».
        usort($stores, static function (array $a, array $b) use ($key, $descending): int {
            if ($a[$key] === null || $b[$key] === null) {
                return ($a[$key] === null) <=> ($b[$key] === null);
            }

            return $descending ? $b[$key] <=> $a[$key] : $a[$key] <=> $b[$key];
        });

        return $stores;
    }

    /**
     * @param  list<array<string, mixed>>  $stores
     * @return array<string, mixed>|null
     */
    private function opening(array $stores, bool $earliest): ?array
    {
        $dated = array_values(array_filter($stores, static fn (array $store): bool => $store['opened'] !== null));

        return $dated === [] ? null : $this->brief($this->ordered($dated, 'opened', ! $earliest)[0]);
    }

    /**
     * @param  list<array<string, mixed>>  $stores
     * @return list<array<string, mixed>>
     */
    private function grouped(array $stores, string $key): array
    {
        $groups = [];

        foreach ($stores as $store) {
            $groups[$store[$key]] ??= ['count' => 0, 'area' => 0.0];
            $groups[$store[$key]]['count']++;
            $groups[$store[$key]]['area'] += $store['area'];
        }

        $result = [];

        foreach ($groups as $name => $group) {
            $result[] = [
                $key => (string) $name,
                'count' => $group['count'],
                'total_area_m2' => round($group['area'], 2),
                'average_area_m2' => round($group['area'] / $group['count'], 2),
            ];
        }

        usort($result, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp((string) $a[$key], (string) $b[$key]));

        return $result;
    }

    /**
     * @param  array<string, mixed>  $store
     * @return array<string, mixed>
     */
    private function brief(array $store): array
    {
        return [
            'name' => $store['name'],
            'city' => $store['city'],
            'format' => $store['format'],
            'area_m2' => $store['area'],
            'opened' => $store['opened'],
        ];
    }

    /**
     * @param  array<string, mixed>  $store
     * @return array<string, mixed>
     */
    private function row(array $store): array
    {
        return $this->brief($store) + ['code' => $store['code'], 'is_distribution_center' => $store['is_distribution_center']];
    }
}
