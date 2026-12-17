<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\DTO\ToolCall;
use App\Support\Measures;

/**
 * Итоговые числа результата, которые текст называет главными, обязаны быть и в виджетах.
 *
 * Ответ «Итог по показателю «Себестоимость»: 82 012 632,41» строится из итога инструмента (`totals`), а панель
 * при разрезе рисовала только строки: в столбцах и таблице итога не было, и число из текста нельзя было найти
 * ни на одной карточке. Тот же разрыв у разбора среднего чека: средний чек и медиана названы в тексте, а на
 * панели стояло лишь распределение по четвертям. Текст, таблица, график и карточки обязаны строиться из одного
 * результата, поэтому недостающие итоги добавляются карточками из него же, ничего не пересчитывая.
 *
 * Источники чисел: `data.totals` (итог по всей выборке у сводной таблицы) и `data.headline` (заглавные значения
 * разборов: средний чек, медиана, чеков, выручка). Число, которое уже есть в любом виджете, повторно не показывается.
 */
final class HeadlineCards
{
    /** Не больше карточек этого вида на ответ: итоги шести показателей панель не читает. */
    private const MAX_CARDS = 4;

    /** Допуск сравнения: числа в виджетах округлены до сотых. */
    private const TOLERANCE = 0.0051;

    /**
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<int, array<string, mixed>>  $widgets
     * @return list<array<string, mixed>> карточки, которых не хватает
     */
    public static function missing(array $toolCalls, array $widgets): array
    {
        // Ответ «ничего не найдено» остаётся одной карточкой «пусто»: итоги к нему не прикладываются.
        if (array_filter($widgets, static fn (array $widget): bool => ($widget['type'] ?? null) !== 'empty') === []) {
            return [];
        }

        $present = self::numbersIn($widgets);
        $cards = [];

        foreach ($toolCalls as $toolCall) {
            $result = $toolCall->result ?? null;

            if (! is_array($result) || ($result['success'] ?? false) !== true || ! is_array($result['data'] ?? null)) {
                continue;
            }

            $data = $result['data'];

            foreach (['totals' => 'Итог по всей выборке', 'headline' => 'Главное число ответа'] as $source => $caption) {
                $values = $data[$source] ?? null;

                if (! is_array($values)) {
                    continue;
                }

                foreach ($values as $field => $value) {
                    // `totals` у разных инструментов — обзор (позиции, доли, залежи), а не итог показателя. Итогом он
                    // считается только у полей, которые результат сам объявил своими показателями.
                    if ($source === 'totals' && ! isset($data['measures'][$field])) {
                        continue;
                    }

                    if (! is_string($field) || ! self::isNumber($value) || self::contains($present, (float) $value)) {
                        continue;
                    }

                    $cards[] = [
                        'type' => 'kpi',
                        'title' => self::titleOf($data, $field),
                        'caption' => $caption,
                        'value' => $value,
                        'unit' => is_string($data['measures'][$field]['unit'] ?? null) ? $data['measures'][$field]['unit'] : '',
                    ];
                    $present[] = (float) $value;

                    if (count($cards) >= self::MAX_CARDS) {
                        return $cards;
                    }
                }
            }
        }

        return $cards;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function titleOf(array $data, string $field): string
    {
        $label = $data['measures'][$field]['label'] ?? null;

        return is_string($label) && $label !== '' ? $label : Measures::title($field);
    }

    private static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    /**
     * @param  list<float>  $present
     */
    private static function contains(array $present, float $value): bool
    {
        foreach ($present as $number) {
            if (abs($number - $value) <= max(self::TOLERANCE, abs($value) * 1e-9)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Все числа, которые видны в виджетах: значения карточек, ряды, строки таблиц, элементы списков.
     *
     * @return list<float>
     */
    private static function numbersIn(mixed $node): array
    {
        if (self::isNumber($node)) {
            return [(float) $node];
        }

        if (! is_array($node)) {
            return [];
        }

        $numbers = [];

        foreach ($node as $child) {
            array_push($numbers, ...self::numbersIn($child));
        }

        return $numbers;
    }
}
