<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Analytics\AnalyticsSchema;
use App\Support\Currency;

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

    /** По каким словам видно, что показатель назван в ответе. */
    private const MENTIONS = [
        'revenue' => 'выручк|оборот|на\s+сумму\s+продаж',
        'cost' => 'себестоим',
        'margin' => 'марж|прибыл',
        'margin_percent' => 'рентабельн',
        'markup_percent' => 'наценк',
        'quantity' => 'количеств|штук|(?<![\p{L}])(?:шт|ед|кг)(?![\p{L}])|единиц',
        'orders_count' => '(?<![\p{L}])чек',
        'average_check' => 'средн\p{L}*\s+чек',
        'average_price' => 'средн\p{L}*\s+цен',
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
     * @param  string|null  $answer  текст ответа: формулы называются только для показателей, о которых он говорит
     */
    public function for(array $toolCalls, ?string $answer = null): string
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

            // Порог по итогу позиции («убыточные») — тоже отбор: без него строка говорила «отбор — нет».
            foreach ($pivot ? (array) ($call['arguments']['materiality'] ?? []) : [] as $threshold) {
                $filters[] = $this->threshold($table, (array) $threshold);
            }

            if ($pivot) {
                foreach ($this->measuresSpokenOf((array) ($data['measures'] ?? []), (array) ($call['arguments'] ?? []), $answer) as $measure) {
                    $formulas[] = $this->formula($table, $measure);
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

        // Суммы в ответах шли без единицы: валюта называется один раз для всего расчёта.
        $currency = Currency::connectedSymbol();

        if ($currency !== null && preg_match('/выручк|себестоим|маржа|сумм|чек|цен|стоим/u', implode(' ', $formulas)) === 1) {
            $parts[] = 'суммы — в '.($currency === 'сомони' ? 'сомони' : $currency);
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
        $tail = $this->tailFor($toolCalls, self::strip($answer));

        return $tail === '' ? $answer : rtrim(self::strip($answer))."\n\n".$tail;
    }

    /**
     * Что приложение дописывает под ответом: уточняющий вопрос расчёта и строка «Проверено».
     *
     * @param  array<int, ToolCall|array<string, mixed>>  $toolCalls
     */
    public function tailFor(array $toolCalls, string $answer): string
    {
        $question = '';
        $appendices = $notes = [];

        foreach ($toolCalls as $call) {
            $result = $call instanceof ToolCall ? $call->result : ($call['result'] ?? null);
            $question = (string) ($result['data']['clarify_question'] ?? $question);
            $note = (string) ($result['data']['presence_note'] ?? '');

            if ($note !== '' && ! str_contains($answer, $note)) {
                $notes[$note] = $note;
            }

            if (($result['data']['answer_appendix'] ?? '') !== '') {
                // Ключ — заголовок с текстом: два расчёта не вытесняют друг друга, а точный повтор не дописывается дважды.
                $title = (string) ($result['data']['appendix_title'] ?? '');
                $block = (string) $result['data']['answer_appendix'];
                $appendices[$title."\n".$block] = [$title, $block];
            }
        }

        // Ответ, уже содержащий перечень дословно, второй раз его не получает.
        $appendices = array_filter($appendices, static fn (array $appendix): bool => ! str_contains($answer, $appendix[1]));

        // Ответ из готового вывода инструмента уже содержит эти сведения: второй раз они не нужны.
        if (preg_match('/По объёмам: |Вес: всего |\*Всего по весу:\*|\*По объёмам и упаковке:\*|По видам: /u', $answer) === 1) {
            $appendices = [];
        }

        // Два набора товаров в одном ответе подписываются, иначе не понять, чей это объём.
        $titled = count($appendices) > 1;
        $appendices = array_values(array_map(
            static fn (array $appendix): string => $titled && $appendix[0] !== '' ? '**'.$appendix[0].'**'."\n".$appendix[1] : $appendix[1],
            $appendices,
        ));

        // Товар без названия в базе показан своим кодом: без пояснения «00000007683» читался как ошибка.
        if (preg_match('/(?<![\d.,])0{3,}\d{4,}(?![\d.,]\d)/', $answer.implode(' ', $appendices)) === 1) {
            $appendices[] = 'Числа вида 00000007683 — это товары, у которых в базе вместо названия записан код.';
        }

        // Тот же вопрос второй раз не дописывается: ответ уже мог пройти этим путём.
        if ($question !== '' && str_contains($answer, $question)) {
            $question = '';
        }

        $line = config('chat.verified_line', true) ? $this->for($toolCalls, $answer) : '';

        return implode("\n\n", array_filter([...array_values($appendices), ...array_values($notes), $question, $line], static fn (string $part): bool => $part !== ''));
    }

    /**
     * Ответ без строки «Проверено» в конце: такой он идёт в историю для модели.
     */
    public static function strip(string $answer): string
    {
        return (string) preg_replace('/\n*'.preg_quote(self::PREFIX, '/').'[^\n]*\s*\z/u', '', $answer);
    }

    /**
     * Показатели расчёта, о которых говорит ответ; если ни один не узнан — главный.
     *
     * Запрос считает и соседние показатели (маржу для директора), и их формулы под ответом о числе чеков
     * читались так, будто посчитано не то.
     *
     * @param  array<string, mixed>  $measures
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    private function measuresSpokenOf(array $measures, array $arguments, ?string $answer): array
    {
        $computed = array_map('strval', array_keys($measures));

        if ($answer === null || count($computed) < 2) {
            return $computed;
        }

        $text = mb_strtolower($answer);
        $spoken = array_values(array_filter($computed, static fn (string $measure): bool => isset(self::MENTIONS[$measure])
            && preg_match('/'.self::MENTIONS[$measure].'/u', $text) === 1));

        if ($spoken !== []) {
            return $spoken;
        }

        $primary = (string) ($arguments['measures'][0] ?? $computed[0]);

        return [in_array($primary, $computed, true) ? $primary : $computed[0]];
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
     * @param  array<string, mixed>  $threshold
     */
    private function threshold(string $table, array $threshold): string
    {
        $words = ['max_value' => 'меньше', 'min_value' => 'больше', 'at_most' => 'не больше', 'at_least' => 'не меньше'];
        $label = mb_strtolower((string) ($this->schema->table($table)['measures'][$threshold['measure'] ?? '']['label'] ?? ''));

        foreach ($words as $key => $word) {
            if ($label !== '' && isset($threshold[$key])) {
                return 'только позиции, где '.$label.' '.$word.' '.str_replace('.', ',', (string) $threshold[$key]);
            }
        }

        if ($label !== '' && isset($threshold['min_share_percent'])) {
            return 'без позиций, где '.$label.' меньше '.str_replace('.', ',', (string) $threshold['min_share_percent']).'% итога';
        }

        return '';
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
        $loaded = [];

        // Период может начинаться раньше данных и кончаться позже них: без этой оговорки итог читался бы как полный.
        if (preg_match('/загружены только с (\d{4}-\d{2}-\d{2})/u', (string) ($data['period_warning'] ?? ''), $first) === 1) {
            $loaded[] = 'с '.$this->date($first[1]);
        }

        if (is_string($last) && $last < $end) {
            $loaded[] = 'по '.$this->date($last);
        }

        // Последний загруженный день обычно неполон: выручка «за вчера» впятеро ниже обычной читалась как провал.
        if ($table === AnalyticsSchema::TABLE_SALES && $start === $end && $end === $last) {
            $loaded[] = 'это последний загруженный день, он может быть неполным';

            return $text.' ('.implode(', ', $loaded).')';
        }

        return $loaded === [] ? $text : $text.' (данные '.implode(' ', $loaded).')';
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
