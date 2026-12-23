<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Enums\AnswerStatus;
use App\Services\Charts\RequestedChartType;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;

/**
 * Виджеты для ответа по SQL: из таблицы результата, в том же формате, что отдаёт `WidgetBuilder`.
 *
 * Виды выбирает код по форме данных, модель их не видит. Одна строка — карточки (KPI) с единицей и валютой; колонка
 * даты и число — линия; категория и число — столбцы (до 15, по убыванию значения); доли, дающие 100 %, — кольцо.
 * К графику добавляется разбор {@see SqlAnalyticsWidgets}: сводка, лидеры, структура, отклонения, ритм во времени.
 * Тип, названный в вопросе («круговой диаграммой»), применяется, если данные его выдерживают. Таблица результата есть
 * всегда, если есть видимые данные. Служебные колонки (идентификаторы, ранги, признаки) не показываются; рисуется
 * только то, что вернул запрос, — «Маржа», о которой не спрашивали, не появится.
 */
final class SqlWidgetBuilder
{
    public const MIN_WIDGETS = 3;

    public const MAX_WIDGETS = 18;

    private const MAX_BARS = 15;

    private const TABLE_ROWS = 100;

    /** Служебные колонки: идентификаторы, номера строк и признаки качества. */
    private const SERVICE = '/(?:^|_)(?:id|uuid|rank|rownum|row_number|position|cost_known|is_[a-z]+|flag|complete|day_complete|complete_day)$|^(?:id|n|rn)$/i';

    /** Место в рейтинге: в таблице остаётся, величиной не является и не рисуется. */
    private const RANK_NAMES = '/^(?:place|ranking|num|number|top)$|(?:^|_)(?:place|rank)(?:_|$)/i';

    private const RANK_TITLES = '/^\s*(?:место(?:\s+в\s+(?:рейтинге|списке|топе))?|ранг|№(?:\s*п\/п)?|позиция\s+в\s+(?:рейтинге|списке|топе))\s*$/iu';

