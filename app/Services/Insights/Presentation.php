<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\Services\Analytics\AnalyticsSchema;
use App\Support\Currency;

/**
 * Подписи чисел в текстах находок: единицы из схемы, валюта из подключённого источника, знак изменения явный.
 *
 * Текст находки — не ответ пользователю (ответ пишет слой ответов), а проверяемая формулировка: каждое число в ней
 * есть и в структурных полях находки, поэтому сверка числа ответа с результатом не зависит от текста.
 */
final class Presentation
{
    public static function amount(AnalyticsSchema $schema, string $metric, float $value, bool $signed = false): string
    {
        $unit = $schema->hasMeasure(AnalyticsSchema::TABLE_SALES, $metric) ? $schema->measure(AnalyticsSchema::TABLE_SALES, $metric)['unit'] : '';
        $rounded = abs($value) >= 1000 ? round($value) : round($value, 2);
        $text = number_format(abs($rounded), abs($rounded) >= 1000 ? 0 : 2, ',', ' ');
        $sign = $signed ? ($rounded > 0 ? '+' : ($rounded < 0 ? '−' : '')) : ($rounded < 0 ? '−' : '');

        return $sign.$text.($unit === 'RUB' ? Currency::suffix() : ($unit === '' ? '' : ' '.$unit));
    }

    public static function percent(?float $value, bool $signed = true): string
    {
        if ($value === null) {
            return 'не определено';
        }

        $text = number_format(abs($value), 1, ',', ' ').' %';

        return ($value < 0 ? '−' : ($signed && $value > 0 ? '+' : '')).$text;
    }
}
