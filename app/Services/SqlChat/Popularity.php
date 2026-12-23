<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * «Больше», «чаще», «лучше продаётся» (и наоборот) без названной меры — это в скольких чеках товар купили.
 *
 * Чеки сравнимы и для килограммов, и для штук, а выручка отвечает на другой вопрос: на чём зарабатывают.
 * Здесь это правило в одном месте: по вопросу — какие списки просят и по какой мере, по запросу модели — соблюдено ли оно.
 */
final class Popularity
{
    public const TOP = 'top';

    public const BOTTOM = 'bottom';

    public const LISTS = [self::TOP, self::BOTTOM];

    /** Кассовые пакеты есть почти в каждом чеке: это упаковка, а не спрос на товар. */
    public const WITHOUT_BAGS = "category != 'Пакет Майка'";

    /** Только то, что говорит о товаре («продаётся», «берут»): «как продавать лучше» — это уже просьба о совете. */
    private const SOLD = '(?:прода[её]тся|продаются|продавал(?:ся|ась|ось|ись)|прода(?:лся|лась|лось|лись)|продаваем\p{L}*|покупают|покупаем\p{L}*|берут|разбирают|расходится|расходятся)';

    private const BETWEEN = '(?:\s+всего)?(?:\s+(?!не\b)\p{L}+){0,2}?\s+';

    /**
     * Списки, которые называет вопрос: что берут чаще и что реже.
     *
     * @return list<'top'|'bottom'>
     */
    public static function lists(string $question): array
    {
        // «Чтобы они тоже лучше продавались» — цель совета, а не просьба показать, что продаётся лучше.
        $text = (string) preg_replace('/(?<!\p{L})(?:чтоб\p{L}*|что\s+бы)(?!\p{L})[^?.!,;]*/iu', ' ', $question);
        // «Не продаются больше 30 дней» — это срок без продаж, а не «продаются больше».
        $text = (string) preg_replace('/(?<!\p{L})не\s+(?:\p{L}+\s+)?'.self::SOLD.'(?:\s+уже)?\s+(?:больше|более|дольше|свыше)(?=\s+(?:чем\s+)?(?:\d|недел|месяц|год))/iu', ' ', $text);
        $lists = [];
        $more = '(?:больше|чаще|лучше)';
        $less = '(?:меньше|реже|хуже|плохо|слабо|медленн\p{L}*)';

        if (preg_match('/(?<!\p{L})'.$more.self::BETWEEN.self::SOLD.'|'.self::SOLD.'\s+'.$more.'|(?<!\p{L})сам(?:ый|ая|ое|ые|ых)\s+(?:продаваем|покупаем|ходов|популярн)\p{L}*|(?<!\p{L})ходов(?:ые|ых|ой|ым|ая|ый)(?!\p{L})|(?<!\p{L})популярн(?:ые|ых|ый)\s+(?:товар|позици|продукт)/iu', $text) === 1) {
            $lists[] = self::TOP;
        }
        if (preg_match('/(?<!\p{L})'.$less.self::BETWEEN.self::SOLD.'|'.self::SOLD.'(?:\s+очень)?\s+'.$less.'|(?<!\p{L})неходов\p{L}*|(?<!\p{L})медленн\p{L}*\s+(?:прода|товар|позици)/iu', $text) === 1) {
            $lists[] = self::BOTTOM;
        }

        return $lists;
    }

    /**
     * Списки, которые человек хочет увидеть («какие…», «что…»), а не только упоминает.
     *
     * @return list<'top'|'bottom'>
     */
    public static function requestedLists(string $question): array
    {
        // Между словом вопроса и «категории/магазины» допускаются только определения: «какие самые слабые магазины».
        // «Какие товары в магазине 5» — вопрос о товарах.
        if (preg_match('/(?<!\p{L})(?:как[иоуа]\p{L}*|покажи|назови|выведи|топ(?:[-\s]*\d+)?)\s+(?:(?:\p{L}+(?:ые|ие|ый|ий|ой|ая|яя|ую|юю)|наши|\d+)\s+){0,2}'
            .'(?:категори\p{L}*|магазин\p{L}*|точк\p{L}*|бренд\p{L}*|поставщик\p{L}*|групп\p{L}*|(?:мар(?:ка|ки|ку|ок|кам|ках)|отдел(?:ы|а|ов|ам|ах)?|дн(?:и|ей|ям|ях)|час(?:ы|ов|ам|ах)?)(?!\p{L}))/iu', $question) === 1) {
            return [];
        }

        return preg_match('/(?<!\p{L})(?:каки[еи]\p{L}*|какой|что|покажи|назови|выведи|список|топ)(?!\p{L})/iu', $question) === 1
            ? self::lists($question)
            : [];
    }

