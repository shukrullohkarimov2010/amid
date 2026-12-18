<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\LLMDriver;
use App\Enums\FinishReason;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\SemanticLayer;
use App\Services\Authorization\AccessScope;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Запасной путь для вопроса, который правила не поняли: модель предлагает структуру запроса, код её проверяет.
 *
 * Модель получает вопрос и компактный каталог показателей и разрезов, видимых этой роли, — ни данных, ни названий из
 * справочников. Отвечает она одним JSON: таблица, показатели, разрезы, отборы, период, порядок, число строк. SQL и код
 * не принимаются: любой лишний ключ в ответе отвергает предложение целиком, а само предложение не исполняется — из него
 * строятся аргументы готового инструмента `run_pivot_query`.
 *
 * Принимается только то, что код может проверить:
 *  - таблица, показатели и разрезы есть в схеме и показаны модели (то есть видны роли и её ограничениям по категориям и магазинам);
 *  - названия категорий, магазинов и товаров взяты из слов вопроса (каждое слово) и найдены в данных — выдуманное название
 *    отвергает предложение;
 *  - период определяет PeriodResolver по тексту вопроса: названные даты и месяцы модель не переписывает, относительный период
 *    («за прошлый месяц») принимается, только если вопрос его действительно называет;
 *  - число строк и направление «по возрастанию» принимаются, только если названы в вопросе.
 *
 * Любой сбой (модель недоступна, ответ не разобран, проверка не пройдена) даёт null, и вопрос идёт прежним путём.
 * Модель вызывается ровно один раз за вопрос и не повторяется.
 */
final class StructuredQueryFallback
{
    /** Сколько таблиц показывается модели: каталог остаётся коротким. */
    private const TABLES_SHOWN = 6;

    /** Колонки, по которым принимается отбор. Остальные отборы — только правилами. */
    private const FILTER_COLUMNS = ['category', 'warehouse', 'product_name'];

    private const MAX_MEASURES = 4;

    private const MAX_DIMENSIONS = 2;

    private const MAX_FILTERS = 3;

    private const MAX_LIMIT = 100;

    /** Ключи, которые вправе содержать предложение модели. Любой другой (`sql`, `query`, `code`…) — отказ. */
    private const ALLOWED_KEYS = ['understood', 'table', 'measures', 'dimensions', 'period', 'filters', 'order_by', 'order_direction', 'limit'];

    /**
     * Какими словами вопрос называет относительный период. Без слова в вопросе период модели не принимается.
     *
     * @var array<string, string>
     */
    private const RELATIVE_CUES = [
        'today' => '/сегодня/u',
        'yesterday' => '/вчера/u',
        'last_7_days' => '/(?:\b7|\bсемь)\s+дн|последн\p{L}*\s+недел|за\s+недел/u',
        'last_30_days' => '/(?:\b30|\bтридцать)\s+дн|последн\p{L}*\s+месяц|за\s+месяц/u',
        'last_90_days' => '/(?:\b90|\bдевяносто)\s+дн|(?:\b3|\bтри)\s+месяц|последн\p{L}*\s+квартал/u',
        'this_week' => '/(?:\bэт\p{L}+|\bтекущ\p{L}+)\s+недел/u',
        'last_week' => '/\bпрошл\p{L}*\s+недел/u',
        'this_month' => '/(?:\bэт\p{L}+|\bтекущ\p{L}+)\s+месяц/u',
        'last_month' => '/\bпрошл\p{L}*\s+месяц/u',
        'this_quarter' => '/(?:\bэт\p{L}+|\bтекущ\p{L}+)\s+квартал/u',
        'last_quarter' => '/\bпрошл\p{L}*\s+квартал/u',
        'this_year' => '/(?:\bэт\p{L}+|\bтекущ\p{L}+)\s+год|с\s+начала\s+года/u',
        'last_year' => '/\bпрошл\p{L}*\s+год/u',
        'last_12_months' => '/(?:\b12|\bдвенадцать)\s+месяц|последн\p{L}*\s+год/u',
        'all_time' => '/вс[её]\s+время|вся\s+истори|всю\s+истори|весь\s+период/u',
    ];

