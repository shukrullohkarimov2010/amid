<?php

declare(strict_types=1);

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Быстрые правила не теряют данные: кавычки вокруг названий, остаток названного склада, служебные слова, вопросы о диалоге.
 *
 * Названия, магазины и категории взяты из тестовой витрины (18 категорий, 36 магазинов и два РЦ).
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

/**
 * @return list<string>
 */
function keepsDataCategories(): array
{
    return [
        'Алкогольная продукция', 'Бакалея', 'Бытовая химия', 'Гигиена и красота', 'Детское питание',
        'Замороженные продукты', 'Кондитерские изделия', 'Корма для животных', 'Кулинария и готовая еда',
        'Молочные продукты', 'Мясо и птица', 'Напитки безалкогольные', 'Овощи и фрукты', 'Рыба и морепродукты',
        'Табачная продукция', 'Товары для дома', 'Хлеб и выпечка', 'Чай и кофе',
    ];
}

/**
 * @return list<string>
 */
function keepsDataProducts(): array
{
    return [
        'Вино белое полусладкое «Пивоварня Град» 1 л',
        'Зубная щётка «Аромат Ветра» 75 мл',
        'Мешки для мусора «Белизна Про» 30 шт',
        'Пшено «Продукт №1» 5 кг',
        'Ведро «Мой Дом» премиум',
        'Молоко «Молочный Дом» 3,2%',
        'Корм для собак сухой «Кот и Пёс» 85 г',
        'Наполнитель для туалета «Гав-Гав» набор 12 шт',
        'Чай зелёный «Гранд Ти» 500 г',
        'Кофе молотый «Гранд Ти» зерно',
        'Крахмал «Первый Сорт» 5 кг',
        'Пицца «Вкус Дня» 400 г',
    ];
}

/**
 * Те же товары под другими марками: в справочнике на слово названия приходится не один товар,
 * и разбор предмета требует нескольких совпадений.
 *
 * @return list<string>
 */
function keepsDataSiblingProducts(): array
{
    $siblings = [];

    foreach (keepsDataProducts() as $name) {
        foreach (['«Альфа»', '«Бета Плюс»'] as $brand) {
            $siblings[] = (string) preg_replace('/«[^»]*»/u', $brand, $name);
        }
    }

    return $siblings;
}

/**
 * @return list<string>
 */
function keepsDataStores(): array
{
    return [
        'Гипермаркет Москва Северный', 'Супермаркет Нижний Новгород Заречный', 'Экспресс Москва Парковый',
        'Гипермаркет Омск Северный', 'Супермаркет Химки Заречный',
    ];
}

function plannerThatKeepsData(): QueryPlanner
{
    $assortment = new FakeAssortment(
        names: [...keepsDataProducts(), ...keepsDataSiblingProducts(), 'Ведро «Мой Дом» компакт', 'Крахмал «Первый Сорт» 1 кг', 'Лимонад «Бодрость» 5 л', 'Молоко «Простоквашино» 3,2% 0,9 л'],
        categories: keepsDataCategories(),
        warehouses: [...keepsDataStores(), 'РЦ Центральный', 'РЦ Сибирский'],
    );
    $stores = new FakeStores([
        ['name' => 'Гипермаркет Москва Северный', 'city' => 'Москва', 'format' => 'Гипермаркет', 'is_distribution_center' => false],
        ['name' => 'Супермаркет Нижний Новгород Заречный', 'city' => 'Нижний Новгород', 'format' => 'Супермаркет', 'is_distribution_center' => false],
        ['name' => 'Экспресс Москва Парковый', 'city' => 'Москва', 'format' => 'Экспресс', 'is_distribution_center' => false],
        ['name' => 'Гипермаркет Омск Северный', 'city' => 'Омск', 'format' => 'Гипермаркет', 'is_distribution_center' => false],
        ['name' => 'Супермаркет Химки Заречный', 'city' => 'Химки', 'format' => 'Супермаркет', 'is_distribution_center' => false],
        ['name' => 'РЦ Центральный', 'city' => 'Домодедово', 'format' => 'Распределительный центр', 'is_distribution_center' => true],
        ['name' => 'РЦ Сибирский', 'city' => 'Новосибирск', 'format' => 'Распределительный центр', 'is_distribution_center' => true],
    ]);

    return new QueryPlanner(
        new IntentClassifier,
        new SubjectResolver($assortment),
        new AnalyticsSchema,
        new PeriodResolver,
        new FakeDepartments,
        warehouses: new WarehouseResolver($assortment, $stores),
        martIsTheSource: static fn (): bool => true,
    );
}

