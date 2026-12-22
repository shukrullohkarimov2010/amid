<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Charts\InsightWidgets;
use App\Services\Charts\ProfessionalWidgets;
use App\Services\Charts\TopicWidgets;
use App\Support\Measures;

/**
 * Профессиональные виджеты к результату SQL: те же, что строит прежний чат, отобранные по форме данных.
 *
 * Всё, что говорит о структуре целого (доли, Парето, итог, сравнение со средним), строится только по полной выдаче:
 * по «топ-10» получилась бы структура десятки, выданная за структуру всего. Для долей нужна складываемая величина
 * в одной единице: кг вместе со штуками, проценты, цены и чеки по категориям (чек входит в несколько категорий)
 * частями целого не являются.
 */
final class SqlAnalyticsWidgets
{
    /** Сколько аналитических виджетов добавляется к основному графику. */
    public const LIMIT = 7;

    private const MIN_ITEMS = 3;

    private const MAX_SHARE_ITEMS = 8;

    /** Сколько позиций показывает список лидеров. */
    private const TOP_ITEMS = 10;

    /** Порядок важности для разреза по категориям: берутся первые LIMIT из того, что выдержали данные. */
    private const CATEGORY_ORDER = ['stat-summary', 'top-list', 'share-bar', 'treemap', 'pareto', 'quadrant', 'diverging-bar', 'abc-classes', 'correlation', 'outliers', 'boxplot', 'histogram', 'waterfall'];

    /** Порядок важности для ряда во времени. */
    private const SERIES_ORDER = ['trend-badge', 'stat-summary', 'extremes', 'growth-bars', 'moving-average', 'weekday-profile', 'calendar-heatmap', 'cumulative', 'waterfall', 'correlation', 'trend-line'];

    /** Часы суток: сводка, самые загруженные и отклонение от среднего часа; «80/20 по часам» ничего не значит. */
    private const HOUR_ORDER = ['stat-summary', 'top-list', 'diverging-bar', 'quadrant'];

    /** По неполной выдаче («топ-5») можно только сравнивать показанное между собой. */
    private const SAMPLE_ORDER = ['top-list', 'quadrant'];

    private const MONTHS = [1 => 'январь', 2 => 'февраль', 3 => 'март', 4 => 'апрель', 5 => 'май', 6 => 'июнь', 7 => 'июль', 8 => 'август', 9 => 'сентябрь', 10 => 'октябрь', 11 => 'ноябрь', 12 => 'декабрь'];

