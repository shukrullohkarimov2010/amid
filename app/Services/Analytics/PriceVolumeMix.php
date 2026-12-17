<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Раскладка изменения выручки на эффекты цены, объёма и структуры («цена — объём — структура»).
 *
 * Одна на всех: её вызывают и `explain_change` (по запросу модели), и движок причин (`app/Services/Insights`).
 * Две копии одной формулы разошлись бы при первой правке, а сходимость раскладки — условие того, что вывод
 * подаётся как факт.
 *
 * По продолжающим продаваться позициям:
 *   эффект цены      = (Ц₁ − Ц₀) × К₀
 *   эффект объёма    = (К₁ − К₀) × Ц₀
 *   эффект структуры = (Ц₁ − Ц₀) × (К₁ − К₀)
 *
 * Сумма трёх эффектов тождественно равна Ц₁К₁ − Ц₀К₀, поэтому вместе с вкладом новых и выбывших позиций раскладка
 * обязана сойтись с общим изменением. Сходимость проверяется явно.
 */
final class PriceVolumeMix
{
    /**
     * Допустимое расхождение при сверке раскладки с общим изменением. Нужно только для компенсации округлений
     * при работе с плавающей точкой.
     */
    public const RECONCILIATION_TOLERANCE = 0.5;

    /**
     * @param  array<string, array{revenue: float, quantity: float}>  $current  позиция => выручка и количество периода
     * @param  array<string, array{revenue: float, quantity: float}>  $baseline  то же за базу
     * @return array<string, mixed>
     */
    public static function decompose(array $current, array $baseline, float $totalChange, float $tolerance = self::RECONCILIATION_TOLERANCE): array
    {
        $priceEffect = 0.0;
        $volumeEffect = 0.0;
        $mixEffect = 0.0;
        $newEffect = 0.0;
        $lostEffect = 0.0;
        $notComparable = 0;

        foreach (array_unique([...array_keys($current), ...array_keys($baseline)]) as $item) {
            $currentItem = $current[$item] ?? null;
            $baselineItem = $baseline[$item] ?? null;

            if ($baselineItem === null) {
                $newEffect += $currentItem['revenue'];

                continue;
            }

            if ($currentItem === null) {
                $lostEffect -= $baselineItem['revenue'];

                continue;
            }

            // Без количества цену вычислить нельзя (деление на ноль).
            // Такие позиции относим к неразложимым и учитываем целиком,
            // чтобы раскладка всё равно сошлась с общим изменением.
            if ($currentItem['quantity'] == 0.0 || $baselineItem['quantity'] == 0.0) {
                $notComparable++;
                $newEffect += $currentItem['revenue'] - $baselineItem['revenue'];

                continue;
            }

            $currentPrice = $currentItem['revenue'] / $currentItem['quantity'];
            $baselinePrice = $baselineItem['revenue'] / $baselineItem['quantity'];
            $priceDelta = $currentPrice - $baselinePrice;
            $quantityDelta = $currentItem['quantity'] - $baselineItem['quantity'];

            $priceEffect += $priceDelta * $baselineItem['quantity'];
            $volumeEffect += $quantityDelta * $baselinePrice;
            $mixEffect += $priceDelta * $quantityDelta;
        }

        $sum = $priceEffect + $volumeEffect + $mixEffect + $newEffect + $lostEffect;
        $reconciled = abs($sum - $totalChange) <= $tolerance;

        return [
            'price_effect' => Metrics::round($priceEffect, 2),
            'volume_effect' => Metrics::round($volumeEffect, 2),
            'mix_effect' => Metrics::round($mixEffect, 2),
            'new_items_effect' => Metrics::round($newEffect, 2),
            'lost_items_effect' => Metrics::round($lostEffect, 2),
            'effects_sum' => Metrics::round($sum, 2),
            'total_change' => Metrics::round($totalChange, 2),
            'reconciled' => $reconciled,
            // Все пять составляющих одной строкой: по частям (цена, новые, структура) модель теряла объём и выбывшие позиции.
            'breakdown_text' => $reconciled
                ? sprintf(
                    'Изменение %s складывается из пяти составляющих: цена %s; объём %s; структура %s; новые позиции %s; выбывшие позиции %s.',
                    self::signed($totalChange),
                    self::signed($priceEffect),
                    self::signed($volumeEffect),
                    self::signed($mixEffect),
                    self::signed($newEffect),
                    self::signed($lostEffect),
                )
                : null,
            'not_comparable_items' => $notComparable,
            'interpretation' => $reconciled
                ? 'Эффект цены — изменение средней цены при прежних объёмах. Эффект объёма — изменение '
                    .'количества при прежних ценах. Эффект структуры — их совместное влияние. '
                    .'Сумма эффектов сходится с общим изменением.'
                : 'ВНИМАНИЕ: раскладка не сошлась с общим изменением. Не приводи её пользователю как точную, '
                    .'ограничься общими цифрами изменения.',
        ];
    }

    private static function signed(float $value): string
    {
        $rounded = Metrics::round($value, 2);

        return ($rounded > 0 ? '+' : ($rounded < 0 ? '−' : '')).number_format(abs($rounded), 2, ',', ' ');
    }
}
