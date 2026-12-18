<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\KnowsTheAssortment;
use App\Exceptions\DataSourceUnavailableException;

/**
 * Справочник витрины для тестов разбора вопроса.
 *
 * Наименования взяты в том же виде, в каком они лежат в витрине: с кавычками,
 * объёмом и брендом внутри строки. Упрощать их нельзя — именно из-за этого
 * вида поиск по падежной форме слова («лимонада») ничего не находит, и тест
 * на аккуратном «Лимонад» проходил бы там, где приложение отвечает
 * «продаж нет».
 */
final class FakeAssortment implements KnowsTheAssortment
{
    /**
     * @param  list<string>  $names
     * @param  list<string>  $categories
     * @param  list<string>  $skus
     * @param  bool  $available  недоступная витрина обязана бросать исключение,
     *                           а не возвращать пустой справочник: пустой
     *                           справочник означает «такого товара нет»
     */
    public function __construct(
        private readonly array $names = [
            'Лимонад «Аква Лайн» 0,33 л',
            'Лимонад «Бодрость» 5 л',
            'Лимонад «Живой Сок» 1,5 л',
            'Лимонад «Криница» 0,33 л',
            'Напиток изотонический «Лимонадный Дом» 5 л',
            'Сок яблочный «Живой Сок» 1 л',
            'Молоко «Простоквашино» 3,2% 0,9 л',
            'Молоко «Домик в деревне» 2,5% 1 л',
            'Молоко ультрапастеризованное «Луговое» 1 л',
            'Шампунь Head & Shoulders Основной уход 400 мл',
        ],
        private readonly array $categories = [
            'Напитки безалкогольные',
            'Молочные продукты',
            'Гигиена и красота',
            'Бакалея',
        ],
        private readonly array $skus = ['CHEM-00001', 'CHEM-00002', 'ALCO-00001'],
        /**
         * Основа наименования → категория. Пара заведена явно: связь
         * товара с категорией живёт в витрине, и вывести её из одного
         * перечня наименований нельзя.
         *
         * @var array<string, string>
         */
        private readonly array $categoryOfStem = [
            'лимонад' => 'Напитки безалкогольные',
            'сок' => 'Напитки безалкогольные',
            'молок' => 'Молочные продукты',
            'шампун' => 'Гигиена и красота',
        ],
        /**
         * Склады как в витрине: гипермаркеты и распределительный центр,
         * у которого есть остатки и нет продаж.
         *
         * @var list<string>
         */
        private readonly array $warehouses = [
            'Гипермаркет Север', 'Гипермаркет Юг', 'Гипермаркет Восток', 'Гипермаркет Химки',
            'Гипермаркет Подольск', 'Гипермаркет Приморский', 'Гипермаркет Московский',
            'Гипермаркет Казань', 'Гипермаркет Екатеринбург', 'Гипермаркет Новосибирск',
            'Гипермаркет Краснодар', 'РЦ Центральный',
        ],
        private readonly bool $available = true,
    ) {}

    public static function unavailable(): self
    {
        return new self(available: false);
    }

    /**
     * @param  list<string>  $stems
     * @return array<string, int>
     */
    public function countInProductNames(array $stems): array
    {
        $this->assertAvailable();

        $counts = [];

        foreach ($stems as $stem) {
            // Совпадение ищется с начала слова — ровно так, как это делает
            // витрина. Подставная реализация, ищущая по вхождению куда попало,
            // была бы снисходительнее настоящей: тест зеленел бы там, где
            // приложение сужает отбор до случайной категории.
            $pattern = '/(?<![\p{L}\d])'.preg_quote($stem, '/').'/iu';

            $counts[$stem] = count(array_filter(
                $this->names,
                static fn (string $name): bool => preg_match($pattern, $name) === 1,
            ));
        }

        return $counts;
    }

    /**
     * @param  list<string>  $stems
     * @return list<string>
     */
    public function namesMatching(string $quoted, array $stems, ?string $suffix): array
    {
        $this->assertAvailable();

        $found = array_filter($this->names, static function (string $name) use ($quoted, $stems, $suffix): bool {
            if (mb_stripos($name, '«'.$quoted.'»') === false) {
                return false;
            }

            foreach ($stems as $stem) {
                if (preg_match('/(?<![\p{L}\d])'.preg_quote($stem, '/').'/iu', $name) !== 1) {
                    return false;
                }
            }

            return $suffix === null || $suffix === '' || str_ends_with(mb_strtolower($name), mb_strtolower($suffix));
        });

        return array_slice(array_values($found), 0, 5);
    }

