<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Charts\RequestedChartType;
use App\Services\SqlChat\Contracts\SqlResult;

/**
 * Виджеты для ответа по SQL: из таблицы результата, в том же формате, что отдаёт `WidgetBuilder`.
 *
 * Форма данных выбирает вид: одна строка — карточки (KPI) с единицей и валютой; колонка даты и число — линия;
 * категория и число — столбцы (до 15, по убыванию значения); доли, дающие 100 %, — кольцо. Таблица результата есть
 * всегда, кроме ответа из одного значения. Не больше четырёх виджетов; служебные колонки (идентификаторы, ранги,
 * признаки) не показываются; рисуется только то, что вернул запрос, — «Маржа», о которой не спрашивали, не появится.
 */
final class SqlWidgetBuilder
{
    private const MAX_WIDGETS = 4;

    private const MAX_KPI = 3;

    private const MAX_BARS = 15;

    private const TABLE_ROWS = 100;

    private const TABLE_COLUMNS = 8;

    /** Служебные колонки: идентификаторы, номера строк и признаки качества. */
    private const SERVICE = '/(?:^|_)(?:id|uuid|rank|rownum|row_number|position|cost_known|is_[a-z]+|flag|complete|day_complete|complete_day)$|^(?:id|n|rn)$/i';

    private const TIME_NAMES = '/^(?:date|day|week|month|quarter|year|period|dt)$/i';

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @return list<array<string, mixed>>
     */
    public function build(SqlResult $result, array $meanings, ?array $period, ?string $dataLast, string $currency = 'сомони'): array
    {
        $widgets = $result->rows === []
            ? [['type' => 'empty', 'title' => 'Данных нет', 'caption' => 'Запрос выполнен: подходящих строк в витрине нет. Это ответ витрины, а не ноль продаж.', 'hint' => null]]
            : $this->widgetsFor($result, $meanings, $period);

        $widgets = array_slice($widgets, 0, self::MAX_WIDGETS);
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
     * @return list<array<string, mixed>>
     */
    private function widgetsFor(SqlResult $result, array $meanings, ?array $period): array
    {
        $visible = array_filter($meanings, fn (ColumnMeaning $meaning): bool => preg_match(self::SERVICE, $meaning->name) !== 1 && ! $this->isFlag($meaning, $result));
        $measures = array_filter($visible, static fn (ColumnMeaning $meaning): bool => $meaning->isNumeric());
        $dimensions = array_filter($visible, static fn (ColumnMeaning $meaning): bool => ! $meaning->isNumeric());
        $rows = $result->rows;
        $widgets = [];

        if ($measures !== [] && count($rows) === 1) {
            $widgets = $this->cards($rows[0], $measures, $dimensions, $period);
        } elseif ($measures !== [] && count($dimensions) === 1 && count($rows) >= 2) {
            $dimension = array_values($dimensions)[0];
            $widgets = $this->charts($rows, $dimension, $measures);
        }

        if ($visible !== []) {
            $widgets[] = $this->table($result, $visible);
        }

        return $widgets;
    }

    /**
     * Число без единицы (или текст «0»/«1»), у которого во всех строках 0 или 1, — признак (день загружен целиком), а не показатель: его не рисуют.
     */
    private function isFlag(ColumnMeaning $meaning, SqlResult $result): bool
    {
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

        foreach ($measures as $name => $meaning) {
            if (count($cards) >= self::MAX_KPI || ! is_numeric($row[$name] ?? null)) {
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
                'value' => round((float) $row[$name], 2),
                'caption' => implode(' · ', $caption),
                'unit' => $meaning->kind === ColumnMeaning::PERCENT ? '%' : null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        return $cards;
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array<string, ColumnMeaning>  $measures
     * @return list<array<string, mixed>>
     */
    private function charts(array $rows, ColumnMeaning $dimension, array $measures): array
    {
        $isTime = $dimension->kind === ColumnMeaning::DATE || preg_match(self::TIME_NAMES, $dimension->name) === 1;
        $groups = [];

        foreach ($measures as $name => $meaning) {
            $groups[$this->unitKey($meaning)][$name] = $meaning;
        }

        $widgets = [];

        foreach (array_slice($groups, 0, 2, true) as $group) {
            $widget = $isTime ? $this->timeChart($rows, $dimension, $group) : $this->categoryChart($rows, $dimension, $group);

            if ($widget !== null) {
                $widgets[] = $widget;
            }
        }

        return $widgets;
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
     * @return array<string, mixed>|null
     */
    private function timeChart(array $rows, ColumnMeaning $dimension, array $group): ?array
    {
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a[$dimension->name] ?? ''), (string) ($b[$dimension->name] ?? '')));
        $raw = array_map(static fn (array $row): string => (string) ($row[$dimension->name] ?? ''), $rows);
        $grain = $this->grainOf($raw);
        $labels = array_map(fn (string $value): string => $this->readable($value, $grain), $raw);

        return [
            'type' => count($rows) >= 3 ? 'line' : 'bar',
            'label_is_time' => true,
            'title' => 'Динамика: '.$this->titles($group),
            'label_field' => $dimension->name,
            'labels' => $labels,
            'label_titles' => [],
            'datasets' => $this->datasets($rows, $group),
        ];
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

        if (! $ascending && ! $descending) {
            usort($rows, static fn (array $a, array $b): int => (float) ($b[$lead] ?? 0) <=> (float) ($a[$lead] ?? 0));
        }

        $total = count($rows);
        $rows = array_slice($rows, 0, self::MAX_BARS);
        $labels = array_map(static fn (array $row): string => (string) ($row[$dimension->name] ?? ''), $rows);
        $datasets = $this->datasets($rows, $group);
        $title = $this->titles($group).' · '.mb_strtolower($dimension->title).($total > self::MAX_BARS ? ' (первые '.self::MAX_BARS.' из '.$total.')' : '');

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
            'type' => $long || count($labels) > 8 ? 'hbar' : 'bar',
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
     * @param  array<string, ColumnMeaning>  $visible
     * @return array<string, mixed>
     */
    private function table(SqlResult $result, array $visible): array
    {
        $shown = array_slice($visible, 0, self::TABLE_COLUMNS, true);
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
                    $meaning->isNumeric() && is_numeric($value) => round((float) $value, 2),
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

        $total = count($result->rows);

        return [
            'type' => 'table',
            'title' => $total > self::TABLE_ROWS ? 'Результат запроса (первые '.self::TABLE_ROWS.' из '.$total.')' : 'Результат запроса',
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
