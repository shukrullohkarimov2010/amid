<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\KnowsTheStores;
use App\Exceptions\DataSourceUnavailableException;
use App\Support\PlaceMatcher;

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

    /**
     * Слова, после которых стоит город: «в Москве», «по Казани», «для Омска».
     *
     * Город принимается только в таком окружении: «москв» без предлога
     * встречается в названиях товаров, а отбор продаж по случайному слову
     * хуже отсутствия отбора.
     *
     * @var list<string>
     */
    private const BEFORE_CITY = ['в', 'во', 'по', 'для', 'из', 'на', 'у', 'около', 'под'];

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

        $tokens = PlaceMatcher::tokens($question);
        $shops = array_values(array_filter($stores, static fn (array $store): bool => ! $store['is_distribution_center']));

        $cities = [];

        foreach (array_unique(array_column($shops, 'city')) as $city) {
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

        $names = array_column(array_filter($shops, static fn (array $store): bool => ($cities === [] || in_array($store['city'], $cities, true))
            && ($formats === [] || in_array($store['format'], $formats, true))), 'name');

        return ['names' => array_values($names), 'cities' => $cities, 'formats' => $formats];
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

        $tokens = PlaceMatcher::tokens($question);
        $shops = array_values(array_filter($stores, static fn (array $store): bool => ! $store['is_distribution_center']));

        $cities = [];

        foreach (array_unique(array_column($shops, 'city')) as $city) {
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
                $groups[$city] = array_values(array_column(array_filter($shops, static fn (array $store): bool => $store['city'] === $city), 'name'));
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

        $q = mb_strtolower($question);
        $words = preg_split('/[^\p{L}\d]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $mentionsAPlace = preg_match('/(?<![\p{L}])(?:склад|магазин|гипермаркет|рц|точк|филиал|подразделен)\p{L}*/u', $q) === 1;

        /** @var array<int, string> $found позиция в вопросе => название */
        $found = [];

        /** @var array<int, string> $weak названия, найденные по короткому слову: позиция => название */
        $weak = [];

        // Слова, уже занятые полным названием склада. «Супермаркет Ижевск Центральный» целиком названо
        // в вопросе, и слово «Центральный» из него не может заодно называть «РЦ Центральный»: остаток
        // магазина считался вместе с остатком распределительного центра — 18,8 млн вместо 243 тыс.
        $covered = [];

        foreach ($warehouses as $name) {
            $full = mb_strtolower($name);

            if (mb_strpos($q, $full) !== false) {
                array_push($covered, ...(preg_split('/[^\p{L}\d]+/u', $full, -1, PREG_SPLIT_NO_EMPTY) ?: []));
            }
        }

        foreach ($warehouses as $name) {
            $full = mb_strtolower($name);
            $position = mb_strpos($q, $full);
            if ($position !== false) {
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
        if (! str_contains($name, '(')) {
            return null;
        }

        $core = fn (string $text): array => array_values(array_filter(
            preg_split('/[^\p{L}\d]+/u', mb_strtolower(trim((string) strstr($text, '(', true))), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn (string $token): bool => ! in_array($token, self::GENERIC, true),
        ));

        $tokens = $core($name);

        if (count($tokens) !== 2 || preg_match('/^\d+$/', $tokens[1]) !== 1 || preg_match('/^\p{L}{3,}$/u', $tokens[0]) !== 1) {
            return null;
        }

        $same = array_filter($warehouses, static fn (string $other): bool => str_contains($other, '(') && $core($other) === $tokens);

        if (count($same) !== 1) {
            return null;
        }

        foreach ($words as $index => $word) {
            if (str_starts_with($word, $tokens[0]) && ($words[$index + 1] ?? null) === $tokens[1]) {
                return $index;
            }
        }

        return null;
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
        $word = mb_strtolower($word);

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
}