    private const TIME_NAMES = '/^(?:date|day|week|month|quarter|year|period|dt)$/i';

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @param  array<string,mixed>  $context
     * @return list<array<string, mixed>>
     */
    public function build(SqlResult $result, array $meanings, ?array $period, ?string $dataLast, string $currency = 'сомони', ?int $totalRows = null, array $context = [], ?string $question = null, ?ValidatedSql $query = null): array
    {
        $widgets = $result->rows === []
            ? $this->guidance(AnswerStatus::NoData, $period === null ? 'По заданным условиям совпадений нет.' : 'Нет подходящих строк за '.$this->periodCaption($period).'.')
            : $this->widgetsFor($result, $meanings, $period, [$context['data_first_available_date'] ?? null, $dataLast], $totalRows, $this->isComplete($result, $totalRows, $query), RequestedChartType::fromQuestion($question),
                $query === null ? [] : array_keys(SqlClauses::constantTotals($query->sql, $result)),
                $question === null ? [] : TopicColumns::offTopic($question, $result, $meanings),
                $this->asksQuantity($question, $query));

        $widgets = self::complete($widgets, $context + [
            'period_text' => $period === null ? null : $this->periodCaption($period),
            'data_last_available_date' => $dataLast,
        ]);
        $periodSpec = $period === null ? null : [
            'start' => $period['start'],
            'end' => $period['end'],
            'label' => $period['named'],
            'data_first' => null,
            'data_last' => $dataLast,
        ];

        return array_map(
            static fn (array $widget): array => [...$widget, 'currency' => $currency]
                + ($periodSpec !== null ? ['period' => $periodSpec] : [])
                + (isset($widget['labels'], $widget['datasets']) ? ['max_slices' => RequestedChartType::MAX_SLICES, 'max_rows' => 300] : []),
            $widgets,
        );
    }

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @param  array{0: string|null, 1: string|null}  $window  первый и последний день данных
     * @param  list<string>  $totals  колонки с общим итогом в каждой строке
     * @param  list<string>  $offTopic  служебные колонки, о которых не спрашивали
     * @return list<array<string, mixed>>
     */
    private function widgetsFor(SqlResult $result, array $meanings, ?array $period, array $window, ?int $totalRows, bool $complete, ?string $requested, array $totals = [], array $offTopic = [], bool $quantityAsked = false): array
    {
        $meanings = array_diff_key($meanings, array_flip($offTopic));
        $visible = array_filter($meanings, fn (ColumnMeaning $meaning): bool => preg_match(self::SERVICE, $meaning->name) !== 1 && ! $this->isFlag($meaning, $result));
        $visible = $this->withoutRepeats($visible, $result->rows);
        $result = $this->withClockHours($result, $visible);
        $total = $result->matchesTotal();
        $summary = [];
        if ($total !== null && isset($visible['matches_total']) && $visible['matches_total']->isNumeric()) {
            $summary[] = ['type' => 'kpi', 'title' => $visible['matches_total']->title, 'value' => $total, 'caption' => 'До ограничения списка'];
            unset($visible['matches_total']);
        }
        // Общий итог, повторённый в строках, — одна карточка, а не ряд одинаковых столбиков и колонка таблицы.
        $repeated = array_intersect_key($visible, array_flip($totals));
        if ($repeated !== []) {
            $summary = [...$summary, ...$this->cards($result->rows[0], $repeated, [], $period)];
            $visible = array_diff_key($visible, $repeated);
        }
        // Количество разных единиц (штуки и килограммы) одним числом — не показатель: такую колонку не рисуют карточкой и графиком.
        $measures = array_filter($visible, static fn (ColumnMeaning $meaning): bool => $meaning->isNumeric() && ! $meaning->mixedUnits && ! in_array($meaning->name, ['store_number', 'sku', 'article'], true)
            && preg_match(self::RANK_NAMES, $meaning->name) !== 1 && preg_match(self::RANK_TITLES, $meaning->title) !== 1);
        $dimensions = array_filter($visible, static fn (ColumnMeaning $meaning): bool => ! $meaning->isNumeric());
        $rows = $result->rows;
        $widgets = [];
        $byUnit = [];

        if ($visible === [] && $summary !== []) {
            return $summary;
        }
        if ($visible === []) {
            return [
                $this->sizeCard($result, $totalRows),
                ['type' => 'empty', 'title' => 'Состав результата', 'caption' => 'Вернулись только служебные поля. Для сравнения добавьте показатель или название объекта.'],
            ];
        }

        if ($measures !== [] && count($rows) === 1) {
            $widgets = $this->cards($rows[0], $measures, $dimensions, $period);
        } elseif ($measures !== [] && $dimensions !== [] && count($rows) >= 2) {
            $dimension = $this->chartDimension($rows, $dimensions);
            $unit = array_key_first(array_filter($dimensions, static fn (ColumnMeaning $column): bool => preg_match('/(?:^|_)unit(?:_|$)/i', $column->name) === 1));
            if ($unit !== null && count(array_unique(array_column($rows, $unit))) > 1) {
                $mixed = array_filter($measures, static fn (ColumnMeaning $column): bool => $column->kind === ColumnMeaning::QUANTITY && $column->unit === null);
                $byUnit = $this->chartsByUnit($rows, $dimension, $mixed, $unit, $period, $window);
                $measures = array_diff_key($measures, $mixed);
            }
            $measures = array_filter($measures, static fn (ColumnMeaning $column): bool => array_filter(array_column($rows, $column->name), 'is_numeric') !== []);
            $widgets = $this->analysed($rows, $dimension, $measures, $period, $window, $complete, $requested);
            // Графики количества идут вперёд, когда спрошено именно количество; иначе они дополняют остальные.
            $widgets = $quantityAsked ? [...$byUnit, ...$widgets] : [...$widgets, ...$byUnit];
        }

        if ($widgets === [] && $complete && isset($dimensions['product_name']) && count($rows) >= 5) {
            $widgets = $this->countsByGroup($rows, $dimensions);
        }

        if ($widgets === [] && $summary === []) {
            $widgets[] = $this->sizeCard($result, $totalRows);
        }
        $widgets = array_slice([...$summary, ...$widgets], 0, self::MAX_WIDGETS - 1);
        $widgets[] = $this->table($result, $visible, $totalRows);

        return $widgets;
    }

    /**
     * Спрошено ли количество: по словам вопроса или по сортировке запроса (в уточнении «а в магазине 3?» слова нет).
     */
    private function asksQuantity(?string $question, ?ValidatedSql $query): bool
    {
        return ($question !== null && (Popularity::measure($question) === 'quantity' || preg_match('/количеств|сколько\s+(?:штук|килограмм|кг)/iu', $question) === 1))
            || ($query !== null && preg_match('/\bORDER\s+BY\s+(?:sum\s*\(\s*)?(?:\w+\.)?\w*(?:quantity|qty)/i', $query->sql) === 1);
    }

    /**
     * Штуки и килограммы на одной шкале не сопоставимы, поэтому у каждой единицы свой график количества.
     *
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $measures  количества без общей единицы
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @param  array{0: string|null, 1: string|null}  $window
     * @return list<array<string, mixed>>
     */
    private function chartsByUnit(array $rows, ColumnMeaning $dimension, array $measures, string $unitColumn, ?array $period, array $window): array
    {
        $charts = [];

        foreach (array_unique(array_map(static fn (array $row): string => (string) ($row[$unitColumn] ?? ''), $rows)) as $unit) {
            $own = array_values(array_filter($rows, static fn (array $row): bool => (string) ($row[$unitColumn] ?? '') === $unit));

            if ($unit === '' || count($own) < 2) {
                continue;
            }

            foreach ($measures as $name => $meaning) {
                $values = array_filter(array_column($own, $name), 'is_numeric');

                // Ряд одинаковых столбиков ничего не показывает.
                if (count($values) < 2 || (float) min($values) === (float) max($values)) {
                    continue;
                }

                $series = [$name => new ColumnMeaning($name, $meaning->title.', '.$unit, $meaning->kind, $meaning->currency, $unit)];
                $chart = $this->isTime($dimension) ? $this->timeChart($own, $dimension, $series, $period, $window) : $this->categoryChart($own, $dimension, $series);

                if ($chart !== null) {
                    $charts[] = $chart;
                }
            }
        }

        return array_slice($charts, 0, 4);
    }