    /** Слова, которыми вопрос просит порядок «от меньшего к большему». */
    private const ASCENDING_CUES = '/по\s+возрастанию|наименьш|меньше\s+всего|худш|минимальн|сам\p{L}*\s+низк|антирейтинг/u';

    private readonly SemanticLayer $semantics;

    /**
     * @param  Closure(string, string, string): list<string>  $resolveEntity  (вид: category|warehouse|product, слово из вопроса, таблица) →
     *                                                                        названия как в данных либо основы слов товара; пусто — в данных такого нет
     */
    public function __construct(
        private readonly LLMDriver $llm,
        private readonly AnalyticsSchema $schema,
        private readonly PeriodResolver $periods,
        private readonly Closure $resolveEntity,
        private readonly int $maxTokens = 700,
    ) {
        $this->semantics = new SemanticLayer($schema);
    }

    /**
     * @return array{arguments: array<string, mixed>, summary: list<string>}|null аргументы `run_pivot_query` и описание для пометки в ответе
     */
    public function propose(string $question, ?User $user): ?array
    {
        $question = trim($question);

        if (mb_strlen($question) < 6 || mb_strlen($question) > 600 || preg_match_all('/\p{L}{2,}/u', $question) < 2) {
            return null;
        }

        $scope = AccessScope::forUser($user);

        // Ни одной доступной категории или магазина: данные роли не открыты, и модели спрашивать нечего.
        if ($scope->categories === [] || $scope->stores === []) {
            return null;
        }

        $tables = $this->visibleTables($scope, $question);

        if ($tables === []) {
            return null;
        }

        $content = $this->ask($question, $tables);

        if ($content === null) {
            return null;
        }

        $proposal = $this->decode($content);

        if ($proposal === null || ($proposal['understood'] ?? false) !== true) {
            $this->log('not_understood');

            return null;
        }

        try {
            $verified = $this->verify($proposal, $question, $tables);
        } catch (Throwable $e) {
            Log::info('structured_fallback', ['verdict' => 'verification_failed', 'error' => mb_substr($e->getMessage(), 0, 120)]);

            return null;
        }

        $this->log($verified === null ? 'rejected' : 'accepted', $verified === null ? [] : ['table' => $verified['arguments']['table'] ?? AnalyticsSchema::TABLE_SALES]);

        return $verified;
    }

    /**
     * Таблицы, видимые роли с её ограничениями, — по смыслу вопроса, не больше TABLES_SHOWN.
     *
     * Условия те же, что ставит исполнение запроса: ограничение по категориям требует колонки категории, ограничение по
     * магазинам — колонки магазина или справочника сетевого уровня. Таблица, которую роли пришлось бы отказать, модели не показывается.
     *
     * @return list<string>
     */
    private function visibleTables(AccessScope $scope, string $question): array
    {
        $visible = [];

        foreach ($this->schema->tables() as $table) {
            if ($scope->categories !== null && ! $this->schema->hasColumn($table, 'category')) {
                continue;
            }

            if ($scope->stores !== null && AccessScope::storeColumns($table, $this->schema) === [] && ! AccessScope::isNetworkLevel($table)) {
                continue;
            }

            $visible[] = $table;
        }

        $stems = [];

        foreach ($this->words($question) as $word) {
            if (mb_strlen($word) >= 4) {
                $stems[mb_substr($word, 0, 5)] = true;
            }
        }

        $scored = [];

        foreach ($visible as $table) {
            if ($table === AnalyticsSchema::TABLE_SALES) {
                continue;
            }

            $definition = $this->schema->table($table);
            $text = mb_strtolower($definition['label'].' '.implode(' ', array_column($definition['measures'], 'label')));
            $score = 0;

            foreach (array_keys($stems) as $stem) {
                if (str_contains($text, (string) $stem)) {
                    $score++;
                }
            }

            if ($score > 0) {
                $scored[$table] = $score;
            }
        }

        arsort($scored);

        // Продажи — основная таблица большинства вопросов: показываются всегда, если роли доступны.
        $shown = in_array(AnalyticsSchema::TABLE_SALES, $visible, true) ? [AnalyticsSchema::TABLE_SALES] : [];

        return array_slice([...$shown, ...array_keys($scored)], 0, self::TABLES_SHOWN);
    }

