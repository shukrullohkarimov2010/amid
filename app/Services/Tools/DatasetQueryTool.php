<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\OperatesOnUploadedDataset;
use App\Contracts\RequiresDataSource;
use App\DTO\ToolCallDefinition;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Analytics\SqlEscaper;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\Uploads\ActiveSourceResolver;
use App\Support\Currency;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Throwable;

/**
 * Аналитика по загруженному файлу — тот же принцип, что и у витрины.
 *
 * Модель не пишет SQL. Единственные имена столбцов, которые инструмент
 * согласится подставить в запрос, — это те, что реально нашлись при
 * разборе файла (UploadedDataset::columnNames()). Незнакомое имя
 * отклоняется с перечнем настоящих — так же, как AnalyticsSchema отклоняет
 * незнакомый показатель витрины.
 *
 * Итог считается отдельным запросом без LIMIT, а не суммой показанных
 * строк: перечень мог оборваться по пределу, и сумма оборванного перечня
 * итогом не является (тот же приём, что и в PivotQueryTool::totals()).
 */
final class DatasetQueryTool extends BaseTool implements OperatesOnUploadedDataset, RequiresDataSource
{
    /**
     * Право на чат, а не на конкретный модуль: файл принадлежит
     * пользователю лично, и складские/аналитические права 1С
     * тут ни при чём — та же логика, что и у CalculatorTool.
     */
    protected string $permission = 'chat.query';

    /** Подписи в результате — из шапки файла, со своей валютой: заменять в них «₽» на валюту базы нельзя. */
    protected bool $localizesCurrency = false;

    private const MAX_LIMIT = 200;

    private const AGGREGATIONS = ['sum', 'avg', 'min', 'max', 'count'];

    private const NUMERIC_ONLY_AGGREGATIONS = ['sum', 'avg'];

