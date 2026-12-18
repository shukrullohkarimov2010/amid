<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Support\Currency;
use App\Support\Measures;
use App\Support\NumberFormat;

/**
 * Таблица результата сводного запроса в виде готовых строк: для карточки дашборда, письма и страницы отчёта.
 *
 * Числа приходят из инструмента и здесь только форматируются: ничего не пересчитывается, не округляется сверх вида
 * и не достраивается. Нет значения (null) — прочерк, а не ноль.
 */
final class ResultTable
{
    /**
     * @param  array<string, mixed>  $data  `data` результата сводного запроса
     * @return array{columns: list<array{key: string, label: string, numeric: bool}>, rows: list<list<string>>, footer: list<string>|null, total_rows: int, truncated: bool}
     */
    public static function fromData(array $data, int $maxRows = 50): array
    {
        $dimensions = array_values(array_filter((array) ($data['dimensions'] ?? []), 'is_string'));
        $measureMeta = is_array($data['measures'] ?? null) ? $data['measures'] : [];
        $measures = array_values(array_filter(array_keys($measureMeta), 'is_string'));
        $columns = [];

        foreach ($dimensions as $dimension) {
            $columns[] = ['key' => $dimension, 'label' => Measures::TITLES[$dimension] ?? $dimension, 'numeric' => false];
        }

        foreach ($measures as $measure) {
            $label = is_array($measureMeta[$measure] ?? null) && is_string($measureMeta[$measure]['label'] ?? null)
                ? $measureMeta[$measure]['label']
                : (Measures::TITLES[$measure] ?? $measure);
            $columns[] = ['key' => $measure, 'label' => $label, 'numeric' => true];
        }

        $allRows = array_values(array_filter((array) ($data['rows'] ?? []), 'is_array'));
        $rows = [];

        foreach (array_slice($allRows, 0, max(1, $maxRows)) as $row) {
            $cells = [];

            foreach ($dimensions as $dimension) {
                $cells[] = self::text($row[$dimension] ?? null);
            }

            foreach ($measures as $measure) {
                $cells[] = self::formatValue($measure, $row[$measure] ?? null, self::unitOf($measureMeta[$measure] ?? null));
            }

            $rows[] = $cells;
        }

        $footer = null;
        $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];

        if ($dimensions !== [] && $totals !== []) {
            $footer = [];

            foreach ($dimensions as $index => $dimension) {
                $footer[] = $index === 0 ? 'Итого' : '';
            }

            foreach ($measures as $measure) {
                $additive = is_array($measureMeta[$measure] ?? null) && ($measureMeta[$measure]['additive'] ?? false) === true;
                $footer[] = $additive && isset($totals[$measure]) && is_numeric($totals[$measure])
                    ? self::formatValue($measure, (float) $totals[$measure], self::unitOf($measureMeta[$measure]))
                    : '—';
            }
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
            'footer' => $footer,
            'total_rows' => count($allRows),
            'truncated' => count($allRows) > count($rows),
        ];
    }

    /**
     * Значение показателя словами: «1 234,50 сомони», «12,3 %», «3 450».
     */
    public static function formatValue(string $measure, mixed $value, ?string $unit = null): string
    {
        if (! is_numeric($value)) {
            return '—';
        }

        $number = (float) $value;

        if (in_array($measure, Measures::MONEY, true)) {
            return NumberFormat::money($number, 2);
        }

        $decimals = abs($number - round($number)) < 0.005 ? 0 : 2;
        $text = NumberFormat::number($number, $decimals);

        if ($unit === '%') {
            return $text.' %';
        }

        return $unit !== null && $unit !== '' && ! in_array($unit, ['RUB', 'TJS', 'USD', 'EUR'], true)
            ? $text.' '.$unit
            : $text.(in_array($unit, ['RUB', 'TJS', 'USD', 'EUR'], true) ? Currency::suffix() : '');
    }

    private static function text(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return is_scalar($value) ? (string) $value : '—';
    }

    private static function unitOf(mixed $meta): ?string
    {
        return is_array($meta) && is_string($meta['unit'] ?? null) ? $meta['unit'] : null;
    }
}
