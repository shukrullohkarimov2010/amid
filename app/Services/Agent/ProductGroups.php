<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Support\ProductPackage;

/**
 * Обиходное слово о группе товаров → категории витрины.
 *
 * Иерархии категорий в витрине нет, а названия категорий слова группы часто не содержат: «Колы» и
 * «Ягодно-фруктовые газированные» — напитки. Поиск по слову давал на «напитки» категорию «Лёд для напитков»,
 * на «фрукты» — товары со словом «фруктовый». Здесь перечень категорий задан явно.
 */
final class ProductGroups
{
    private const SODA = ['Ягодно-фруктовые газированные', 'Колы', 'Лимонные, лимонад', 'Содовые напитки СП'];

    private const JUICE = ['Сок т/п', 'Сок п/б', 'Сок с/б', 'Сок ж/б'];

    private const WATER = ['Столовая вода (негазированная)', 'Минеральная вода', 'Вода для дет пит'];

    private const OTHER_DRINKS = [
        'Чайный напиток', 'Чайный напиток СП', 'Энергетик', 'Негазированный напиток', 'Квас',
        'Сокосодержащий напиток', 'Компоты и морсы', 'Морс, кисель, компот для дет пит', 'Кофейный напиток', 'Кофейный напиток СП',
    ];

    private const MILK = [
        'Молоко пастеризованное', 'Молоко домашнее.', 'Молоко стерилизованное', 'Молоко топленое',
        'Молоко безлактозное', 'Молоко растительное',
    ];

    private const YOGURT = ['Йогурт густой (ложковый)', 'Йогурт питьевой', 'Йогурт натуральный.'];

    private const OTHER_LIQUIDS = [
        'Кефир', 'Кефир с добавками', 'Ряженка', 'Тан, айран, дугоб', 'Дугоб.', 'Чургот домашний.', 'Молочные напитки-коктейли',
    ];

    /**
     * Молочная продукция в обиходном смысле: молоко, кисломолочное, сметана, творог, сливки, сливочное масло, сыры.
     * Молочные сладости, печенье и «молочко для купания» сюда не входят — они лишь называются похоже.
     */
    private const DAIRY = [
        'Молоко сгущенное', 'Молоко сгущенное вареное', 'Сухое молоко/Сухие сливки',
        'Сметана домашняя СП', 'Сметана, жирность 15%', 'Сметана, жирность 20%-24%', 'Сметана, жирность 25% и больше',
        'Творог домашний.', 'Творог жирность до 5,4%', 'Творог от 5,4% до 9%', 'Творожная масса с добавками и без', 'Творожок', 'Десерт творожный',
        'Сливки', 'Сливки взбитые', 'Каймак домашний.', 'Каймак жирность 25%-20% и ниже', 'Каймак жирность 30%-35%', 'Каймак жирность 45%',
        'Масло сливочное 72-81%', 'Масло сливочное 82-82,5%', 'Масло сливочное прочие-%', 'Масло сливочное топленое.', 'Масло сливочное.',
        'Брынза', 'Сыр Голландский.', 'Сыры с добавками', 'Сырки глазированные',
    ];

    private const FRUITS = [
        'Яблоко', 'Банан', 'Мандарин', 'Апельсин', 'Лимон', 'Грейпфрут', 'Виноград', 'Груша', 'Гранат', 'Арбуз', 'Дыня', 'Киви',
        'Хурма', 'Персик', 'Абрикос', 'Слива', 'Черешня', 'Вишня', 'Клубника', 'Малина', 'Айва', 'Инжир', 'Манго', 'Мангостин', 'Ананас',
    ];

    private const VEGETABLES = [
        'картофель', 'морковь', 'лук', 'Лук зеленый.', 'чеснок', 'Чеснок зеленый.', 'помидор', 'огурец', 'свекла', 'редька',
        'Редиска.', 'репа', 'Тыква', 'баклажан', 'кабачки', 'кукуруза', 'Капуста белокочанная', 'Капуста пекинская', 'Капуста цветная',
        'Капуста прочая', 'Перец болгарский (местный)', 'Перец болгарский (Паприка)', 'Перец стручковый (острый)',
    ];

    private const EGGS = [
        'Яйцо куриное шт', 'Яйцо куриное по 10шт', 'Яйцо куриное по 15шт', 'Яйцо куриное по 20шт', 'Яйцо куриное по 30шт',
        'Яйцо куриное в других упаковках', 'Яйцо перепелиное',
    ];

    private const BAGS = [
        'Пакет Майка', 'Пакеты, Сумки Упаковочные', 'Пакеты Полиэтиленовые Для Мусора', 'Пакеты Для Замораживания',
        'Пакеты Полиэтиленовые Фасовочные', 'Пакет для хлебобулочных.',
    ];

