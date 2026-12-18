<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\KnowsTheAssortment;
use App\DTO\Agent\ResolvedSubject;
use App\Exceptions\DataSourceUnavailableException;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlEscaper;
use App\Services\Analytics\SupplierGroups;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Services\Dashboards\FilterNames;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;

/**
 * Проверка значений отбора по категориальным колонкам до выполнения запроса.
 *
 * Живой дефект банка (Q026): модель построила отбор category = «молочка»,
 * в данных такого значения нет (есть «Молочные продукты»), запрос вернул
 * выручку 0 и долю 0, и ответ гласил «доля молочки в выручке сети — 0 %».
 * Ноль здесь не результат, а следствие неверного названия, и отличить его
 * от настоящего нуля читателю нечем.
 *
 * Проверяются только eq и in по колонкам с конечным набором значений
 * (enumerable в AnalyticsSchema: category, warehouse, unit, status).
 * Остальное — product_name, sku, document_id, даты, операторы contains,
 * word_starts, ne, gt и прочие — иная семантика и сюда не попадает.
 *
 * Исходы по каждому значению:
 *  - найдено после нормализации (регистр, ё/е, кавычки, пробелы) — подставляется
 *    написание из данных, поведение прежнее;
 *  - не найдено, но категория называется обиходным словом из словаря
 *    SubjectResolver («молочка») — подставляется категория и сообщается,
 *    как слово понято;
 *  - не найдено вовсе — значение отбрасывается, а если не осталось ни одного,
 *    запрос не выполняется.
 */
final class FilterValueResolver
{
    private const CHECKED_OPERATORS = ['eq', 'in'];

    /**
     * Колонки, где слово, стоящее в начале нескольких названий, раскрывается до них всех.
     *
     * Поставщики названы семействами («Туркуаз Арнест», «Туркуаз Рошен»). Склад и категория сюда не входят намеренно: город вместо
     * названия склада предлагает варианты и не считает молча по всем магазинам города — это решено отдельно и закреплено тестом.
     */
    private const EXPANDABLE_COLUMNS = ['supplier'];

    private const MAX_SUGGESTIONS = 5;

    /** Столько значений и меньше перечисляются все. */
    public const LIST_ALL_UP_TO = 25;

    /** Ниже этого сходства значение не предлагается как «возможно, имелось в виду». */
    private const MIN_SIMILARITY = 0.6;

    private const CACHE_TTL_SECONDS = 300;

    /** Предел значений справочника: колонка с тысячами значений не «конечный набор». */
    private const MAX_KNOWN_VALUES = 5000;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * Сверить значения отбора со справочником и подставить написание из данных.
     *
     * @param  array<string, mixed>  $arguments  аргументы инструмента
     * @return array{
     *     arguments: array<string, mixed>,
     *     resolutions: list<array{column: string, requested: string, resolved: string}>,
     *     not_found: list<array{column: string, requested: string, suggestions: list<string>, available_count: int, available_values?: list<string>}>,
     *     blocked: bool,
     *     expanded: list<string>,
     *     without_rows: list<array<string, mixed>>,
     *     supplier_matches: array<string, list<string>>
     * }
     */
    public function check(string $table, array $arguments): array
    {
        $result = ['arguments' => $arguments, 'resolutions' => [], 'not_found' => [], 'blocked' => false, 'expanded' => [], 'without_rows' => [], 'supplier_matches' => []];

        if (! $this->schema->hasTable($table) || ! is_array($arguments['filters'] ?? null)) {
            return $result;
        }

        $enumerable = $this->schema->enumerableColumns($table);
        $filters = array_values($arguments['filters']);

        foreach ($filters as $position => $filter) {
            if (! is_array($filter) || ! is_string($filter['column'] ?? null) || ! in_array($filter['column'], $enumerable, true)) {
                continue;
            }

            $operator = strtolower((string) ($filter['operator'] ?? 'eq'));

            if (! in_array($operator, self::CHECKED_OPERATORS, true)) {
                continue;
            }

            $key = array_key_exists('value', $filter) ? 'value' : 'values';
            $requested = $this->requestedValues($filter[$key] ?? null);

            if ($requested === null) {
                continue;
            }

            $known = $this->knownValues($table, $filter['column']);

            if ($known === []) {
                continue;
            }

            $outcome = $this->resolveFilter($filter['column'], $requested, $known, $table);

            array_push($result['resolutions'], ...$outcome['resolutions']);
            array_push($result['not_found'], ...$outcome['not_found']);
            array_push($result['without_rows'], ...$outcome['without_rows']);

            if ($filter['column'] === 'supplier') {
                $result['supplier_matches'] += $outcome['matches'];
            }

            if ($outcome['expanded']) {
                $result['expanded'][] = $filter['column'];
            }

            if ($outcome['values'] === []) {
                $result['blocked'] = true;

                continue;
            }

            $filters[$position][$key] = count($outcome['values']) === 1 && ! is_array($filter[$key]) ? $outcome['values'][0] : $outcome['values'];
            $filters[$position]['operator'] = count($outcome['values']) > 1 ? 'in' : $operator;
        }

        $result['arguments']['filters'] = $filters;

        return $result;
    }