    private const FILTER_OPERATORS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'contains'];

    /** Единственные аргументы, которые описывает схема инструмента. */
    private const ARGUMENT_NAMES = ['measures', 'dimensions', 'filters', 'order_by', 'order_direction', 'limit'];

    public function __construct(
        private readonly ActiveSourceResolver $activeSource,
        private readonly ClickHouseService $clickHouse,
    ) {}

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'query_uploaded_file',
            description: $this->describeAvailableColumns()
                .'Аналитика по загруженному пользователем файлу — сумма, среднее, минимум, '
                .'максимум, счёт, с разрезом по столбцам и отбором по значению. Вызови без '
                .'measures, чтобы увидеть столбцы и несколько первых строк, если не уверен, '
                .'какие есть данные. Названия столбцов бери точно такими, как они перечислены — '
                .'придуманное имя будет отклонено.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'measures' => [
                        'type' => 'array',
                        'description' => 'Что посчитать: список {column, agg}, agg — sum/avg/min/max/count.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'column' => ['type' => 'string'],
                                'agg' => ['type' => 'string', 'enum' => self::AGGREGATIONS],
                            ],
                            'required' => ['column', 'agg'],
                        ],
                    ],
                    'dimensions' => [
                        'type' => 'array',
                        'description' => 'Столбцы для разреза (GROUP BY). Если в вопросе есть «по магазинам», '
                            .'«по товарам», «в разбивке» и подобное — передай разрез СРАЗУ вместе с measures '
                            .'в одном вызове, не отдельным вторым.',
                        'items' => ['type' => 'string'],
                    ],
                    'filters' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'column' => ['type' => 'string'],
                                'operator' => ['type' => 'string', 'enum' => self::FILTER_OPERATORS],
                                'value' => ['description' => 'Строка или число'],
                            ],
                            'required' => ['column', 'operator', 'value'],
                        ],
                    ],
                    'order_by' => ['type' => 'string', 'description' => 'Столбец или agg-псевдоним для сортировки.'],
                    'order_direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT],
                ],
                'required' => [],
            ],
            requiredPermissions: ['chat.query'],
        );
    }

    /**
     * Таблицы загруженных файлов живут в том же ClickHouse, что и витрина:
     * без него отвечать нечем, и предлагать инструмент модели незачем.
     */
    public function dataSourceAvailable(): bool
    {
        return app(ClickHouseHealthCheck::class)->isAvailable();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(array $arguments, ?User $user = null): array
    {
        $dataset = $user !== null ? $this->activeSource->active($user) : null;

        if ($dataset === null || ! $dataset->isTabular()) {
            return $this->error('Активный табличный файл не найден.', 'no_active_dataset');
        }

        // Чужие аргументы — отказ, а не образец строк. Живой прогон: модель звала
        // этот инструмент как соседний («action: get_sales, period: all»), получала
        // «успех» с пятью строками файла и называла первое попавшееся число в них
        // итогом по файлу. Пустой вызов остаётся разрешённым — это просмотр столбцов.
        $unknown = array_values(array_diff(array_keys($arguments), self::ARGUMENT_NAMES));

        if ($unknown !== []) {
            return $this->error(
                sprintf(
                    'Инструмент не принимает аргумент «%s». Допустимо: %s. Чтобы увидеть столбцы файла, вызови без аргументов; чтобы посчитать — передай measures.',
                    implode('», «', $unknown),
                    implode(', ', self::ARGUMENT_NAMES),
                ),
                'invalid_query',
            );
        }

        $measures = $this->arrayArgument($arguments['measures'] ?? []);
        $requestedDimensions = $this->arrayArgument($arguments['dimensions'] ?? []);

        // Столбец разреза, положенный среди показателей без действия
        // ({agg: null, column: «Категория»}), — это разрез, а не ошибка:
        // смысл однозначен, а отказ тратил последнюю попытку модели.
        [$measures, $moved] = $this->separateDimensionsFromMeasures($measures, $dataset);
        $requestedDimensions = array_values(array_unique([...array_map('strval', $requestedDimensions), ...$moved]));

        // Только разрез, без показателей: «сколько магазинов», «какие категории».
        // Это перечень значений столбца с числом строк у каждого. Прежде такой
        // вызов отвечал образцом из пяти строк, и модель отвечала, что магазинов
        // «определить невозможно», при двадцати тысячах строк с сорока складами.
        $dimensionsOnly = false;

        if ($measures === [] && $requestedDimensions !== []) {
            $dimensionsOnly = true;
            $first = $dataset->resolveColumnName($requestedDimensions[0]);

            if ($first === null) {
                return $this->error($this->unknownColumnMessage($requestedDimensions[0], $dataset->columnNames(), 'разрез'), 'invalid_query');
            }

            $measures = [['agg' => 'count', 'column' => $first]];
        }

        // Без measures — описание, а не отказ: так модель может сначала
        // посмотреть, что в файле есть, не тратя попытку на угадывание.
        if ($measures === []) {
            return $this->describe($dataset);
        }

        try {
            $measureSpecs = $this->validateMeasures($measures, $dataset);
            $dimensions = $this->validateColumns($requestedDimensions, $dataset, 'разрез');
            $filters = $this->validateFilters($this->arrayArgument($arguments['filters'] ?? []), $dataset);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 'invalid_query');
        }

        $table = (string) config('services.clickhouse.database', 'analytics').'.'.$dataset->clickhouse_table;
        $where = $this->compileWhere($filters);

        $select = array_map(
            static fn (array $m): string => sprintf('%s(`%s`) AS `%s`', $m['agg'], $m['column'], $m['alias']),
            $measureSpecs,
        );
        $groupBy = array_map(static fn (string $d): string => "`{$d}`", $dimensions);

        $orderBy = $this->resolveOrderBy($arguments, $measureSpecs, $dimensions);
        // Перечень значений обрезать нельзя: по обрезанному не сосчитать, сколько их.
        $limit = min((int) ($arguments['limit'] ?? ($dimensionsOnly ? self::MAX_LIMIT : 20)), self::MAX_LIMIT);

        $sql = sprintf(
            'SELECT %s FROM %s%s%s%s%s',
            implode(', ', array_merge($groupBy, $select)),
            $table,
            $where !== '' ? " WHERE {$where}" : '',
            $groupBy !== [] ? ' GROUP BY '.implode(', ', $groupBy) : '',
            $orderBy !== null ? " ORDER BY `{$orderBy['column']}` {$orderBy['direction']}" : '',
            " LIMIT {$limit}",
        );

        try {
            $rows = $this->clickHouse->readQuery($sql);
            $totals = $this->totals($table, $where, $measureSpecs);
        } catch (Throwable $e) {
            report($e);

            return $this->error('Витрина файла недоступна — повторите попытку позже.', 'source_unavailable');
        }

        return $this->success([
            'file' => $dataset->original_name,
            'row_count' => $dataset->row_count,
            'returned_rows' => count($rows),
            ...($dimensionsOnly && count($rows) < $limit ? [
                // Готовая фраза с числом: считать строки перечня модель не умеет и называла число строк файла.
                'summary' => sprintf('Различных значений в столбце «%s»: %d.', $this->fieldLabels($dataset, [], $dimensions)[$dimensions[0]] ?? $dimensions[0], count($rows)),
            ] : []),
            'truncated' => count($rows) >= $limit,
            'rows' => $rows,
            'totals' => $totals,
            // Русские подписи имён, которые видит панель виджетов. Без них
            // показатель `avg_roznichnaya_cena_rub_0` выходил на экран как есть.
            'field_labels' => $this->fieldLabels($dataset, $measureSpecs, $dimensions),
            ...$this->currencyOf($dataset, $measureSpecs),
        ]);
    }

    /**
     * Валюта файла — из шапок его столбцов, а не из привычки.
     *
     * «Цена, сомони» и «Сумма, $» называют валюту сами; «Количество» и
     * «Артикул» — нет. Денежным считается показатель, если в шапке его столбца
     * валюта названа, а действие — не подсчёт строк. Нигде не названа — валюты
     * нет (null), и панель не ставит знака вовсе: файл молчит, а рубль, которого
     * в нём не было, числам приписывать нельзя.
     *
     * @param  list<array{column: string, agg: string, alias: string}>  $measureSpecs
     * @return array{currency: string|null, money_fields: list<string>}
     */
    private function currencyOf(UploadedDataset $dataset, array $measureSpecs): array
    {
        $labels = [];

        foreach ($dataset->columns ?? [] as $column) {
            $labels[(string) $column['name']] = (string) ($column['label'] ?? $column['name']);
        }

        $codes = [];
        $money = [];

        foreach ($measureSpecs as $spec) {
            $code = Currency::detect($labels[$spec['column']] ?? '');

            if ($code !== null && $spec['agg'] !== 'count') {
                $codes[] = $code;
                $money[] = $spec['alias'];
            }
        }

        return ['currency' => $codes[0] ?? null, 'money_fields' => $money];
    }

    /**
     * Подписи полей результата: разрезы и показатели с действием.
     *
     * Подпись столбца — та, что была в шапке файла («Розничная цена, руб»);
     * к показателю добавляется, что с ним сделано: «(среднее)», «(сумма)».
     * Без этого «Выручка» по сумме и «Выручка» по среднему на экране
     * неотличимы, а это разные числа.
     *
     * @param  list<array{column: string, agg: string, alias: string}>  $measureSpecs
     * @param  list<string>  $dimensions
     * @return array<string, string>
     */
    private function fieldLabels(UploadedDataset $dataset, array $measureSpecs, array $dimensions): array
    {
        $labels = [];

        foreach ($dataset->columns ?? [] as $column) {
            $labels[(string) $column['name']] = (string) ($column['label'] ?? $column['name']);
        }

        $result = [];

        foreach ($dimensions as $dimension) {
            $result[$dimension] = $labels[$dimension] ?? $dimension;
        }

        $action = ['sum' => 'сумма', 'avg' => 'среднее', 'min' => 'минимум', 'max' => 'максимум', 'count' => 'количество'];

        foreach ($measureSpecs as $spec) {
            $result[$spec['alias']] = sprintf('%s (%s)', $labels[$spec['column']] ?? $spec['column'], $action[$spec['agg']] ?? $spec['agg']);
        }

        return $result;
    }

    /**
     * Значение параметра-массива, каким бы модель его ни прислала.
     *
     * Найдено живым прогоном: локальная модель иногда сериализует
     * вложенный массив как JSON-строку — {"measures": "[{...}]"} вместо
     * {"measures": [{...}]}. Без разбора foreach по такой строке
     * бросает TypeError, инструмент падает целиком, и вопрос об активном
     * файле остаётся без ответа даже при верных по смыслу аргументах.
     *
     * @return list<mixed>
     */
    private function arrayArgument(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return array_values($decoded);
            }
        }

        return [];
    }

    private function describeAvailableColumns(): string
    {
        $user = Auth::user();
        $dataset = $user instanceof User ? $this->activeSource->active($user) : null;

        if ($dataset === null || ! $dataset->isTabular()) {
            return '';
        }

        $columns = array_map(
            static fn (array $c): string => "{$c['name']} ({$c['label']}, {$c['type']})",
            $dataset->columns ?? [],
        );

        return sprintf(
            'Активный файл «%s», строк: %d. Столбцы: %s. ',
            $dataset->original_name,
            (int) $dataset->row_count,
            implode(', ', $columns),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(UploadedDataset $dataset): array
    {
        $table = (string) config('services.clickhouse.database', 'analytics').'.'.$dataset->clickhouse_table;

        try {
            $sample = $this->clickHouse->readQuery("SELECT * FROM {$table} LIMIT 5");
        } catch (Throwable $e) {
            report($e);
            $sample = [];
        }

        return $this->success([
            'file' => $dataset->original_name,
            'row_count' => $dataset->row_count,
            // Готовая фраза: число строк модель брала из образца и называла «10».
            'summary' => sprintf(
                'В файле «%s» строк: %d. Столбцы: %s. Ниже — только образец первых строк, это не итог.',
                $dataset->original_name,
                (int) $dataset->row_count,
                implode(', ', array_map(static fn (array $c): string => (string) $c['label'], $dataset->columns ?? [])),
            ),
            'columns' => $dataset->columns,
            'sample_rows' => $sample,
        ], 'Столбцы и несколько первых строк файла. Позови снова с measures, чтобы посчитать.');
    }

    /**
     * Показатели без действия, у которых столбец не числовой, — на самом деле разрезы.
     *
     * @param  list<mixed>  $measures
     * @return array{0: list<mixed>, 1: list<string>}
     */
    private function separateDimensionsFromMeasures(array $measures, UploadedDataset $dataset): array
    {
        $kept = [];
        $moved = [];
        $types = [];

        foreach ($dataset->columns ?? [] as $column) {
            $types[(string) $column['name']] = (string) $column['type'];
        }

        foreach ($measures as $measure) {
            $agg = is_array($measure) ? trim((string) ($measure['agg'] ?? '')) : '';
            $name = is_array($measure) ? $dataset->resolveColumnName((string) ($measure['column'] ?? '')) : null;

            if ($agg === '' && $name !== null && ($types[$name] ?? 'number') !== 'number') {
                $moved[] = $name;

                continue;
            }

            $kept[] = $measure;
        }

        return [$kept, $moved];
    }

    /**
     * @param  list<array{column: string, agg: string}>  $measures
     * @return list<array{column: string, agg: string, alias: string}>
     */
    private function validateMeasures(array $measures, UploadedDataset $dataset): array
    {
        $columnsByName = [];

        foreach ($dataset->columns ?? [] as $column) {
            $columnsByName[$column['name']] = $column;
        }

        $specs = [];

        foreach ($measures as $index => $measure) {
            $requested = (string) ($measure['column'] ?? '');
            $agg = (string) ($measure['agg'] ?? '');

            // Поля перепутаны местами: {agg: «revenue», column: «sum»}. Живой прогон
            // видел это на каждой второй попытке; смысл однозначен, когда одно
            // значение — действие, а другое — столбец файла.
            if (! in_array($agg, self::AGGREGATIONS, true)
                && in_array($requested, self::AGGREGATIONS, true)
                && $dataset->resolveColumnName($agg) !== null) {
                [$requested, $agg] = [$agg, $requested];
            }

            $column = $dataset->resolveColumnName($requested);

            if ($column === null || ! isset($columnsByName[$column])) {
                throw new InvalidArgumentException($this->unknownColumnMessage($requested, $dataset->columnNames()));
            }

            if (! in_array($agg, self::AGGREGATIONS, true)) {
                throw new InvalidArgumentException(
                    "Показатель «{$agg}» неизвестен. Допустимо: ".implode(', ', self::AGGREGATIONS).'.',
                );
            }

            if (in_array($agg, self::NUMERIC_ONLY_AGGREGATIONS, true) && $columnsByName[$column]['type'] !== 'number') {
                throw new InvalidArgumentException(
                    "Столбец «{$column}» не числовой ({$columnsByName[$column]['type']}) — sum/avg к нему неприменимы.",
                );
            }

            $specs[] = ['column' => $column, 'agg' => $agg, 'alias' => "{$agg}_{$column}_{$index}"];
        }

        return $specs;
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function validateColumns(array $columns, UploadedDataset $dataset, string $label): array
    {
        $resolved = [];

        foreach ($columns as $column) {
            $name = $dataset->resolveColumnName((string) $column);

            if ($name === null) {
                throw new InvalidArgumentException(
                    $this->unknownColumnMessage((string) $column, $dataset->columnNames(), $label),
                );
            }

            $resolved[] = $name;
        }

        return $resolved;
    }

    /**
     * @param  list<array{column: string, operator: string, value: mixed}>  $filters
     * @return list<array{column: string, operator: string, value: mixed, type: string}>
     */
    private function validateFilters(array $filters, UploadedDataset $dataset): array
    {
        $columnsByName = [];

        foreach ($dataset->columns ?? [] as $column) {
            $columnsByName[$column['name']] = $column['type'];
        }

        $compiled = [];

        foreach ($filters as $filter) {
            $requested = (string) ($filter['column'] ?? '');
            $operator = (string) ($filter['operator'] ?? '');
            $column = $dataset->resolveColumnName($requested);

            if ($column === null || ! isset($columnsByName[$column])) {
                throw new InvalidArgumentException($this->unknownColumnMessage($requested, $dataset->columnNames()));
            }

            if (! in_array($operator, self::FILTER_OPERATORS, true)) {
                throw new InvalidArgumentException(
                    "Оператор «{$operator}» неизвестен. Допустимо: ".implode(', ', self::FILTER_OPERATORS).'.',
                );
            }

            $compiled[] = [
                'column' => $column,
                'operator' => $operator,
                'value' => $filter['value'] ?? null,
                'type' => $columnsByName[$column],
            ];
        }

        return $compiled;
    }

    /**
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     */
    private function compileWhere(array $filters): string
    {
        $parts = [];

        foreach ($filters as $filter) {
            $column = "`{$filter['column']}`";
            $literal = $filter['type'] === 'number' && is_numeric($filter['value'])
                ? (string) (float) $filter['value']
                : SqlEscaper::literal((string) $filter['value']);

            $parts[] = match ($filter['operator']) {
                'eq' => "{$column} = {$literal}",
                'ne' => "{$column} != {$literal}",
                'gt' => "{$column} > {$literal}",
                'gte' => "{$column} >= {$literal}",
                'lt' => "{$column} < {$literal}",
                'lte' => "{$column} <= {$literal}",
                'contains' => "positionCaseInsensitiveUTF8({$column}, {$literal}) > 0",
            };
        }

        return implode(' AND ', $parts);
    }

    /**
     * @param  list<array{column: string, agg: string, alias: string}>  $measureSpecs
     * @return array<string, mixed>
     */
    private function totals(string $table, string $where, array $measureSpecs): array
    {
        if ($measureSpecs === []) {
            return [];
        }

        $select = array_map(
            static fn (array $m): string => sprintf('%s(`%s`) AS `%s`', $m['agg'], $m['column'], $m['alias']),
            $measureSpecs,
        );

        $sql = sprintf(
            'SELECT %s FROM %s%s',
            implode(', ', $select),
            $table,
            $where !== '' ? " WHERE {$where}" : '',
        );

        return $this->clickHouse->readQuery($sql)[0] ?? [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<array{column: string, agg: string, alias: string}>  $measureSpecs
     * @param  list<string>  $dimensions
     * @return array{column: string, direction: string}|null
     */
    private function resolveOrderBy(array $arguments, array $measureSpecs, array $dimensions): ?array
    {
        $requested = $arguments['order_by'] ?? null;

        if ($requested === null && $measureSpecs !== []) {
            $requested = $measureSpecs[0]['alias'];
        }

        if ($requested === null) {
            return null;
        }

        $known = array_merge($dimensions, array_map(static fn (array $m): string => $m['alias'], $measureSpecs));

        if (! in_array($requested, $known, true)) {
            return null;
        }

        $direction = ($arguments['order_direction'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';

        return ['column' => $requested, 'direction' => $direction];
    }

    /**
     * @param  list<string>  $known
     */
    private function unknownColumnMessage(string $column, array $known, string $label = 'столбец'): string
    {
        return sprintf(
            'В файле нет %s «%s». Настоящие столбцы: %s. Это ошибка запроса, а не сбой: возьми имя из списка и повтори вызов.',
            $label,
            $column,
            implode(', ', $known),
        );
    }
}
