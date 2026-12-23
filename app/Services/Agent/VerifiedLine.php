<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Analytics\AnalyticsSchema;
use App\Support\Currency;
use App\Support\NumberFormat;
use App\Support\PlainTerms;

/**
 * Строка «Проверено: источник, период, фильтры, формула» под ответом.
 *
 * Собирается кодом из выполненных запросов, а не моделью: по ней человек сверяет, что посчитано именно то, о чём он
 * спрашивал. Добавляется после проверки ответа и вырезается из истории разговора, чтобы модель не писала такие
 * строки сама.
 */
final class VerifiedLine
{
    /** Сколько фраз оговорок слоя показывается в строке. */
    private const CAVEATS_SHOWN = 2;

    /** Начало строки; ключ перевода в `lang/<язык>.json` (по-русски — как записан). */
    private const PREFIX = 'Проверено: источник — ';

    /** Языки, на которых строка могла быть написана: вырезать её нужно на любом. */
    private const LANGUAGES = ['ru', 'tg', 'en'];

    /** Сколько значений отбора перечислять; остальные названы числом. */
    private const VALUES_SHOWN = 3;

    /** Сколько формул называть: строка должна оставаться короткой. */
    private const FORMULAS_SHOWN = 3;

    private const SALES_FORMULAS = [
        'revenue' => 'выручка = сумма по строкам чеков, возвраты покупателей учтены отдельно и не вычтены',
        'cost' => 'себестоимость = сумма по строкам чеков',
        'margin' => 'маржа = выручка − себестоимость, по строкам с известной себестоимостью',
        'margin_percent' => 'рентабельность = маржа / выручка × 100, по строкам с известной себестоимостью',
        'markup_percent' => 'наценка = маржа / себестоимость × 100, по строкам с известной себестоимостью',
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

    /** Язык строки и фраз оговорок (`provenance.metrics[].caveat_texts`): ru, tg или en. */
    private string $language = 'ru';

    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Та же строка с оговорками на языке ответа; язык вне ru/tg/en остаётся русским.
     */
    public function forLanguage(string $language): self
    {
        $copy = clone $this;
        $copy->language = in_array($language, ['ru', 'tg', 'en'], true) ? $language : 'ru';

        return $copy;
    }

    /**
     * Перевод фразы строки на язык ответа; ключ — русская фраза, нет перевода — она же.
     *
     * @param  array<string, string|int>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        return (string) __($key, $replace, $this->language);
    }

    /**
     * Оговорки показателей результата дословно из слоя (`caveat_texts`): текст не придумывается приложением.
     *
     * @param  list<string>|null  $spoken  показатели, о которых говорит ответ; null — все показатели результата
     * @return list<string>
     */
    private function caveatsOf(mixed $metrics, ?array $spoken): array
    {
        $texts = [];

        foreach ((array) $metrics as $metric) {
            if (! is_array($metric) || ($spoken !== null && ! in_array($metric['id'] ?? null, $spoken, true))) {
                continue;
            }

            foreach ((array) ($metric['caveat_texts'] ?? []) as $byLanguage) {
                $text = is_array($byLanguage) ? ($byLanguage[$this->language] ?? ($byLanguage['ru'] ?? '')) : '';

                if (is_string($text) && trim($text) !== '') {
                    $texts[] = trim($text);
                }
            }
        }

        return $texts;
    }

    /**
     * Проверки данных, не пройденные (`provenance.checks[]` со статусом fail): пояснение проверки, а без него её идентификатор.
     *
     * @return list<string>
     */
    private function failedChecksOf(mixed $checks): array
    {
        $failed = [];

        foreach ((array) $checks as $check) {
            if (is_array($check) && ($check['status'] ?? null) === 'fail') {
                $detail = trim((string) ($check['detail'] ?? ''));
                $failed[] = $detail !== '' ? $detail : (string) ($check['id'] ?? $this->t('проверка'));
            }
        }

        return $failed;
    }

    /**
     * Чем ограничен доступ пользователя по `provenance.scope` результата: «ваших категорий (3)», «ваших магазинов (2)».
     *
     * @return list<string>
     */
    private function accessLimitsOf(mixed $scope): array
    {
        if (! is_array($scope) || ($scope['limited'] ?? false) !== true) {
            return [];
        }

        $limits = [];

        if ((int) ($scope['categories_count'] ?? 0) > 0) {
            $limits[] = $this->t('ваших категорий (:count)', ['count' => (int) $scope['categories_count']]);
        }

        if (is_numeric($scope['stores_count'] ?? null)) {
            $limits[] = $this->t('ваших магазинов (:count)', ['count' => (int) $scope['stores_count']]);
        }

        return $limits === [] ? [$this->t('вашего доступа')] : $limits;
    }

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
        $limits = [];
        $partialDay = false;
        $caveats = $failedChecks = $blockedBy = [];
        $sqlCurrency = null;

        foreach ($toolCalls as $call) {
            $call = $call instanceof ToolCall ? ['name' => $call->name, 'arguments' => $call->arguments, 'result' => $call->result] : $call;
            $name = (string) ($call['name'] ?? '');
            $data = $call['result']['data'] ?? null;

            if (($call['result']['success'] ?? false) !== true || ! is_array($data)) {
                continue;
            }

            // Ответ движка SQL: источник, период и отбор называет сам вызов (их собрал код при ответе), а не схема витрины.
            if ($name === 'sql_query') {
                $sources[] = implode(', ', array_map('strval', (array) ($data['view_titles'] ?? $data['views'] ?? [])));
                $periods[] = (string) ($data['period_text'] ?? $this->t('на момент последней выгрузки'));
                $filters = [...$filters, ...array_map('strval', (array) ($data['filters_text'] ?? []))];
                $caveats = [...$caveats, ...array_map('strval', (array) ($data['caveats'] ?? []))];
                $partialDay = $partialDay || ($data['partial_last_day'] ?? false) === true;
                $sqlCurrency = is_string($data['currency'] ?? null) && $data['currency'] !== '' ? $data['currency'] : $sqlCurrency;

                continue;
            }

            $pivot = $name === 'run_pivot_query';
            $table = $pivot ? (string) ($data['table'] ?? '') : AnalyticsSchema::TABLE_SALES;

            if ($pivot ? ! $this->schema->hasTable($table) : (! isset(self::ANALYSIS_SOURCES[$name]) || ! isset($data['period']['start']))) {
                continue;
            }

            $sources[] = $this->t($pivot ? (string) $this->schema->table($table)['label'] : self::ANALYSIS_SOURCES[$name]);
            // У запасов период — окно спроса: сам остаток берётся текущий.
            $periods[] = $name === 'inventory_analytics'
                ? $this->t('спрос за :period, остатки на момент последней выгрузки', ['period' => $this->period($table, $data)])
                : $this->period($table, $data);
            $scoped = $scoped || isset($data['category_scope']);
            $limits = [...$limits, ...$this->accessLimitsOf($call['result']['provenance']['scope'] ?? null)];
            $partialDay = $partialDay || ($call['result']['provenance']['period']['is_partial'] ?? false) === true;
            $failedChecks = [...$failedChecks, ...$this->failedChecksOf($call['result']['provenance']['checks'] ?? [])];
            $blockedBy = [...$blockedBy, ...array_map('strval', (array) ($call['result']['provenance']['conclusion_blocked_by'] ?? []))];
            $caveats = [...$caveats, ...$this->caveatsOf(
                $call['result']['provenance']['metrics'] ?? [],
                $pivot ? $this->measuresSpokenOf((array) ($data['measures'] ?? []), (array) ($call['arguments'] ?? []), $answer) : null,
            )];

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
                $formulas[] = $this->t(self::SALES_FORMULAS['average_check']);
            } elseif (is_string($data['measure_label'] ?? null)) {
                $formulas[] = $this->t('показатель «:label»', ['label' => mb_strtolower($this->t($data['measure_label']))]);
            }
        }