    /**
     * Сверить именованные аргументы инструмента («category», «warehouse», список «warehouses»).
     *
     * Для инструментов без списка фильтров: аргументы превращаются в отборы eq/in, проверяются так же,
     * как отборы сводной таблицы, и возвращаются в аргументы в написании данных. Пустые и незаданные
     * аргументы не проверяются и запросов к витрине не порождают.
     *
     * @param  array<string, mixed>  $arguments  аргументы инструмента
     * @param  array<string, string>  $map  имя аргумента => колонка таблицы
     * @return array{
     *     arguments: array<string, mixed>,
     *     resolutions: list<array{column: string, requested: string, resolved: string}>,
     *     not_found: list<array{column: string, requested: string, suggestions: list<string>, available_count: int, available_values?: list<string>}>,
     *     blocked: bool
     * }
     */
    public function checkNamed(string $table, array $arguments, array $map): array
    {
        $filters = [];
        $names = [];

        foreach ($map as $argument => $column) {
            $raw = $arguments[$argument] ?? null;

            if (is_string($raw) && trim($raw) !== '') {
                $filters[] = ['column' => $column, 'operator' => 'eq', 'value' => $raw];
                $names[] = $argument;
            } elseif (is_array($raw) && $raw !== []) {
                $filters[] = ['column' => $column, 'operator' => 'in', 'value' => array_values($raw)];
                $names[] = $argument;
            }
        }

        $result = ['arguments' => $arguments, 'resolutions' => [], 'not_found' => [], 'blocked' => false];

        if ($filters === []) {
            return $result;
        }

        $check = $this->check($table, ['filters' => $filters]);
        $result['resolutions'] = $check['resolutions'];
        $result['not_found'] = $check['not_found'];
        $result['blocked'] = $check['blocked'];
        $result['without_rows'] = $check['without_rows'];

        foreach ($names as $position => $argument) {
            $value = $check['arguments']['filters'][$position]['value'] ?? null;

            $result['arguments'][$argument] = is_array($arguments[$argument])
                ? array_values((array) $value)
                : (is_array($value) ? (string) ($value[0] ?? '') : $value);
        }

        return $result;
    }

