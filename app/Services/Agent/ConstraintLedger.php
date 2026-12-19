<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;

/**
 * Реестр условий вопроса: что человек ограничил словами «кроме», «без», «исключая», «помимо», «за исключением».
 *
 * Правило одно для любой формулировки: условие, названное в вопросе, либо попадает в выполненный запрос, либо
 * превращается в уточнение или честный отказ, но число с молча потерянным условием не считается. Класс держит ту часть
 * правила, которая не зависит от справочника витрины: как выписать условие из текста, на какие названия оно
 * распадается, какое из совпадений с названием категории достаточно крепко, чтобы по нему что-то исключать,
 * и когда голое число — номер магазина. Справочники (магазины, категории) подставляет планировщик.
 *
 * Здесь нет слов-исключений под конкретный вопрос: «молочка» узнаётся через `ProductGroups`, «5» — через номер
 * магазина, а то, что не узнано ни так, ни так, остаётся неузнанным и спрашивается.
 */
final class ConstraintLedger
{
    /** Причина: названное не нашлось среди магазинов, категорий, групп и товаров. */
    public const UNKNOWN = 'unknown';

    /** Причина: число названо без слова «магазин», а в расчёте магазинов нет — неясно, что оно значит. */
    public const AMBIGUOUS_NUMBER = 'ambiguous_number';

    /** Причина: магазина с таким номером в справочнике нет. */
    public const UNKNOWN_NUMBER = 'unknown_number';

    /** Причина: слово похоже на часть названия категории или на несколько категорий, и выбирать за человека нельзя. */
    public const DOUBTFUL = 'doubtful';

    /** Причина: часть названного опознана, часть — нет; исключить «половину» значило бы молча потерять вторую. */
    public const PARTIAL = 'partial';

    /** Причина: расчёт этого вида не умеет исключать, и условие в него не попадёт. */
    public const INAPPLICABLE = 'inapplicable';

    /**
     * Слова-маркеры исключения. Сильные (`кроме`, `исключая`) исключают всегда; слабые читаются как исключение только
     * тогда, когда за ними названо то, что есть в данных: «без округления» и «минус себестоимость» исключением не бывают.
     */
    private const MARKERS = 'кроме(?!\s+того)|за\s+исключением|исключ(?:ая|ив|ите|ить|и)|не\s+считая|не\s+включая|не\s+учитывая|помимо|без';

    private const WEAK_MARKERS = ['без', 'не учитывая', 'помимо'];

    /**
     * Слово, называющее место: после него число — номер магазина.
     */
    private const PLACE_WORD = '(?:(?:магазин|склад|точк|филиал|гипермаркет|супермаркет|экспресс|универсам)\p{L}*|точек)';

    /** Слова названий категорий, которые саму категорию не называют. */
    private const GENERIC_TITLE_WORDS = ['для', 'и', 'с', 'со', 'из', 'без', 'на', 'по', 'от', 'под', 'над', 'при', 'прочие', 'прочее', 'другие', 'товары', 'товаров', 'продукты', 'продукция', 'изделия', 'изделий', 'производства', 'производство', 'собственного', 'шт'];

    /** Слова хвоста исключения, которые ничего не называют. */
    private const FILLER_WORDS = ['всех', 'все', 'всю', 'всего', 'любых', 'любые', 'любой', 'вообще', 'также', 'учёта', 'учета', 'только', 'этих', 'этого', 'этот', 'эти', 'такие', 'такой', 'товар', 'товары', 'товаров', 'категории', 'категорию', 'категория', 'категорий', 'сети', 'сеть', 'нашей', 'нашего', 'нашу'];

    /**
     * Единицы разбивки, названные словом «каждый»: основа слова → разрезы, любой из которых годится, и оборот «по …».
     *
     * @var array<string, array{0: list<string>, 1: string}>
     */
    private const EACH_UNITS = [
        'магазин' => [['warehouse'], 'по магазинам'],
        'склад' => [['warehouse'], 'по складам'],
        'категори' => [['category'], 'по категориям'],
        'товар' => [['product_name', 'sku', 'name'], 'по товарам'],
        'артикул' => [['sku'], 'по артикулам'],
        'поставщик' => [['supplier'], 'по поставщикам'],
        'месяц' => [['month'], 'по месяцам'],
        'недел' => [['week'], 'по неделям'],
        'день' => [['day', 'date'], 'по дням'],
    ];

