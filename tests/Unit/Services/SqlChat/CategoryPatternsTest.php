<?php

declare(strict_types=1);

use App\Services\Agent\ProductGroups;
use App\Services\SqlChat\CategoryPatterns;

it('finds name patterns on categories and tells a glued group from a single word', function (string $condition, bool $homeMade): void {
    $patterns = CategoryPatterns::in('SELECT sum(revenue) FROM sales AS s WHERE '.$condition);

    expect($patterns)->not->toBeEmpty()
        ->and(CategoryPatterns::isHomeMadeGroup($patterns))->toBe($homeMade)
        ->and(CategoryPatterns::probe($patterns, ['start' => '2026-09-01', 'end' => '2026-11-30'], 31))->toStartWith('SELECT category, sum(revenue)')->not->toContain('s.category');
})->with([
    'roots in one regex' => ["match(lowerUTF8(s.category), '(фрукт|овощ|зелень)') AND NOT match(lowerUTF8(s.category), 'конс|замор')", true],
    'two likes' => ["lowerUTF8(category) LIKE '%фрукт%' OR lowerUTF8(category) LIKE '%овощ%'", true],
    'multi search' => ["multiSearchAny(lowerUTF8(category), ['фрукт', 'овощ'])", true],
    'one word' => ["category ILIKE '%колбас%' AND category NOT ILIKE '%СП%'", false],
    'position' => ["position(lowerUTF8(category), 'чай') > 0", false],
]);

it('leaves exact category lists and product name filters alone', function (): void {
    $patterns = CategoryPatterns::in("SELECT 1 FROM sales WHERE category IN ('Банан') AND match(lowerUTF8(product_name), 'банан|киви')");

    expect($patterns)->toBe([])->and(CategoryPatterns::probe($patterns, null, 31))->toBeNull();
});

it('gives the whole produce department for the trade word', function (string $question): void {
    $groups = ProductGroups::namedIn($question);

    expect(array_column($groups, 'key'))->toBe(['produce'])
        ->and($groups[0]['categories'])->toContain('Банан', 'помидор', 'картофель', 'Зелень.', 'Грибы')
        ->not->toContain('Ягодно-фруктовые газированные')
        ->and(ProductGroups::kindOf($groups[0]['categories']))->toBe('produce');
})->with(['плодоовощная продукция за ноябрь', 'выручка по овощам-фруктам']);

it('reads the house word of this chain as fruit only', function (): void {
    $groups = ProductGroups::namedIn('какой рост категории фров за три месяца');

    expect(array_column($groups, 'key'))->toBe(['fruits'])
        ->and($groups[0]['categories'])->toContain('Банан', 'Виноград', 'Клубника')
        ->not->toContain('помидор', 'картофель', 'Ягодно-фруктовые газированные')
        ->and(ProductGroups::houseWords('продажи ФРОВ за ноябрь'))->toContain('фрукты')
        ->and(ProductGroups::houseWords('продажи фруктов за ноябрь'))->toBeNull();
});