        if ($sources === []) {
            return '';
        }

        $filters = array_values(array_unique(array_filter($filters)));

        // Область доступа берётся из provenance результата (C4): итог посчитан не по всей сети, и читатель обязан это
        // видеть. Прежняя строка о закреплённых категориях остаётся, пока область в результате не названа.
        if ($limits !== []) {
            $filters[] = $this->t('в пределах :limits', ['limits' => implode(' '.$this->t('и').' ', array_values(array_unique($limits)))]);
        } elseif ($scoped) {
            $filters[] = $this->t('только закреплённые за вами категории');
        }

        $parts = [
            $this->t(self::PREFIX).implode(', ', array_unique($sources)),
            $this->t('период — :value', ['value' => implode(', ', array_unique($periods))]),
            $this->t('отбор — :value', ['value' => $filters === [] ? $this->t('нет') : implode(', ', $filters)]),
        ];

        // Последний день окна загружен не целиком (C4, `provenance.period.is_partial`): итог за него занижен.
        if ($partialDay) {
            $parts[] = $this->t('в период входит неполно загруженный день — итог за него занижен');
        }

        // Оговорки слоя (нулевая себестоимость, условный остаток) и непройденные проверки — рядом с числом, дословно.
        $caveats = array_slice(array_values(array_unique($caveats)), 0, self::CAVEATS_SHOWN);

