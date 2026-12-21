<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

use App\Services\Analytics\ProductAttributeExtractor;

/**
 * Признаки товара, которые лежат внутри наименования: бренд, объём, вес, вкус, тара, процент (жирность, крепость).
 *
 * Отдельных полей под них в данных нет, и модель, не найдя колонки, отвечала «нет данных». Здесь они выводятся выражениями ClickHouse по
 * тем же правилам, что и в `ProductAttributeExtractor` (кавычки либо слова между видом товара и размером; словари вкусов и тары;
 * единицы объёма и веса): модель не пишет регулярки сама, а получает готовые колонки справочника товаров. Что распознать нельзя —
 * честное «не определён» либо NULL, а не угадывание.
 */
final class ProductNameParts
{
    /** Значение текстовых признаков, когда по наименованию их определить нельзя. */
    public const UNKNOWN = 'не определён';

    /** Признаки справочника товаров, выведенные из наименования. */
    public const COLUMNS = ['brand', 'brand_known', 'volume_l', 'weight_g', 'name_percent', 'flavor', 'package'];

    /**
     * Подпись признака в оговорке: колонка => слово.
     *
     * @var array<string, string>
     */
    public const LABELS = [
        'brand' => 'бренд',
        'brand_known' => 'бренд',
        'volume_l' => 'объём',
        'weight_g' => 'вес',
        'flavor' => 'вкус',
        'package' => 'тара',
        'name_percent' => 'процент в названии',
    ];

    /**
     * Условие «признак определён» для проверки охвата, с префиксом источника (`pr.` или пусто).
     *
     * @return array<string, string>
     */
    public static function knownConditions(string $prefix = ''): array
    {
        return [
            'brand' => "{$prefix}brand_known = 1",
            'volume_l' => "{$prefix}volume_l IS NOT NULL",
            'weight_g' => "{$prefix}weight_g IS NOT NULL",
            'flavor' => "{$prefix}flavor != '".self::UNKNOWN."'",
            'package' => "{$prefix}package != '".self::UNKNOWN."'",
            'name_percent' => "{$prefix}name_percent IS NOT NULL",
        ];
    }

    /**
     * Вспомогательные колонки для среднего слоя представления: разбор наименования на слова и границы размера.
     * Имена с префиксом np_, чтобы не совпасть с колонками каталога.
     */
    public static function helperColumns(string $name = 'product_name'): string
    {
        $pack = '^(?:т/п|п/б|с/б|ж/б|пл/б|п/э|пэт|жб|стекло|тетрапак)$';

        return implode(', ', [
            "lowerUTF8(trimBoth(replaceAll({$name}, ',', '.'))) AS np_text",
            "length(splitByWhitespace({$name})) AS np_count",
            "arrayPopFront(splitByWhitespace({$name})) AS np_tail",
            "arrayFirstIndex(x -> match(x, '^[0-9]'), np_tail) AS np_digit",
            "arrayFirstIndex(x -> match(lowerUTF8(x), '{$pack}'), np_tail) AS np_pack",
            '(np_digit > 0 AND (np_pack = 0 OR np_digit < np_pack)) AS np_sized',
            "(np_sized AND match(np_tail[np_digit], '^[0-9]{1,3}\$') AND match(ifNull(np_tail[np_digit + 1], ''), '^[0-9]+([.][0-9]+)?[^0-9.]+')) AS np_number_in_brand",
            'if(np_sized, arraySlice(np_tail, 1, np_digit - 1 + toUInt8(np_number_in_brand)), []) AS np_span',
            "arrayFirstIndex(x -> NOT (lowerUTF8(substringUTF8(x, 1, 1)) = substringUTF8(x, 1, 1) AND match(x, '\\\\p{L}')), np_span) AS np_keep",
            'if(np_keep > 0, arraySlice(np_span, np_keep), []) AS np_words',
            "arrayStringConcat(np_words, ' ') AS np_phrase",
            "extract({$name}, '[«\"\u{201C}\u{201E}]\\\\s*([^»\"\u{201D}\u{201C}]{2,40}?)\\\\s*[»\"\u{201D}]') AS np_quoted",
            "if(positionUTF8(np_text, ' ') = 0, '', substringUTF8(np_text, positionUTF8(np_text, ' ') + 1)) AS np_rest",
        ]);
    }

