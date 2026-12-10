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
                .'придуманное имя будет отклонено. Сравнение значений («сравни А и Б», «чем отличаются») — '
                .'тот же вызов: показатель с разрезом по столбцу значений (dimensions), нужные строки возьми из ответа. '
                .'Вопрос «что продаётся мало / хуже всего / слабо» без названного показателя неоднозначен: '
                .'посчитай два списка — по количеству и по выручке (или сумме), если в файле есть оба столбца, '
                .'и скажи в ответе прямо, что слово «мало» понято двумя способами, и назови оба.',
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
                    'order_by' => ['type' => 'string', 'description' => 'По чему сортировать: столбец разреза или столбец показателя '
                        .'(тогда по его итогу, например «Выручка» при sum). Для «больше всего», «топ N», '
                        .'«меньше всего» задай вместе с order_direction и limit.'],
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
            $orderBy = $this->resolveOrderBy($arguments, $measureSpecs, $dimensions, $dataset);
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
            $rows = array_map(
                fn (array $row): array => $this->roundedAverages($row, $measureSpecs),
                $this->clickHouse->readQuery($sql),
            );
            $totals = $this->totals($table, $where, $measureSpecs);
            $matchingRows = (int) ($totals['matching_rows'] ?? 0);
            unset($totals['matching_rows']);
            $totals = $this->roundedAverages($totals, $measureSpecs);
            $textMatches = $this->textFilterMatches($table, $filters, $dataset);
            $emptyResult = $matchingRows === 0 ? $this->describeEmptyResult($table, $dataset, $filters) : null;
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
            ...($textMatches === [] ? [] : ['text_filter_matches' => $textMatches]),
            ...($emptyResult === null ? [] : ['empty_result' => $emptyResult]),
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
                'contains' => $this->containsCondition($column, (string) $filter['value']),
            };
        }

        return implode(' AND ', $parts);
    }

    /**
     * Вхождение текста без учёта регистра и пробелов: в файле «Амид- 4 (Шелкокомбинат)», а спрашивают «Амид-4».
     * Прежде такой отбор молча не находил ничего, и ответ звучал «выручка не указана» при живых 106 тысячах.
     */
    private function containsCondition(string $column, string $value): string
    {
        $needle = (string) preg_replace('/\s+/u', '', $value);

        if ($needle === '') {
            return 'positionCaseInsensitiveUTF8('.$column.', '.SqlEscaper::literal($value).') > 0';
        }

        return sprintf(
            'positionCaseInsensitiveUTF8(replaceRegexpAll(%s, %s, \'\'), %s) > 0',
            $column,
            SqlEscaper::literal('\\s+'),
            SqlEscaper::literal($needle),
        );
    }

    /**
     * С какими значениями столбца совпал отбор по тексту.
     *
     * «Амид-1» входит и в «Амид-1», и в «Амид-19»: итог тогда сложен из нескольких магазинов, а читается
     * как один. Модель получает перечень совпавших значений и обязана назвать его в ответе.
     *
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     * @return list<array<string, mixed>>
     */
    private function textFilterMatches(string $table, array $filters, UploadedDataset $dataset): array
    {
        $labels = [];

        foreach ($dataset->columns ?? [] as $column) {
            $labels[$column['name']] = (string) ($column['label'] ?? $column['name']);
        }

        $found = [];

        foreach ($filters as $filter) {
            if ($filter['operator'] !== 'contains' || $filter['type'] === 'number' || $filter['type'] === 'date') {
                continue;
            }

            $values = $this->clickHouse->readQuery(sprintf(
                'SELECT DISTINCT toString(`%1$s`) AS value FROM %2$s WHERE %3$s ORDER BY value LIMIT 21',
                $filter['column'],
                $table,
                $this->compileWhere([$filter]),
            ));
            $matched = array_map(static fn (array $row): string => (string) $row['value'], $values);

            $squash = static fn (string $text): string => mb_strtolower((string) preg_replace('/\s+/u', '', $text));

            // Совпало ровно то, что названо, — сказать нечего.
            if ($matched === [] || (count($matched) === 1 && $squash($matched[0]) === $squash((string) $filter['value']))) {
                continue;
            }

            $more = count($matched) > 20;
            $matched = array_slice($matched, 0, 20);
            $column = $labels[$filter['column']] ?? $filter['column'];

            $found[] = [
                'column' => $column,
                'text' => (string) $filter['value'],
                'matched_values' => $matched,
                'more_than_listed' => $more,
                'note' => count($matched) === 1
                    ? sprintf(
                        'Отбор «%s» нашёл в столбце «%s» одно значение: «%s». Назови в ответе, что посчитано именно по нему.',
                        (string) $filter['value'],
                        $column,
                        $matched[0],
                    )
                    : sprintf(
                        'Отбор «%s» совпал с несколькими значениями столбца «%s»%s: итог сложен из всех них. '
                        .'Назови это в ответе; если нужно одно значение — повтори запрос с его полным названием (operator eq).',
                        (string) $filter['value'],
                        $column,
                        $more ? ' (показаны первые 20)' : '',
                    ),
            ];
        }

        return $found;
    }

    /**
     * Что сказать, когда по отбору нет ни одной строки: за какие даты файл и какие значения в нём есть.
     * Голое «данные не найдены» не отличало «товара нет» от «в файле другой месяц».
     *
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     * @return array<string, mixed>
     */
    private function describeEmptyResult(string $table, UploadedDataset $dataset, array $filters): array
    {
        $periods = [];

        foreach ($dataset->columns ?? [] as $column) {
            if (($column['type'] ?? null) !== 'date') {
                continue;
            }

            $range = $this->clickHouse->readQuery(sprintf(
                'SELECT toString(min(`%1$s`)) AS first, toString(max(`%1$s`)) AS last FROM %2$s',
                $column['name'],
                $table,
            ))[0] ?? null;

            if ($range !== null) {
                $periods[] = sprintf('%s: с %s по %s', $column['label'] ?? $column['name'], $range['first'], $range['last']);
            }
        }

        $elsewhere = $this->textFoundInOtherColumns($table, $filters, $dataset);

        return [
            'note' => 'В файле нет ни одной строки под этот отбор. '
                .($this->hasContradictingFilters($filters) ? 'Два отбора по одному столбцу с разными значениями соединены «И» — такой строки быть не может. '
                    .'Для сравнения значений возьми этот столбец в dimensions и выбери нужные строки из результата. ' : '')
                .($elsewhere === [] ? '' : implode(' ', $elsewhere).' ')
                .($periods === [] ? '' : 'Что есть в файле — '.implode('; ', $periods).'. ')
                .'Скажи пользователю, что именно в файле отсутствует (период или значение), и не подставляй числа из другого источника.',
        ];
    }

    /**
     * Два отбора одного столбца с разными значениями («Магазин = А» и «Магазин = Б», или «содержит А» и «содержит Б»):
     * вместе, через «И», они пусты всегда — так модель записывала «сравни А и Б».
     *
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     */
    private function hasContradictingFilters(array $filters): bool
    {
        $squash = static fn (mixed $value): string => mb_strtolower((string) preg_replace('/\s+/u', '', (string) $value));
        $seen = [];

        foreach ($filters as $filter) {
            if (! in_array($filter['operator'], ['eq', 'contains'], true) || $filter['type'] !== 'string') {
                continue;
            }

            $value = $squash($filter['value']);

            foreach ($seen[$filter['column']] ?? [] as [$operator, $other]) {
                // Подстрока другого значения («Амид-1» и «Амид-19») ещё может совпасть с одной строкой.
                $nested = $operator === 'contains' && $filter['operator'] === 'contains'
                    && ($value === $other || str_contains($value, $other) || str_contains($other, $value));

                if (! $nested && $value !== $other) {
                    return true;
                }
            }

            $seen[$filter['column']][] = [$filter['operator'], $value];
        }

        return false;
    }

    /**
     * Искомый текст нашёлся в другом столбце: «Амид-19» отбирали по «Товару», а это значение столбца «Магазин».
     * Пустой отбор по неверному столбцу читался как «такого нет в файле», и это была неправда.
     *
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     * @return list<string>
     */
    private function textFoundInOtherColumns(string $table, array $filters, UploadedDataset $dataset): array
    {
        $found = [];

        foreach ($filters as $filter) {
            if (! in_array($filter['operator'], ['contains', 'eq'], true) || $filter['type'] !== 'string') {
                continue;
            }

            // Искомое «Амид-19», отобранное точным равенством по «Товару», в «Магазине» стоит частью длинного названия.
            $filter['operator'] = 'contains';

            foreach ($dataset->columns ?? [] as $column) {
                if ($column['name'] === $filter['column'] || ($column['type'] ?? null) !== 'string') {
                    continue;
                }

                $values = $this->clickHouse->readQuery(sprintf(
                    'SELECT DISTINCT toString(`%1$s`) AS value FROM %2$s WHERE %3$s ORDER BY value LIMIT 5',
                    $column['name'],
                    $table,
                    $this->compileWhere([['column' => $column['name']] + $filter]),
                ));

                if ($values === []) {
                    continue;
                }

                $found[] = sprintf(
                    'Текст «%s» есть в другом столбце — «%s» (например: %s). Повтори запрос с отбором по нему.',
                    (string) $filter['value'],
                    $column['label'] ?? $column['name'],
                    implode('; ', array_map(static fn (array $row): string => '«'.$row['value'].'»', $values)),
                );
            }
        }

        return $found;
    }

    /**
     * Среднее приходит из ClickHouse с хвостом знаков («970,8863…»), и модель пересказывала его как есть.
     * Округляет код, а не модель: копейки для денег, четыре знака для долей меньше единицы.
     *
     * @param  array<string, mixed>  $row
     * @param  list<array{column: string, agg: string, alias: string}>  $measureSpecs
     * @return array<string, mixed>
     */
    private function roundedAverages(array $row, array $measureSpecs): array
    {
        foreach ($measureSpecs as $spec) {
            $value = $row[$spec['alias']] ?? null;

            if ($spec['agg'] === 'avg' && is_numeric($value)) {
                $row[$spec['alias']] = round((float) $value, abs((float) $value) >= 1 ? 2 : 4);
            }
        }

        return $row;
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
        $select[] = 'count() AS `matching_rows`';

        $sql = sprintf(
            'SELECT %s FROM %s%s',
            implode(', ', $select),
            $table,
            $where !== '' ? " WHERE {$where}" : '',
        );

        return $this->clickHouse->readQuery($sql)[0] ?? [];
    }

    /**
     * Порядок строк. Названное моделью имя, которое не удалось понять, — отказ, а не молчаливый пропуск:
     * без ORDER BY «первый магазин по выручке» с LIMIT 1 выходил случайной строкой группы. Живой прогон
     * на файле: «какой магазин принёс больше всего» назвал четвёртый по выручке с её числом.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<array{column: string, agg: string, alias: string}>  $measureSpecs
     * @param  list<string>  $dimensions
     * @return array{column: string, direction: string}|null
     *
     * @throws InvalidArgumentException
     */
    private function resolveOrderBy(array $arguments, array $measureSpecs, array $dimensions, UploadedDataset $dataset): ?array
    {
        $requested = $arguments['order_by'] ?? null;
        $requested = is_string($requested) && trim($requested) !== '' ? trim($requested) : null;
        $direction = ($arguments['order_direction'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';

        if ($requested === null) {
            return $measureSpecs === [] ? null : ['column' => $measureSpecs[0]['alias'], 'direction' => $direction];
        }

        $column = $this->orderColumn($requested, $measureSpecs, $dimensions, $dataset);

        if ($column === null) {
            $aliases = array_map(static fn (array $m): string => $m['alias'], $measureSpecs);

            throw new InvalidArgumentException(sprintf(
                'Сортировать по «%s» нельзя. Допустимо: %s. Это ошибка запроса, а не сбой: назови одно из этих '
                .'имён (или столбец показателя, тогда сортировка пойдёт по его итогу) либо не указывай order_by.',
                $requested,
                implode(', ', array_merge($dimensions, $aliases)),
            ));
        }

        return ['column' => $column, 'direction' => $direction];
    }

    /**
     * Что на самом деле названо в order_by: псевдоним показателя, столбец разреза или столбец показателя.
     * Модель не видит псевдонимов вида `sum_vyruchka_0`, поэтому шлёт `sum_vyruchka`, `Выручка` или `sum_Выручка`.
     *
     * @param  list<array{column: string, agg: string, alias: string}>  $measureSpecs
     * @param  list<string>  $dimensions
     */
    private function orderColumn(string $requested, array $measureSpecs, array $dimensions, UploadedDataset $dataset): ?string
    {
        foreach ($dimensions as $dimension) {
            if ($dimension === $requested) {
                return $dimension;
            }
        }

        foreach ($measureSpecs as $spec) {
            if ($spec['alias'] === $requested) {
                return $spec['alias'];
            }
        }

        // «sum_vyruchka», «sum(Выручка)», «sum_Выручка_0»: действие и столбец.
        if (preg_match('/^(sum|avg|min|max|count)[\s_(]+(.+?)\)?(?:_\d+)?$/iu', $requested, $parts) === 1) {
            $column = $dataset->resolveColumnName($parts[2]);

            foreach ($measureSpecs as $spec) {
                if ($column !== null && $spec['column'] === $column && $spec['agg'] === mb_strtolower($parts[1])) {
                    return $spec['alias'];
                }
            }
        }

        // Просто столбец: разреза — по нему самому, показателя — по его итогу, если он один.
        $column = $dataset->resolveColumnName($requested);

        if ($column === null) {
            return null;
        }

        if (in_array($column, $dimensions, true)) {
            return $column;
        }

        $matching = array_values(array_filter($measureSpecs, static fn (array $spec): bool => $spec['column'] === $column));

        return count($matching) === 1 ? $matching[0]['alias'] : null;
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