    /**
     * Список товаров без сопоставимого числа (штуки вперемешку с килограммами): сколько позиций в каждой категории —
     * тоже ответ, который видно глазами.
     *
     * @param  list<array<string, scalar|null>>  $rows  все строки результата
     * @param  array<string, ColumnMeaning>  $dimensions
     * @return list<array<string, mixed>>
     */
    private function countsByGroup(array $rows, array $dimensions): array
    {
        foreach (['category', 'store', 'supplier', 'stock_state'] as $name) {
            if (! isset($dimensions[$name])) {
                continue;
            }

            $counts = array_count_values(array_map(static fn (array $row): string => (string) ($row[$name] ?? ''), $rows));
            unset($counts['']);
            arsort($counts);

            // Когда почти каждая строка — своя группа, считать нечего.
            if (count($counts) < 2 || count($counts) > count($rows) * 0.7) {
                continue;
            }

            $shown = array_slice($counts, 0, self::MAX_BARS, true);

            return [[
                'type' => 'hbar',
                'label_is_time' => false,
                'title' => $dimensions[$name]->title.': сколько позиций'.(count($counts) > count($shown) ? ' (первые '.count($shown).' из '.count($counts).')' : ''),
                'label_field' => $name,
                'labels' => array_map('strval', array_keys($shown)),
                'label_titles' => [],
                'datasets' => [['label' => 'Позиций', 'data' => array_values($shown)]],
            ]];
        }

        return [];
    }

    /**
     * Показаны ли все строки, по которым судят о целом: выдача не обрезана ни пределом строк, ни «топ-N» запроса,
     * ни отбором групп. По неполной выдаче доли и итоги не строятся.
     */
    private function isComplete(SqlResult $result, ?int $totalRows, ?ValidatedSql $query): bool
    {
        $shown = count($result->rows);
        $matches = $result->matchesTotal();

        if ($result->truncated || ($totalRows !== null && $totalRows > $shown) || ($matches !== null && $matches > $shown)) {
            return false;
        }
        if ($query === null) {
            return true;
        }

        return $shown < $query->limit
            && preg_match('/\b(?:QUALIFY|HAVING|UNION)\b|\bLIMIT\s+\d+\s+BY\b/i', $query->sql) !== 1
            && preg_match_all('/\bLIMIT\s+\d+/i', $query->sql) <= 1;
    }

    /**
     * Час суток подписывается временем («17:00»): голое «17» на оси читается как количество.
     *
     * @param  array<string, ColumnMeaning>  $visible
     */
    private function withClockHours(SqlResult $result, array $visible): SqlResult
    {
        $names = array_filter(array_keys($visible), static fn (string $name): bool => preg_match(ColumnMeaning::HOUR_NAME, $name) === 1);

        if ($names === []) {
            return $result;
        }

        $rows = array_map(static function (array $row) use ($names): array {
            foreach ($names as $name) {
                if (is_numeric($row[$name] ?? null) && $row[$name] >= 0 && $row[$name] <= 23) {
                    $row[$name] = sprintf('%02d:00', (int) $row[$name]);
                }
            }

            return $row;
        }, $result->rows);

        return new SqlResult($result->columns, $result->types, $rows, $result->seconds, $result->truncated);
    }

    /**
     * Убирает точные повторы: две колонки с одной подписью и теми же числами — это две одинаковые карточки.
     *
     * @param  array<string, ColumnMeaning>  $visible
     * @param  list<array<string, scalar|null>>  $rows
     * @return array<string, ColumnMeaning>
     */
    private function withoutRepeats(array $visible, array $rows): array
    {
        $seen = [];

        foreach ($visible as $name => $meaning) {
            if (! $meaning->isNumeric()) {
                continue;
            }

            $repeat = json_encode([$meaning->title, $meaning->kind, $meaning->unit, array_map(static fn (array $row): mixed => $row[$name] ?? null, $rows)]);

            if (isset($seen[$repeat])) {
                unset($visible[$name]);
            }

            $seen[$repeat] = true;
        }

        return $visible;
    }

