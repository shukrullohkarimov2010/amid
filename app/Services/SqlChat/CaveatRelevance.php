<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;

/**
 * Какие оговорки меняют чтение чисел этого ответа (остаются в тексте), а какие лишь описывают устройство данных
 * (уходят в «Как получено»). Неизвестная оговорка остаётся в тексте.
 */
final class CaveatRelevance
{
    private const BACKGROUND = [
        'Остатки — снимок на одну дату',
        'Условные остатки 1С под собственное производство в итог не включены',
        'В остатках бывают отрицательные значения',
        'Цена в остатках — цена последней продажи',
        'Цена за единицу: за штуку',
        'Оплаты картами — часть продаж',
        'Себестоимость загружена за ограниченный период',
        'Возвраты от покупателей загружены за ограниченный период',
        'Продажи по дисконтным картам — часть общих продаж',
        'Число карт по строкам нельзя складывать',
        'Виды цен — служебные коды',
        'Это установленные цены из регистра цен',
        'Справочная цена — установленная цена',
        'Бренд, объём, вес',
        'Закупки загружены за ограниченный период',
        'Сумму закупок посчитали по регистру',
        'Спрос рассчитан за последние тридцать дней',
        'Поступления загружены за ограниченный период',
        'Сумму поступлений посчитали по накладным',
        'Возвраты поставщикам загружены за ограниченный период',
        'Расчёты с поставщиками загружены за ограниченный период',
        'Последние дни регистра расчётов',
        'Перемещения загружены за ограниченный период',
    ];

    /**
     * @param  list<string>  $caveats
     * @param  array<string, ColumnMeaning>  $meanings  показанные колонки
     * @return array{list<string>, list<string>} в тексте ответа и в «Как получено»
     */
    public static function split(array $caveats, SqlResult $result, array $meanings): array
    {
        $mixed = array_filter($meanings, static fn (ColumnMeaning $meaning): bool => $meaning->mixedUnits) !== [];
        $idle = array_filter($meanings, static fn (ColumnMeaning $meaning): bool => preg_match('/without_sales|idle/i', $meaning->name) === 1 || preg_match('/без продаж/iu', $meaning->title) === 1) !== [];
        $body = [];
        $background = [];

        foreach ($caveats as $caveat) {
            $aside = match (true) {
                str_starts_with($caveat, 'Количество измеряется в штуках') || str_starts_with($caveat, 'Остаток измеряется в штуках') => ! $mixed,
                str_starts_with($caveat, 'Среди поставщиков есть внутренний') => ! self::mentions($result, 'РЦ'),
                str_starts_with($caveat, 'Условные слои исключены') => ! $idle,
                default => array_filter(self::BACKGROUND, static fn (string $start): bool => str_starts_with($caveat, $start)) !== [],
            };

            if ($aside) {
                $background[] = $caveat;
            } else {
                $body[] = $caveat;
            }
        }

        return [$body, $background];
    }

    private static function mentions(SqlResult $result, string $word): bool
    {
        foreach ($result->rows as $row) {
            foreach ($row as $cell) {
                if (is_string($cell) && str_contains($cell, $word)) {
                    return true;
                }
            }
        }

        return false;
    }
}