/**
 * @param  list<string>  $earlier
 * @return list<QueryPlan>
 */
function plansThatKeepData(string $question, ?string $previous = null, array $earlier = []): array
{
    return plannerThatKeepsData()->planAll($question, null, $previous, $earlier);
}

/**
 * Значения отбора плана по колонке: строки и элементы списков.
 *
 * @param  list<QueryPlan>  $plans
 * @param  list<string>  $columns
 * @return list<string>
 */
function filterValuesOf(array $plans, array $columns): array
{
    $values = [];

    foreach ($plans as $plan) {
        foreach ($plan->arguments['filters'] ?? [] as $filter) {
            if (in_array($filter['column'] ?? null, $columns, true)) {
                array_push($values, ...array_map('strval', (array) ($filter['value'] ?? [])));
            }
        }
    }

    return $values;
}

/**
 * @param  list<QueryPlan>  $plans
 */
function hasFilter(array $plans, string $column, string $operator, string $value): bool
{
    foreach ($plans as $plan) {
        foreach ($plan->arguments['filters'] ?? [] as $filter) {
            if (($filter['column'] ?? null) === $column && ($filter['operator'] ?? null) === $operator && ($filter['value'] ?? null) === $value) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Варианты написания названия: без кавычек, «ёлочки», "прямые", 'апострофы', незакрытая.
 *
 * @return array<string, callable(string): string>
 */
function quoteStyles(): array
{
    return [
        'без кавычек' => static fn (string $name): string => $name,
        'ёлочки' => static fn (string $name): string => '«'.$name.'»',
        'прямые' => static fn (string $name): string => '"'.$name.'"',
        'апострофы' => static fn (string $name): string => "'".$name."'",
        'незакрытая' => static fn (string $name): string => '«'.$name,
    ];
}

// 1. Кавычки вокруг категорий: 18 категорий × 5 написаний × 3 формулировки.

it('builds the same category plan with any kind of quotes', function (string $category, string $style, string $template): void {
    $name = quoteStyles()[$style]($category);
    $plans = plansThatKeepData(sprintf($template, $name));

    expect($plans)->not->toBeEmpty()
        ->and(hasFilter($plans, 'category', 'eq', $category))->toBeTrue();
})->with(function (): Generator {
    $templates = [
        'топ' => 'Топ-10 позиций в категории %s по выручке',
        'сколько товаров' => 'Сколько товаров в категории %s?',
        'выручка' => 'Выручка по категории %s',
    ];

    foreach (keepsDataCategories() as $category) {
        foreach (array_keys(quoteStyles()) as $style) {
            foreach ($templates as $label => $template) {
                yield "{$category} | {$style} | {$label}" => [$category, $style, $template];
            }
        }
    }
});

it('does not cut a category with the conjunction into two clauses', function (): void {
    $plans = plansThatKeepData('Топ-10 позиций в категории «Чай и кофе» по выручке');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['limit'])->toBe(10)
        ->and($plans[0]->arguments['dimensions'])->toBe(['product_name'])
        ->and($plans[0]->arguments['order_by'])->toBe('revenue');
});

it('ignores case, yo, extra spaces and quotes around a category together', function (string $question): void {
    $plans = plansThatKeepData($question);

    expect(hasFilter($plans, 'category', 'eq', 'Чай и кофе'))->toBeTrue();
})->with([
    'заглавными' => 'ВЫРУЧКА ПО КАТЕГОРИИ «ЧАЙ И КОФЕ»',
    'строчными' => 'выручка по категории «чай и кофе»',
    'лишние пробелы внутри' => 'выручка по категории «  Чай   и  кофе  »',
    'пробелы у кавычек' => 'выручка по категории " Чай и кофе "',
    'апострофы и регистр' => "выручка по категории 'ЧАЙ и Кофе'",
    'без слова категория' => 'Выручка «Чай и кофе» за октябрь',
]);

it('keeps the quoted brand of a product as it is and matches the whole name', function (string $name, string $style): void {
    $written = match ($style) {
        'родные' => $name,
        'всё в ёлочках' => '«'.$name.'»',
        'всё в прямых' => '"'.$name.'"',
        'всё в апострофах' => "'".$name."'",
        'бренд в прямых' => (string) preg_replace('/«([^»]*)»/u', '"$1"', $name),
        'бренд в апострофах' => (string) preg_replace('/«([^»]*)»/u', "'\$1'", $name),
    };

    $plans = plansThatKeepData('Выручка по товару '.$written.' за октябрь');

    expect(hasFilter($plans, 'product_name', 'eq', $name))->toBeTrue();
})->with(function (): Generator {
    foreach (keepsDataProducts() as $name) {
        foreach (['родные', 'всё в ёлочках', 'всё в прямых', 'всё в апострофах', 'бренд в прямых', 'бренд в апострофах'] as $style) {
            yield "{$name} | {$style}" => [$name, $style];
        }
    }
});

it('selects the named store whatever the quotes are', function (string $store, string $style): void {
    $name = quoteStyles()[$style]($store);

    foreach ([
        "Выручка магазина {$name} за октябрь",
        "Топ-5 товаров по выручке в {$name}",
    ] as $question) {
        $plans = plansThatKeepData($question);

        expect($plans)->not->toBeEmpty()
            ->and(hasFilter($plans, 'warehouse', 'eq', $store))->toBeTrue();
    }
})->with(function (): Generator {
    foreach (keepsDataStores() as $store) {
        foreach (array_keys(quoteStyles()) as $style) {
            yield "{$store} | {$style}" => [$store, $style];
        }
    }
});

it('normalizes the quotes of a question into one kind and leaves apostrophes inside words', function (string $input, string $expected): void {
    expect(plannerThatKeepsData()->withoutNameQuotes($input))->toBe($expected);
})->with([
    'ёлочки категории снимаются' => ['в категории «Чай и кофе» по выручке', 'в категории Чай и кофе по выручке'],
    'прямые категории снимаются' => ['в категории "Чай и кофе" по выручке', 'в категории Чай и кофе по выручке'],
    'апострофы категории снимаются' => ["в категории 'Чай и кофе' по выручке", 'в категории Чай и кофе по выручке'],
    'бренд остаётся в ёлочках' => ['товар Ведро "Мой Дом" премиум', 'товар Ведро «Мой Дом» премиум'],
    'внешняя кавычка снимается' => ['товар "Ведро «Мой Дом» премиум"', 'товар Ведро «Мой Дом» премиум'],
    'внешние ёлочки снимаются' => ['товар «Ведро «Мой Дом» премиум»', 'товар Ведро «Мой Дом» премиум'],
    'незакрытая кавычка отбрасывается' => ['в категории «Чай и кофе по выручке', 'в категории Чай и кофе по выручке'],
    'апостроф внутри слова' => ["бренд Д'Артаньян", "бренд Д'Артаньян"],
    'без кавычек не меняется' => ['Выручка за октябрь', 'Выручка за октябрь'],
    'одинокая закрывающая' => ['выручка» за октябрь', 'выручка за октябрь'],
]);

// 2. Остаток названного склада или РЦ читается из остатков, а не из продаж.

it('reads the stock of a named product from the stock table of the named place', function (string $question, string $warehouse, string $product): void {
    $plans = plansThatKeepData($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_STOCK)
        ->and($plans[0]->arguments['measures'])->toContain('quantity')
        ->and(hasFilter($plans, 'warehouse', 'eq', $warehouse))->toBeTrue()
        ->and(hasFilter($plans, 'product_name', 'eq', $product))->toBeTrue()
        ->and($plans[0]->arguments)->not->toHaveKey('period');
})->with([
    'Q037' => ['Сколько на РЦ Центральный Вина белого полусладкого «Пивоварня Град» 1 л?', 'РЦ Центральный', 'Вино белое полусладкое «Пивоварня Град» 1 л'],
    'Сибирский' => ['Сколько на РЦ Сибирский Вина белого полусладкого «Пивоварня Град» 1 л?', 'РЦ Сибирский', 'Вино белое полусладкое «Пивоварня Град» 1 л'],
    'на Центральном РЦ' => ['Сколько на Центральном РЦ вина белого полусладкого «Пивоварня Град» 1 л', 'РЦ Центральный', 'Вино белое полусладкое «Пивоварня Град» 1 л'],
    'остаток на складе' => ['Остаток Вина белого полусладкого «Пивоварня Град» 1 л на складе РЦ Центральный', 'РЦ Центральный', 'Вино белое полусладкое «Пивоварня Град» 1 л'],
    'остаток с прямыми кавычками' => ['Остаток вина белого полусладкого "Пивоварня Град" 1 л на складе РЦ Центральный', 'РЦ Центральный', 'Вино белое полусладкое «Пивоварня Град» 1 л'],
    'есть ли на РЦ' => ['Есть ли на РЦ Сибирский Ведро «Мой Дом» премиум?', 'РЦ Сибирский', 'Ведро «Мой Дом» премиум'],
    'есть ли, название в кавычках' => ['Есть ли Ведро "Мой Дом" премиум на РЦ Центральный', 'РЦ Центральный', 'Ведро «Мой Дом» премиум'],
    'сколько осталось в магазине' => ['Сколько осталось Молоко «Молочный Дом» 3,2% в магазине Гипермаркет Москва Северный', 'Гипермаркет Москва Северный', 'Молоко «Молочный Дом» 3,2%'],
    'регистр и лишние пробелы' => ['  СКОЛЬКО  на  рц  центральный  Вина белого полусладкого «Пивоварня Град» 1 л  ', 'РЦ Центральный', 'Вино белое полусладкое «Пивоварня Град» 1 л'],
    'остатки на РЦ товара' => ['Остатки на РЦ Центральный Ведро «Мой Дом» премиум', 'РЦ Центральный', 'Ведро «Мой Дом» премиум'],
]);

it('reads the stock of the whole named place by categories when no product is named', function (string $question, string $warehouse): void {
    $plans = plansThatKeepData($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_STOCK)
        ->and($plans[0]->arguments['dimensions'])->toBe(['category'])
        ->and(hasFilter($plans, 'warehouse', 'eq', $warehouse))->toBeTrue();
})->with([
    'остатки на РЦ' => ['Остатки на РЦ Центральный', 'РЦ Центральный'],
    'на складе' => ['Что лежит на складе РЦ Сибирский', 'РЦ Сибирский'],
    'сколько товара' => ['Сколько товара на РЦ Сибирский?', 'РЦ Сибирский'],
    'какой остаток' => ['Какой остаток на РЦ Центральный', 'РЦ Центральный'],
    'прямые кавычки' => ['Остатки на "РЦ Центральный"', 'РЦ Центральный'],
    'ёлочки' => ['Остатки на «РЦ Сибирский»', 'РЦ Сибирский'],
]);

it('does not take a sales question about a place for a stock question', function (string $question): void {
    $plans = plansThatKeepData($question);

    foreach ($plans as $plan) {
        expect($plan->arguments['table'] ?? 'sales')->not->toBe(AnalyticsSchema::TABLE_STOCK);
    }
})->with([
    'выручка магазина' => 'Выручка магазина Гипермаркет Омск Северный за октябрь',
    'сколько продали' => 'Сколько продали молока в магазине Гипермаркет Омск Северный за октябрь',
    'топ товаров' => 'Топ-5 товаров по выручке в Гипермаркет Москва Северный',
    'средний чек' => 'Средний чек в Гипермаркет Москва Северный',
]);

it('does not take "is there an address" for a stock question', function (): void {
    $plans = plansThatKeepData('Есть ли у магазина Гипермаркет Москва Северный адрес');

    foreach ($plans as $plan) {
        expect($plan->arguments['table'] ?? null)->not->toBe(AnalyticsSchema::TABLE_STOCK);
    }
});

it('reads the stock of both distribution centers when asked about the class of places', function (string $question): void {
    $plans = plansThatKeepData($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_STOCK)
        ->and($plans[0]->arguments['dimensions'])->toBe(['warehouse'])
        ->and($plans[0]->arguments['filters'][0]['value'])->toBe(['РЦ Центральный', 'РЦ Сибирский']);
})->with([
    'Q035' => 'Покажи остатки по РЦ',
    'остатки на РЦ' => 'Какие остатки на РЦ?',
    'регистр' => 'ПОКАЖИ ОСТАТКИ ПО РЦ',
]);

it('ranks the warehouses by stock including the distribution centers', function (string $question, string $direction): void {
    $plans = plansThatKeepData($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_STOCK)
        ->and($plans[0]->arguments['dimensions'])->toBe(['warehouse'])
        ->and($plans[0]->arguments['order_direction'])->toBe($direction)
        ->and($plans[0]->arguments)->not->toHaveKey('filters');
})->with([
    'Q038' => ['На каком складе больше всего товара в штуках?', 'desc'],
    'меньше всего' => ['На каком складе меньше всего товара?', 'asc'],
    'остаток' => ['На каком складе больше всего остатков?', 'desc'],
]);

it('keeps the sales ranking of warehouses for a sales question', function (): void {
    $plans = plansThatKeepData('В каком магазине больше всего выручки?');

    foreach ($plans as $plan) {
        expect($plan->arguments['table'] ?? 'sales')->not->toBe(AnalyticsSchema::TABLE_STOCK);
    }
});

// 3. Служебные слова и местоимения никогда не становятся отбором по названию.

/**
 * @return list<string>
 */
function junkNameWords(): array
{
    return ['дня', 'перв', 'первой', 'первый', 'обе', 'оба', 'мой', 'моя', 'мои', 'мне', 'мы', 'нас', 'наш', 'наша', 'каждый', 'весь', 'всего', 'вся', 'все', 'самый', 'второй', 'половине'];
}

it('never turns a service word into a product name filter', function (string $question): void {
    $plans = plansThatKeepData($question);
    $values = array_map('mb_strtolower', filterValuesOf($plans, ['product_name', 'name']));

    foreach ($values as $value) {
        expect(in_array($value, junkNameWords(), true))->toBeFalse("Служебное слово «{$value}» стало отбором: {$question}");
    }

    expect(array_intersect($values, junkNameWords()))->toBe([]);
})->with([
    'Q024' => 'Покажи 3 лучших дня по выручке у Гипермаркет Омск Северный',
    'Q063' => 'Как выросла выручка во второй половине периода по сравнению с первой?',
    'Q071' => 'Средний чек в Гипермаркет Омск Северный выше или ниже, чем в среднем по сети? Дай обе цифры',
    'лучшие дни' => 'Покажи 5 лучших дней по выручке',
    'худший день' => 'Какой худший день по выручке за октябрь',
    'первый месяц' => 'Выручка за первый месяц периода',
    'первая половина' => 'Сравни выручку первой половины октября со второй',
    'обе категории' => 'Сравни выручку категорий Бакалея и Молочные продукты, дай обе цифры',
    'оба магазина' => 'Выручка в обоих магазинах: Гипермаркет Омск Северный и Гипермаркет Москва Северный',
    'мои' => 'Покажи мои любимые категории по выручке',
    'моя' => 'Какая моя выручка за месяц',
    'мне' => 'Покажи мне выручку по категориям',
    'мы' => 'Сколько мы продали за последние 7 дней',
    'нас' => 'Какая у нас выручка за всю историю',
    'наш' => 'Какой наш самый продаваемый товар за октябрь',
    'наши' => 'Топ-5 наших категорий по марже',
    'каждый' => 'Сколько в каждый день недели продаём',
    'каждая' => 'Выручка по каждой категории',
    'всего' => 'Сколько всего продано за месяц',
    'весь' => 'Покажи весь список категорий по выручке',
    'все' => 'Покажи выручку по всем категориям за октябрь',
    'самый' => 'Какой самый продаваемый день недели',
    'второй' => 'Какая выручка во второй декаде октября',
    'первые' => 'Покажи первые 10 категорий по выручке',
    'последний' => 'Какая выручка за последний месяц',
    'в начале' => 'Сколько продали в самом начале периода',
    'цифры' => 'Дай цифры по выручке за октябрь',
    'вместе' => 'Выручка по двум категориям вместе: Бакалея и Бытовая химия',
]);

it('keeps a product name that merely contains a service word when it is named as a whole', function (string $question, string $expected): void {
    $plans = plansThatKeepData($question);

    expect(hasFilter($plans, 'product_name', 'eq', $expected))->toBeTrue();
})->with([
    'Мой Дом' => ['Выручка по товару Ведро «Мой Дом» премиум за октябрь', 'Ведро «Мой Дом» премиум'],
    'Первый Сорт' => ['Выручка по товару Крахмал «Первый Сорт» 5 кг за октябрь', 'Крахмал «Первый Сорт» 5 кг'],
    'Вкус Дня' => ['Выручка по товару Пицца «Вкус Дня» 400 г за октябрь', 'Пицца «Вкус Дня» 400 г'],
    'Мой Дом в прямых' => ['Выручка по товару Ведро "Мой Дом" премиум за октябрь', 'Ведро «Мой Дом» премиум'],
]);

it('keeps the brand words of an unquoted name that stand together in one product name', function (): void {
    $plans = plansThatKeepData('Выручка по товару Ведро мой дом за октябрь');
    $values = array_map('mb_strtolower', filterValuesOf($plans, ['product_name']));

    expect($values)->toContain('мой')->toContain('дом');
});

// 4. Вопросы о самом диалоге идут модели: плана нет, продолжения их не наследуют.

it('gives no plan to a question about the conversation itself', function (string $question): void {
    expect(plansThatKeepData($question))->toBe([])
        ->and(plannerThatKeepsData()->missingEntity($question))->toBeNull();
})->with([
    'исходная' => 'Напомни, о чём был мой самый первый вопрос в этом разговоре?',
    'какой первый' => 'Какой был мой первый вопрос?',
    'что спрашивал' => 'Напомни, что я спрашивал раньше',
    'что я спрашивал' => 'Что я спрашивал в начале разговора?',
    'о чём говорили' => 'О чём мы говорили?',
    'о чём мы с тобой' => 'О чем мы говорили в начале?',
    'повтори ответ' => 'Повтори предыдущий ответ',
    'повтори свой ответ' => 'Повтори свой последний ответ, пожалуйста',
    'что отвечал' => 'Что ты мне отвечал на прошлый вопрос?',
    'в начале разговора' => 'В начале разговора я спрашивал про выручку, напомни цифру',
    'мои вопросы' => 'Покажи мои вопросы в этом диалоге',
    'история' => 'Покажи историю диалога',
    'мой запрос' => 'Какой был мой самый первый запрос?',
    'верхний регистр' => 'НАПОМНИ, О ЧЁМ БЫЛ МОЙ ПЕРВЫЙ ВОПРОС',
    'ё и е' => 'о чем был мой первый вопрос в этом разговоре',
    'с лишними пробелами' => '  Что   я   спрашивал   ранее  ',
    'в этом чате' => 'Что мы обсуждали в этом чате?',
]);

it('does not inherit the question about the conversation into the follow-up', function (): void {
    $meta = 'Напомни, о чём был мой самый первый вопрос в этом разговоре?';

    $plans = plansThatKeepData('Сколько товаров было в той категории, о которой я спрашивал в самом начале?', $meta);

    expect($plans)->toBe([]);

    foreach (plansThatKeepData('а по категориям?', $meta, ['Выручка за октябрь']) as $plan) {
        expect(filterValuesOf([$plan], ['product_name', 'name']))->toBe([]);
    }
});

it('continues the last data question when the previous reply was about the conversation', function (): void {
    $plans = plansThatKeepData('а по категориям?', 'Что я спрашивал раньше?', ['Выручка за октябрь']);

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['dimensions'] ?? [])->toBe(['category'])
        ->and($plans[0]->arguments)->toHaveKeys(['period_start', 'period_end']);
});

it('does not take a data question with a service word for a question about the conversation', function (string $question): void {
    expect(plansThatKeepData($question))->not->toBe([]);
})->with([
    'товар Мой Дом' => 'Выручка по товару Ведро «Мой Дом» премиум за октябрь',
    'первые товары' => 'Покажи первые 10 товаров по выручке за октябрь',
    'топ товаров' => 'Топ-5 товаров по выручке за октябрь',
    'сколько в категории' => 'Сколько товаров в категории Бакалея?',
    'остаток на РЦ' => 'Сколько на РЦ Центральный Ведро «Мой Дом» премиум?',
    'отчёт по вопросам' => 'Выручка по категории Бакалея за последний месяц',
]);