    /**
     * Производные колонки для внешнего слоя: выражения над вспомогательными колонками.
     */
    public static function derivedColumns(): string
    {
        $unknown = self::UNKNOWN;

        return implode(', ', [
            "multiIf(np_quoted != '', trimBoth(np_quoted), np_count >= 3 AND length(np_words) BETWEEN 1 AND 4 AND lengthUTF8(np_phrase) BETWEEN 2 AND 40, np_phrase, '{$unknown}') AS brand",
            "toUInt8(brand != '{$unknown}') AS brand_known",
            self::volume().' AS volume_l',
            self::weight().' AS weight_g',
            "if(match(np_text, '[0-9]+([.][0-9]+)?\\\\s*%'), toFloat64OrNull(extract(np_text, '([0-9]+(?:[.][0-9]+)?)\\\\s*%')), NULL) AS name_percent",
            self::dictionary(ProductAttributeExtractor::FLAVOUR_TERMS, 'np_rest').' AS flavor',
            self::dictionary(ProductAttributeExtractor::PACK_TERMS, 'np_text').' AS package',
        ]);
    }

    /**
     * Литры: число перед «мл» либо «л» с границей слова (как \b в разборе на PHP).
     */
    private static function volume(): string
    {
        $end = '(?:[^\\\\p{L}\\\\p{N}]|$)';
        $ml = "extract(np_text, '([0-9]+(?:[.][0-9]+)?)\\\\s*(?:мл|ml){$end}')";
        $litres = "extract(np_text, '([0-9]+(?:[.][0-9]+)?)\\\\s*(?:л|l){$end}')";

        return "multiIf({$ml} != '', if(toFloat64OrZero({$ml}) > 0 AND toFloat64OrZero({$ml}) <= 100000, round(toFloat64OrZero({$ml}) / 1000, 3), NULL), "
            ."{$litres} != '', if(toFloat64OrZero({$litres}) > 0 AND toFloat64OrZero({$litres}) <= 100, round(toFloat64OrZero({$litres}), 3), NULL), NULL)";
    }

    /**
     * Граммы: число перед «кг» либо «г/гр».
     */
    private static function weight(): string
    {
        $end = '(?:[^\\\\p{L}\\\\p{N}]|$)';
        $kg = "extract(np_text, '([0-9]+(?:[.][0-9]+)?)\\\\s*(?:кг|kg){$end}')";
        $grams = "extract(np_text, '([0-9]+(?:[.][0-9]+)?)\\\\s*(?:гр|г|g){$end}')";

        return "multiIf({$kg} != '', if(toFloat64OrZero({$kg}) > 0 AND toFloat64OrZero({$kg}) <= 100, round(toFloat64OrZero({$kg}) * 1000, 1), NULL), "
            ."{$grams} != '', if(toFloat64OrZero({$grams}) > 0 AND toFloat64OrZero({$grams}) <= 100000, round(toFloat64OrZero({$grams}), 1), NULL), NULL)";
    }

    /**
     * Первое подходящее значение словаря «подпись => основы слов».
     *
     * @param  array<string, list<string>>  $terms
     */
    private static function dictionary(array $terms, string $haystack): string
    {
        $branches = [];

        foreach ($terms as $label => $needles) {
            $checks = array_map(static fn (string $needle): string => "positionUTF8({$haystack}, ".self::literal($needle).') > 0', $needles);
            $branches[] = implode(' OR ', $checks).', '.self::literal($label);
        }

        return 'multiIf('.implode(', ', $branches).', '.self::literal(self::UNKNOWN).')';
    }

    private static function literal(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }
}
