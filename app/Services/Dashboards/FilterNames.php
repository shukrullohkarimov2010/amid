<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Contracts\KnowsTheAssortment;
use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\UnknownFilterNameException;

/**
 * Название магазина или категории из формы — ровно в том написании, в каком оно записано в данных.
 *
 * Человек пишет «магазин 5», а в витрине «Магазин Амид- 5 (19 мкр.)»: отбор по точному равенству не находил такого
 * значения, и правило или виджет молча превращались в «не проверено» только при первом расчёте, иногда через сутки.
 * Здесь название разрешается сразу, как это делает чат:
 *  - совпало с записью данных с точностью до регистра, пробелов и знаков — берётся она;
 *  - все слова и числа написанного есть среди слов одной записи — берётся она;
 *  - подходят несколько — отказ со списком (угадывать, какую из них имели в виду, нельзя);
 *  - не подходит ни одна — отказ с похожими названиями.
 * Число в написанном сравнивается как целое слово: «5» не подходит магазину «Амид-15».
 * Витрина не отвечает или справочник пуст — название принимается как написано: проверить его нечем, а расчёт всё равно
 * сверит его сам.
 */
final class FilterNames
{
    private const SUGGESTIONS = 4;

    public function __construct(private readonly KnowsTheAssortment $assortment) {}

    /**
     * @throws UnknownFilterNameException
     */
    public function store(string $typed): string
    {
        return $this->resolve($typed, 'Магазин', 'store', fn (): array => $this->assortment->warehouses());
    }

    /**
     * @throws UnknownFilterNameException
     */
    public function category(string $typed): string
    {
        return $this->resolve($typed, 'Категория', 'category', fn (): array => $this->assortment->categories());
    }

    /**
     * @param  callable(): list<string>  $names
     */
    private function resolve(string $typed, string $what, string $field, callable $names): string
    {
        $typed = trim($typed);

        try {
            $all = $names();
        } catch (DataSourceUnavailableException) {
            return $typed;
        }

        // Справочник пуст: витрина не загружена или названий в ней нет. Проверить нечем, поэтому название принимается как
        // написано, а настоящий расчёт сверит его сам.
        if ($all === []) {
            return $typed;
        }

        $key = self::key($typed);

        foreach ($all as $name) {
            if (self::key($name) === $key) {
                return $name;
            }
        }

        $fits = self::fitting($typed, $all);

        if (count($fits) === 1) {
            return $fits[0];
        }

        if (count($fits) > 1) {
            $shown = array_slice($fits, 0, self::SUGGESTIONS);
            $more = count($fits) - count($shown);

            throw new UnknownFilterNameException(
                sprintf('%s «%s» подходит нескольким записям: %s%s. Укажите название точнее.', $what, $typed, implode('; ', $shown), $more > 0 ? " и ещё {$more}" : ''),
                $field,
            );
        }

        $similar = $this->similar($typed, $all);

        throw new UnknownFilterNameException(
            sprintf('%s «%s» не найден в данных.%s', $what, $typed, $similar === [] ? ' Проверьте написание.' : ' Похожие: '.implode('; ', $similar).'.'),
            $field,
        );
    }

    /**
     * @param  list<string>  $all
     * @return list<string>
     */
    private function similar(string $typed, array $all): array
    {
        $key = self::key($typed);
        $scored = [];

        foreach ($all as $name) {
            similar_text($key, self::key($name), $percent);

            if ($percent >= 45.0) {
                $scored[$name] = $percent;
            }
        }

        arsort($scored);

        return array_slice(array_keys($scored), 0, self::SUGGESTIONS);
    }

    /**
     * Записи данных, которые подходят набранному названию: все слова на месте, слитное «34мкр» читается как «34 мкр».
     *
     * Одна запись — название однозначно. «Магазин 8» — это магазин с номером 8 (первое число в названии), а не
     * «Магазин Амид-13 (8 мкр.)», где 8 — часть адреса. Пустой список — подходящих нет; несколько — название неоднозначно.
     * Общая для формы дашборда и для проверки отбора в инструментах: слитное написание есть в обоих местах.
     *
     * @param  list<string>  $all
     * @return list<string>
     */
    public static function fitting(string $typed, array $all): array
    {
        // Предлог перед названием («в магазине Амид-15», «по категории Колы») названием не является.
        $words = array_values(array_diff(self::words($typed), ['в', 'во', 'на', 'по', 'из', 'для', 'у', 'за']));

        if ($words === []) {
            return [];
        }

        $fits = array_values(array_filter($all, static fn (string $name): bool => self::covers($words, self::words($name))));
        $numbers = array_values(array_filter($words, static fn (string $word): bool => ctype_digit($word)));

        if (count($fits) > 1 && $numbers !== []) {
            $byNumber = array_values(array_filter($fits, static fn (string $name): bool => preg_match('/\d+/u', $name, $first) === 1 && in_array($first[0], $numbers, true)));

            if (count($byNumber) === 1) {
                return $byNumber;
            }
        }

        return $fits;
    }

    /**
     * Все слова названия из просьбы есть в записи данных — в той же или в косвенной форме.
     *
     * Люди пишут «магазина 8» и «горошка», а в данных «Магазин Амид- 8» и «Горошек консервированный»: слово совпадает, если
     * отличается только окончанием (общее начало не короче длины без двух знаков). Числа сравниваются точно: «8» — не «18».
     *
     * @param  list<string>  $typed
     * @param  list<string>  $recorded
     */
    private static function covers(array $typed, array $recorded): bool
    {
        foreach ($typed as $word) {
            $found = false;

            foreach ($recorded as $candidate) {
                if ($word === $candidate || self::sameStem($word, $candidate)) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    private static function sameStem(string $a, string $b): bool
    {
        if (preg_match('/\d/u', $a.$b) === 1) {
            return false;
        }

        $lengthA = mb_strlen($a);
        $lengthB = mb_strlen($b);
        $shortest = min($lengthA, $lengthB);

        if ($shortest < 5 || abs($lengthA - $lengthB) > 3) {
            return false;
        }

        $common = 0;

        while ($common < $shortest && mb_substr($a, $common, 1) === mb_substr($b, $common, 1)) {
            $common++;
        }

        return $common >= max(5, max($lengthA, $lengthB) - 2);
    }

    /** Написание без регистра, «ё», пробелов и знаков. */
    private static function key(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', str_replace('ё', 'е', mb_strtolower($text)));
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        // Слитное «34мкр», «8мкр» читается как «34 мкр», «8 мкр»: так в названиях магазинов пишут и с пробелом, и без.
        $text = (string) preg_replace(['/(?<=\d)(?=\p{L})/u', '/(?<=\p{L})(?=\d)/u'], ' ', str_replace('ё', 'е', mb_strtolower($text)));

        return array_values(array_unique(preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }
}