    /**
     * Поля ответа, когда значение отбора не найдено в данных: запрос не выполняется, нулей нет.
     *
     * Одинаковы у всех инструментов, чтобы модель читала их одним правилом.
     *
     * @param  array{resolutions: list<array{column: string, requested: string, resolved: string}>, not_found: list<array<string, mixed>>}  $check
     * @return array<string, mixed>
     */
    public function notFoundFields(string $table, array $check): array
    {
        $titles = [];
        $lines = [];
        $outsideScope = false;

        foreach ($check['not_found'] as $missing) {
            $label = $this->schema->hasTable($table) ? ($this->schema->columns($table)[$missing['column']]['label'] ?? $missing['column']) : $missing['column'];
            $titles[] = sprintf('«%s» (%s)', $missing['requested'], mb_strtolower((string) $label));

            // Под ограничением по категориям «нет» значит «нет среди закреплённых»: утверждать, что категории
            // нет в данных вообще, нельзя, а различать «нет» и «не ваша» ответом — значит раскрывать чужие категории.
            if (CategoryScope::active() !== null && $missing['column'] === 'category') {
                $outsideScope = true;
                $line = sprintf('%s «%s»: нет среди закреплённых за пользователем категорий, данные по ней ему не доступны.', $label, $missing['requested']);

                if (($missing['available_values'] ?? []) !== []) {
                    $line .= ' Закреплены: «'.implode('», «', $missing['available_values']).'».';
                }

                $lines[] = $line;

                continue;
            }

            $line = sprintf('%s «%s»: значения «%s» в данных нет.', $label, $missing['requested'], $missing['requested']);

            if ($missing['suggestions'] !== []) {
                $line .= ' Ближайшие существующие: «'.implode('», «', $missing['suggestions']).'».';
            } elseif (isset($missing['available_values'])) {
                $line .= ' Существуют: «'.implode('», «', $missing['available_values']).'».';
            }

            $lines[] = $line;
        }

        $fields = [
            'filter_value_not_found' => true,
            'filters_not_found' => $check['not_found'],
            'conclusion' => 'Расчёт не выполнялся: '.implode(' ', $lines),
            'answer_guidance' => 'Не называй ноль и не пиши, что показатель равен нулю, продаж или остатков не было: запрос не выполнялся, '
                .'потому что такого значения нет в данных. Скажи прямо, что '.implode(', ', $titles).' в данных не найдено, '
                .'и перечисли ближайшие существующие варианты из filters_not_found (suggestions, а если их нет — available_values). '
                .'Чтобы дать число, повтори запрос с точным значением из этого перечня; своих чисел вместо него не подставляй.'
                .($outsideScope ? ' Категорию, которой нет среди закреплённых, называй так: «не закреплена за вами, данные по ней вам не доступны»; не утверждай, что её нет в данных вообще.' : ''),
        ];

        if ($check['resolutions'] !== []) {
            $fields['filter_resolutions'] = $check['resolutions'];
        }

        return $fields;
    }

    /**
     * Дописать к ответу, как поняты названия отбора и какие из них в данных не найдены.
     *
     * @param  array<string, mixed>  $response  ответ success()
     * @param  array{resolutions: list<array{column: string, requested: string, resolved: string}>, not_found: list<array<string, mixed>>}  $check
     * @return array<string, mixed>
     */
    public function withNotes(array $response, array $check): array
    {
        $withoutRows = $check['without_rows'] ?? [];

        if (! is_array($response['data'] ?? null) || ($check['resolutions'] === [] && $check['not_found'] === [] && $withoutRows === [])) {
            return $response;
        }

        $guidance = [];

        if ($withoutRows !== []) {
            $response['data']['in_directory_without_rows'] = $withoutRows;
            $guidance[] = $this->withoutRowsGuidance($withoutRows);
            $response['data']['conclusion'] = trim($this->withoutRowsFacts($withoutRows).'. '.((string) ($response['data']['conclusion'] ?? '')));
        }

        if ($check['resolutions'] !== []) {
            $response['data']['filter_resolutions'] = $check['resolutions'];
            $understood = [];

            foreach ($check['resolutions'] as $item) {
                $understood[$item['requested']][] = '«'.$item['resolved'].'»';
            }

            $guidance[] = 'Названия в отборе понято так: '.implode('; ', array_map(
                static fn (string|int $requested, array $resolved): string => sprintf('«%s» → %s', $requested, implode(', ', $resolved)),
                array_keys($understood),
                $understood,
            )).'. Назови в ответе, как понято, и что расчёт сделан по этим значениям; если их несколько, перечисли каждое с его числом.';
        }

        if ($check['not_found'] !== []) {
            // Часть значений списка нашлась, часть — нет: расчёт сделан только по найденным.
            $response['data']['filters_not_found'] = $check['not_found'];
            $guidance[] = 'Часть значений отбора в данных не найдена ('.implode(', ', array_map(
                static fn (array $item): string => '«'.$item['requested'].'»',
                $check['not_found'],
            )).'): расчёт сделан только по найденным. Скажи об этом прямо и не включай ненайденные в итог.';
        }

        $response['data']['answer_guidance'] = trim(((string) ($response['data']['answer_guidance'] ?? '')).' '.implode(' ', $guidance));

        return $response;
    }