    /**
     * «У каждого поставщика», «по каждому магазину», «в каждой категории»: разбивка, которую вопрос назвал единицей счёта.
     *
     * Условие такого рода терялось тихо: итог за период без разреза выглядел ответом на «сколько у каждого».
     * Сторож (`QueryMeaningGuard`) сверяет эти разрезы с выполненным запросом, а починка добавляет недостающий.
     *
     * @return list<array{dimensions: list<string>, label: string}>
     */
    public static function eachBreakdownsIn(string $text): array
    {
        $units = implode('|', array_map(static fn (string $stem): string => preg_quote($stem, '/'), array_keys(self::EACH_UNITS)));
        $found = [];

        if (preg_match_all('/(?<![\p{L}])кажд\p{L}{1,3}\s+('.$units.')\p{L}*(\s+недели)?/u', mb_strtolower($text), $matches, PREG_SET_ORDER) < 1) {
            return [];
        }

        foreach ($matches as $match) {
            [$dimensions, $label] = self::EACH_UNITS[$match[1]];

            // «Каждый день недели» — разрез по дню недели, а не по датам.
            if ($match[1] === 'день' && ! empty($match[2])) {
                [$dimensions, $label] = [['weekday'], 'по дням недели'];
            }

            $found[$label] = ['dimensions' => $dimensions, 'label' => $label];
        }

        return array_values($found);
    }

    /**
     * Регулярное выражение, которое находит условие исключения: маркер и хвост до периода, знака препинания или конца.
     *
     * @param  string  $periodWords  слова периода, перед которыми хвост обрывается («за ноябрь», «в 2026»)
     */
    public static function exclusionPattern(string $periodWords): string
    {
        // Запятая обрывает хвост, кроме запятой перед числом: «кроме 5, 7 и 12» — один перечень номеров.
        return '/(?<![\p{L}])('.self::MARKERS.')\s+(.+?)(?=\s+(?:за|в|во|на|по|с|до)\s+'.$periodWords.'|[?!;]|,(?!\s*(?:№|#)?\d)|\.(?!\))|$)/iu';
    }