        if ($caveats !== []) {
            $parts[] = $this->t('оговорка — :value', ['value' => implode(' ', $caveats)]);
        }

        $failedChecks = array_values(array_unique($failedChecks));

        if ($failedChecks !== []) {
            $parts[] = $this->t('проверка данных не пройдена — :value', ['value' => implode('; ', $failedChecks)]);
        }

        if ($blockedBy !== []) {
            $parts[] = $this->t('вывод по этим данным нельзя считать установленным фактом (:value)', ['value' => implode(', ', array_values(array_unique($blockedBy)))]);
        }

        $formulas = array_slice(array_values(array_unique(array_filter($formulas))), 0, self::FORMULAS_SHOWN);

        if ($formulas !== []) {
            $parts[] = $this->t('формула — :value', ['value' => implode(', ', $formulas)]);
        }

        // Суммы в ответах шли без единицы: валюта называется один раз для всего расчёта.
        $currency = Currency::connectedSymbol();

        if ($currency !== null && preg_match('/выручк|себестоим|маржа|сумм|чек|цен|стоим|revenue|cost|margin|sum|check|price|value|даромад|арзиш|маржа|маблағ|чек|нарх/ui', implode(' ', $formulas)) === 1) {
            $parts[] = $this->t('суммы — в :currency', ['currency' => Currency::connectedSymbol($this->language)]);
        }

        // Валюту ответа движка SQL называет каталог по колонкам результата, а не настройка подключённой базы.
        if ($sqlCurrency !== null) {
            $parts[] = $this->t('суммы — в :currency', ['currency' => $this->t($sqlCurrency)]);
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
            $appendices[] = $this->t('Числа вида 00000007683 — это товары, у которых в базе вместо названия записан код.');
        }

        // Тот же вопрос второй раз не дописывается: ответ уже мог пройти этим путём.
        if ($question !== '' && str_contains($answer, $question)) {
            $question = '';
        }

        $line = config('chat.verified_line', true) ? $this->for($toolCalls, $answer) : '';

        $tail = implode("\n\n", array_filter([...array_values($appendices), ...array_values($notes), $question, $line], static fn (string $part): bool => $part !== ''));

