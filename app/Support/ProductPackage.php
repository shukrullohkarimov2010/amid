<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Объём, вес и упаковка из названия товара.
 *
 * Отдельных полей в витрине нет: справочник 1С пишет их в названии — «1,5л», «200мл», «100гр»,
 * «п/б», «с/б», «ж/б», «т/п». Чего в названии нет, то не додумывается: вернётся null.
 */
final class ProductPackage
{
    public const GLASS = 'стекло';

    public const PLASTIC = 'пластиковая бутылка';

    public const CARTON = 'асептический картон (Тетра Пак)';

    public const CAN = 'жестяная банка';

    public const CUP = 'стакан';

    /** Пометки упаковки в названии; тот же образец годится и для ClickHouse (RE2), и для PCRE. */
    public const MARKS = [
        self::GLASS => '(^|[\s.,(])(с/б|ст/б|стекло)($|[\s.,)])',
        self::PLASTIC => '(^|[\s.,(])(п/б|пл/б|пэт|п/бут)($|[\s.,)])',
        self::CARTON => '(^|[\s.,(])(т/п|т/пак|тетрапак|тетра пак)($|[\s.,)])',
        self::CAN => '(^|[\s.,(])(ж/б)($|[\s.,)])',
        self::CUP => '(^|[\s.,(])(стакан|стаканчик|стаканчике)($|[\s.,)])',
    ];

    /** Две фасовки через дробь («170/200гр»): какая из них продана, по названию не узнать. */
    private const AMBIGUOUS_SIZE = '/(\d+(?:[.,]\d+)?)\/(\d+(?:[.,]\d+)?)\s*(мл|гр|г|л)(?![\p{L}])/u';

    /**
     * Пометка в названии, а без неё — в названии категории: 1С раскладывает соки по «Сок т/п», «Сок с/б».
     */
    public static function packaging(string $name, ?string $category = null): ?string
    {
        foreach ([$name, (string) $category] as $text) {
            $text = mb_strtolower($text);

            foreach (self::MARKS as $packaging => $pattern) {
                if (preg_match('#'.$pattern.'#u', $text) === 1) {
                    return $packaging;
                }
            }
        }

        return null;
    }

    /** Объём в миллилитрах. */
    public static function millilitres(string $name): ?float
    {
        $name = mb_strtolower($name);

        if (preg_match(self::AMBIGUOUS_SIZE, $name) === 1) {
            return null;
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:мл|ml)(?![\p{L}])/u', $name, $match) === 1) {
            return self::number($match[1]);
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:литр\p{L}*|л|l)(?![\p{L}\d])/u', $name, $match) === 1) {
            return self::number($match[1]) * 1000;
        }

        return null;
    }

    /** Вес упаковки в граммах («100гр», «1 кг»); у весового товара без числа веса упаковки нет. */
    public static function grams(string $name): ?float
    {
        $name = mb_strtolower($name);

        if (preg_match(self::AMBIGUOUS_SIZE, $name) === 1) {
            return null;
        }

        // «Картофель кг 721 …»: здесь «кг» — единица продажи, а число после неё — код сорта.
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*кг(?![\p{L}])/u', $name, $match) === 1) {
            return self::number($match[1]) * 1000;
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:гр|г)(?![\p{L}])/u', $name, $match) === 1) {
            return self::number($match[1]);
        }

        return null;
    }

    /** Продаётся ли на вес: «кг» стоит отдельным словом, не после числа — количество тогда в килограммах. */
    public static function soldByKilogram(string $name): bool
    {
        return preg_match('/(?<![\d.,])(?<![\d.,]\s)(?<![\p{L}])кг(?![\p{L}])/u', mb_strtolower($name)) === 1;
    }

    /** «200 мл», «1,5 л», «100 г»; null — в названии нет ни объёма, ни веса. */
    public static function size(string $name): ?string
    {
        if (preg_match(self::AMBIGUOUS_SIZE, mb_strtolower($name), $match) === 1) {
            return $match[1].'/'.$match[2].' '.($match[3] === 'гр' ? 'г' : $match[3]);
        }

        $millilitres = self::millilitres($name);

        if ($millilitres !== null) {
            return $millilitres < 1000 ? self::text($millilitres).' мл' : self::text($millilitres / 1000).' л';
        }

        $grams = self::grams($name);

        if ($grams !== null) {
            return $grams < 1000 ? self::text($grams).' г' : self::text($grams / 1000).' кг';
        }

        return null;
    }

    private static function number(string $value): float
    {
        return (float) str_replace(',', '.', $value);
    }

    private static function text(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', ''), '0'), ',');
    }
}
