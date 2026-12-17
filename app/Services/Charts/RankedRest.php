<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\Support\Measures;

/**
 * «Топ-N и остальные»: хвост рейтинга сворачивается в одну строку-агрегат, а не отбрасывается.
 *
 * Отброшенный хвост делает картинку частью, выданной за целое: круг из пяти товаров не даёт и 100 %, столбцы
 * обрываются на трёхсотой позиции, а сумма на экране расходится с итогом. Здесь строки хвоста складываются
 * в «Остальные (K)», так что сумма ряда равна прежней — либо итогу, который объявил сам инструмент.
 *
 * Складывать можно не всякий показатель: средняя цена, доля и число уникальных по категориям в сумме
 * дают число, которого нет ни в одной строке данных. Решает семантический слой (`Measures::isAdditive` с разрезом
 * ряда); одно неаддитивное значение — и строка «Остальные» не строится вовсе, а причина называется словами.
 */
final class RankedRest
{
    public const LABEL = 'Остальные';

    /** Допуск при сверке итога инструмента с суммой показанных строк. */
    private const TOLERANCE = 0.01;

    /**
     * Свернуть хвост за первыми `keep` строками.
     *
     * Строки приходят отсортированными рейтингом: сворачивается именно хвост, порядок не меняется.
     *
     * @param  array<string, mixed>  $chart  labels, label_field, label_is_time, totals, sample_of
     * @param  list<array<string, mixed>>  $datasets  label (поле показателя), title, unit, data
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>, rest: array{index: int, count: int, source: string}|null, note: string|null}
     */
    public static function fold(array $chart, array $datasets, int $keep): array
    {
        $labels = array_values(array_map('strval', $chart['labels'] ?? []));
        $unchanged = ['labels' => $labels, 'datasets' => $datasets, 'rest' => null, 'note' => null];

        if ($keep < 1 || count($labels) <= $keep || $datasets === [] || ($chart['label_is_time'] ?? false) === true) {
            return $unchanged;
        }

        $dimension = is_string($chart['label_field'] ?? null) ? $chart['label_field'] : null;
        $notAdditive = [];

        foreach ($datasets as $dataset) {
            if (! Measures::isAdditive((string) $dataset['label'], $dimension)) {
                $notAdditive[] = '«'.($dataset['title'] ?? $dataset['label']).'»';
            }
        }

        if ($notAdditive !== []) {
            return [...$unchanged, 'note' => sprintf(
                'Остальные позиции в одну строку не сведены: %s по этому разрезу не складывается.',
                count($notAdditive) === 1 ? 'показатель '.$notAdditive[0] : 'показатели '.implode(', ', $notAdditive),
            )];
        }

        $population = is_numeric($chart['sample_of'] ?? null) ? (int) $chart['sample_of'] : count($labels);
        $totals = is_array($chart['totals'] ?? null) ? $chart['totals'] : [];
        $partial = $population > count($labels);
        $rests = [];

        foreach ($datasets as $index => $dataset) {
            $values = array_map('floatval', $dataset['data'] ?? []);
            $head = array_sum(array_slice($values, 0, $keep));

            if (! $partial) {
                $rests[$index] = array_sum(array_slice($values, $keep));

                continue;
            }

            // Строк в ответе меньше, чем в выборке: хвост за пределами ответа известен только по итогу инструмента.
            $total = $totals[$dataset['label']] ?? null;

            if (! is_numeric($total)) {
                return [...$unchanged, 'note' => 'Остальные позиции в одну строку не сведены: инструмент не передал итог по всей выборке.'];
            }

            $rest = (float) $total - $head;
            $hasNegative = array_filter($values, static fn (float $value): bool => $value < 0) !== [];

            if (! $hasNegative && $rest < -self::TOLERANCE * max(1.0, abs((float) $total))) {
                return [...$unchanged, 'note' => 'Остальные позиции в одну строку не сведены: итог инструмента меньше суммы показанных строк.'];
            }

            $rests[$index] = $rest;
        }

        $count = $population - $keep;
        $folded = [];

        foreach ($datasets as $index => $dataset) {
            $values = array_values($dataset['data'] ?? []);
            $folded[] = [...$dataset, 'data' => [...array_slice($values, 0, $keep), round($rests[$index], 3)]];
        }

        return [
            'labels' => [...array_slice($labels, 0, $keep), sprintf('%s (%d)', self::LABEL, $count)],
            'datasets' => $folded,
            'rest' => ['index' => $keep, 'count' => $count, 'source' => $partial ? 'totals' : 'rows'],
            'note' => null,
        ];
    }
}