        // Имена колонок из расчёта и пояснений модели под ответом не показываются; SQL в блоке кода остаётся как есть.
        return PlainTerms::clean($tail, $this->language);
    }

    /**
     * Ответ без строки «Проверено» в конце: такой он идёт в историю для модели.
     */
    public static function strip(string $answer): string
    {
        $prefixes = array_unique(array_map(static fn (string $language): string => (string) __(self::PREFIX, [], $language), self::LANGUAGES));

        return (string) preg_replace('/\n*(?:'.implode('|', array_map(static fn (string $prefix): string => preg_quote($prefix, '/'), $prefixes)).')[^\n]*\s*\z/u', '', $answer);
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
        $label = mb_strtolower($this->t((string) ($this->schema->table($table)['measures'][$threshold['measure'] ?? '']['label'] ?? '')));

        foreach ($words as $key => $word) {
            if ($label !== '' && isset($threshold[$key])) {
                return $this->t('только позиции, где :label :word :value', ['label' => $label, 'word' => $this->t($word), 'value' => NumberFormat::localizedDecimal((string) $threshold[$key], $this->language)]);
            }
        }

        if ($label !== '' && isset($threshold['min_share_percent'])) {
            return $this->t('без позиций, где :label меньше :value% итога', ['label' => $label, 'value' => NumberFormat::localizedDecimal((string) $threshold['min_share_percent'], $this->language)]);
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
            return $this->t('на момент последней выгрузки');
        }

        $text = $start === $end ? $this->date($start) : $this->date($start).'–'.$this->date($end);
        $last = $data['data_last_available_date'] ?? null;
        $loaded = [];

        // Период может начинаться раньше данных и кончаться позже них: без этой оговорки итог читался бы как полный.
        if (preg_match('/загружены только с (\d{4}-\d{2}-\d{2})/u', (string) ($data['period_warning'] ?? ''), $first) === 1) {
            $loaded[] = $this->t('с :date', ['date' => $this->date($first[1])]);
        }

        if (is_string($last) && $last < $end) {
            $loaded[] = $this->t('по :date', ['date' => $this->date($last)]);
        }

        // Последний загруженный день обычно неполон: выручка «за вчера» впятеро ниже обычной читалась как провал.
        if ($table === AnalyticsSchema::TABLE_SALES && $start === $end && $end === $last) {
            $loaded[] = $this->t('это последний загруженный день, он может быть неполным');

            return $text.' ('.implode(', ', $loaded).')';
        }

        return $loaded === [] ? $text : $text.' ('.$this->t('данные :value', ['value' => implode(' ', $loaded)]).')';
    }

    private function date(string $iso): string
    {
        return NumberFormat::date($iso, $this->language);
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
            return ((int) $values[0] === 1 ? '' : $this->t('не').' ').mb_strtolower($this->t((string) $derived['label']));
        }

        $label = isset(self::COLUMNS[$column]) ? $this->t(self::COLUMNS[$column]) : mb_strtolower($this->t((string) ($this->schema->columns($table)[$column]['label'] ?? $derived['label'] ?? $column)));
        $quoted = '«'.implode('», «', array_slice($values, 0, self::VALUES_SHOWN)).'»'
            .(count($values) > self::VALUES_SHOWN ? ' '.$this->t('и ещё :count', ['count' => count($values) - self::VALUES_SHOWN]) : '');

        return match ($operator) {
            'eq', 'in' => $label.' '.$quoted,
            'ne', 'not_in' => $this->t(':label кроме :value', ['label' => $label, 'value' => $quoted]),
            'word_starts', 'words_start' => $this->t(':label по словам в названии :value', ['label' => $label, 'value' => $quoted]),
            'contains' => $this->t(':label содержит :value', ['label' => $label, 'value' => $quoted]),
            'starts_with' => $this->t(':label начинается с :value', ['label' => $label, 'value' => $quoted]),
            'ends_with' => $this->t(':label оканчивается на :value', ['label' => $label, 'value' => $quoted]),
            'gt' => $this->t(':label больше :value', ['label' => $label, 'value' => $values[0]]),
            'gte' => $this->t(':label не меньше :value', ['label' => $label, 'value' => $values[0]]),
            'lt' => $this->t(':label меньше :value', ['label' => $label, 'value' => $values[0]]),
            'lte' => $this->t(':label не больше :value', ['label' => $label, 'value' => $values[0]]),
            'between' => $this->t(':label от :from до :to', ['label' => $label, 'from' => $values[0], 'to' => $values[1] ?? $values[0]]),
            default => $label.' '.$quoted,
        };
    }

    private function formula(string $table, string $measure): string
    {
        if ($table === AnalyticsSchema::TABLE_SALES && isset(self::SALES_FORMULAS[$measure])) {
            return $this->t(self::SALES_FORMULAS[$measure]);
        }

        if (! $this->schema->hasMeasure($table, $measure)) {
            return '';
        }

        $label = mb_strtolower($this->t((string) $this->schema->measure($table, $measure)['label']));
        $expression = $this->schema->measureExpression($table, $measure);

        return match (true) {
            str_starts_with($expression, 'sum(') && ! str_contains($expression, '/') => $this->t(':label = сумма по строкам', ['label' => $label]),
            str_starts_with($expression, 'uniqExact(') => $this->t(':label = число разных значений', ['label' => $label]),
            default => $label,
        };
    }
}