    /**
     * Мера рейтинга. Деньги и количество — только когда вопрос называет их мерой сравнения:
     * «сколько они принесли» просит показать сумму, а не ранжировать по ней.
     *
     * @return 'receipts'|'money'|'quantity'
     */
    public static function measure(string $question): string
    {
        if (preg_match('/по\s+(?:выручк|сумм|деньг|доход|прибыл|марж)\p{L}*|на\s+(?:большую\s+)?сумму|(?:больше|меньше)(?:\s+всего)?\s+(?:выручк|денег|деньг|дохода|прибыли)|принос\p{L}*\s+(?:больше|меньше)|(?:больше|меньше)(?:\s+всего)?\s+принос/iu', $question) === 1) {
            return 'money';
        }

        return preg_match('/по\s+(?:количеств|штук|вес|объ[её]м|килограмм)\p{L}*|(?<!\p{L})в\s+(?:штуках|килограммах|кг)(?!\p{L})|(?:больше|меньше)(?:\s+всего)?\s+(?:штук|килограмм|кг)(?!\p{L})/iu', $question) === 1
            ? 'quantity'
            : 'receipts';
    }

    /**
     * Что не так с рейтингом товаров в запросе модели, если спрошено, что берут чаще или реже.
     *
     * @return list<string>
     */
    public static function objections(string $question, string $sql): array
    {
        $lists = self::lists($question);

        if ($lists === [] || self::measure($question) !== 'receipts') {
            return [];
        }

        // «Каких ходовых товаров хватит меньше чем на 3 дня»: ходовые — это часть ассортимента, а не всё проданное,
        // иначе «ходовыми» называются все товары с малым запасом.
        if (in_array(self::TOP, $lists, true) && preg_match('/\bstock(?:_coverage)?\b/i', $sql) === 1 && preg_match('/\blimit\s+\d+\s*\)/i', $sql) !== 1) {
            return ['«Ходовые» — это не все проданные товары. Сначала вложенным списком возьми первые 100 товаров этого отбора по числу чеков (uniqExact(document_id) за последние 30 полных дней, '.self::WITHOUT_BAGS.', ORDER BY этого числа DESC LIMIT 100), а остатки и сроки отбирай уже среди них; назови это в assumptions.'];
        }

        if (preg_match('/\bgroup\s+by\b[^()]*\bproduct_name\b/i', $sql) !== 1 || preg_match('/\border\s+by\b/i', $sql) !== 1) {
            return [];
        }

        preg_match_all('/(?:uniqExact|uniq)\s*\(\s*(?:\w+\.)?document_id\s*\)\s+AS\s+(\w+)|count\s*\(\s*distinct\s+(?:\w+\.)?document_id\s*\)\s+AS\s+(\w+)/i', $sql, $found);
        $aliases = array_filter([...$found[1], ...$found[2]]);
        $byReceipts = preg_match('/\border\s+by\s+(?:uniqExact|uniq|count\s*\(\s*distinct)\s*\(/i', $sql) === 1
            || ($aliases !== [] && preg_match('/\border\s+by\b[^()]*?(?<![\w])(?:'.implode('|', $aliases).')(?![\w])/i', $sql) === 1);

        if (! $byReceipts) {
            return ['Спрошено, что берут чаще или реже, а рейтинг товаров построен не по чекам. Ранжируй по числу чеков: uniqExact(document_id) AS receipts, ORDER BY receipts (DESC — чаще, ASC — реже); рядом покажи unit, количество и выручку.'];
        }

        if (in_array(self::TOP, $lists, true) && ! str_contains($sql, 'Пакет') && preg_match('/пакет/iu', $question) !== 1) {
            return ['Кассовые пакеты есть почти в каждом чеке и займут первые места: добавь '.self::WITHOUT_BAGS.' в WHERE и filters и назови это в assumptions.'];
        }

        return [];
    }
}
