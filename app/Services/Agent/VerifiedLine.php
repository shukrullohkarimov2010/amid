<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Analytics\AnalyticsSchema;

/**
 * Строка «Проверено: источник, период, фильтры, формула» под ответом.
 *
 * Собирается кодом из выполненных запросов, а не моделью: по ней человек сверяет, что посчитано именно то, о чём он
 * спрашивал. Добавляется после проверки ответа и вырезается из истории разговора, чтобы модель не писала такие
 * строки сама.
 */
final class VerifiedLine
{
    private const PREFIX = 'Проверено: источник — ';

    /** Сколько значений отбора перечислять; остальные названы числом. */
    private const VALUES_SHOWN = 3;

    /** Сколько формул называть: строка должна оставаться короткой. */
    private const FORMULAS_SHOWN = 3;

    private const SALES_FORMULAS = [
        'revenue' => 'выручка = сумма по строкам чеков, возвраты вычтены',
        'cost' => 'себестоимость = сумма по строкам чеков',
        'margin' => 'маржа = выручка − себестоимость',
        'margin_percent' => 'рентабельность = маржа / выручка × 100',
        'markup_percent' => 'наценка = маржа / себестоимость × 100',
        'quantity' => 'количество = сумма по строкам чеков',
        'orders_count' => 'чеки = число разных чеков',
        'average_check' => 'средний чек = выручка / число чеков',
        'average_price' => 'средняя цена = выручка / количество',
    ];

    /** Расчёты не через run_pivot_query: откуда они берут данные. Прочие инструменты строку не получают. */
    private const ANALYSIS_SOURCES = [
        'analyze_trend' => 'Продажи',
        'abc_xyz_analysis' => 'Продажи',
        'analyze_average_check' => 'Продажи',
        'detect_anomalies' => 'Продажи',
        'explain_change' => 'Продажи',
        'basket_analysis' => 'Продажи',
        'inventory_analytics' => 'Остатки и продажи',
    ];

    private const COLUMNS = [
        'warehouse' => 'магазин',
        'category' => 'категория',
        'product_name' => 'товар',
        'sku' => 'артикул',
    ];

    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Строка по выполненным расчётам; пусто, если расчёта по витрине не было.
     *
     * @param  array<int, ToolCall|array<string, mixed>>  $toolCalls
     */
    public function for(array $toolCalls): string
    {
        $sources = $periods = $filters = $formulas = [];
        $scoped = false;

        foreach ($toolCalls as $call) {
            $call = $call instanceof ToolCall ? ['name' => $call->name, 'arguments' => $call->arguments, 'result' => $call->result] : $call;
            $name = (string) ($call['name'] ?? '');
            $data = $call['result']['data'] ?? null;

            if (($call['result']['success'] ?? false) !== true || ! is_array($data)) {
                continue;
            }

            $pivot = $name === 'run_pivot_query';
            $table = $pivot ? (string) ($data['table'] ?? '') : AnalyticsSchema::TABLE_SALES;

            if ($pivot ? ! $this->schema->hasTable($table) : (! isset(self::ANALYSIS_SOURCES[$name]) || ! isset($data['period']['start']))) {
                continue;
            }

            $sources[] = $pivot ? (string) $this->schema->table($table)['label'] : self::ANALYSIS_SOURCES[$name];
            // У запасов период — окно спроса: сам остаток берётся текущий.
            $periods[] = $name === 'inventory_analytics'
                ? 'спрос за '.$this->period($table, $data).', остатки на момент последней выгрузки'
                : $this->period($table, $data);
            $scoped = $scoped || isset($data['category_scope']);

            foreach ($this->filtersOf((array) ($call['arguments'] ?? [])) as $filter) {
                $filters[] = $this->filter($table, $filter);
            }

            if ($pivot) {
                foreach (array_keys((array) ($data['measures'] ?? [])) as $measure) {
                    $formulas[] = $this->formula($table, (string) $measure);
                }
            } elseif ($name === 'analyze_average_check') {
                $formulas[] = self::SALES_FORMULAS['average_check'];
            } elseif (is_string($data['measure_label'] ?? null)) {
                $formulas[] = 'показатель «'.mb_strtolower($data['measure_label']).'»';
            }
        }

        if ($sources === []) {
            return '';
        }

        $filters = array_values(array_unique(array_filter($filters)));

        if ($scoped) {
            $filters[] = 'только закреплённые за вами категории';
        }

        $parts = [
            self::PREFIX.implode(', ', array_unique($sources)),
            'период — '.implode(', ', array_unique($periods)),
            'отбор — '.($filters === [] ? 'нет' : implode(', ', $filters)),
        ];

        $formulas = array_slice(array_values(array_unique(array_filter($formulas))), 0, self::FORMULAS_SHOWN);

        if ($formulas !== []) {
            $parts[] = 'формула — '.implode(', ', $formulas);
        }

        return implode('; ', $parts).'.';
    }

