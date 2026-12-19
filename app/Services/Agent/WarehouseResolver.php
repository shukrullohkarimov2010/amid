<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\KnowsTheStores;
use App\Exceptions\DataSourceUnavailableException;
use App\Support\EditDistance;
use App\Support\PlaceMatcher;
use App\Support\Transliteration;

/**
 * Какой склад или магазин назван в вопросе.
 *
 * Планировщик умел отбирать по товару и категории, но не по складу: название
 * «Гипермаркет Север» в вопросе молча пропадало, и «выручка Гипермаркет
 * Север за июль» отвечалась итогом по всей сети под именем одного магазина.
 * Вариант «на складе Гипермаркет Юг» читался как название товара, которого
 * нет, и вопрос отвергался целиком.
 *
 * Название берётся из витрины, а не из списка в коде: склады заводятся в 1С,
 * и список в коде отстал бы от них при первом же новом магазине.
 */
final class WarehouseResolver
{
    /**
     * Слова, общие для названий, — по ним склад не отличить от соседнего.
     *
     * @var list<string>
     */
    private const GENERIC = ['гипермаркет', 'магазин', 'склад', 'рц', 'супермаркет', 'филиал', 'точка'];

    /** Единица измерения сразу за числом: «сок Амид 1 л» называет объём, а не магазин Амид-1. */
    private const UNIT = '/^(?:г|гр|грамм[а-я]*|кг|мл|л|литр[а-я]*|шт|штук[а-я]*)$/u';

    /**
     * Слова, после которых стоит город: «в Москве», «по Казани», «для Омска».
     *
     * Город принимается только в таком окружении: «москв» без предлога
     * встречается в названиях товаров, а отбор продаж по случайному слову
     * хуже отсутствия отбора.
     *
     * @var list<string>
     */
    private const BEFORE_CITY = ['в', 'во', 'по', 'для', 'из', 'на', 'у', 'около', 'под', 'только', 'лишь', 'именно', 'теперь', 'а', 'и'];

    public function __construct(
        private readonly KnowsTheAssortment $assortment,
        private readonly ?KnowsTheStores $stores = null,
    ) {}

    /**
     * Магазины города или формата, названных в вопросе: «в Москве», «в гипермаркетах».
     *
     * Склад в продажах называется по магазину («Гипермаркет Москва Северный»), а
     * города в вопросе стоит один — по нему склад `namedIn` не находит, и отбор
     * молча пропадал: «выручка в Москве» отвечалась итогом по всей сети.
     *
     * Распределительные центры сюда не входят: продаж у них нет.
     *
     * @return array{names: list<string>, cities: list<string>, formats: list<string>}
     */
    public function namedByPlace(string $question): array
    {
        $none = ['names' => [], 'cities' => [], 'formats' => []];
        $stores = $this->stores?->stores() ?? [];

        if ($stores === []) {
            return $none;
        }

        $question = mb_strtolower($question);
        $tokens = PlaceMatcher::tokens(str_replace(array_map('mb_strtolower', $this->explicitStoreNames($question, $stores)), ' ', $question));
        $shops = array_values(array_filter($stores, static fn (array $store): bool => ! $store['is_distribution_center']));

        $cities = [];
        $groups = self::cityGroups($shops);
        $inCities = [];

        foreach (array_keys($groups) as $city) {
            $at = PlaceMatcher::find($tokens, $city);

            if ($at === null) {
                continue;
            }

            $before = $tokens[$at - 1] ?? '';

            // Название в изменённой форме («выручка Москвы», «продажи Омска», «остатки Казани») — это город:
            // для названия магазина или товара такая форма не бывает, а им стоит быть в именительном. Без этого
            // «выручка Москвы» получала итог всей сети.
            $nominative = PlaceMatcher::tokens($city)[0] ?? '';
            $inflected = mb_strlen($nominative) > 2 && $tokens[$at] !== $nominative;

            // «В Москве», «по Казани», «города Омск», «гипермаркеты Москвы».
            if ($inflected
                || in_array($before, self::BEFORE_CITY, true)
                || preg_match('/^(?:город|магазин|гипермаркет|супермаркет|экспресс|точк|филиал)\p{L}*$/u', $before) === 1) {
                $cities[] = $city;
                array_push($inCities, ...$groups[$city]);
            }
        }

        $formats = [];

        foreach (array_unique(array_column($shops, 'format')) as $format) {
            $at = PlaceMatcher::find($tokens, $format);

            // Формат называет группу магазинов, когда стоит во множественном числе:
            // «в гипермаркетах», «выручка экспрессов». В единственном это начало
            // названия одного магазина, и его разбирает namedIn.
            // Единственное число тоже называет группу, когда формат назван форматом: «магазины формата
            // Экспресс», «экспресс-магазины». Средний чек по такому вопросу выходил по всей сети.
            $namedAsFormat = $at !== null
                && (in_array($tokens[$at - 1] ?? '', ['формат', 'формата', 'формате', 'формату', 'типа', 'тип'], true)
                    || preg_match('/^магазин/u', $tokens[$at + 1] ?? '') === 1);

            if ($at !== null && (preg_match('/(?:ы|и|ов|ев|ам|ям|ах|ях|ами|ями)$/u', $tokens[$at]) === 1 || $namedAsFormat)) {
                $formats[] = $format;
            }
        }

        if ($cities === [] && $formats === []) {
            return $none;
        }

        $names = array_column(array_filter($shops, static fn (array $store): bool => ($cities === [] || in_array($store['name'], $inCities, true))
            && ($formats === [] || in_array($store['format'], $formats, true))), 'name');

        return ['names' => array_values($names), 'cities' => $cities, 'formats' => $formats];
    }