    /**
     * @param  list<array<string, scalar|null>>  $rows  все строки результата
     * @param  array<string, ColumnMeaning>  $measures
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @return list<array<string, mixed>>
     */
    public function build(array $rows, ColumnMeaning $dimension, array $measures, bool $isTime, bool $complete, ?array $period, ?string $dataFirst, ?string $dataLast): array
    {
        if ($measures === [] || $this->isMetricList($dimension, $rows)) {
            return [];
        }

        $lead = $this->leadingMeasure($rows, $measures, $dimension, $isTime);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => is_numeric($row[$lead] ?? null)));

        if (count($rows) < self::MIN_ITEMS) {
            return [];
        }

        if ($isTime) {
            usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a[$dimension->name] ?? ''), (string) ($b[$dimension->name] ?? '')));
        }

        $labels = array_map(static fn (array $row): string => (string) ($row[$dimension->name] ?? ''), $rows);
        $dates = $isTime && array_filter($labels, static fn (string $label): bool => preg_match('/^\d{4}-\d{2}-\d{2}/', $label) !== 1) === [];

        if ($dates) {
            $labels = array_map(static fn (string $label): string => substr($label, 0, 10), $labels);
        }

        [$chart, $titles, $money, $leadKey] = $this->chartOf($rows, $labels, $dimension, $measures, $lead, $isTime);
        $partial = $dates ? self::partialSteps($labels, $period, $dataFirst, $dataLast) : [];
        $chart['partial_labels'] = $partial;

        $call = (object) ['result' => ['data' => ['field_labels' => $titles, 'money_fields' => $money]]];
        $widgets = Measures::withDeclared([$call], fn (): array => [
            ...(new ProfessionalWidgets)->build($chart, $leadKey),
            ...(new InsightWidgets)->build($chart, $leadKey),
            // Значок динамики сравнивает концы ряда: неполный месяц на конце показал бы обвал, которого не было.
            ...(new TopicWidgets)->fromChart($this->without($chart, $partial), $leadKey),
            ...($isTime ? [] : $this->rankings($chart, $leadKey)),
        ]);

        $order = match (true) {
            ! $complete => $isTime ? [] : self::SAMPLE_ORDER,
            $isTime => self::SERIES_ORDER,
            preg_match(ColumnMeaning::HOUR_NAME, $dimension->name) === 1 => self::HOUR_ORDER,
            default => self::CATEGORY_ORDER,
        };
        $byType = [];

        foreach ($widgets as $widget) {
            $byType[$widget['type']] ??= $widget;
        }

        // Матрица двух пропорциональных величин (доля от того же числа, соседние периоды) — прямая линия, а не разбор.
        if (isset($byType['quadrant']) && $this->isProportional($byType['quadrant']['points'] ?? [])) {
            unset($byType['quadrant']);
        }

        // Прирост «день к дню» на длинном ряду — шум: его место занимают среднее скользящее и дни недели.
        $grain = $dates ? self::grain($labels) : null;

        if ($grain === 'day') {
            unset($byType['growth-bars']);
        }

        $chosen = [];

        foreach ($order as $type) {
            if (isset($byType[$type]) && count($chosen) < self::LIMIT) {
                $chosen[] = $byType[$type];
            }
        }

        return $grain === null ? $chosen : array_map(fn (array $widget): array => $this->readableDates($widget, $grain), $chosen);
    }

    /**
     * Шаги ряда, в которые входит не весь месяц или неделя: окно или данные начинаются позже начала шага либо кончаются раньше конца.
     *
     * @param  list<string>  $dates  даты шагов по возрастанию, ГГГГ-ММ-ДД
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @return list<string>
     */
    public static function partialSteps(array $dates, ?array $period, ?string $dataFirst, ?string $dataLast): array
    {
        $grain = self::grain($dates);

        if ($grain === 'day') {
            return [];
        }

        $ends = array_filter([$period['end'] ?? null, $dataLast], static fn (?string $date): bool => is_string($date) && $date !== '');
        $limit = $ends === [] ? null : min($ends);
        $starts = array_filter([$period['start'] ?? null, $dataFirst], static fn (?string $date): bool => is_string($date) && $date !== '');
        $start = $starts === [] ? null : max($starts);
        $partial = [];

        foreach ($dates as $date) {
            $first = new \DateTimeImmutable($date);
            $last = match ($grain) {
                'year' => $first->setDate((int) $first->format('Y'), 12, 31),
                'month' => $first->modify('last day of this month'),
                default => $first->modify('+6 days'),
            };

            if (($limit !== null && $last->format('Y-m-d') > $limit) || ($start !== null && $date < $start)) {
                $partial[] = $date;
            }
        }

        return $partial;
    }

    /**
     * @param  list<string>  $dates
     * @return 'day'|'week'|'month'|'year'
     */
    public static function grain(array $dates): string
    {
        if (count($dates) < 2) {
            return 'day';
        }
        if (array_filter($dates, static fn (string $date): bool => substr($date, 5, 5) !== '01-01') === []) {
            return 'year';
        }
        if (array_filter($dates, static fn (string $date): bool => substr($date, 8, 2) !== '01') === []) {
            return 'month';
        }
        for ($i = 1; $i < count($dates); $i++) {
            if ((new \DateTimeImmutable($dates[$i - 1]))->modify('+7 days')->format('Y-m-d') !== $dates[$i]) {
                return 'day';
            }
        }

        return 'week';
    }

    /**
     * Показатель, вокруг которого строится разбор: тот, по которому запрос уже упорядочил строки, иначе деньги.
     *
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $measures
     */
    private function leadingMeasure(array $rows, array $measures, ColumnMeaning $dimension, bool $isTime): string
    {
        $additive = array_keys(array_filter($measures, fn (ColumnMeaning $measure): bool => $this->isAdditive($measure, $dimension, $isTime)));
        $candidates = $additive ?: array_keys($measures);

        if (! $isTime) {
            foreach ($candidates as $name) {
                $values = array_map('floatval', array_filter(array_column($rows, $name), 'is_numeric'));
                $descending = $values;
                rsort($descending);
                $ascending = array_reverse($descending);

                if (count(array_unique($values)) > 1 && ($values === $descending || $values === $ascending)) {
                    return $name;
                }
            }
        }

        // Колонка изменения — то, ради чего сравнивали: разбор строится вокруг неё, а не вокруг одного из периодов.
        foreach ($candidates as $name) {
            if ($measures[$name]->kind === ColumnMeaning::MONEY && preg_match('/change|diff|delta|изменени|прирост/iu', $name.' '.$measures[$name]->title) === 1) {
                return $name;
            }
        }

        foreach ($candidates as $name) {
            if ($measures[$name]->kind === ColumnMeaning::MONEY) {
                return $name;
            }
        }

        return $candidates[0];
    }

    /**
     * Можно ли складывать значения по строкам этого разреза.
     */
    public function isAdditive(ColumnMeaning $measure, ColumnMeaning $dimension, bool $isTime): bool
    {
        $text = mb_strtolower($measure->name.' '.$measure->title);

        if ($measure->kind === ColumnMeaning::PERCENT
            || ($measure->kind === ColumnMeaning::QUANTITY && $measure->unit === null)
            || ! Measures::isAdditive($measure->name)
            || preg_match('/средн|доля|наценк|\bцена\b|%/u', $text) === 1) {
            return false;
        }
        // Остаток на разные даты не складывается: это один и тот же товар, посчитанный снова.
        if ($isTime && preg_match('/stock|balance|on_hand|остат/u', $text) === 1) {
            return false;
        }
        if ($measure->kind === ColumnMeaning::MONEY) {
            return true;
        }
        if (preg_match('/receipt|check|чек/u', $text) === 1) {
            return $isTime || preg_match('/store|warehouse|shop|hour|магазин|склад|час/u', mb_strtolower($dimension->name.' '.$dimension->title)) === 1;
        }

        // Число разных покупателей, товаров, поставщиков, магазинов и дней по строкам не складывается.
        return preg_match('/customer|buyer|sku|products?_count|count_products?|supplier|stores?_count|count_stores?|days|покупател|наименован|поставщик|дней/u', $text) !== 1;
    }

    /**
     * Строки «показатель — значение» (разные величины в одной колонке) и выдача с собственной строкой итога: долей и рейтинга здесь нет.
     *
     * @param  list<array<string, scalar|null>>  $rows
     */
    private function isMetricList(ColumnMeaning $dimension, array $rows): bool
    {
        if (preg_match('/^(?:metric|indicator|measure|parameter|section|показатель)(?:_name)?$/iu', $dimension->name) === 1) {
            return true;
        }

        foreach ($rows as $row) {
            if (preg_match('/^(?:итого|всего|total)\b/iu', (string) ($row[$dimension->name] ?? '')) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Срез в формате построителей прежнего чата. Имена показателей внутренние: префикс `avg_` говорит построителям,
     * что величину нельзя складывать, а подписи объявляются по-русски вместе с единицей.
     *
     * @param  list<array<string, scalar|null>>  $rows
     * @param  list<string>  $labels
     * @param  array<string, ColumnMeaning>  $measures
     * @return array{array<string, mixed>, array<string, string>, list<string>, string}
     */
    private function chartOf(array $rows, array $labels, ColumnMeaning $dimension, array $measures, string $lead, bool $isTime): array
    {
        $datasets = [];
        $titles = [];
        $money = [];
        $leadKey = '';
        $ordered = [$lead => $measures[$lead]] + $measures;

        foreach (array_keys($ordered) as $index => $name) {
            $measure = $ordered[$name];
            $key = $this->isAdditive($measure, $dimension, $isTime) ? 'm'.$index : 'avg_m'.$index;
            $unit = $measure->kind === ColumnMeaning::PERCENT ? '%' : $measure->unit;
            $titles[$key] = $unit === null || $unit === '' || $measure->kind === ColumnMeaning::MONEY || str_ends_with($measure->title, $unit) ? $measure->title : $measure->title.', '.$unit;

            if ($measure->kind === ColumnMeaning::MONEY) {
                $money[] = $key;
            }
            if ($name === $lead) {
                $leadKey = $key;
            }

            $datasets[] = [
                'label' => $key,
                'title' => $titles[$key],
                'unit' => $measure->kind === ColumnMeaning::MONEY ? 'money' : 'count',
                'data' => array_map(static fn (array $row): float => round((float) ($row[$name] ?? 0), 3), $rows),
            ];
        }

        $chart = [
            'type' => $isTime ? 'line' : 'bar',
            'labels' => $labels,
            'label_field' => $dimension->name,
            'label_is_time' => $isTime,
            'datasets' => $datasets,
        ];

        return [$chart, $titles, $money, $leadKey];
    }

    /**
     * Список лидеров и полоса долей.
     *
     * @param  array<string, mixed>  $chart
     * @return list<array<string, mixed>>
     */
    private function rankings(array $chart, string $lead): array
    {
        $values = $chart['datasets'][0]['data'];
        $items = [];

        foreach ($values as $index => $value) {
            $items[] = ['label' => $chart['labels'][$index], 'value' => $value];
        }

        // Запрос отсортирован по возрастанию («меньше всего», «сильнее всего упали»): список начинается с того же конца.
        $ascending = $values;
        sort($ascending);
        $fromBottom = count(array_unique($values)) >= self::MIN_ITEMS && $values === $ascending;
        usort($items, static fn (array $a, array $b): int => $fromBottom ? $a['value'] <=> $b['value'] : $b['value'] <=> $a['value']);
        $heading = match (true) {
            ! $fromBottom => 'Лидеры',
            min($values) < 0 => 'Наибольшее снижение',
            default => 'Меньше всего',
        };
        $widgets = [['type' => 'top-list', 'title' => $heading.': '.Measures::title($lead), 'items' => array_slice($items, 0, self::TOP_ITEMS)]];

        if (Measures::isAdditive($lead) && count($items) <= self::MAX_SHARE_ITEMS && min($values) >= 0 && array_sum($values) > 0) {
            $widgets[] = ['type' => 'share-bar', 'title' => 'Доли: '.Measures::title($lead), 'items' => $items];
        }

        return $widgets;
    }

    /**
     * @param  list<array{x: float|int, y: float|int}>  $points
     */
    private function isProportional(array $points): bool
    {
        $count = count($points);

        if ($count < 2) {
            return false;
        }

        $meanX = array_sum(array_column($points, 'x')) / $count;
        $meanY = array_sum(array_column($points, 'y')) / $count;
        $together = $spreadX = $spreadY = 0.0;

        foreach ($points as $point) {
            $together += ($point['x'] - $meanX) * ($point['y'] - $meanY);
            $spreadX += ($point['x'] - $meanX) ** 2;
            $spreadY += ($point['y'] - $meanY) ** 2;
        }

        return $spreadX > 0 && $spreadY > 0 && abs($together) / sqrt($spreadX * $spreadY) >= 0.98;
    }

    /**
     * @param  array<string, mixed>  $chart
     * @param  list<string>  $labels  шаги, которые надо убрать
     * @return array<string, mixed>
     */
    private function without(array $chart, array $labels): array
    {
        if ($labels === []) {
            return $chart;
        }

        $keep = array_keys(array_filter($chart['labels'], static fn (string $label): bool => ! in_array($label, $labels, true)));
        $pick = static fn (array $values): array => array_map(static fn (int $index): mixed => $values[$index], $keep);
        $chart['labels'] = $pick($chart['labels']);

        foreach ($chart['datasets'] as &$dataset) {
            $dataset['data'] = $pick($dataset['data']);
        }
        unset($dataset);

        return $chart;
    }

    /**
     * Даты в подписях — по-русски. Поле `date` календаря остаётся машинным: раскладку по нему делает клиент.
     *
     * @param  array<array-key, mixed>  $widget
     * @return array<array-key, mixed>
     */
    private function readableDates(array $widget, string $grain): array
    {
        foreach ($widget as $key => $value) {
            if ($key === 'date') {
                continue;
            }
            if (is_array($value)) {
                $widget[$key] = $this->readableDates($value, $grain);
            } elseif (is_string($value)) {
                $widget[$key] = preg_replace_callback(
                    '/\b(\d{4})-(\d{2})-(\d{2})\b/',
                    static fn (array $match): string => match ($grain) {
                        'year' => $match[1],
                        'month' => self::MONTHS[(int) $match[2]].' '.$match[1],
                        default => $match[3].'.'.$match[2].'.'.$match[1],
                    },
                    $value,
                );
            }
        }

        // «с ноябрь по декабрь» по-русски не читается: месяцы и годы показываются стрелкой.
        if (($widget['type'] ?? null) === 'trend-badge' && $grain !== 'day') {
            $widget['caption'] = preg_replace('/^с (.+?) по ([^:]+)/u', '$1 → $2', (string) $widget['caption']);
        }

        return $widget;
    }
}
