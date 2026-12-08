<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Support\TabSeparated;

/**
 * Значение ячейки: как его прочитать, не потеряв.
 *
 * Правило всей загрузки одно: тип столбца расширяется, а значение не
 * отбрасывается. Столбец становится числом или датой, только если такими
 * оказались ВСЕ его непустые значения; иначе он остаётся текстом, и ни одна
 * ячейка не превращается молча в пустую.
 */
final class CellValue
{
    /** Слова, по которым строка считается итоговой, если ими начинается первая заполненная ячейка. */
    private const TOTAL_ROW = '/^\s*(итого|итог|всего|общий итог|total|grand total|subtotal)(?=$|[\s:.,;])/iu';

    /** Заголовки столбцов, значения которых — коды, а не величины: складывать их бессмысленно. */
    private const IDENTIFIER_HEADER = '/(?:^|[\s_\-\/.(])(артикул|арт|код|номер|№|штрихкод|штрих-код|штрих код|id|sku|инн|кпп|огрн|ean|gtin|barcode)(?:$|[\s_\-\/.)])/iu';

    /**
     * Текст ячейки: null для пустой, иначе строка без крайних пробелов.
     *
     * Числа из xlsx приходят числами, и превращать их в строку обычным
     * приведением нельзя: PHP печатает дробные с точностью 14 знаков.
     */
    public static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'ИСТИНА' : 'ЛОЖЬ';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? TabSeparated::float($value) : null;
        }

        $text = trim((string) preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', (string) $value));

        return $text === '' ? null : $text;
    }

    /**
     * Число из текста. «1 234,50», «-12,5», «1E3» читаются; «н/д», «12%», «5 шт» — нет.
     */
    public static function number(string $text): ?float
    {
        $plain = str_replace(["\u{00A0}", "\u{202F}", ' '], '', $text);

        if (preg_match('/^[+-]?\d+(?:[.,]\d+)?$/', $plain) === 1) {
            // Группы разрядов через пробел допустимы только правильные:
            // «12 34» — не число, а два.
            if ($plain !== $text && preg_match('/^[+-]?\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?$/u', $text) !== 1) {
                return null;
            }

            return (float) str_replace(',', '.', $plain);
        }

        if (preg_match('/^[+-]?\d+(?:\.\d+)?[eE][+-]?\d+$/', $plain) === 1) {
            return (float) $plain;
        }

        return null;
    }

    /**
     * Дата без времени: ISO, а также дд.мм.гггг и дд/мм/гггг (день первым, как принято).
     * Возвращает Y-m-d.
     */
    public static function date(string $text): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
        }

        if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})$/', $text, $m) === 1
            && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    /** Дата со временем: в дату её не превратить без потери времени, поэтому столбец остаётся текстом. */
    public static function isDateTime(string $text): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/', $text) === 1
            || preg_match('/^\d{1,2}[.\/]\d{1,2}[.\/]\d{4}[ T]\d{1,2}:\d{2}(?::\d{2})?$/', $text) === 1;
    }

    /**
     * Похоже ли значение на код, который нельзя читать как число.
     *
     * Ведущий ноль («00123») и длинный номер (больше 15 цифр — Float64 их
     * не удержит) теряются при превращении в число молча.
     */
    public static function looksLikeCode(string $text): bool
    {
        if (preg_match('/^0\d+$/', $text) === 1) {
            return true;
        }

        return preg_match('/^\d{16,}$/', $text) === 1;
    }

    /** Заголовок называет код или идентификатор. */
    public static function headerNamesCode(string $header): bool
    {
        return preg_match(self::IDENTIFIER_HEADER, mb_strtolower($header)) === 1;
    }

    /**
     * Итоговая ли это строка: первая заполненная ячейка — «ИТОГО», «Всего» и подобное.
     *
     * @param  list<mixed>  $row
     */
    public static function isTotalRow(array $row): bool
    {
        foreach ($row as $cell) {
            $text = self::text($cell);

            if ($text === null) {
                continue;
            }

            return preg_match(self::TOTAL_ROW, $text) === 1;
        }

        return false;
    }
}