    /**
     * Магазины по городам: поле «город» справочника, а где оно пусто — слово, общее для названий нескольких магазинов.
     *
     * В подключённой базе города стоят только в скобках названия: «Ф1 Исфара1», «Ф1 Исфара2». Без такой группы
     * «продажи в Исфаре» отбирали товары со словом «Исфара», а «в Душанбе» — один магазин из двух.
     *
     * @param  list<array{name: string, city: string, format: string, is_distribution_center: bool}>  $shops
     * @return array<string, list<string>> город => названия магазинов
     */
    private static function cityGroups(array $shops): array
    {
        $groups = [];
        $byWord = [];

        foreach ($shops as $store) {
            if ($store['city'] !== '') {
                $groups[$store['city']][] = $store['name'];

                continue;
            }

            foreach (self::nicknameTokens($store['name']) as $word) {
                $byWord[$word][] = $store['name'];
            }
        }

        foreach ($byWord as $word => $names) {
            if (count($names) > 1) {
                $groups[mb_convert_case((string) $word, MB_CASE_TITLE)] ??= $names;
            }
        }

        return $groups;
    }

    /**
     * Распределительные центры подключённой базы — по признаку справочника, а не по списку имён.
     *
     * @return list<string>
     */
    public function distributionCenters(): array
    {
        return array_values(array_column(array_filter(
            $this->stores?->stores() ?? [],
            static fn (array $store): bool => $store['is_distribution_center'],
        ), 'name'));
    }

    /**
     * Назван ли в тексте распределительный центр как класс: «РЦ», «распределительные центры».
     */
    public function mentionsDistributionCenters(string $text): bool
    {
        return preg_match('/(?<![\p{L}])(?:рц|распределительн\p{L}*\s+центр\p{L}*)(?![\p{L}])/iu', $text) === 1;
    }

