<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\MeaningFinding;
use App\DTO\Agent\MeaningMismatch;
use App\DTO\Analytics\PivotSpec;
use App\Services\Analytics\AnalyticsSchema;

/**
 * Перестраивает аргументы вызова по расхождениям, которые назвал QueryMeaningGuard.
 *
 * Чинится только то, что явно названо в вопросе: показатель, разрез, даты и месяц, название в кавычках, число позиций,
 * направление сортировки. Догадок здесь нет — вид расхождения и ожидаемое значение приходят из самого сторожа. Всё, что
 * нельзя исправить однозначно (особый расчёт: доля, место в рейтинге, порог; разрез, спорящий с другим разрезом времени;
 * название, которого нет в данных), даёт отказ, и вопрос идёт прежним путём — уточнением.
 *
 * Класс только строит аргументы: вызов исполняет приложение теми же инструментами, с теми же правами и ограничениями по
 * категориям, а результат снова проходит сторожа.
 */
final class MeaningRepair
{
    /**
     * Ключи аргументов обычного расчёта. Остальные (`share_of_whole`, `rank_among`, `within_top`, `materiality`, `catalog_request`…)
     * означают особый расчёт: добавленный разрез или отбор менял бы его смысл, поэтому такой вызов не чинится.
     *
     * @var list<string>
     */
    private const PLAIN_KEYS = ['table', 'measures', 'dimensions', 'filters', 'period', 'period_start', 'period_end', 'order_by', 'order_direction', 'limit'];

    public function __construct(private readonly AnalyticsSchema $schema = new AnalyticsSchema) {}

    /**
     * @param  array<string, mixed>  $arguments  аргументы исходного вызова
     * @param  list<MeaningFinding>  $findings  расхождения одного расчёта
     * @param  bool  $periodIsChosen  период выбран пользователем на панели: дат вопроса он не меняет
     * @param  (callable(string, string): ?string)|null  $resolveName  название отбора как в данных (колонка, слово вопроса); null — такого нет или оно неоднозначно
     * @param  list<string>  $questionMetrics  показатели продаж, названные в вопросе: рейтинг перестроенного вызова обязан идти по одному из них
     * @return array{arguments: array<string, mixed>, changes: list<string>}|null null — исправить нельзя
     */
    public function repair(array $arguments, array $findings, bool $periodIsChosen = false, ?callable $resolveName = null, array $questionMetrics = []): ?array
    {
        if ($findings === [] || array_diff(array_keys($arguments), self::PLAIN_KEYS) !== []) {
            return null;
        }

        $args = $arguments;
        $changes = [];

        foreach ($findings as $finding) {
            $table = (string) ($args['table'] ?? AnalyticsSchema::TABLE_SALES);

            $change = match ($finding->kind) {
                MeaningMismatch::Source => $this->switchTable($args, (string) ($finding->expected['table'] ?? ''), (string) ($finding->expected['measure'] ?? '')),
                MeaningMismatch::SalesSource => $this->switchTable($args, (string) ($finding->expected['table'] ?? ''), null),
                MeaningMismatch::Measure => $this->withMeasure($args, $table, (string) ($finding->expected['measure'] ?? ''), (array) ($finding->expected['named'] ?? [])),
                MeaningMismatch::Breakdown => $this->withBreakdown($args, $table, (array) ($finding->expected['dimensions'] ?? []), $finding->reason),
                MeaningMismatch::TopSize => $this->withLimit($args, (int) ($finding->expected['limit'] ?? 0)),
                MeaningMismatch::SortDirection => $this->withDirection($args, (string) ($finding->expected['order_direction'] ?? '')),
                // Число вместо показа содержимого перестроить нечем: нужен другой инструмент, а не другие аргументы.
                MeaningMismatch::AnswerShape => null,
                MeaningMismatch::FilterName, MeaningMismatch::FilterExclusion => $this->withFilter(
                    $args,
                    $table,
                    (string) ($finding->expected['column'] ?? ''),
                    (string) ($finding->expected['value'] ?? ''),
                    (bool) ($finding->expected['negative'] ?? false),
                    $resolveName,
                ),
                MeaningMismatch::StoreName => $this->withFilter($args, $table, 'warehouse', (string) ($finding->expected['store_phrase'] ?? ''), false, $resolveName),
                MeaningMismatch::PeriodBounds, MeaningMismatch::PeriodMonth, MeaningMismatch::Period => $this->withPeriod($args, $table, (array) ($finding->expected['period'] ?? []), $periodIsChosen),
            };

            if ($change === null) {
                return null;
            }

            if ($change !== '') {
                $changes[] = $change;
            }
        }

        if (! $this->isValid($args) || $args === $arguments) {
            return null;
        }

        // Рейтинг по другому показателю, чем назвал вопрос («выручка и маржа… топ 3», а вызов отсортирован по количеству),
        // «топ» вышел бы не по тому, о чём спрашивали: исправление отклоняется, остаётся прежнее уточнение.
        $ranking = $args['order_by'] ?? (((array) ($args['measures'] ?? []))[0] ?? null);

        if ($questionMetrics !== [] && isset($args['limit']) && ($args['table'] ?? AnalyticsSchema::TABLE_SALES) === AnalyticsSchema::TABLE_SALES
            && $ranking !== null && ! in_array($ranking, $questionMetrics, true)) {
            return null;
        }

        return ['arguments' => $args, 'changes' => $changes];
    }