    private const BREAD = [
        'Хлеб белый', 'Хлеб Ржаной (бородинский)', 'Хлеб нарезанный', 'Хлеб с добавками', 'Хлеб Собственного Производства.',
        'Батоны.', 'Батоны',
    ];

    private const FLATBREAD = ['Лепешки, Фатир СП.', 'Лаваши и Лепешки', 'Нон Фатир', 'Нон оби'];

    private const CHOCOLATE = [
        'Шоколад молочный', 'Шоколад белый', 'Шоколад темный (горький)', 'Шоколад пористый', 'Плиточный шоколад прочие',
        'Шоколад фигурный', 'Шоколад, шоколадные конфеты для здорого питания',
    ];

    /** Один овощ или фрукт, названный сам: отбор по его категории, а не по словам в названиях («картофельные чипсы»). */
    private const SINGLE_PRODUCE = [
        'картофел\p{L}{0,2}|картошк\p{L}{0,2}' => ['картофель'],
        'яблок(?:о|и|а|ам|ами|ах)?' => ['Яблоко'],
        'банан(?:ы|ов|а|у|ом|ам)?' => ['Банан'],
        'морков(?:ь|и|ью|ка|ки)?' => ['морковь'],
        'огур(?:ец|цы|цов|ца|цам)' => ['огурец'],
        'помидор(?:ы|ов|а|у|ам)?' => ['помидор'],
        'лук(?:а|у|ом|е)?' => ['лук', 'Лук зеленый.'],
        'капуст(?:а|ы|у|ой|е)' => ['Капуста белокочанная', 'Капуста пекинская', 'Капуста цветная', 'Капуста прочая'],
        'мандарин(?:ы|ов|а|ам)?' => ['Мандарин'],
        'апельсин(?:ы|ов|а|ам)?' => ['Апельсин'],
        'виноград(?:а|у|ом)?' => ['Виноград'],
        'лимон(?:ы|ов|а|ам)?' => ['Лимон'],
        'груш(?:а|и|у|ей)?' => ['Груша'],
        'арбуз(?:ы|ов|а|ам)?' => ['Арбуз'],
        'дын(?:я|и|ь|ю|ей)' => ['Дыня'],
        'свекл(?:а|ы|у|ой)' => ['свекла'],
        'чеснок(?:а|у|ом)?|чеснока' => ['чеснок', 'Чеснок зеленый.'],
        'гранат(?:ы|ов|а|ам)?' => ['Гранат'],
        'хурм(?:а|ы|у|ой)' => ['Хурма'],
        'киви' => ['Киви'],
    ];

    /** Слова, при которых речь не о свежем овоще или фрукте: «яблочный сок», «консервированные огурцы», «чипсы». */
    private const NOT_FRESH = 'консерв|маринов|солен|заморож|сушен|сухофрукт|чипс|пюре|паст[аыу]|кетчуп|сок(?:а|и|ов|у|ом)?(?![\p{L}])|напит|йогурт|вкус|аромат|шампун|мыл[оа]|крем|варень|джем|приправ|кислот|салат';