    /**
     * Слабый ли маркер: слабый исключает, только когда хвост опознан.
     */
    public static function isWeakMarker(string $marker): bool
    {
        return in_array(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $marker))), self::WEAK_MARKERS, true);
    }

    /**
     * Части перечисления в хвосте: «5 и 7», «магазин 5, 7», «молочки или мяса».
     *
     * @return list<string>
     */
    public static function itemsOf(string $tail): array
    {
        $items = preg_split('/\s*(?:[,;]|(?<![\p{L}])(?:и|или|а\s+также|и\s+также|плюс)(?![\p{L}]))\s*/iu', trim($tail), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(array_map('trim', $items), static fn (string $item): bool => $item !== ''));
    }

    /**
     * Номера магазинов, названные в хвосте голым числом: «5», «№5», «5-го», «магазинов 5 и 7».
     *
     * Число с единицей («5 штук», «10%»), год и месяц номером не считаются: часть перечисления должна быть только числом,
     * возможно со словом «магазин» или знаком номера перед ним.
     *
     * @return list<string> номера без ведущих нулей, без повторов
     */
    public static function storeNumbersIn(string $tail): array
    {
        $numbers = [];

        foreach (self::itemsOf($tail) as $item) {
            $item = mb_strtolower($item);
            // Слово о месте стоит до числа («магазин 5», «точку №9») или после него («5 магазина», «5-го магазина»).
            $item = (string) preg_replace('/^(?:'.self::PLACE_WORD.'|номер\p{L}*|№|#|no\.?)\s*/iu', '', $item);
            $item = (string) preg_replace('/^(?:'.self::PLACE_WORD.'|номер\p{L}*|№|#|no\.?)\s*/iu', '', $item);
            $item = (string) preg_replace('/\s+'.self::PLACE_WORD.'$/iu', '', $item);

            if (preg_match('/^(?:№|#)?\s*(\d{1,3})(?:\s*-?\s*(?:й|го|м|му|ом|ой|ый|ая|е))?$/u', trim($item), $match) === 1) {
                $numbers[] = (string) (int) $match[1];
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * Называет ли хвост время: месяц, год, неделю, день. Числа рядом с такими словами — даты и сроки, а не номера магазинов.
     */
    public static function namesTime(string $tail): bool
    {
        return preg_match('/(?<![\p{L}])(?:январ|феврал|март|апрел|ма[йяе](?![\p{L}])|июн|июл|август|сентябр|октябр|ноябр|декабр|недел|месяц|квартал|год|лет|дн[яеи]|день|сутк|час|минут|вчера|сегодня)/iu', $tail) === 1;
    }

    /**
     * Называет ли текст магазины: тогда голое число в нём — номер магазина.
     */
    public static function mentionsStores(string $text): bool
    {
        return preg_match('/(?<![\p{L}])'.self::PLACE_WORD.'|(?<![\p{L}])амид(?![\p{L}])/iu', $text) === 1;
    }

    /**
     * Затрагивает ли расчёт магазины: разрез по магазинам или отбор по ним.
     */
    public static function planTouchesStores(QueryPlan $plan): bool
    {
        $arguments = $plan->arguments;

        if (in_array('warehouse', (array) ($arguments['dimensions'] ?? []), true) || ! empty($arguments['warehouse']) || ! empty($arguments['warehouses'])) {
            return true;
        }

        foreach ((array) ($arguments['filters'] ?? []) as $filter) {
            if (is_array($filter) && ($filter['column'] ?? null) === 'warehouse') {
                return true;
            }
        }

        return false;
    }

    /**
     * Категории, чьё название стоит в хвосте целиком, дословно: «без «Мясо говядина СП» и «Мясо баранина СП»».
     *
     * Дословное название точнее любого нечёткого поиска и годится для перечня: нечёткий находит одну категорию на слово,
     * и остальные из перечня пропадали бы молча. Название, которое лишь часть более длинного найденного («Сыр» внутри
     * «Сыр Голландский.»), не берётся.
     *
     * @param  list<string>  $known  категории витрины
     * @return list<string>
     */
    public static function categoriesNamedExactly(string $tail, array $known): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($tail));
        $found = [];

        foreach ($known as $category) {
            $name = trim(str_replace('ё', 'е', mb_strtolower($category)), " .\t");

            if (mb_strlen($name) < 4 || mb_stripos($text, $name) === false) {
                continue;
            }

            if (preg_match('/(?<![\p{L}\d])'.preg_quote($name, '/').'(?![\p{L}\d])/u', $text) === 1) {
                $found[$category] = $name;
            }
        }

        foreach ($found as $category => $name) {
            foreach ($found as $other => $longer) {
                if ($other !== $category && mb_strlen($longer) > mb_strlen($name) && str_contains($longer, $name)) {
                    unset($found[$category]);

                    break;
                }
            }
        }

        return array_map('strval', array_keys($found));
    }

    /**
     * Текст без названий, которые уже разобраны, и без кавычек вокруг них.
     *
     * @param  list<string>  $names
     */
    public static function withoutNames(string $text, array $names): string
    {
        foreach ($names as $name) {
            $text = (string) preg_replace('/[«"“]?'.preg_quote(trim($name, " \t"), '/').'[»"”]?/iu', ' ', $text);
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Названа ли категория в хвосте целиком, а не одним словом из её названия.
     *
     * «Молочные продукты» названа целиком словами «молочных продуктов»; «Молочко для купания Для Малышей» словом
     * «молочки» — нет: из значимых слов названа одна первая. По такому совпадению ничего не исключается и не
     * отбирается без вопроса: слово из разговорной речи совпало с названием, не похожим по смыслу.
     */
    public static function namesWholeCategory(string $category, string $tail): bool
    {
        $title = self::significantWords($category);

        if (count($title) <= 1) {
            return true;
        }

        $said = self::significantWords($tail);

        foreach ($title as $part) {
            $named = false;

            foreach ($said as $word) {
                if (self::sameStem($part, $word)) {
                    $named = true;

                    break;
                }
            }

            if (! $named) {
                return false;
            }
        }

        return true;
    }

    /**
     * Слова хвоста, которым не нашлось объяснения: не часть названия опознанного магазина или категории, не слово группы,
     * не слово места и не служебное слово.
     *
     * @param  list<string>  $recognizedNames  названия, найденные в хвосте (магазины, категории)
     * @param  \Closure(string): bool  $isKnownWord  слово известно справочнику (город, формат, часть названия)
     * @return list<string>
     */
    public static function unexplainedWords(string $tail, array $recognizedNames, \Closure $isKnownWord): array
    {
        $explained = [];

        foreach ($recognizedNames as $name) {
            array_push($explained, ...self::words($name));
        }

        $left = [];

        foreach (self::words($tail) as $word) {
            if (mb_strlen($word) < 4 || preg_match('/^\d+$/u', $word) === 1 || in_array($word, self::FILLER_WORDS, true)) {
                continue;
            }

            if (preg_match('/^(?:'.self::PLACE_WORD.'|номер\p{L}*|распределительн\p{L}*|центр\p{L}*|формат\p{L}*|точек|мкр)$/u', $word) === 1) {
                continue;
            }

            foreach ($explained as $known) {
                if (self::sameStem($known, $word)) {
                    continue 2;
                }
            }

            if ($isKnownWord($word)) {
                continue;
            }

            $left[] = $word;
        }

        return array_values(array_unique($left));
    }

    /**
     * Одна основа у слова названия и слова вопроса: общее начало не короче трёх букв и не короче слова минус два знака.
     */
    public static function sameStem(string $first, string $second): bool
    {
        $first = str_replace('ё', 'е', mb_strtolower($first));
        $second = str_replace('ё', 'е', mb_strtolower($second));
        $limit = min(mb_strlen($first), mb_strlen($second));
        $common = 0;

        while ($common < $limit && mb_substr($first, $common, 1) === mb_substr($second, $common, 1)) {
            $common++;
        }

        return $common >= 3 && $common >= $limit - 2;
    }

    /**
     * Слова текста в нижнем регистре, ё как е.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\d]+/u', str_replace('ё', 'е', mb_strtolower($text)), $found);

        return $found[0];
    }

    /**
     * Значимые слова названия: без предлогов и общих слов, три буквы и больше.
     *
     * @return list<string>
     */
    private static function significantWords(string $text): array
    {
        return array_values(array_filter(
            self::words($text),
            static fn (string $word): bool => mb_strlen($word) >= 3 && preg_match('/^\d+$/u', $word) !== 1 && ! in_array($word, self::GENERIC_TITLE_WORDS, true),
        ));
    }
}