    /**
     * Пометка для пользователя: запрос перестроен автоматически, и как именно.
     *
     * Числа в ней — только из вопроса и из исходных результатов (даты периода, число позиций), новых цифр нет.
     *
     * @param  list<string>  $changes
     */
    public static function note(array $changes): string
    {
        return 'Первый расчёт не совпал с вопросом, поэтому запрос уточнён автоматически по названному в вопросе: '
            .implode('; ', array_values(array_unique($changes)))
            .'. Ответ ниже — по уточнённому запросу и проверен по данным.';
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function switchTable(array &$args, string $to, ?string $measure): ?string
    {
        if ($to === '' || ! $this->schema->hasTable($to) || $to === ($args['table'] ?? AnalyticsSchema::TABLE_SALES)) {
            return null;
        }

        $measures = $measure !== null && $measure !== '' ? [$measure] : array_values((array) ($args['measures'] ?? []));
        $dimensions = array_values((array) ($args['dimensions'] ?? []));

        foreach ($measures as $item) {
            if (! is_string($item) || ! $this->schema->hasMeasure($to, $item)) {
                return null;
            }
        }

        foreach ($dimensions as $item) {
            if (! is_string($item) || ! $this->schema->hasDimension($to, $item)) {
                return null;
            }
        }

        foreach ((array) ($args['filters'] ?? []) as $filter) {
            if (! is_array($filter) || ! is_string($filter['column'] ?? null) || ! $this->schema->hasColumn($to, $filter['column'])) {
                return null;
            }
        }

        $hasPeriod = isset($args['period']) || isset($args['period_start']) || isset($args['period_end']);

        if ($measures === [] || ($hasPeriod && $this->schema->dateColumn($to) === null)) {
            return null;
        }

        $args['table'] = $to;
        $args['measures'] = $measures;

        if (isset($args['order_by']) && ! in_array($args['order_by'], [...$measures, ...$dimensions], true)) {
            unset($args['order_by']);
        }

        return 'источник — «'.$this->schema->table($to)['label'].'»';
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  list<mixed>  $named  все показатели продаж, названные в вопросе
     */
    private function withMeasure(array &$args, string $table, string $measure, array $named): ?string
    {
        if ($measure === '' || ! $this->schema->hasMeasure($table, $measure)) {
            return null;
        }

        $measures = array_values((array) ($args['measures'] ?? []));

        if (! in_array($measure, $measures, true)) {
            // Рейтинг идёт по первому показателю либо по order_by: если он не назван в вопросе, названный встаёт на его место.
            $leading = $args['order_by'] ?? ($measures[0] ?? null);
            $leadingIsNamed = $leading !== null && in_array($leading, $named, true);

            if (! $leadingIsNamed && isset($args['order_by']) && in_array($args['order_by'], $measures, true)) {
                $args['order_by'] = $measure;
            }

            $measures = $leadingIsNamed ? [...$measures, $measure] : [$measure, ...$measures];
        }

        if (count($measures) > PivotSpec::MAX_MEASURES) {
            return null;
        }

        $args['measures'] = $measures;

        return 'показатель «'.$this->schema->measure($table, $measure)['label'].'»';
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  list<mixed>  $candidates
     */
    private function withBreakdown(array &$args, string $table, array $candidates, string $reason): ?string
    {
        $dimensions = array_values((array) ($args['dimensions'] ?? []));

        // Разрез уже есть (его добавило предыдущее расхождение): исправлять нечего.
        if (array_intersect($candidates, $dimensions) !== []) {
            return '';
        }

        $dimension = null;

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $this->schema->hasDimension($table, $candidate)) {
                $dimension = $candidate;

                break;
            }
        }

        if ($dimension === null) {
            return null;
        }

        // Два разных разреза по времени в одном расчёте — не то, что просили: какой из них оставить, вопрос не говорит.
        $grains = $this->schema->timeGrains();

        if (in_array($dimension, $grains, true) && array_intersect($grains, $dimensions) !== []) {
            return null;
        }

        if (count($dimensions) >= PivotSpec::MAX_DIMENSIONS) {
            return null;
        }

        $args['dimensions'] = [...$dimensions, $dimension];

        return 'добавлена '.preg_replace('/^разбивку/u', 'разбивка', $reason);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function withLimit(array &$args, int $limit): ?string
    {
        if ($limit < 1) {
            return null;
        }

        $args['limit'] = min($limit, PivotSpec::MAX_LIMIT);

        return 'число позиций — '.$args['limit'];
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function withDirection(array &$args, string $direction): ?string
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            return null;
        }

        $args['order_direction'] = $direction;

        return $direction === 'asc' ? 'сортировка по возрастанию' : 'сортировка по убыванию';
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  (callable(string, string): ?string)|null  $resolveName
     */
    private function withFilter(array &$args, string $table, string $column, string $value, bool $negative, ?callable $resolveName): ?string
    {
        if (! in_array($column, ['category', 'warehouse'], true) || trim($value) === '' || ! $this->schema->hasColumn($table, $column)) {
            return null;
        }

        // Название магазина без справочника не принимается: в данных оно записано иначе, чем в вопросе. Категорию проверит сам инструмент.
        if ($resolveName === null && $column === 'warehouse') {
            return null;
        }

        $resolved = $resolveName === null ? trim($value) : $resolveName($column, trim($value));

        if ($resolved === null || trim($resolved) === '') {
            return null;
        }

        $operator = $negative ? 'ne' : 'eq';
        $filters = array_values((array) ($args['filters'] ?? []));

        foreach ($filters as $index => $filter) {
            if (! is_array($filter) || ($filter['column'] ?? null) !== $column || ! $this->sameName($filter['value'] ?? $filter['values'] ?? null, $resolved)) {
                continue;
            }

            // Название уже в отборе с тем же смыслом — расхождение не в нём, и угадывать, в чём, нельзя.
            if (($filter['operator'] ?? 'eq') === $operator) {
                return null;
            }

            $filters[$index]['operator'] = $operator;
            $args['filters'] = $filters;

            return $this->filterChange($column, $resolved, $negative);
        }

        $filters[] = ['column' => $column, 'operator' => $operator, 'value' => $resolved];
        $args['filters'] = $filters;

        return $this->filterChange($column, $resolved, $negative);
    }

    private function filterChange(string $column, string $value, bool $negative): string
    {
        return ($negative ? 'исключено: ' : 'добавлен отбор: ').($column === 'category' ? 'категория' : 'магазин').' «'.$value.'»';
    }

    private function sameName(mixed $filterValue, string $name): bool
    {
        foreach ((array) $filterValue as $candidate) {
            if (is_scalar($candidate) && mb_strtolower(trim((string) $candidate)) === mb_strtolower(trim($name))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<array-key, mixed>  $period
     */
    private function withPeriod(array &$args, string $table, array $period, bool $periodIsChosen): ?string
    {
        $start = $period['start'] ?? null;
        $end = $period['end'] ?? null;

        if ($periodIsChosen || ! is_string($start) || ! is_string($end) || $this->schema->dateColumn($table) === null
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) !== 1 || $start > $end) {
            return null;
        }

        unset($args['period']);
        $args['period_start'] = $start;
        $args['period_end'] = $end;

        return 'период — с '.$start.' по '.$end;
    }

    /**
     * Перестроенный вызов обязан быть допустимым по схеме: полную проверку всё равно делает инструмент.
     *
     * @param  array<string, mixed>  $args
     */
    private function isValid(array $args): bool
    {
        $table = (string) ($args['table'] ?? AnalyticsSchema::TABLE_SALES);
        $measures = $args['measures'] ?? [];
        $dimensions = $args['dimensions'] ?? [];

        if (! $this->schema->hasTable($table) || ! is_array($measures) || $measures === [] || ! is_array($dimensions)
            || count($measures) > PivotSpec::MAX_MEASURES || count($dimensions) > PivotSpec::MAX_DIMENSIONS) {
            return false;
        }

        foreach ($measures as $measure) {
            if (! is_string($measure) || ! $this->schema->hasMeasure($table, $measure)) {
                return false;
            }
        }

        foreach ($dimensions as $dimension) {
            if (! is_string($dimension) || ! $this->schema->hasDimension($table, $dimension)) {
                return false;
            }
        }

        foreach ((array) ($args['filters'] ?? []) as $filter) {
            if (! is_array($filter) || ! is_string($filter['column'] ?? null) || ! $this->schema->hasColumn($table, $filter['column'])) {
                return false;
            }
        }

        return true;
    }
}