    /**
     * Основные графики и разбор вокруг них: значок динамики — перед графиком, остальное — после.
     *
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $measures
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @param  array{0: string|null, 1: string|null}  $window
     * @return list<array<string, mixed>>
     */
    private function analysed(array $rows, ColumnMeaning $dimension, array $measures, ?array $period, array $window, bool $complete, ?string $requested): array
    {
        $isTime = $this->isTime($dimension);
        $charts = $this->charts($rows, $dimension, $measures, $period, $window);

        if ($charts !== [] && $requested !== null && isset($charts[0]['labels'])) {
            $charts[0] = $this->asRequested($charts[0], $requested, $rows, $dimension, $measures, $complete);
        }

        // Составная подпись («дата · категория») — не разрез: доли и ритм по таким парам ничего не значат.
        $analysis = $dimension->name === '__chart_label'
            ? []
            : (new SqlAnalyticsWidgets)->build($rows, $dimension, $measures, $isTime, $complete, $period, ...$window);
        $types = array_column($analysis, 'type');

        // Круг и полоса долей говорят одно и то же.
        if (array_intersect(array_column($charts, 'type'), ['pie', 'doughnut', 'polar-area']) !== []) {
            $analysis = array_values(array_filter($analysis, static fn (array $widget): bool => $widget['type'] !== 'share-bar'));
        }
        // Сводка уже показывает минимум, среднее и максимум; по неполной выдаче среднее и минимум не говорят о целом.
        if (! $complete || in_array('stat-summary', $types, true)) {
            $charts = array_values(array_filter($charts, static fn (array $widget): bool => $widget['type'] !== 'range'));
        }

        $before = array_values(array_filter($analysis, static fn (array $widget): bool => $widget['type'] === 'trend-badge'));
        $after = array_values(array_filter($analysis, static fn (array $widget): bool => $widget['type'] !== 'trend-badge'));

        return [...$before, ...$charts, ...$after];
    }

    private function isTime(ColumnMeaning $dimension): bool
    {
        return $dimension->kind === ColumnMeaning::DATE || preg_match(self::TIME_NAMES, $dimension->name) === 1;
    }

    /**
     * Вид графика, названный в вопросе. Круг из многих частей складывается в «пять крупнейших и прочее»,
     * если выдача полная; если данные вид не выдерживают, под графиком сказано почему.
     *
     * @param  array<string, mixed>  $chart
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $measures
     * @return array<string, mixed>
     */
    private function asRequested(array $chart, string $requested, array $rows, ColumnMeaning $dimension, array $measures, bool $complete): array
    {
        if (RequestedChartType::satisfies($requested, $chart['type'])) {
            return $chart;
        }

        $isTime = (bool) $chart['label_is_time'];
        $round = in_array($requested, ['pie', 'doughnut', 'polar-area'], true);

        if (! $round || $isTime) {
            $reason = RequestedChartType::unfitReason($requested, $chart['labels'], $chart['datasets'], $isTime);

            return $reason === null ? ['type' => $requested] + $chart : $this->unfit($chart, $requested, $reason);
        }

        $lead = $chart['datasets'][0]['label'];
        $additive = (new SqlAnalyticsWidgets)->isAdditive($measures[$lead], $dimension, false);
        usort($rows, static fn (array $a, array $b): int => (float) ($b[$lead] ?? 0) <=> (float) ($a[$lead] ?? 0));
        $values = array_map(static fn (array $row): float => (float) ($row[$lead] ?? 0), $rows);
        $labels = array_map(static fn (array $row): string => (string) ($row[$dimension->name] ?? ''), $rows);

        if (count($values) < 2 || min($values) < 0) {
            return $this->unfit($chart, $requested, count($values) < 2 ? 'для круга нужно хотя бы две части' : 'есть отрицательные значения, а доля не бывает отрицательной');
        }
        if (! $additive) {
            return $this->unfit($chart, $requested, 'эти значения не складываются в целое');
        }
        if (count($values) > RequestedChartType::MAX_SLICES) {
            if (! $complete) {
                return $this->unfit($chart, $requested, 'показана только часть списка, и остальное сложить не из чего');
            }

            $kept = RequestedChartType::MAX_SLICES - 1;
            $labels = [...array_slice($labels, 0, $kept), 'Прочее ('.(count($values) - $kept).')'];
            $values = [...array_slice($values, 0, $kept), array_sum(array_slice($values, $kept))];
        }

        return [
            'type' => $requested,
            'title' => $measures[$lead]->title.' · '.mb_strtolower($dimension->title).($complete ? '' : ' (доли среди показанных)'),
            'labels' => $labels,
            'datasets' => [['data' => array_map(static fn (float $value): float => round($value, 3), $values)] + $chart['datasets'][0]],
        ] + $chart;
    }

    /**
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>
     */
    private function unfit(array $chart, string $requested, string $reason): array
    {
        return ['partial_note' => 'Вид «'.RequestedChartType::nameOf($requested).'» здесь не подходит: '.$reason.'.'] + $chart;
    }