    /**
     * Есть ли справочник магазинов с городами и форматами.
     *
     * Без него город из вопроса неотличим от выдуманного, и отказывать по месту нельзя.
     */
    public function hasPlaceDirectory(): bool
    {
        try {
            return ($this->stores?->stores() ?? []) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Слово — часть названия склада, города или формата подключённой базы.
     *
     * Нужно, чтобы «по магазинам Тверь и Псков» не отвечалось итогом по всей сети: города, которого в базе нет, тоже нет.
     * Если база недоступна, слово считается известным: назвать его отсутствующим нечем.
     */
    public function isKnownPlaceWord(string $word): bool
    {
        try {
            $names = $this->assortment->warehouses();
        } catch (DataSourceUnavailableException) {
            return true;
        }

        $stores = $this->stores?->stores() ?? [];

        return $this->coversWord([...$names, ...array_column($stores, 'name'), ...array_column($stores, 'city'), ...array_column($stores, 'format')], $word);
    }

    /**
     * Форматы магазинов подключённой базы: первое слово названия склада («Формат Город Район»).
     *
     * Берутся из справочника магазинов, а при его отсутствии — из названий складов: слово, с которого начинаются
     * не меньше двух из них. Списка форматов в коде нет: другая база назовёт их иначе.
     *
     * @return list<string>
     */
    public function formatWords(): array
    {
        $formats = array_column(array_filter($this->stores?->stores() ?? [], static fn (array $store): bool => ! $store['is_distribution_center']), 'format');
        $formats = array_filter(array_map('trim', $formats), static fn (string $format): bool => $format !== '');

        if ($formats !== []) {
            return array_values(array_unique($formats));
        }

        try {
            $names = $this->assortment->warehouses();
        } catch (DataSourceUnavailableException) {
            return [];
        }

        $count = [];

        foreach ($names as $name) {
            $first = preg_split('/\s+/u', trim($name))[0] ?? '';

            if ($first !== '') {
                $count[$first] = ($count[$first] ?? 0) + 1;
            }
        }

        return array_keys(array_filter($count, static fn (int $times): bool => $times >= 2));
    }

    /**
     * Группы магазинов, которые сравниваются между собой: два города или два формата.
     *
     * «Сравни средний чек в Москве и Санкт-Петербурге», «сравни маржу форматов Экспресс и Супермаркет». Каждая
     * группа — отдельный отбор по её магазинам, потому что в витрине нет колонок «город» и «формат»: сложить
     * магазины группы в одну строку можно только отбором. Два города или два формата в вопросе — признак
     * сравнения, поэтому форма слова («гипермаркета и экспресса») здесь не требует множественного числа.
     *
     * @return array{kind: string, groups: array<string, list<string>>}|null
     */
    public function comparedGroups(string $question): ?array
    {
        $stores = $this->stores?->stores() ?? [];

        if ($stores === []) {
            return null;
        }

        $question = mb_strtolower($question);
        $tokens = PlaceMatcher::tokens(str_replace(array_map('mb_strtolower', $this->explicitStoreNames($question, $stores)), ' ', $question));
        $shops = array_values(array_filter($stores, static fn (array $store): bool => ! $store['is_distribution_center']));

        $cities = [];
        $byCity = self::cityGroups($shops);

        foreach (array_keys($byCity) as $city) {
            $at = PlaceMatcher::find($tokens, $city);

            if ($at !== null) {
                $cities[$at] = $city;
            }
        }

        // В порядке упоминания: «во сколько раз Москва больше Казани» отличается от обратного порядком групп.
        ksort($cities);
        $cities = array_values($cities);

        if (count($cities) >= 2) {
            $groups = [];

            foreach ($cities as $city) {
                $groups[$city] = $byCity[$city];
            }

            return ['kind' => 'city', 'groups' => $groups];
        }

        $formats = [];

        foreach (array_unique(array_column($shops, 'format')) as $format) {
            $at = PlaceMatcher::find($tokens, $format);

            if ($at !== null) {
                $formats[$at] = $format;
            }
        }

        ksort($formats);
        $formats = array_values($formats);

        if (count($formats) >= 2) {
            $groups = [];

            foreach ($formats as $format) {
                $groups[$format] = array_values(array_column(array_filter($shops, static fn (array $store): bool => $store['format'] === $format), 'name'));
            }

            return ['kind' => 'format', 'groups' => $groups];
        }

        return null;
    }

    /**
     * Склады, названные в вопросе, в порядке упоминания.
     *
     * @return list<string> названия так, как они записаны в витрине
     */
    public function namedIn(string $question): array
    {
        try {
            $warehouses = $this->assortment->warehouses();
        } catch (DataSourceUnavailableException) {
            // Витрина молчит — назвать склад нечем. Ответ об этом даст сам
            // инструмент; угадывать название здесь значило бы выдумать отбор.
            return [];
        }

        $q = self::withNumberedStores(mb_strtolower($question));
        if ($this->stores !== null && preg_match('/[«“"]|\b(?:магазин|склад|филиал|точк|гипермаркет|супермаркет|экспресс)/u', $q)) {
            $warehouses = array_unique([...$warehouses, ...$this->explicitStoreNames($q, $this->stores->stores())]);
        }
        $mentionsAPlace = preg_match('/(?<![\p{L}])(?:склад|магазин|гипермаркет|рц|точк|филиал|подразделен)\p{L}*/u', $q) === 1;

        /** @var array<int, string> $found позиция в вопросе => название */
        $found = [];

        /** @var array<int, string> $weak названия, найденные по короткому слову: позиция => название */
        $weak = [];

        // Слова, уже занятые полным названием склада. «Супермаркет Ижевск Центральный» целиком названо
        // в вопросе, и слово «Центральный» из него не может заодно называть «РЦ Центральный»: остаток
        // магазина считался вместе с остатком распределительного центра — 18,8 млн вместо 243 тыс.
        $covered = [];

        // Текст, занятый полным названием, остальным способам поиска не принадлежит: в «кроме Амид-19 (Ф5 ДушанбеЦУМ) и Амид-17
        // (8мкр-Миёна)» числа «19», «5» и «мкр» из этих названий складывались в третий магазин «Амид- 5 (19 мкр.)», и его
        // выручка выпадала из итога (96,1 млн вместо 104,5 млн). Название заменяется словами-пустышками того же числа:
        // порядок слов в вопросе не сдвигается.
        $remaining = $q;

        foreach ($warehouses as $name) {
            $full = mb_strtolower($name);

            if ($this->fullNamePosition($q, $full) !== null) {
                array_push($covered, ...(preg_split('/[^\p{L}\d]+/u', $full, -1, PREG_SPLIT_NO_EMPTY) ?: []));
                $remaining = $this->withoutNamedStore($remaining, $full);
            }
        }

        $words = self::questionWords($remaining);

        foreach ($warehouses as $name) {
            $full = mb_strtolower($name);
            $position = $this->fullNamePosition($q, $full);
            if ($position !== null) {
                $found[$position] = $name;

                continue;
            }

            $tokens = array_values(array_filter(
                preg_split('/[^\p{L}\d]+/u', $full, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $token): bool => ! in_array($token, self::GENERIC, true),
            ));

            if ($tokens === [] || array_diff($tokens, $covered) === []) {
                continue;
            }

            $short = $this->namedByShortForm($name, $words, $warehouses);

            if ($short !== null) {
                $found[$short] = $name;

                continue;
            }

            $numbered = $this->namedByNumber($name, $words, $warehouses);

            if ($numbered !== null) {
                $found[$numbered] = $name;

                continue;
            }

            $nickname = $this->namedByNickname($name, $words, $warehouses, $mentionsAPlace);

            if ($nickname !== null) {
                $found[$nickname] = $name;

                continue;
            }

            $positions = [];

            foreach ($tokens as $token) {
                $at = $this->positionOf($words, $token);

                if ($at === null) {
                    continue 2;
                }

                $positions[] = $at;
            }

            // Короткое или общее слово («юг», «центральный») называет склад
            // только рядом со словом «склад» или «магазин»: само по себе оно
            // встречается в чём угодно.
            $distinctive = max(array_map('mb_strlen', $tokens)) >= 5 && $tokens !== ['центральный'];

            if (! $distinctive && ! $mentionsAPlace) {
                // Короткое слово принимается позже, если рядом названо другое
                // место: в «Север продал больше Юга» слово «Юга» без слова
                // «склад» — это второй магазин, а не что-то иное.
                $weak[min($positions)] = $name;

                continue;
            }

            $found[min($positions)] = $name;
        }

        if ($found !== []) {
            $found += $weak;
        }

        // Номер микрорайона называет магазин, только когда он не назван точнее: в «Амид-13 (8 мкр.)» слова «8 мкр»
        // принадлежат этому названию, а не соседнему «8мкр-Миёна».
        if ($found === []) {
            return array_values(array_filter($warehouses, fn (string $name): bool => $this->namedByDistrictNumber($name, $words)));
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * Магазин, названный без скобок: «Амид-3» вместо «Магазин Амид- 3 (13 мкр.)».
     *
     * Полное название — с районом в скобках, и пользователь его не пишет. Живой случай: вопрос про «Амид-3» не нашёл
     * магазин, слово «амид» ушло в отбор по наименованию товаров, и ответ посчитал выручку товаров с «Амид» в названии:
     * 103 тыс. вместо 2,9 млн магазина. Короткая форма принимается только когда она однозначна: название до скобок
     * одно на весь справочник, число названо целиком («3», а не начало «31») и стоит рядом со словом бренда.
     *
     * @param  list<string>  $words  слова вопроса
     * @param  list<string>  $warehouses
     * @return int|null позиция слова бренда в вопросе
     */
    private function namedByShortForm(string $name, array $words, array $warehouses): ?int
    {
        // Название без скобок («Магазин Амид- 9») — то же «бренд и номер»: без этой ветки магазин без района
        // в названии не находился, и слово «амид» уходило в отбор по наименованию товаров.
        $core = fn (string $text): array => array_values(array_filter(
            preg_split('/[^\p{L}\d]+/u', mb_strtolower(trim(str_contains($text, '(') ? (string) strstr($text, '(', true) : $text)), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn (string $token): bool => ! in_array($token, self::GENERIC, true),
        ));

        $tokens = $core($name);

        if (count($tokens) !== 2 || preg_match('/^\d+$/', $tokens[1]) !== 1 || preg_match('/^\p{L}{3,}$/u', $tokens[0]) !== 1) {
            return null;
        }

        $same = array_filter($warehouses, static fn (string $other): bool => $core($other) === $tokens);

        if (count($same) !== 1) {
            return null;
        }

        foreach ($words as $index => $word) {
            if (str_starts_with($word, $tokens[0]) && ($words[$index + 1] ?? null) === $tokens[1]
                && preg_match(self::UNIT, $words[$index + 2] ?? '') !== 1
                // «Амид 31 мкр» — район, а не номер магазина: его разбирает namedByDistrictNumber.
                && preg_match('/^(?:мкр|микрорайон)/u', $words[$index + 2] ?? '') !== 1) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Слова вопроса; слитые буквы и цифры разделяются: «Амид4», «амид№4» — это «амид» и «4».
     *
     * @return list<string>
     */
    private static function wordsOf(string $lowercased): array
    {
        $words = [];

        foreach (preg_split('/[^\p{L}\d]+/u', $lowercased, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            array_push($words, ...(preg_split('/(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [$word]));
        }

        return $words;
    }

    /**
     * Порядковые числительные словами, которыми называют номер магазина: «в одиннадцатом магазине», «двадцать первая точка».
     *
     * Основа слова → число. Склонение берётся окончанием, поэтому «одиннадцатом», «одиннадцатого» и «одиннадцатый» — одно слово.
     *
     * @var array<string, int>
     */
    private const ORDINAL_STEMS = [
        'перв' => 1, 'втор' => 2, 'трет' => 3, 'четвёрт' => 4, 'четверт' => 4, 'пят' => 5, 'шест' => 6, 'седьм' => 7,
        'восьм' => 8, 'девят' => 9, 'десят' => 10, 'одиннадцат' => 11, 'двенадцат' => 12, 'тринадцат' => 13,
        'четырнадцат' => 14, 'пятнадцат' => 15, 'шестнадцат' => 16, 'семнадцат' => 17, 'восемнадцат' => 18,
        'девятнадцат' => 19, 'двадцат' => 20, 'тридцат' => 30, 'сороков' => 40, 'пятидесят' => 50, 'шестидесят' => 60,
        'семидесят' => 70, 'восьмидесят' => 80, 'девяност' => 90,
    ];

    /**
     * Номер магазина словом превращается в цифру: «одиннадцатом магазине» → «11-й магазине».
     *
     * Дальше работает прежний разбор «9-й магазин». Число берётся только перед словом «магазин», «склад», «точка»,
     * «филиал» или «гипермаркет»: «первая закупка магазина» и «второй квартал» остаются как были.
     */
    public static function withNumberedStores(string $lowercased): string
    {
        // Длинные основы первыми: «пятнадцатом» не должно читаться как «пят…».
        $keys = array_keys(self::ORDINAL_STEMS);
        usort($keys, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $stems = implode('|', array_map(static fn (string $stem): string => preg_quote($stem, '/'), $keys));
        // Только порядковое окончание: «пятёрочка магазин» — название сети, а не пятый магазин.
        $ending = '(?:ы[йхм]|ыми|ого|ому|ом|ой|ая|ую|ое|ые|ий|ье\p{L}*|ья|ью)';
        $place = '(?:магазин|склад|точк|филиал|гипермаркет)\p{L}*';

        // «двадцать первый магазин»: десяток и единица.
        $compound = (string) preg_replace_callback(
            '/(?<![\p{L}])(двадцать|тридцать)\s+('.$stems.')'.$ending.'\s+(?='.$place.')/u',
            static function (array $match): string {
                $units = self::ORDINAL_STEMS[$match[2]];

                return $units <= 9 ? (($match[1] === 'двадцать' ? 20 : 30) + $units).'-й ' : $match[0];
            },
            $lowercased,
        );

        return (string) preg_replace_callback(
            '/(?<![\p{L}\d])('.$stems.')'.$ending.'\s+(?='.$place.')/u',
            static fn (array $match): string => self::ORDINAL_STEMS[$match[1]].'-й ',
            $compound,
        );
    }

    /**
     * Слова вопроса для поиска магазина: латиница переписана кириллицей — «amid9», «Shelkokombinat».
     *
     * Названия магазинов в справочнике кириллические, а сотрудники пишут и латиницей. Берётся самое вероятное
     * написание из таблицы Transliteration.
     *
     * @return list<string>
     */
    private static function questionWords(string $lowercased): array
    {
        return array_map(self::cyrillicSpelling(...), self::wordsOf($lowercased));
    }

    private static function cyrillicSpelling(string $word): string
    {
        if (preg_match('/^[a-z]+$/', $word) !== 1) {
            return $word;
        }

        return Transliteration::variants($word)[0] ?? $word;
    }

    /**
     * Магазин, названный номером при слове «магазин»: «выручка магазина 9», «9-й магазин», «точка №9».
     *
     * Номер — второе слово названия до скобок («Магазин Амид- 9»), и он должен быть ровно у одного магазина.
     * «Топ 5 магазинов» сюда не попадает: число стоит перед словом во множественном числе, а не при нём.
     *
     * @param  list<string>  $words  слова вопроса
     * @param  list<string>  $warehouses
     * @return int|null позиция номера в вопросе
     */
    private function namedByNumber(string $name, array $words, array $warehouses): ?int
    {
        $number = self::storeNumber($name);

        if ($number === null) {
            return null;
        }

        $same = array_filter($warehouses, static fn (string $other): bool => self::storeNumber($other) === $number);

        if (count($same) !== 1) {
            return null;
        }

        $placeWord = '/^(?:магазин|магазина|магазине|магазину|магазином|точка|точки|точке|точку|филиал|филиала|филиале)$/u';
        // Число перед мерой («за 7 дней») или месяцем в родительном падеже («9 ноября») — не номер магазина.
        $notANumberOfStores = '/^(?:дн|день|недел|месяц|мес|год|лет|час|шт|тыс|млн|процент|раз|позиц|товар|магазинов|числ'
            .'|января|февраля|марта|апреля|мая$|июня|июля|августа|сентября|октября|ноября|декабря)/u';

        foreach ($words as $index => $word) {
            if ($word !== $number || preg_match($notANumberOfStores, $words[$index + 1] ?? '') === 1) {
                continue;
            }

            $before = preg_match($placeWord, $words[$index - 1] ?? '') === 1;
            $ordinal = in_array($words[$index + 1] ?? '', ['й', 'го', 'му', 'м', 'ом', 'ый', 'ой'], true)
                && preg_match('/^магазин/u', $words[$index + 2] ?? '') === 1;

            if ($before || $ordinal || $this->inNumberList($words, $index)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Число стоит в перечне номеров при слове о магазинах: «магазины 3 и 4», «по магазинам 3, 4 и 5», «3-го и 4-го магазинов».
     *
     * Перечень — это два номера и больше, соединённых «и», «или» или запятой, и слово о магазинах (в любом числе) перед ним
     * либо за ним. Одно число перед словом во множественном числе («топ 5 магазинов») перечнем не является и счётом остаётся.
     *
     * @param  list<string>  $words  слова вопроса
     */
    private function inNumberList(array $words, int $index): bool
    {
        $glue = static fn (string $word): bool => in_array($word, ['и', 'или', 'й', 'го', 'му', 'м', 'ом', 'ой', 'ый'], true);
        $isNumber = static fn (string $word): bool => preg_match('/^\d{1,3}$/', $word) === 1;
        $inRun = static fn (?string $word): bool => $word !== null && ($isNumber($word) || $glue($word));

        $start = $index;
        $end = $index;

        while ($inRun($words[$start - 1] ?? null)) {
            $start--;
        }

        while ($inRun($words[$end + 1] ?? null)) {
            $end++;
        }

        $numbers = count(array_filter(array_slice($words, $start, $end - $start + 1), $isNumber));
        $place = '/^(?:магазин\p{L}*|точк\p{L}*|точек|филиал\p{L}*)$/u';

        return $numbers >= 2
            && (preg_match($place, $words[$start - 1] ?? '') === 1 || preg_match($place, $words[$end + 1] ?? '') === 1);
    }

    /**
     * Назван номер магазина, которого в справочнике нет: «амид 99», «в магазине 40».
     *
     * Без этой проверки магазин не находился, слово «амид» уходило в отбор по наименованию товаров, и на вопрос
     * о несуществующем магазине приходили числа товаров с «Амид» в названии. Число перед единицей измерения
     * («Амид 400 гр»), словом района («31 мкр») или месяцем номером магазина не считается.
     *
     * @return array{phrase: string, number: string, similar: list<string>}|null номер и до трёх похожих магазинов
     */
    public function unknownNumberIn(string $question): ?array
    {
        try {
            $warehouses = $this->assortment->warehouses();
        } catch (DataSourceUnavailableException) {
            return null;
        }

        $numbers = [];
        $brands = [];

        foreach ($warehouses as $name) {
            $number = self::storeNumber($name);

            if ($number !== null) {
                $numbers[$number] = $name;
                $brands[self::brandWord($name)] = true;
            }
        }

        if ($numbers === []) {
            return null;
        }

        $lowered = self::withNumberedStores(mb_strtolower($question));

        // «В 40-м магазине», «в сороковом магазине»: номер перед словом «магазин». Такого номера в справочнике нет — отбор
        // не построить, и вопрос не должен уйти итогом по всей сети.
        if (preg_match('/(?<![\p{L}\d])(\d{1,3})-(?:й|го|му|м|ом|ый|ой|я|ю|е)\s+(?:магазин|точк|филиал)\p{L}*/u', $lowered, $ordinal) === 1
            && ! isset($numbers[ltrim($ordinal[1], '0')])) {
            return [
                'phrase' => $ordinal[0],
                'number' => $ordinal[1],
                'similar' => array_slice(self::storesLike($ordinal[1], $numbers, $warehouses), 0, 3),
            ];
        }

        preg_match_all('/[\p{L}]+|\d+/u', $lowered, $matches, PREG_OFFSET_CAPTURE);
        $written = array_column($matches[0], 0);
        $words = array_map(self::cyrillicSpelling(...), $written);

        $notANumberOfStores = '/^(?:г|гр|грамм|кг|мл|л|литр|шт|штук|пач|уп|см|мм|м|км|мкр|дн|день|недел|месяц|мес|год|лет|час|тыс|млн|процент|раз|позиц|товар|сомон|руб|х|x|числ'
            .'|январ|феврал|март|апрел|мая$|июн|июл|август|сентябр|октябр|ноябр|декабр)(?:$|[а-я]{0,4}$)/u';

        foreach ($words as $index => $word) {
            $next = $words[$index + 1] ?? '';

            if (preg_match('/^\d{1,3}$/', $next) !== 1 || isset($numbers[ltrim($next, '0')])) {
                continue;
            }

            $isBrand = array_filter(array_keys($brands), static fn (string $brand): bool => str_starts_with($word, $brand) && mb_strlen($word) <= mb_strlen($brand) + 2) !== [];
            $isPlaceWord = preg_match('/^(?:магазин|магазина|магазине|магазину|точка|точки|точке|филиал|филиала|филиале)$/u', $word) === 1;

            if (! $isBrand && ! $isPlaceWord) {
                continue;
            }

            $end = $matches[0][$index + 1][1] + strlen($next);

            // «Амид 99%», «амид 99,5» — это крепость или доля, а не номер.
            if (preg_match('/^\s*[%.,]\s*\d|^\s*%/u', substr($lowered, $end)) === 1
                || preg_match($notANumberOfStores, $words[$index + 2] ?? '') === 1) {
                continue;
            }

            $similar = self::storesLike($next, $numbers, $warehouses);

            $start = $matches[0][$index][1];

            return [
                'phrase' => substr($lowered, $start, $end - $start),
                'number' => $next,
                'similar' => array_slice($similar, 0, 3),
            ];
        }

        return null;
    }

    /**
     * Похожие на названный номер магазины: ближайшие по написанию номера, а магазин с этим числом в названии района — первым.
     *
     * @param  array<int|string, string>  $numbers  номер → название
     * @param  list<string>  $warehouses
     * @return list<string>
     */
    private static function storesLike(string $next, array $numbers, array $warehouses): array
    {
        $similar = $numbers;
        uksort($similar, static fn (int|string $a, int|string $b): int => [EditDistance::between((string) $a, $next), abs((int) $a - (int) $next)]
            <=> [EditDistance::between((string) $b, $next), abs((int) $b - (int) $next)]);

        // Число из названия района («31 мкр.») называет магазин вернее, чем похожий номер.
        $byDistrict = array_values(array_filter($warehouses, static fn (string $name): bool => preg_match('/\(\D*'.(int) $next.'(?!\d)/u', $name) === 1));

        return array_values(array_unique([...$byDistrict, ...array_values($similar)]));
    }

    /**
     * Слово бренда в названии с номером: «Магазин Амид- 9» → «амид».
     */
    private static function brandWord(string $name): string
    {
        $core = str_contains($name, '(') ? (string) strstr($name, '(', true) : $name;
        $tokens = array_values(array_filter(
            preg_split('/[^\p{L}\d]+/u', mb_strtolower($core), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn (string $token): bool => ! in_array($token, self::GENERIC, true),
        ));

        return $tokens[0] ?? '';
    }

    /**
     * Магазин, названный номером микрорайона из скобок: «31 мкр» — это «Магазин Амид- 2 (31 мкр.)».
     *
     * Если номер микрорайона носят два магазина («8 мкр.» и «8мкр-Миёна»), названы оба.
     *
     * @param  list<string>  $words  слова вопроса
     */
    private function namedByDistrictNumber(string $name, array $words): bool
    {
        if (preg_match('/\(\s*(\d+)\s*-?\s*мкр/u', mb_strtolower($name), $match) !== 1) {
            return false;
        }

        foreach ($words as $index => $word) {
            if ($word === $match[1] && preg_match('/^(?:мкр|микрорайон)/u', $words[$index + 1] ?? '') === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Номер магазина — число сразу за словом бренда до скобок: «Магазин Амид- 9» → «9»; null — номера нет.
     */
    private static function storeNumber(string $name): ?string
    {
        $core = str_contains($name, '(') ? (string) strstr($name, '(', true) : $name;
        $tokens = array_values(array_filter(
            preg_split('/[^\p{L}\d]+/u', mb_strtolower($core), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn (string $token): bool => ! in_array($token, self::GENERIC, true),
        ));

        return count($tokens) === 2 && preg_match('/^\d+$/', $tokens[1]) === 1 ? ltrim($tokens[1], '0') : null;
    }

    /**
     * Слово вопроса с опечаткой в районе магазина: «бустан» — «Бустон», «шелкокомбнат» — «Шелкокомбинат».
     *
     * Одна правка на слово до семи букв, две — на длинное; падежное окончание до двух букв отбрасывается. Слово,
     * с которого начинаются названия товаров, опечаткой района не считается.
     *
     * @param  list<string>  $words
     */
    private function typoPositionOf(array $words, string $token): ?int
    {
        $allowed = mb_strlen($token) >= 8 ? 2 : 1;

        foreach ($words as $index => $word) {
            if (mb_strlen($word) < 5 || preg_match('/^\p{L}+$/u', $word) !== 1) {
                continue;
            }

            $forms = [$word];

            for ($cut = 1; $cut <= 2 && mb_strlen($word) - $cut >= 5; $cut++) {
                $forms[] = mb_substr($word, 0, mb_strlen($word) - $cut);
            }

            foreach ($forms as $form) {
                if (EditDistance::between($form, $token) <= $allowed) {
                    return $index;
                }
            }
        }

        return null;
    }

    /**
     * Слова района из скобок как последовательность букв и чисел: «Ф4 Душанбе7км» → [ф, 4, душанбе, 7, км].
     *
     * Берутся только названия с настоящим словом (от четырёх букв): одно число микрорайона («31 мкр.») магазин не называет.
     * Вторая последовательность — без ведущего «ф4» (буква и число), которое пользователь часто не пишет.
     *
     * @return list<list<string>>
     */
    private static function districtSequences(string $name): array
    {
        if (preg_match('/\(([^)]*)\)/u', $name, $match) !== 1) {
            return [];
        }

        $tokens = array_values(array_filter(self::wordsOf(mb_strtolower($match[1])), static fn (string $token): bool => ! in_array($token, self::GENERIC, true)));
        $hasWord = static fn (array $list): bool => array_filter($list, static fn (string $token): bool => preg_match('/^\p{L}{4,}$/u', $token) === 1) !== [];

        if (count($tokens) < 2 || ! $hasWord($tokens)) {
            return [];
        }

        $sequences = [$tokens];

        if (count($tokens) >= 4 && preg_match('/^\p{L}$/u', $tokens[0]) === 1 && ctype_digit($tokens[1]) && $hasWord(array_slice($tokens, 2))) {
            $sequences[] = array_slice($tokens, 2);
        }

        return $sequences;
    }

    /**
     * Позиция, с которой слова вопроса подряд дают эту последовательность; слово из букв может стоять в падеже.
     *
     * @param  list<string>  $words
     * @param  list<string>  $sequence
     */
    private static function sequenceAt(array $words, array $sequence): ?int
    {
        for ($start = 0; $start + count($sequence) <= count($words); $start++) {
            foreach ($sequence as $offset => $token) {
                $word = $words[$start + $offset];

                if ($word === $token) {
                    continue;
                }

                if (preg_match('/^\p{L}{5,}$/u', $token) === 1 && mb_strlen($word) <= mb_strlen($token) + 3 && str_starts_with($word, mb_substr($token, 0, mb_strlen($token) - 2))) {
                    continue;
                }

                continue 2;
            }

            return $start;
        }

        return null;
    }

    /**
     * Магазины, названные этим словом района («Спутник» → «Магазин Амид- 8 (Спутник)»).
     *
     * Нужно, когда слово совпало и с названием товара: тогда оно не принимается за магазин само, но отказ «нет ни товара,
     * ни категории» про слово, которым называют магазин, ложен.
     *
     * @return list<string>
     */
    public function storesNicknamed(string $word): array
    {
        $word = mb_strtolower(trim($word));

        if ($word === '') {
            return [];
        }

        try {
            $warehouses = $this->assortment->warehouses();
        } catch (DataSourceUnavailableException) {
            return [];
        }

        return array_values(array_filter($warehouses, static fn (string $name): bool => in_array($word, self::nicknameTokens($name), true)));
    }

    /**
     * Слова района в скобках, по которым магазин называют: длинные, из одних букв, не общие.
     *
     * @return list<string>
     */
    private static function nicknameTokens(string $name): array
    {
        if (preg_match('/\(([^)]*)\)/u', $name, $match) !== 1) {
            return [];
        }

        // «ДушанбеЦУМ» называет и «душанбецум», и «Душанбе»: слитное написание разделяется по заглавной букве.
        $split = (string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', $match[1]);

        // Аббревиатура из заглавных («ХГУ», «СЭС», «ЦУМ») короче пяти букв, но магазин называют ею же.
        $acronyms = array_map(
            'mb_strtolower',
            array_filter(
                preg_split('/[^\p{L}]+/u', $split, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $word): bool => mb_strlen($word) >= 3 && preg_match('/^\p{Lu}+$/u', $word) === 1,
            ),
        );

        return array_values(array_filter(
            array_unique([...self::wordsOf(mb_strtolower($match[1])), ...self::wordsOf(mb_strtolower($split))]),
            static fn (string $token): bool => (mb_strlen($token) >= 5 || in_array($token, $acronyms, true))
                && preg_match('/^\p{L}+$/u', $token) === 1
                && ! in_array($token, self::GENERIC, true),
        ));
    }

    /**
     * Магазин, названный словом из скобок: «шелкокомбинат» — это «Магазин Амид- 4 (Шелкокомбинат)».
     *
     * Сотрудники называют магазин районом, а не номером. Прежде такое слово не находило склада (в вопросе нет
     * остальных слов названия), отбор пропадал, и «скока продал шелкокомбинат в ноябре» отвечалось выручкой всей
     * сети — 114 млн вместо 16,7 млн магазина. Слово принимается, только если оно есть в названии ровно одного
     * склада и не встречается в названиях товаров; товарное слово называет магазин лишь рядом со словом «магазин»
     * или после предлога места («в Бустоне»).
     *
     * @param  list<string>  $words  слова вопроса
     * @param  list<string>  $warehouses
     * @return int|null позиция слова в вопросе
     */
    private function namedByNickname(string $name, array $words, array $warehouses, bool $mentionsAPlace): ?int
    {
        // Район с числом («Исфара1», «Исфара2», «Душанбе7км»): по буквам такие магазины неразличимы, различает число, а слова
        // вопроса режутся на буквы и цифры так же, как слова названия. Последовательность из скобок ищется в вопросе подряд.
        foreach (self::districtSequences($name) as $sequence) {
            $owners = array_filter($warehouses, static fn (string $other): bool => in_array($sequence, self::districtSequences($other), true));

            if (count($owners) !== 1) {
                continue;
            }

            $at = self::sequenceAt($words, $sequence);

            if ($at !== null) {
                return $at;
            }
        }

        foreach (self::nicknameTokens($name) as $token) {
            $owners = array_filter($warehouses, static fn (string $other): bool => in_array($token, [...self::wordsOf(mb_strtolower($other)), ...self::nicknameTokens($other)], true));

            if (count($owners) !== 1) {
                continue;
            }

            $at = $this->positionOf($words, $token);

            // Основа без окончания совпадает и с началом длинного слова («театр» — «театральный»): падежное
            // окончание добавляет не больше трёх букв.
            if ($at !== null && mb_strlen($words[$at]) > mb_strlen($token) + 3) {
                $at = null;
            }

            if ($at !== null) {
                $placed = $mentionsAPlace || in_array($words[$at - 1] ?? '', self::BEFORE_CITY, true);

                if ($placed || ! $this->startsProductNames($token)) {
                    return $at;
                }

                continue;
            }

            // Опечатка в районе: принимается, только если ближе ни к какому другому магазину слово не подходит
            // и с него не начинаются названия товаров — даже рядом со словом «магазин».
            $at = $this->typoPositionOf($words, $token);

            if ($at === null || $this->startsProductNames($words[$at])) {
                continue;
            }

            foreach ($warehouses as $other) {
                if ($other === $name) {
                    continue;
                }

                foreach (self::nicknameTokens($other) as $otherToken) {
                    if ($this->typoPositionOf([$words[$at]], $otherToken) !== null) {
                        continue 3;
                    }
                }
            }

            return $at;
        }

        return null;
    }

    /**
     * Начинаются ли с этого слова названия товаров; витрина не ответила — считается, что да, и слово магазином не станет.
     */
    private function startsProductNames(string $word): bool
    {
        try {
            return ($this->assortment->countInProductNames([$word])[$word] ?? 0) > 0;
        } catch (DataSourceUnavailableException) {
            return true;
        }
    }

    /**
     * Принадлежит ли слово вопроса названию одного из найденных складов.
     *
     * Нужно, чтобы слово склада — «Юга», «Севера» — не осталось в разборе
     * названием товара: иначе к запросу добавлялся отбор по товарам на «юга».
     *
     * @param  list<string>  $names  названия складов, уже найденные в вопросе
     */
    public function coversWord(array $names, string $word): bool
    {
        $word = self::cyrillicSpelling(mb_strtolower($word));

        foreach ($names as $name) {
            foreach (preg_split('/[^\p{L}\d]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                if (in_array($token, self::GENERIC, true)) {
                    continue;
                }

                if ($this->positionOf([$word], $token) !== null) {
                    return true;
                }

                // Основа слова, обрезанная разбором («зареч», «красно»), — начало того же слова:
                // она принадлежит названию магазина или города и отбором по товару быть не может.
                if (mb_strlen($word) >= 4 && str_starts_with($token, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Позиция слова вопроса, начинающегося с основы токена.
     *
     * Падеж не имеет значения: «Севере», «Казани», «Химках».
     *
     * @param  list<string>  $words
     */
    private function positionOf(array $words, string $token): ?int
    {
        $length = mb_strlen($token);
        $stem = $length >= 6 ? mb_substr($token, 0, $length - 2) : ($length >= 4 ? mb_substr($token, 0, $length - 1) : $token);

        foreach ($words as $index => $word) {
            if (ctype_digit($token) && $word !== $token) {
                continue;
            }

            if (! str_starts_with($word, $stem)) {
                continue;
            }

            // «Юг» — три буквы: без предела длины оно находило бы «югославию».
            if ($length <= 3 && mb_strlen($word) > $length + 2) {
                continue;
            }

            return $index;
        }

        return null;
    }

    /**
     * @param  list<array{name:string}>  $stores
     * @return list<string>
     */
    private function explicitStoreNames(string $question, array $stores): array
    {
        $names = [];
        foreach ($stores as $store) {
            $name = mb_strtolower($store['name']);
            if (! str_contains($question, $name) || $name === '') {
                continue;
            }
            $literal = preg_quote($name, '/');
            if (preg_match('/\b(?:магазин|филиал|склад|точк|гипермаркет|супермаркет)\p{L}*\s+[«“"]'.$literal.'[»”"]/u', $question)
                || (str_contains($name, ' ') && $this->fullNamePosition($question, $name) !== null)) {
                $names[] = $store['name'];
            }
        }

        return $names;
    }

    /**
     * Вопрос, в котором полное название магазина заменено пустыми словами того же числа.
     */
    private function withoutNamedStore(string $question, string $name): string
    {
        return (string) preg_replace_callback(
            '/(?<![\p{L}\d])'.preg_quote($name, '/').'(?![\p{L}\d])/u',
            static fn (array $match): string => ' '.implode(' ', array_fill(0, max(1, count(self::wordsOf($match[0]))), 'ъъъ')).' ',
            $question,
        );
    }

    private function fullNamePosition(string $question, string $name): ?int
    {
        if ($name === '' || ! str_contains($question, $name)
            || ! preg_match('/(?<![\p{L}\d])'.preg_quote($name, '/').'(?![\p{L}\d])/u', $question, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        // Позиция — номер слова, как у остальных способов найти магазин: порядок названий в вопросе (кто делимое, кто
        // делитель в «во сколько раз») определяется общей сортировкой, и символы вперемешку со словами её ломали.
        return count(self::wordsOf(substr($question, 0, $match[0][1])));
    }
}