    /**
     * Группы, названные в вопросе, в порядке разбора: более узкая забирает свои слова у более широкой.
     *
     * @return list<array{key: string, title: string, kind: string, stems: list<string>, categories: list<string>}>
     */
    public static function namedIn(string $question): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($question));
        $found = [];

        foreach (self::groups() as $key => $group) {
            if (isset($group['unless']) && preg_match('/'.$group['unless'].'/u', $text) === 1) {
                continue;
            }

            $pattern = '/(?<![\p{L}])(?:'.$group['words'].')(?![\p{L}])/u';

            if (preg_match($pattern, $text) !== 1) {
                continue;
            }

            $text = (string) preg_replace($pattern, ' ', $text);
            $found[] = ['key' => $key, 'title' => $group['title'], 'kind' => $group['kind'], 'stems' => $group['stems'], 'categories' => $group['categories']];
        }

        return $found;
    }

    /**
     * Текст без слов, которыми названы группы: остаток ищется по справочнику категорий отдельно.
     *
     * Слово группы («молочки») нельзя отдавать ещё и поиску по названиям категорий: он находил «Молочко для купания»
     * и исключал или отбирал не то, что просили.
     */
    public static function withoutGroupWords(string $question): string
    {
        $text = str_replace('ё', 'е', mb_strtolower($question));

        foreach (self::groups() as $group) {
            if (isset($group['unless']) && preg_match('/'.$group['unless'].'/u', $text) === 1) {
                continue;
            }

            $text = (string) preg_replace('/(?<![\p{L}])(?:'.$group['words'].')(?![\p{L}])/u', ' ', $text);
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Полное название группы или перечисление групп в поиске по справочнику.
     *
     * @return array<string, list<string>>
     */
    public static function categoriesForLookup(string $query): array
    {
        $parts = preg_split('/\s+и\s+|\s*,\s*/u', str_replace('ё', 'е', mb_strtolower(trim($query))));
        $groups = [];
        foreach ($parts ?: [] as $part) {
            foreach (self::groups() as $definition) {
                if (($definition['lookup'] ?? true) === false) {
                    continue;
                }

                if ($part === str_replace('ё', 'е', mb_strtolower($definition['title']))
                    || preg_match('/^(?:'.$definition['words'].')$/uD', $part) === 1) {
                    $groups[$definition['title']] = $definition['categories'];

                    continue 2;
                }
            }

            return [];
        }

        return $groups;
    }

    /**
     * Упаковка, названная в вопросе: «в стеклянной бутылке», «в асептической упаковке».
     */
    public static function packagingNamedIn(string $question): ?string
    {
        $text = str_replace('ё', 'е', mb_strtolower($question));

        return match (true) {
            preg_match('/стекл|(?<![\p{L}])с\/б/u', $text) === 1 => ProductPackage::GLASS,
            preg_match('/асептич|тетра|картон|(?<![\p{L}])т\/п/u', $text) === 1 => ProductPackage::CARTON,
            preg_match('/жестян|(?<![\p{L}])ж\/б|в\s+банк/u', $text) === 1 => ProductPackage::CAN,
            preg_match('/пластик|(?<![\p{L}])пэт|(?<![\p{L}])п\/б/u', $text) === 1 => ProductPackage::PLASTIC,
            default => null,
        };
    }

    /**
     * Название группы, которой принадлежат все категории; null — такой нет.
     *
     * @param  list<string>  $categories
     */
    public static function titleOf(array $categories): ?string
    {
        foreach (self::groups() as $group) {
            if ($categories !== [] && array_diff($categories, $group['categories']) === []) {
                return mb_strtoupper(mb_substr($group['title'], 0, 1)).mb_substr($group['title'], 1);
            }
        }

        return null;
    }

    /**
     * 'liquid' — все названные категории жидкие или молочные (объём и упаковка), 'produce' — овощи и фрукты (килограммы),
     * 'pieces' — яйца, пакеты, хлеб, лепёшки, шоколад (количество по видам).
     *
     * @param  list<string>  $categories
     */
    public static function kindOf(array $categories): ?string
    {
        if ($categories === []) {
            return null;
        }

        $liquids = array_merge(self::SODA, self::JUICE, self::WATER, self::OTHER_DRINKS, self::MILK, self::YOGURT, self::OTHER_LIQUIDS);

        if (array_diff($categories, $liquids) === []) {
            return 'liquid';
        }

        if (array_diff($categories, self::FRUITS, self::VEGETABLES) === []) {
            return 'produce';
        }

        // Каждая группа — своя: смесь «яйца и пакеты» одной группой не является.
        foreach ([self::EGGS, self::BAGS, self::BREAD, self::FLATBREAD, self::CHOCOLATE] as $pieces) {
            if (array_diff($categories, $pieces) === []) {
                return 'pieces';
            }
        }

        return null;
    }

    /**
     * @return array<string, array{title: string, kind: string, words: string, unless?: string, lookup?: bool, stems: list<string>, categories: list<string>}>
     */
    private static function groups(): array
    {
        $groups = [
            'soda' => [
                'title' => 'газированные напитки', 'kind' => 'liquid',
                'words' => 'газированн\p{L}*\s+(?:напит\p{L}*|вод\p{L}*)|газировк\p{L}*|лимонад(?:ы|ов|а|у|ам)?',
                'stems' => ['газир', 'лимонад'], 'categories' => self::SODA,
            ],
            'juice' => [
                'title' => 'соки', 'kind' => 'liquid',
                'words' => 'сок(?:а|и|ов|у|ом|е|ам|ах)?',
                // «Консервы в собственном соку», «вкусы соков» разбирает анализ свойств.
                'unless' => 'собственн\p{L}*\s+соку|вкус',
                'stems' => ['сок'], 'categories' => self::JUICE,
            ],
            'water' => [
                'title' => 'питьевая и минеральная вода', 'kind' => 'liquid',
                'words' => 'вод(?:а|ы|у|е|ой)',
                'unless' => 'туалетн|мицел|парфюм',
                'stems' => ['вод'], 'categories' => self::WATER,
            ],
            'milk' => [
                'title' => 'молоко', 'kind' => 'liquid',
                'words' => 'молок(?:о|а|у|ом|е)',
                'unless' => 'сгущ|сухо[ей]|шоколад|смес',
                'stems' => ['молок'], 'categories' => self::MILK,
            ],
            'yogurt' => [
                'title' => 'йогурт', 'kind' => 'liquid',
                'words' => 'йогурт(?:ы|ов|а|у|ом|ам)?',
                'stems' => ['йогурт'], 'categories' => self::YOGURT,
            ],
            'dairy' => [
                'title' => 'молочная продукция', 'kind' => 'mixed',
                'words' => 'молочк\p{L}*|молочн\p{L}*\s+(?:продукц\p{L}*|продукт\p{L}*|гастроном\p{L}*|изделия|изделий)|молочн\p{L}*\s+и\s+кисломолочн\p{L}*\s+продукт\p{L}*',
                // «Молочко для купания» и «молочко для тела» — косметика, а не молочная продукция.
                'unless' => 'купан|для\s+(?:ванн|тела|лица|рук|волос|снятия)|косметич|демакияж|очищающ',
                // В поиске по справочнику группа не участвует: «Молочные продукты» в другой базе может быть настоящей категорией.
                'lookup' => false,
                'stems' => ['молочк', 'молочн'], 'categories' => array_merge(self::MILK, self::YOGURT, self::OTHER_LIQUIDS, self::DAIRY),
            ],
            'drinks' => [
                'title' => 'безалкогольные напитки', 'kind' => 'liquid',
                'words' => 'напит(?:ок|ка|ки|ков|кам|ками|ках|ку|ком|ке)',
                // Названные виды напитков — это их собственные категории, а не все напитки.
                'unless' => '(?:молочн|кофейн|какао|чайн|алкогол(?<!безалкогол))\p{L}*\s+напит|напит\p{L}*[\s-]+коктейл|л[её]д\s+для',
                'stems' => ['напит'], 'categories' => array_merge(self::SODA, self::JUICE, self::WATER, self::OTHER_DRINKS),
            ],
            'fruits' => [
                'title' => 'свежие фрукты', 'kind' => 'produce',
                'words' => 'фрукт(?:ы|ов|а|ам|ами|ах)?',
                'unless' => self::NOT_FRESH,
                'stems' => ['фрукт'], 'categories' => self::FRUITS,
            ],
            'vegetables' => [
                'title' => 'свежие овощи (без зелени)', 'kind' => 'produce',
                'words' => 'овощ(?:и|ей|а|ам|ами|ах)?',
                'unless' => self::NOT_FRESH,
                'stems' => ['овощ'], 'categories' => self::VEGETABLES,
            ],
            'eggs' => [
                'title' => 'яйца', 'kind' => 'pieces',
                'words' => 'яйц(?:а|о|у|ом|ам|ами|ах|е)?|яиц',
                // «Яйца сюрприз», киндер и шоколадные яйца — это сладости.
                'unless' => 'сюрприз|киндер|kinder|шоколад',
                'stems' => ['яйц', 'яиц'], 'categories' => self::EGGS,
            ],
            'bags' => [
                'title' => 'пакеты', 'kind' => 'pieces',
                'words' => 'пакет(?:ы|ов|а|у|ом|ам|ами|ах|е)?',
                // «Молоко в пакете», «чай в пакетах» — это упаковка товара, а не пакеты.
                'unless' => 'в\s+пакет|чай|чая|сок|молок|кефир|корм',
                'stems' => ['пакет'], 'categories' => self::BAGS,
            ],
            'bread' => [
                'title' => 'хлеб (без лепёшек)', 'kind' => 'pieces',
                'words' => 'хлеб(?:а|у|ом|е)?',
                'stems' => ['хлеб'], 'categories' => self::BREAD,
            ],
            'flatbread' => [
                'title' => 'лепёшки, фатир и лаваш', 'kind' => 'pieces',
                'words' => 'лепеш(?:ка|ки|ек|ку|кам|ками|ках|кой|ке)',
                'stems' => ['лепеш', 'лепёш'], 'categories' => self::FLATBREAD,
            ],
            'chocolate' => [
                'title' => 'шоколад (плиточный и фигурный, без конфет и батончиков)', 'kind' => 'pieces',
                'words' => 'шоколад(?:а|у|ом|ы|ов|е)?',
                'unless' => 'паст|конфет|батончик|яйц|молок[оа]\s|крем|горяч|вкус|сырок|йогурт|морожен|печень',
                'stems' => ['шоколад'], 'categories' => self::CHOCOLATE,
            ],
        ];

        $position = 0;

        foreach (self::SINGLE_PRODUCE as $words => $categories) {
            $groups['produce_'.$position++] = [
                'title' => implode(', ', $categories), 'kind' => 'produce',
                'words' => $words,
                'unless' => self::NOT_FRESH,
                'stems' => [(string) preg_replace('/[^\p{L}].*$/u', '', $words)], 'categories' => $categories,
            ];
        }

        return $groups;
    }
}