    /**
     * Компактный каталог для подсказки: таблица, её показатели и разрезы — только идентификаторы и названия, без данных.
     *
     * @param  list<string>  $tables
     */
    private function catalog(array $tables): string
    {
        $lines = [];

        foreach ($tables as $table) {
            $definition = $this->schema->table($table);
            $measures = [];

            foreach ($definition['measures'] as $id => $measure) {
                if ($this->semantics->measureStatus($table, (string) $id) !== SemanticLayer::STATUS_ABSENT) {
                    $measures[] = $id.' ('.$measure['label'].')';
                }
            }

            $dimensions = [];

            foreach ($this->dimensionsOf($table) as $id) {
                $dimensions[] = isset($definition['columns'][$id]) ? $id.' ('.$definition['columns'][$id]['label'].')' : $id;
            }

            $lines[] = sprintf('- %s — %s. Показатели: %s. Разрезы: %s.', $table, $definition['label'], implode(', ', $measures), implode(', ', $dimensions));
        }

        return implode("\n", $lines);
    }

    /**
     * Разрезы таблицы, которые можно предлагать: без имён покупателей.
     *
     * @return list<string>
     */
    private function dimensionsOf(string $table): array
    {
        $dimensions = [];

        foreach (array_keys($this->schema->dimensions($table)) as $id) {
            if (! str_contains((string) $id, 'customer')) {
                $dimensions[] = (string) $id;
            }
        }

        return $dimensions;
    }

    /**
     * Один вызов модели с коротким пределом ожидания (его задаёт драйвер, который передал вызывающий код).
     *
     * @param  list<string>  $tables
     */
    private function ask(string $question, array $tables): ?string
    {
        $system = 'Ты разбираешь вопрос сотрудника сети магазинов и возвращаешь СТРУКТУРУ запроса к витрине данных. '
            .'Никакого SQL, кода и пояснений — только один JSON-объект.'."\n\n"
            ."Таблицы витрины (используй только их идентификаторы):\n".$this->catalog($tables)."\n\n"
            .'Формат ответа: {"understood": true, "table": "<таблица>", "measures": ["<показатель>"], "dimensions": ["<разрез>"], '
            .'"period": null, "filters": [{"column": "category|warehouse|product_name", "value": "<слова из вопроса>", "exclude": false}], '
            .'"order_by": null, "order_direction": null, "limit": null}'."\n\n"
            .'Правила. Показатели и разрезы — только из каталога выше. '
            .'В отборе (filters) название категории, магазина или товара бери дословно из вопроса: не придумывай, не переводи, не исправляй. '
            .'period: null, если период в вопросе не назван; для «вчера», «за прошлый месяц», «за последние 7 дней» — одно из значений '
            .implode(', ', $this->periods->availablePeriods()).'; даты и названия месяцев не переписывай — по ним период определит приложение. '
            .'limit — только если число названо в вопросе. order_direction asc — только если вопрос просит наименьшие значения. '
            .'Если вопрос нельзя выразить такой структурой или он не о данных магазинов, верни {"understood": false}.';

        try {
            $response = $this->llm->chat(
                [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $question]],
                [],
                ['max_tokens' => $this->maxTokens, 'temperature' => 0],
            );
        } catch (Throwable $e) {
            Log::info('structured_fallback', ['verdict' => 'llm_unavailable', 'error' => mb_substr($e->getMessage(), 0, 120)]);

            return null;
        }

        if ($response->finishReason === FinishReason::Error || trim($response->content) === '') {
            $this->log('llm_empty');

            return null;
        }