    /**
     * Указание для магазина, который есть в справочнике, а строк в таблице у него нет.
     *
     * @param  list<array{column: string, requested: string, resolved: string, last_row_date?: string|null, table_starts?: string|null}>  $withoutRows
     */
    private function withoutRowsGuidance(array $withoutRows): string
    {
        return $this->withoutRowsFacts($withoutRows).'. Расчёт выполнен с этим отбором. Если строк за период нет, не пиши, что такого магазина нет в базе '
            .'или что он не найден, и не называй это нулём по ошибке названия: скажи, что магазин есть, но за проверенный период '
            .'(назови его) данных по нему нет, и назови дату последней строки, если она дана.'
            .(CategoryScope::active() !== null ? ' Данные ограничены закреплёнными категориями: говори «в доступных вам данных».' : '');
    }

    /**
     * @param  list<array{column: string, requested: string, resolved: string, last_row_date?: string|null, table_starts?: string|null}>  $withoutRows
     */
    private function withoutRowsFacts(array $withoutRows): string
    {
        $facts = [];

        foreach ($withoutRows as $item) {
            $fact = sprintf('магазин «%s» есть в справочнике магазинов', $item['resolved']);
            $last = $item['last_row_date'] ?? null;
            $starts = $item['table_starts'] ?? null;

            if (is_string($last)) {
                $fact .= sprintf(', последняя строка по нему в этих данных — %s', self::russianDate($last));
            } elseif (is_string($starts)) {
                $fact .= sprintf(', но строк по нему в этих данных нет ни одной (данные загружены с %s)', self::russianDate($starts));
            }

            $facts[] = $fact;
        }

        return 'Проверено: '.implode('; ', $facts);
    }

    private static function russianDate(string $isoDate): string
    {
        $parts = explode('-', $isoDate);

        return count($parts) === 3 ? $parts[2].'.'.$parts[1].'.'.$parts[0] : $isoDate;
    }

    /**
     * Нормальная форма значения для сравнения: регистр, ё/е, кавычки, пробелы.
     */
    public static function normalize(string $value): string
    {
        $value = str_replace('ё', 'е', mb_strtolower($value));
        $value = (string) preg_replace('/[«»"“”„‟\'`´‘’]+/u', '', $value);
        $value = (string) preg_replace('/[\s\x{00A0}]+/u', ' ', $value);

        return trim($value, ' .,;:!?');
    }

    /**
     * Значения отбора как строки; null — отбор не по скалярам, проверять нечего.
     *
     * @return list<string>|null
     */
    private function requestedValues(mixed $raw): ?array
    {
        $values = is_array($raw) ? array_values($raw) : [$raw];
        $strings = [];

        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                return null;
            }