    /**
     * @param  list<string>  $categories
     * @param  list<string>  $stems
     */
    public function countNamesInCategories(array $categories, array $stems): int
    {
        $this->assertAvailable();

        return count(array_filter(
            $this->names,
            function (string $name) use ($categories, $stems): bool {
                $category = null;

                foreach ($this->categoryOfStem as $stem => $candidate) {
                    if (preg_match('/(?<![\p{L}\d])'.preg_quote($stem, '/').'/iu', $name) === 1) {
                        $category = $candidate;

                        break;
                    }
                }

                if ($category === null || ! in_array($category, $categories, true)) {
                    return false;
                }

                foreach ($stems as $stem) {
                    if (preg_match('/(?<![\p{L}\d])'.preg_quote($stem, '/').'/iu', $name) !== 1) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }

    /**
     * Та же логика, что и в боевой реализации: наименование обязано
     * содержать все основы разом, каждую — с начала слова. Реализация,
     * отвечающая по одной основе, зеленила бы тест там, где витрина
     * не находит ни одного товара: «молоко простоквашино» существует,
     * а «молоко криница» — нет, и различить их можно только счётом
     * по паре.
     *
     * @param  list<string>  $stems
     */
    public function countNamesWithAllStems(array $stems): int
    {
        $this->assertAvailable();

        if (count($stems) < 2) {
            return 0;
        }

        return count(array_filter(
            $this->names,
            static function (string $name) use ($stems): bool {
                foreach ($stems as $stem) {
                    $pattern = '/(?<![\p{L}\d])'.preg_quote($stem, '/').'/iu';

                    if (preg_match($pattern, $name) !== 1) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }

    /**
     * @return list<string>
     */
    public function categories(): array
    {
        $this->assertAvailable();

        return $this->categories;
    }

    /**
     * @return list<string>
     */
    public function warehouses(): array
    {
        $this->assertAvailable();

        return $this->warehouses;
    }

    /**
     * Та же логика, что и в боевой реализации: конец строки без учёта
     * регистра. Подставная реализация, отвечающая «есть» на любое
     * окончание, зеленила бы тест там, где витрина не находит ничего.
     *
     * @param  list<string>  $suffixes
     * @return array<string, int>
     */
    public function countNamesEndingWith(array $suffixes): array
    {
        $this->assertAvailable();

        $counts = [];

        foreach ($suffixes as $suffix) {
            $counts[$suffix] = count(array_filter(
                $this->names,
                static fn (string $name): bool => str_ends_with(
                    mb_strtolower($name),
                    mb_strtolower($suffix),
                ),
            ));
        }

        return $counts;
    }

    /**
     * Та же логика, что и в боевой реализации: буквенный код и число
     * сравниваются раздельно, без учёта ведущих нулей и дефиса. Упрощённая
     * реализация — точное совпадение строк — зеленила бы тест там, где
     * реальная витрина отвечает «нет данных»: артикул «CHEM-00001» и код
     * «CHEM001» из вопроса строками не совпадают никогда.
     */
    public function categoryOfNameStem(string $stem): ?string
    {
        $this->assertAvailable();

        $stem = mb_strtolower(trim($stem));

        foreach ($this->categoryOfStem as $known => $category) {
            if ($stem !== '' && str_starts_with($known, $stem)) {
                return $category;
            }
        }

        return null;
    }

    public function matchingSku(string $code): ?string
    {
        $this->assertAvailable();

        if (preg_match('/^([A-Za-z]{2,8})[\s\-]?0*(\d{1,6})$/u', trim($code), $m) !== 1) {
            return null;
        }

        $prefix = mb_strtoupper($m[1]);
        $number = (int) $m[2];

        foreach ($this->skus as $sku) {
            if (preg_match('/^([A-Za-z]{2,8})[\s\-]?0*(\d{1,6})$/u', $sku, $sm) === 1
                && mb_strtoupper($sm[1]) === $prefix
                && (int) $sm[2] === $number) {
                return $sku;
            }
        }

        return null;
    }

    private function assertAvailable(): void
    {
        if (! $this->available) {
            throw DataSourceUnavailableException::clickHouse();
        }
    }
}