        return $response->content;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $content): ?array
    {
        if (preg_match('/\{.*\}/su', $content, $json) !== 1) {
            $this->log('unparsed');

            return null;
        }

        $decoded = json_decode($json[0], true);

        return is_array($decoded) && ! array_is_list($decoded) ? $decoded : null;
    }

    /**
     * Проверка предложения кодом. Возвращает аргументы инструмента либо null.
     *
     * @param  array<string, mixed>  $proposal
     * @param  list<string>  $tables  таблицы, показанные модели: другие не принимаются
     * @return array{arguments: array<string, mixed>, summary: list<string>}|null
     */
    private function verify(array $proposal, string $question, array $tables): ?array
    {
        if (array_diff(array_keys($proposal), self::ALLOWED_KEYS) !== []) {
            return null;
        }

        $table = $proposal['table'] ?? null;

        if (! is_string($table) || ! in_array($table, $tables, true) || ! $this->schema->hasTable($table)) {
            return null;
        }

        $measures = $this->identifiers($proposal['measures'] ?? null, 1, self::MAX_MEASURES);
        $dimensions = $this->identifiers($proposal['dimensions'] ?? [], 0, self::MAX_DIMENSIONS);

        if ($measures === null || $dimensions === null) {
            return null;
        }

        foreach ($measures as $measure) {
            if (! $this->schema->hasMeasure($table, $measure) || $this->semantics->measureStatus($table, $measure) === SemanticLayer::STATUS_ABSENT) {
                return null;
            }
        }

        foreach ($dimensions as $dimension) {
            if (! in_array($dimension, $this->dimensionsOf($table), true)) {
                return null;
            }
        }

        $arguments = ['table' => $table, 'measures' => $measures];
        $summary = ['таблица «'.$this->schema->table($table)['label'].'»', 'показатель: '.implode(', ', array_map(
            fn (string $measure): string => '«'.$this->schema->measure($table, $measure)['label'].'»',
            $measures,
        ))];

        if ($dimensions !== []) {
            $arguments['dimensions'] = $dimensions;
            $summary[] = 'разрез: '.implode(', ', array_map(
                fn (string $dimension): string => '«'.($this->schema->table($table)['columns'][$dimension]['label'] ?? $dimension).'»',
                $dimensions,
            ));
        }

        $filters = $this->filters($proposal['filters'] ?? [], $table, $question);

        if ($filters === null) {
            return null;
        }

        if ($filters['filters'] !== []) {
            $arguments['filters'] = $filters['filters'];
            array_push($summary, ...$filters['summary']);
        }

        $period = $this->period($proposal['period'] ?? null, $table, $question);

        if ($period === null) {
            return null;
        }

        $arguments += $period['arguments'];

        if ($period['label'] !== null) {
            $summary[] = 'период: '.$period['label'];
        }

        $orderBy = $proposal['order_by'] ?? null;

        if (is_string($orderBy) && $orderBy !== '' && (in_array($orderBy, $measures, true) || in_array($orderBy, $dimensions, true))) {
            $arguments['order_by'] = $orderBy;
        }

        $direction = $proposal['order_direction'] ?? null;

        if ($direction === 'asc' && preg_match(self::ASCENDING_CUES, mb_strtolower($question)) === 1) {
            $arguments['order_direction'] = 'asc';
            $summary[] = 'сортировка по возрастанию';
        } elseif ($direction === 'asc') {
            return null;
        }

        $limit = $proposal['limit'] ?? null;

        if ($limit !== null) {
            if (! is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT || preg_match('/(?<![\d.,])'.$limit.'(?![\d])/u', $question) !== 1) {
                return null;
            }

            $arguments['limit'] = $limit;
            $summary[] = 'число позиций — '.$limit;
        }

        return ['arguments' => $arguments, 'summary' => $summary];
    }

    /**
     * @return list<string>|null null — не список коротких строк нужной длины
     */
    private function identifiers(mixed $raw, int $min, int $max): ?array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) < $min || count($raw) > $max) {
            return null;
        }

        $ids = [];

        foreach ($raw as $item) {
            if (! is_string($item) || preg_match('/^[a-z][a-z0-9_]{0,60}$/', $item) !== 1) {
                return null;
            }

            $ids[] = $item;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array{filters: list<array<string, mixed>>, summary: list<string>}|null null — отбор не прошёл проверку
     */
    private function filters(mixed $raw, string $table, string $question): ?array
    {
        if ($raw === null || $raw === []) {
            return ['filters' => [], 'summary' => []];
        }

        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > self::MAX_FILTERS) {
            return null;
        }

        $filters = [];
        $summary = [];

        foreach ($raw as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['column', 'value', 'exclude']) !== []) {
                return null;
            }

            $column = $item['column'] ?? null;
            $value = $item['value'] ?? null;
            $exclude = ($item['exclude'] ?? false) === true;

            if (! is_string($column) || ! in_array($column, self::FILTER_COLUMNS, true) || ! $this->schema->hasColumn($table, $column)
                || ! is_string($value) || mb_strlen(trim($value)) < 2 || mb_strlen($value) > 80
                || preg_match('/[;<>{}\\\\]|--|\/\*/u', $value) === 1) {
                return null;
            }

            $value = trim($value);

            // Слова названия обязаны стоять в вопросе: модель не знает справочников и не может «знать» название, которого там нет.
            if (! $this->grounded($value, $question)) {
                return null;
            }

            $kind = $column === 'product_name' ? 'product' : $column;
            $names = ($this->resolveEntity)($kind, $value, $table);

            if ($names === []) {
                return null;
            }

            $filters[] = $this->filterFor($column, $names, $exclude);
            $summary[] = ($exclude ? 'исключено: ' : 'отбор: ').match ($column) {
                'category' => 'категория',
                'warehouse' => 'магазин',
                default => 'товар',
            }.' «'.($column === 'product_name' ? $value : implode('», «', $names)).'»';
        }

        return ['filters' => $filters, 'summary' => $summary];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function filterFor(string $column, array $names, bool $exclude): array
    {
        if ($column === 'product_name') {
            $operator = count($names) === 1
                ? ($exclude ? 'not_word_starts' : 'word_starts')
                : ($exclude ? 'not_words_start' : 'words_start');

            return ['column' => $column, 'operator' => $operator, 'value' => count($names) === 1 ? $names[0] : $names];
        }

        if (count($names) === 1) {
            return ['column' => $column, 'operator' => $exclude ? 'ne' : 'eq', 'value' => $names[0]];
        }

        return ['column' => $column, 'operator' => $exclude ? 'not_in' : 'in', 'value' => $names];
    }

    /**
     * Период: названный в вопросе определяет PeriodResolver, относительный принимается по слову вопроса.
     *
     * @return array{arguments: array<string, mixed>, label: string|null}|null null — период не прошёл проверку
     */
    private function period(mixed $proposed, string $table, string $question): ?array
    {
        $spans = $this->periods->namedSpansIn($question);

        // Несколько названных периодов — сравнение, а не один расчёт: его собирают правила.
        if (count($spans) > 1) {
            return null;
        }

        if (count($spans) === 1) {
            if ($this->schema->dateColumn($table) === null) {
                return null;
            }

            return ['arguments' => ['period_start' => $spans[0]['start'], 'period_end' => $spans[0]['end']], 'label' => (string) ($spans[0]['label'] ?? $spans[0]['start'].' — '.$spans[0]['end'])];
        }

        if ($proposed === null) {
            return ['arguments' => [], 'label' => null];
        }

        if (! is_string($proposed) || $this->schema->dateColumn($table) === null
            || ! in_array($proposed, $this->periods->availablePeriods(), true)
            || preg_match(self::RELATIVE_CUES[$proposed] ?? '/(?!)/u', mb_strtolower($question)) !== 1) {
            return null;
        }

        return ['arguments' => ['period' => $proposed], 'label' => $proposed];
    }

    /**
     * Каждое значимое слово названия стоит в вопросе (в любой форме).
     */
    private function grounded(string $value, string $question): bool
    {
        $questionWords = $this->words($question);
        $checked = 0;

        foreach ($this->words($value) as $word) {
            if (mb_strlen($word) < 3) {
                continue;
            }

            $checked++;
            $found = false;

            foreach ($questionWords as $candidate) {
                if ($this->related($word, $candidate)) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return $checked > 0;
    }

    /**
     * Слова одного корня: общее начало не короче трёх букв и не короче трёх четвертей меньшего слова.
     */
    private function related(string $a, string $b): bool
    {
        $limit = min(mb_strlen($a), mb_strlen($b));
        $common = 0;

        while ($common < $limit && mb_substr($a, $common, 1) === mb_substr($b, $common, 1)) {
            $common++;
        }

        return $common >= 3 && $common >= (int) floor($limit * 0.75);
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', str_replace('ё', 'е', mb_strtolower($text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function log(string $verdict, array $context = []): void
    {
        Log::info('structured_fallback', ['verdict' => $verdict] + $context);
    }
}