    /**
     * @param  list<array<string,mixed>>  $widgets
     * @param  array<string,mixed>  $context
     * @return list<array<string,mixed>>
     */
    public static function complete(array $widgets, array $context): array
    {
        if (count($widgets) >= self::MIN_WIDGETS) {
            return array_slice($widgets, 0, self::MAX_WIDGETS);
        }
        $details = [];
        foreach (['Период' => $context['period_text'] ?? null, 'Данные по' => $context['data_last_available_date'] ?? null,
            'Отбор' => implode(', ', $context['filters_text'] ?? []), 'Источник' => implode(', ', $context['view_titles'] ?? $context['views'] ?? [])] as $name => $value) {
            if (is_string($value) && $value !== '') {
                $details[] = ['name' => $name, 'value' => $value];
            }
        }
        if ($details !== []) {
            $widgets[] = [
                'type' => 'table', 'title' => 'Условия расчёта', 'columns' => ['name', 'value'],
                'column_titles' => ['name' => 'Параметр', 'value' => 'Значение'], 'rows' => $details, 'units' => [], 'footer' => null,
            ];
        }

        return $widgets;
    }

    /**
     * @param  list<string>  $options
     * @return list<array<string,mixed>>
     */
    public function guidance(AnswerStatus $status, string $message, array $options = []): array
    {
        if (count($options) >= 2) {
            $cards = [];
            if (count($options) < self::MIN_WIDGETS) {
                $cards[] = ['type' => 'empty', 'title' => 'Что нужно уточнить', 'caption' => $message];
            }
            foreach (array_slice($options, 0, self::MAX_WIDGETS) as $index => $option) {
                $cards[] = ['type' => 'empty', 'title' => 'Вариант '.($index + 1), 'caption' => $option];
            }

            return $cards;
        }
        [$title, $next] = match ($status) {
            AnswerStatus::NoData, AnswerStatus::DataGap => ['Данных нет', 'Проверьте период и название. Попробуйте расширить отбор или запросить доступные даты.'],
            AnswerStatus::Forbidden => ['Доступ ограничен', 'Выберите доступную категорию или магазин. Для расширения прав обратитесь к администратору.'],
            AnswerStatus::OutOfScope => ['Возможности чата', 'Спросите о продажах, остатках, закупках или сравнении магазинов.'],
            default => ['Что нужно уточнить', 'Укажите показатель, период и товар или магазин. Например, спросите о выручке по магазинам за прошлый месяц.'],
        };

        $example = match ($status) {
            AnswerStatus::Forbidden => 'Уточните у администратора, какие магазины и категории закреплены за вашей ролью.',
            AnswerStatus::NoData, AnswerStatus::DataGap => 'За какие даты есть данные по этому запросу?',
            default => 'Покажи продажи по категориям за последний полный месяц.',
        };

        return [
            ['type' => 'empty', 'title' => $title, 'caption' => $message],
            ['type' => 'empty', 'title' => 'Следующий шаг', 'caption' => $options[0] ?? $next],
            ['type' => 'empty', 'title' => $status === AnswerStatus::Forbidden ? 'Проверка прав' : 'Пример вопроса', 'caption' => $example],
        ];
    }

    /** @return array<string,mixed> */
    private function sizeCard(SqlResult $result, ?int $totalRows): array
    {
        $known = $totalRows !== null || ! $result->truncated;

        return [
            'type' => 'kpi', 'title' => $known ? 'Строк в результате' : 'Получено строк',
            'value' => $totalRows ?? count($result->rows),
            'caption' => $known ? 'По условиям запроса' : 'Выборка ограничена, полный размер неизвестен',
        ];
    }

    /**
     * @param  list<array<string,scalar|null>>  $rows
     * @param  array<string,ColumnMeaning>  $dimensions
     */
    private function chartDimension(array &$rows, array $dimensions): ColumnMeaning
    {
        if (count($dimensions) === 1) {
            return reset($dimensions);
        }
        $varying = array_filter($dimensions, static fn (ColumnMeaning $column): bool => count(array_unique(array_column($rows, $column->name))) > 1);
        // Номер места в рейтинге — не подпись: «1 · Банан» читается как часть названия.
        $names = array_filter($varying, static fn (ColumnMeaning $column): bool => ! preg_match('/^(?:sku|article|code|unit|unit_name|unit_label|store_number)$/i', $column->name)
            && preg_match(self::RANK_NAMES, $column->name) !== 1 && preg_match(self::RANK_TITLES, $column->title) !== 1);
        if (count($names) === 1 && count(array_unique(array_column($rows, array_key_first($names)))) === count($rows)) {
            return reset($names);
        }
        $fields = $names ?: ($varying ?: $dimensions);
        $labels = array_map(static fn (array $row): string => json_encode(array_intersect_key($row, $fields), JSON_THROW_ON_ERROR), $rows);
        if (count(array_unique($labels)) < count($rows)) {
            $fields = $varying ?: $dimensions;
        }
        foreach ($rows as &$row) {
            $parts = [];
            foreach ($fields as $column) {
                $parts[] = (string) ($row[$column->name] ?? '—');
            }
            $row['__chart_label'] = implode(' · ', $parts);
        }
        unset($row);

        return new ColumnMeaning('__chart_label', $this->titles($fields), ColumnMeaning::LABEL, null, null);
    }