    /**
     * Ответ с добавленной строкой; без расчётов — без изменений.
     *
     * @param  array<int, ToolCall|array<string, mixed>>  $toolCalls
     */
    public function appendTo(string $answer, array $toolCalls): string
    {
        $line = config('chat.verified_line', true) ? $this->for($toolCalls) : '';

        return $line === '' ? $answer : rtrim(self::strip($answer))."\n\n".$line;
    }

    /**
     * Ответ без строки «Проверено» в конце: такой он идёт в историю для модели.
     */
    public static function strip(string $answer): string
    {
        return (string) preg_replace('/\n*'.preg_quote(self::PREFIX, '/').'[^\n]*\s*\z/u', '', $answer);
    }

    /**
     * Отборы запроса: список filters и отдельные аргументы «категория» и «магазин» у аналитических инструментов.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    private function filtersOf(array $arguments): array
    {
        $filters = array_values(array_filter((array) ($arguments['filters'] ?? []), 'is_array'));

        foreach (['category' => 'category', 'warehouse' => 'warehouse', 'warehouses' => 'warehouse'] as $argument => $column) {
            if (! empty($arguments[$argument])) {
                $filters[] = ['column' => $column, 'operator' => 'in', 'value' => $arguments[$argument]];
            }
        }

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function period(string $table, array $data): string
    {
        $start = $data['period']['start'] ?? null;
        $end = $data['period']['end'] ?? null;

        if ($this->schema->dateColumn($table) === null || ! is_string($start) || ! is_string($end)) {
            return 'на момент последней выгрузки';
        }

        $text = $start === $end ? $this->date($start) : $this->date($start).'–'.$this->date($end);
        $last = $data['data_last_available_date'] ?? null;

        // Период может кончаться позже данных: без этой оговорки итог читался бы как полный.
        return is_string($last) && $last < $end ? $text.' (данные по '.$this->date($last).')' : $text;
    }

    private function date(string $iso): string
    {
        return implode('.', array_reverse(explode('-', substr($iso, 0, 10))));
    }

    /**
     * @param  array<string, mixed>  $filter
     */
    private function filter(string $table, array $filter): string
    {
        $column = (string) ($filter['column'] ?? '');
        $operator = (string) ($filter['operator'] ?? 'eq');
        $values = array_values(array_filter((array) ($filter['value'] ?? []), 'is_scalar'));

        if ($column === '' || $values === []) {
            return '';
        }

        $derived = $this->schema->derivedFilter($table, $column);

        // Условие-признак («выходные», «штучные товары») называется своим именем: значение 1 читателю ничего не говорит.
        if ($derived !== null && $operator === 'eq' && in_array($values[0], [0, 1, '0', '1'], true)) {
            return ((int) $values[0] === 1 ? '' : 'не ').mb_strtolower((string) $derived['label']);
        }

        $label = self::COLUMNS[$column] ?? mb_strtolower((string) ($this->schema->columns($table)[$column]['label'] ?? $derived['label'] ?? $column));
        $quoted = '«'.implode('», «', array_slice($values, 0, self::VALUES_SHOWN)).'»'
            .(count($values) > self::VALUES_SHOWN ? ' и ещё '.(count($values) - self::VALUES_SHOWN) : '');

        return match ($operator) {
            'eq', 'in' => $label.' '.$quoted,
            'ne', 'not_in' => $label.' кроме '.$quoted,
            'word_starts', 'words_start' => $label.' по словам в названии '.$quoted,
            'contains' => $label.' содержит '.$quoted,
            'starts_with' => $label.' начинается с '.$quoted,
            'ends_with' => $label.' оканчивается на '.$quoted,
            'gt' => $label.' больше '.$values[0],
            'gte' => $label.' не меньше '.$values[0],
            'lt' => $label.' меньше '.$values[0],
            'lte' => $label.' не больше '.$values[0],
            'between' => $label.' от '.$values[0].' до '.($values[1] ?? $values[0]),
            default => $label.' '.$quoted,
        };
    }

    private function formula(string $table, string $measure): string
    {
        if ($table === AnalyticsSchema::TABLE_SALES && isset(self::SALES_FORMULAS[$measure])) {
            return self::SALES_FORMULAS[$measure];
        }

        if (! $this->schema->hasMeasure($table, $measure)) {
            return '';
        }

        $label = mb_strtolower((string) $this->schema->measure($table, $measure)['label']);
        $expression = $this->schema->measureExpression($table, $measure);

        return match (true) {
            str_starts_with($expression, 'sum(') && ! str_contains($expression, '/') => $label.' = сумма по строкам',
            str_starts_with($expression, 'uniqExact(') => $label.' = число разных значений',
            default => $label,
        };
    }
}