            $strings[] = (string) $value;
        }

        return $strings === [] ? null : $strings;
    }

    /**
     * @param  list<string>  $requested
     * @param  list<string>  $known
     * @return array{
     *     values: list<string>,
     *     resolutions: list<array{column: string, requested: string, resolved: string}>,
     *     not_found: list<array{column: string, requested: string, suggestions: list<string>, available_count: int, available_values?: list<string>}>,
     *     expanded: bool,
     *     matches: array<string, list<string>>,
     *     without_rows: list<array<string, mixed>>
     * }
     */
    private function resolveFilter(string $column, array $requested, array $known, string $table): array
    {
        $index = [];

        foreach ($known as $value) {
            $index[self::normalize($value)][] = $value;
        }

        $values = [];
        $resolutions = [];
        $notFound = [];
        $expanded = false;
        $refreshed = false;
        $withoutRows = [];
        $matchesByRequest = [];

        foreach ($requested as $value) {
            $matches = $index[self::normalize($value)] ?? null;

            if ($matches === null && ! $refreshed) {
                $refreshed = true;

                // Перечень мог устареть: значение появилось после кэширования. Перед отказом читаем заново.
                $fresh = $this->knownValues($table, $column, true);

                if ($fresh !== $known) {
                    $known = $fresh;
                    $index = [];

                    foreach ($known as $item) {
                        $index[self::normalize($item)][] = $item;
                    }

                    $matches = $index[self::normalize($value)] ?? null;
                }
            }

            $family = in_array($column, self::EXPANDABLE_COLUMNS, true) ? $this->nameFamily($value, $known, $matches !== null) : [];

            if ($matches !== null && count($family) < 2) {
                // Совпавшее написание: точное, если есть, иначе все варианты, различающиеся только регистром.
                $matchesByRequest[$value] = in_array($value, $matches, true) ? [$value] : $matches;
                array_push($values, ...$matchesByRequest[$value]);

                continue;
            }

            $colloquial = $column === 'category' ? $this->colloquialCategory($value, $known) : null;

            if ($colloquial !== null) {
                $values[] = $colloquial;
                $resolutions[] = ['column' => $column, 'requested' => $value, 'resolved' => $colloquial];

                continue;
            }

            if ($family !== []) {
                $matchesByRequest[$value] = $family;

                foreach ($family as $name) {
                    $values[] = $name;
                    $resolutions[] = ['column' => $column, 'requested' => $value, 'resolved' => $name];
                }

                $expanded = $expanded || count($family) > 1;

                continue;
            }

            // Магазин, названный не так, как в данных, но однозначно: «34мкр» вместо «Магазин Амид-12 (34 мкр.)», «магазина 8».
            // Модель передаёт название в том виде, как его написал человек, и отказ «такого значения нет» при существующем
            // магазине оставлял вопрос без ответа. Однозначное название приводится к записи данных и называется в ответе;
            // двусмысленное («8мкр» — два магазина) по-прежнему не угадывается.
            if ($column === 'warehouse') {
                $fits = FilterNames::fitting($value, $known);

                if (count($fits) === 1) {
                    $values[] = $fits[0];
                    $resolutions[] = ['column' => $column, 'requested' => $value, 'resolved' => $fits[0]];

                    continue;
                }
            }

            // «Магазин Амид- 9» есть в справочнике магазинов, но последние чеки у него в январе, а витрина продаж начинается
            // с сентября: в продажах его нет. «Такого магазина нет в данных» здесь ложь — магазин есть, нет строк за период.
            // Значение остаётся в отборе, запрос выполняется и честно возвращает пустоту, а ответ говорит, что проверено.
            $store = $column === 'warehouse' ? $this->storeInDirectory($value) : null;

            if ($store !== null) {
                $values[] = $store;
                $withoutRows[] = ['column' => $column, 'requested' => $value, 'resolved' => $store] + $this->lastRowOf($table, $store);

                continue;
            }

            $notFound[] = $this->describeMissing($column, $value, $known);
        }

        return [
            'values' => array_values(array_unique($values)),
            'resolutions' => $resolutions,
            'not_found' => $notFound,
            'expanded' => $expanded,
            'without_rows' => $withoutRows,
            'matches' => $matchesByRequest,
        ];
    }

    /**
     * Название магазина из справочника магазинов в его написании; null — в справочнике такого нет или он не ответил.
     */
    private function storeInDirectory(string $requested): ?string
    {
        $normalized = self::normalize($requested);

        foreach ($this->storeDirectory() as $name) {
            // Магазин вне области пользователя для него не существует: ни название, ни «есть, но без строк» не раскрываются.
            if (self::normalize($name) === $normalized && StoreScope::allows($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Названия справочника магазинов (analytics.stores): там и магазины, у которых в витрине нет ни одной строки.
     *
     * @return list<string>
     */
    private function storeDirectory(): array
    {
        // Справочник не ответил — значит, проверить, есть ли такой магазин, не удалось. Пустой список читался бы как
        // «такого магазина нет», и ответ утверждал бы то, чего источник не подтвердил: отказ источника идёт дальше.
        /** @var list<string> $names */
        $names = Cache::remember('analytics:store-directory', self::CACHE_TTL_SECONDS, function (): array {
            $rows = $this->clickHouse->readQuery(sprintf(
                'SELECT DISTINCT name FROM %s.stores WHERE name != %s ORDER BY name LIMIT %d',
                (string) config('services.clickhouse.database', 'analytics'),
                SqlEscaper::literal(''),
                self::MAX_KNOWN_VALUES,
            ));

            return array_values(array_filter(array_map(static fn (array $row): string => (string) ($row['name'] ?? ''), $rows), static fn (string $name): bool => $name !== ''));
        });

        if ($names === []) {
            Cache::forget('analytics:store-directory');
        }

        return $names;
    }

    /**
     * Когда у магазина последняя строка в таблице и с какой даты таблица вообще заполнена — за всё время, не за период вопроса.
     *
     * @return array{last_row_date?: string|null, table_starts?: string|null}
     */
    private function lastRowOf(string $table, string $store): array
    {
        $dateColumn = $this->schema->dateColumn($table);

        if ($dateColumn === null) {
            return [];
        }

        try {
            $rows = $this->clickHouse->readQuery(sprintf(
                'SELECT countIf(warehouse = %1$s) AS store_rows, maxIf(%2$s, warehouse = %1$s) AS store_last_date, min(%2$s) AS table_first_date FROM %3$s WHERE 1 = 1%4$s',
                SqlEscaper::literal($store),
                $dateColumn,
                $this->schema->qualifiedName($table),
                AccessScope::andCondition($table),
            ));
        } catch (DataSourceUnavailableException) {
            return [];
        }

        $row = $rows[0] ?? [];
        $date = static fn (mixed $value): ?string => is_string($value) && $value !== '' && ! str_starts_with($value, '1970') ? substr($value, 0, 10) : null;

        return [
            'last_row_date' => (int) ($row['store_rows'] ?? 0) > 0 ? $date($row['store_last_date'] ?? null) : null,
            'table_starts' => $date($row['table_first_date'] ?? null),
        ];
    }

    /**
     * Категория по разговорному названию — тем же разбором, что и у вопроса пользователя.
     *
     * Словарь («молочка», «алкоголь», «табак», «заморозка» и основы слов) живёт в SubjectResolver
     * и здесь не дублируется: ему подставляется справочник реальных категорий.
     * Принимается только однословное название и только если категория единственная:
     * «продукты питания» не должно молча стать «Детским питанием».
     *
     * @param  list<string>  $categories
     */
    private function colloquialCategory(string $requested, array $categories): ?string
    {
        $normalized = self::normalize($requested);

        if ($normalized === '' || str_contains($normalized, ' ')) {
            return null;
        }

        $subject = (new SubjectResolver($this->categoryAssortment($categories)))->resolve($normalized);

        if ($subject === null || $subject->source !== ResolvedSubject::IN_CATEGORY || ! in_array($subject->term, $categories, true)) {
            return null;
        }

        return $subject->term;
    }

    /**
     * Значения справочника, в которых названное слово стоит целым словом: «Туркуаз» → «Туркуаз Арнест», «Туркуаз Рошен».
     *
     * Граница слова — не буква и не цифра, поэтому «Колгейт» найдёт «Туркуаз Колгейт-Палмалив», но не «Колгейтовский».
     * Слишком короткое слово, слово без букв и слово, под которое подпадает больше значений, чем перечисляется целиком,
     * не раскрываются: это уже не название, а случайное совпадение.
     *
     * @param  list<string>  $known
     * @return list<string>
     */
    private function nameFamily(string $requested, array $known, bool $hasExactMatch): array
    {
        $needle = self::normalize($requested);

        if (mb_strlen($needle) < 3 || preg_match('/\p{L}/u', $needle) !== 1) {
            return [];
        }

        $groups = new SupplierGroups;
        $word = $groups->groupWord($requested);

        if ($word !== null && self::normalize($word) === $needle) {
            $byPrefix = array_values(array_filter($known, static fn (string $name): bool => self::normalize($groups->groupWord($name) ?? '') === $needle));

            if ($byPrefix !== []) {
                return count($byPrefix) <= (int) config('chat.supplier_groups.max_family', 100) ? $byPrefix : [];
            }
        }

        if ($hasExactMatch || ($word === null && ! str_contains($needle, ' '))) {
            return [];
        }

        $pattern = '/(?<![\p{L}\d])'.preg_quote($needle, '/').'(?![\p{L}\d])/u';
        $matches = [];

        foreach ($known as $value) {
            if (preg_match($pattern, self::normalize($value)) === 1) {
                $matches[] = $value;
            }
        }

        return count($matches) <= self::LIST_ALL_UP_TO ? $matches : [];
    }

    /**
     * @param  list<string>  $known
     * @return array{column: string, requested: string, suggestions: list<string>, available_count: int, available_values?: list<string>}
     */
    private function describeMissing(string $column, string $requested, array $known): array
    {
        $needle = self::normalize($requested);
        $scored = [];

        foreach ($known as $value) {
            $score = $this->similarity($needle, self::normalize($value));

            if ($score >= self::MIN_SIMILARITY) {
                $scored[$value] = $score;
            }
        }

        uksort($scored, static fn (string $a, string $b): int => [$scored[$b], $a] <=> [$scored[$a], $b]);

        $entry = [
            'column' => $column,
            'requested' => $requested,
            'suggestions' => array_slice(array_keys($scored), 0, self::MAX_SUGGESTIONS),
            'available_count' => count($known),
        ];

        if (count($known) <= self::LIST_ALL_UP_TO) {
            $entry['available_values'] = $known;
        }

        return $entry;
    }

    /**
     * Сходство двух нормализованных строк от 0 до 1: вхождение, общее начало слов, расстояние Левенштейна.
     */
    private function similarity(string $needle, string $candidate): float
    {
        if ($needle === '' || $candidate === '') {
            return 0.0;
        }

        if (mb_strlen($needle) >= 3 && (str_contains($candidate, $needle) || str_contains($needle, $candidate))) {
            return 1.0;
        }

        // Каждое слово названного значения ищет себе пару среди слов кандидата; оценка — среднее по словам,
        // взвешенное длиной: «молочная продукция» ближе к «Молочные продукты», чем к «Алкогольная продукция».
        $weight = 0;
        $sum = 0.0;

        foreach (explode(' ', $needle) as $word) {
            if (mb_strlen($word) < 3) {
                continue;
            }

            $bestForWord = 0.0;

            foreach (explode(' ', $candidate) as $other) {
                if (mb_strlen($other) < 3) {
                    continue;
                }

                $prefix = $this->commonPrefix($word, $other);
                $shorter = min(mb_strlen($word), mb_strlen($other));

                if ($prefix >= 4 || ($prefix >= 3 && $shorter <= 4)) {
                    $bestForWord = max($bestForWord, 0.7 + 0.3 * $prefix / max(mb_strlen($word), mb_strlen($other)));
                }
            }

            $weight += mb_strlen($word);
            $sum += $bestForWord * mb_strlen($word);
        }

        $best = $weight > 0 ? $sum / $weight : 0.0;

        $length = max(mb_strlen($needle), mb_strlen($candidate));

        return max($best, 1 - $this->distance($needle, $candidate) / $length);
    }

    private function commonPrefix(string $a, string $b): int
    {
        $left = mb_str_split($a);
        $right = mb_str_split($b);
        $length = 0;

        while (isset($left[$length], $right[$length]) && $left[$length] === $right[$length]) {
            $length++;
        }

        return $length;
    }

    /** Расстояние Левенштейна по символам, а не по байтам: кириллица в UTF-8 двухбайтная. */
    private function distance(string $a, string $b): int
    {
        $left = mb_str_split($a);
        $right = mb_str_split($b);
        $previous = range(0, count($right));

        foreach ($left as $i => $charA) {
            $current = [$i + 1];

            foreach ($right as $j => $charB) {
                $current[$j + 1] = min($previous[$j + 1] + 1, $current[$j] + 1, $previous[$j] + ($charA === $charB ? 0 : 1));
            }

            $previous = $current;
        }

        return $previous[count($right)];
    }

    /**
     * Существующие значения колонки в написании данных.
     *
     * Пустой список означает «проверить нечем»: колонка пуста, значений слишком много
     * или витрина не ответила, — отбор тогда выполняется как прежде.
     *
     * @return list<string>
     */
    private function knownValues(string $table, string $column, bool $fresh = false): array
    {
        // Под ограничением по категориям список значений свой: другим категориям он не принадлежит
        // и в общий кэш попасть не должен.
        $scope = AccessScope::active();
        $key = 'analytics:filter-values:'.$table.':'.$column.($scope->isRestricted() ? ':scope:'.$scope->hash : '');

        if ($column === 'category') {
            $key .= ':complete';
        }
        if ($fresh) {
            Cache::forget($key);
        }

        /** @var list<string> $values */
        $values = Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($table, $column): array {
            $rows = $this->clickHouse->readQuery(sprintf(
                'SELECT DISTINCT %1$s AS value FROM %2$s WHERE %1$s != %3$s%5$s ORDER BY value%4$s',
                $column,
                $this->schema->qualifiedName($table),
                SqlEscaper::literal(''),
                $column === 'category' ? '' : ' LIMIT '.(self::MAX_KNOWN_VALUES + 1),
                AccessScope::andCondition($table),
            ));

            $values = [];

            foreach ($rows as $row) {
                $value = (string) ($row['value'] ?? '');

                if ($value !== '') {
                    $values[] = $value;
                }
            }

            return $values;
        });

        if ($values === []) {
            Cache::forget($key);
        }

        return $column !== 'category' && count($values) > self::MAX_KNOWN_VALUES ? [] : $values;
    }

    /**
     * Справочник, у которого известны только категории: остального SubjectResolver здесь не спрашивает.
     *
     * @param  list<string>  $categories
     */
    private function categoryAssortment(array $categories): KnowsTheAssortment
    {
        return new class($categories) implements KnowsTheAssortment
        {
            /**
             * @param  list<string>  $categories
             */
            public function __construct(private readonly array $categories) {}

            public function countInProductNames(array $stems): array
            {
                return array_fill_keys($stems, 0);
            }

            public function categories(): array
            {
                return $this->categories;
            }

            public function warehouses(): array
            {
                return [];
            }

            public function countNamesEndingWith(array $suffixes): array
            {
                return array_fill_keys($suffixes, 0);
            }

            public function countNamesWithAllStems(array $stems): int
            {
                return 0;
            }

            public function countNamesInCategories(array $categories, array $stems): int
            {
                return 0;
            }

            public function namesMatching(string $quoted, array $stems, ?string $suffix): array
            {
                return [];
            }

            public function matchingSku(string $code): ?string
            {
                return null;
            }

            public function categoryOfNameStem(string $stem): ?string
            {
                return null;
            }
        };
    }

    /** @return list<string> */
    public function categoriesFor(string $table, bool $refresh = false): array
    {
        return $this->knownValues($table, 'category', $refresh);
    }
}