    /**
     * Число без единицы (или текст «0»/«1»), у которого во всех строках 0 или 1, — признак (день загружен целиком), а не показатель: его не рисуют.
     */
    private function isFlag(ColumnMeaning $meaning, SqlResult $result): bool
    {
        // Часы 0 и 1 — это полночь и час ночи, а не признак «да/нет».
        if (preg_match(ColumnMeaning::HOUR_NAME, $meaning->name) === 1) {
            return false;
        }

        if (! in_array($meaning->kind, [ColumnMeaning::NUMBER, ColumnMeaning::LABEL], true) || count($result->rows) < 2) {
            return false;
        }

        foreach ($result->rows as $row) {
            if (! in_array((string) ($row[$meaning->name] ?? ''), ['0', '1', '0.0', '1.0'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, scalar|null>  $row
     * @param  array<string, ColumnMeaning>  $measures
     * @param  array<string, ColumnMeaning>  $dimensions
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @return list<array<string, mixed>>
     */
    private function cards(array $row, array $measures, array $dimensions, ?array $period): array
    {
        $subject = [];

        foreach ($dimensions as $name => $meaning) {
            $value = $row[$name] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                $subject[] = $meaning->kind === ColumnMeaning::DATE ? $this->readable((string) $value, 'day') : (string) $value;
            }
        }

        $cards = [];
        $filled = [];

        foreach ($measures as $name => $meaning) {
            if ($meaning->kind === ColumnMeaning::QUANTITY && (float) ($row[$name] ?? 0) !== 0.0) {
                $filled[] = $meaning->unit;
            }
        }

        foreach ($measures as $name => $meaning) {
            if (count($cards) >= self::MAX_WIDGETS - 1 || ! is_numeric($row[$name] ?? null)) {
                continue;
            }
            // «Продано штучного 0» рядом с килограммами — шум: товар весовой. В таблице колонка остаётся.
            if ($meaning->kind === ColumnMeaning::QUANTITY && (float) $row[$name] === 0.0 && array_filter($filled, static fn (?string $unit): bool => $unit !== $meaning->unit) !== []) {
                continue;
            }

            $caption = array_filter([
                $subject === [] ? null : implode(', ', $subject),
                $meaning->kind === ColumnMeaning::PERCENT ? null : $meaning->unitLabel(),
                // Несколько показателей одной строки — чаще сравнение окон: общий период под каждым числом был бы неверен.
                $period === null || count($measures) > 1 ? null : $this->periodCaption($period),
            ], static fn (?string $part): bool => $part !== null && $part !== '');

            $cards[] = array_filter([
                'type' => 'kpi',
                'title' => $meaning->title,
                'value' => round((float) $row[$name], $meaning->kind === ColumnMeaning::QUANTITY ? 3 : 2),
                'caption' => implode(' · ', $caption),
                'unit' => $meaning->kind === ColumnMeaning::PERCENT ? '%' : null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        return $cards;
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $measures
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @param  array{0: string|null, 1: string|null}  $window
     * @return list<array<string, mixed>>
     */
    private function charts(array $rows, ColumnMeaning $dimension, array $measures, ?array $period, array $window): array
    {
        $isTime = $this->isTime($dimension);
        $groups = [];

        foreach ($measures as $name => $meaning) {
            $groups[$this->unitKey($meaning)][$name] = $meaning;
        }

        $nonzero = array_filter($groups, static function (array $group) use ($rows): bool {
            foreach ($group as $name => $meaning) {
                foreach ($rows as $row) {
                    if (is_numeric($row[$name] ?? null) && (float) $row[$name] !== 0.0) {
                        return true;
                    }
                }
            }

            return false;
        });
        $widgets = [];

        $ranges = [];
        foreach ($nonzero ?: $groups as $group) {
            foreach (array_chunk($group, 3, true) as $series) {
                $widget = $isTime ? $this->timeChart($rows, $dimension, $series, $period, $window) : $this->categoryChart($rows, $dimension, $series);
                if ($widget !== null) {
                    $widgets[] = $widget;
                }
                if (count($widgets) >= self::MAX_WIDGETS - 1) {
                    break 2;
                }
            }
            foreach ($group as $name => $meaning) {
                $values = array_filter(array_column($rows, $name), 'is_numeric');
                if (count($values) < 2 || (float) min($values) === (float) max($values)) {
                    continue;
                }
                $unit = $meaning->unitLabel();
                $ranges[] = [
                    'type' => 'range',
                    'title' => $meaning->title.($unit && ! str_ends_with($meaning->title, $unit) ? ', '.$unit : '').' · по строкам с данными ('.count($values).')',
                    'min' => (float) min($values), 'max' => (float) max($values),
                    'avg' => round(array_sum($values) / count($values), $meaning->kind === ColumnMeaning::QUANTITY ? 3 : 2),
                ];
            }
        }

        return [...$widgets, ...$ranges];
    }

    /**
     * Деньги, проценты и каждая единица количества — отдельные графики: на одной шкале они не сопоставимы.
     */
    private function unitKey(ColumnMeaning $meaning): string
    {
        return match ($meaning->kind) {
            ColumnMeaning::MONEY => 'money:'.$meaning->currency,
            ColumnMeaning::PERCENT => 'percent',
            default => 'count:'.($meaning->unit ?? ''),
        };
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $group
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @param  array{0: string|null, 1: string|null}  $window
     * @return array<string, mixed>|null
     */
    private function timeChart(array $rows, ColumnMeaning $dimension, array $group, ?array $period, array $window): ?array
    {
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a[$dimension->name] ?? ''), (string) ($b[$dimension->name] ?? '')));
        $raw = array_map(static fn (array $row): string => (string) ($row[$dimension->name] ?? ''), $rows);
        $grain = $this->grainOf($raw);
        $labels = array_map(fn (string $value): string => $this->readable($value, $grain), $raw);

        $dates = array_values(array_filter(array_map(static fn (string $value): string => substr($value, 0, 10), $raw), static fn (string $value): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1));
        $partial = count($dates) === count($raw)
            ? array_map(fn (string $value): string => $this->readable($value, $grain), SqlAnalyticsWidgets::partialSteps($dates, $period, ...$window))
            : [];

        return [
            'type' => count($rows) >= 3 ? 'line' : 'bar',
            'label_is_time' => true,
            'title' => 'Динамика: '.$this->titles($group),
            'label_field' => $dimension->name,
            'labels' => $labels,
            'label_titles' => [],
            'datasets' => $this->datasets($rows, $group),
        ] + ($partial === [] ? [] : [
            'partial_labels' => $partial,
            'partial_note' => 'Пунктир — неполные периоды ('.implode(', ', $partial).'): в них вошли не все дни, поэтому они ниже соседних.',
        ]);
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $group
     * @return array<string, mixed>|null
     */
    private function categoryChart(array $rows, ColumnMeaning $dimension, array $group): ?array
    {
        $lead = array_key_first($group);
        $values = array_map(static fn (array $row): float => (float) ($row[$lead] ?? 0), $rows);
        $ascending = $values === $this->sorted($values, false);
        $descending = $values === $this->sorted($values, true);
        // Часы идут по порядку суток и показываются все: пик виден по форме, а не по месту в рейтинге.
        $byHour = preg_match(ColumnMeaning::HOUR_NAME, $dimension->name) === 1;

        if ($byHour) {
            usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a[$dimension->name] ?? ''), (string) ($b[$dimension->name] ?? '')));
        } elseif (! $ascending && ! $descending) {
            usort($rows, static fn (array $a, array $b): int => (float) ($b[$lead] ?? 0) <=> (float) ($a[$lead] ?? 0));
        }

        $total = count($rows);
        $rows = array_slice($rows, 0, $byHour ? 24 : self::MAX_BARS);
        $labels = array_map(static fn (array $row): string => (string) ($row[$dimension->name] ?? ''), $rows);
        $datasets = $this->datasets($rows, $group);
        $title = $this->titles($group).' · '.mb_strtolower($dimension->title).($total > count($rows) ? ' (первые '.count($rows).' из '.$total.')' : '');

        if (count($group) === 1 && $this->isWholeShare($group[$lead], $rows, $total)) {
            return [
                'type' => 'doughnut',
                'label_is_time' => false,
                'title' => $title,
                'label_field' => $dimension->name,
                'labels' => $labels,
                'label_titles' => [],
                'datasets' => $datasets,
            ];
        }

        $long = count(array_filter($labels, static fn (string $label): bool => mb_strlen($label) > 14)) > 0;

        return [
            'type' => ! $byHour && ($long || count($labels) > 8) ? 'hbar' : 'bar',
            'label_is_time' => false,
            'title' => $title,
            'label_field' => $dimension->name,
            'labels' => $labels,
            'label_titles' => [],
            'datasets' => $datasets,
        ];
    }

    /**
     * Доли: процентная колонка, строк больше одной, и вместе они дают 100 % (все строки результата показаны).
     *
     * @param  list<array<string, scalar|null>>  $rows
     */
    private function isWholeShare(ColumnMeaning $meaning, array $rows, int $total): bool
    {
        if ($meaning->kind !== ColumnMeaning::PERCENT || count($rows) !== $total || $total < 2 || $total > RequestedChartType::MAX_SLICES + 2) {
            return false;
        }

        $sum = 0.0;
        foreach ($rows as $row) {
            if (! is_numeric($row[$meaning->name] ?? null) || $row[$meaning->name] < 0) {
                return false;
            }
            $sum += (float) $row[$meaning->name];
        }

        return abs($sum - 100.0) <= 1.0;
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $group
     * @return list<array<string, mixed>>
     */
    private function datasets(array $rows, array $group): array
    {
        $datasets = [];

        foreach ($group as $name => $meaning) {
            $datasets[] = [
                'label' => $name,
                'title' => $meaning->title,
                'unit' => $meaning->kind === ColumnMeaning::MONEY ? 'money' : 'count',
                'data' => array_map(static fn (array $row): ?float => isset($row[$name]) ? round((float) $row[$name], 3) : null, $rows),
            ];
        }

        return $datasets;
    }

    /**
     * @param  array<string, ColumnMeaning>  $group
     */
    private function titles(array $group): string
    {
        return implode(', ', array_map(static fn (ColumnMeaning $meaning): string => $meaning->title, $group));
    }

    /**
     * @param  list<float>  $values
     * @return list<float>
     */
    private function sorted(array $values, bool $descending): array
    {
        $copy = $values;
        $descending ? rsort($copy) : sort($copy);

        return $copy;
    }

    /**
     * @param  array<string, ColumnMeaning>  $shown
     * @return array<string, mixed>
     */
    private function table(SqlResult $result, array $shown, ?int $totalRows): array
    {
        $columns = array_keys($shown);
        $dateColumn = array_key_first(array_filter($shown, static fn (ColumnMeaning $meaning): bool => $meaning->kind === ColumnMeaning::DATE));
        $grain = $dateColumn === null ? 'day' : $this->grainOf(array_map(static fn (array $row): string => (string) ($row[$dateColumn] ?? ''), $result->rows));
        $rows = [];

        foreach (array_slice($result->rows, 0, self::TABLE_ROWS) as $row) {
            $line = [];

            foreach ($shown as $name => $meaning) {
                $value = $row[$name] ?? null;
                $line[$name] = match (true) {
                    $value === null => null,
                    $meaning->isNumeric() && is_numeric($value) => round((float) $value, $meaning->kind === ColumnMeaning::QUANTITY ? 3 : 2),
                    $meaning->kind === ColumnMeaning::DATE => $this->readable((string) $value, $grain),
                    default => (string) $value,
                };
            }

            $rows[] = $line;
        }

        $units = [];

        foreach ($shown as $name => $meaning) {
            if ($meaning->kind === ColumnMeaning::MONEY) {
                $units[$name] = 'money';
            }
        }

        $total = $totalRows ?? count($result->rows);

        return [
            'type' => 'table',
            'title' => $total > count($rows) ? 'Результат запроса (первые '.count($rows).' из '.$total.')' : 'Результат запроса',
            'columns' => $columns,
            'column_titles' => array_map(static function (ColumnMeaning $meaning): string {
                $unit = $meaning->kind === ColumnMeaning::PERCENT ? '%' : $meaning->unit;
                if ($unit === null || $unit === '' || str_ends_with($meaning->title, $unit)) {
                    return $meaning->title;
                }

                return $meaning->title.', '.$unit;
            }, $shown),
            'units' => $units,
            'rows' => $rows,
            'footer' => null,
        ];
    }

    /**
     * Шаг ряда по значениям дат: год, месяц (все первого числа) или день.
     *
     * @param  list<string>  $values
     */
    private function grainOf(array $values): string
    {
        $dates = array_filter($values, static fn (string $value): bool => preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1);

        if ($dates === []) {
            return 'day';
        }

        if (array_filter($dates, static fn (string $value): bool => substr($value, 5, 5) !== '01-01') === []) {
            return 'year';
        }

        return array_filter($dates, static fn (string $value): bool => substr($value, 8, 2) !== '01') === [] ? 'month' : 'day';
    }

    private function readable(string $value, string $grain): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$/', $value, $match) !== 1) {
            return $value;
        }

        $months = [1 => 'январь', 2 => 'февраль', 3 => 'март', 4 => 'апрель', 5 => 'май', 6 => 'июнь', 7 => 'июль', 8 => 'август', 9 => 'сентябрь', 10 => 'октябрь', 11 => 'ноябрь', 12 => 'декабрь'];

        return match ($grain) {
            'year' => $match[1],
            'month' => $months[(int) $match[2]].' '.$match[1],
            default => $match[3].'.'.$match[2].'.'.$match[1],
        };
    }

    /**
     * @param  array{start: string, end: string, named: string|null}  $period
     */
    private function periodCaption(array $period): string
    {
        $from = $this->readable($period['start'], 'day');
        $to = $this->readable($period['end'], 'day');

        return $period['start'] === $period['end'] ? $from : $from.' – '.$to;
    }
}
