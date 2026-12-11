<?php

declare(strict_types=1);

use App\Services\Agent\ShelfStockQuestion;

/**
 * «Магазин 11, на какую сумму есть товары на полках» — вопрос об остатке без слова «остаток».
 *
 * Признак строгий: сумма или количество, речь о том, что лежит сейчас, и никаких слов продаж и движения товара.
 */
test('a question about the money value of what lies on the shelves is recognised', function (string $question, bool $namesAPlace): void {
    expect(ShelfStockQuestion::kind($question, $namesAPlace))->toBe(ShelfStockQuestion::VALUE)
        ->and(ShelfStockQuestion::asksValue($question, $namesAPlace))->toBeTrue();
})->with([
    'the question from the chat' => ['магазин 11 на какую сумму есть товары на полках', true],
    'shelves first' => ['на какую сумму товаров на полках в магазине 11', true],
    'no shelf word, a named store and goods' => ['магазин 11 на какую сумму есть товары', true],
    'in money' => ['на какую сумму товара на полках', false],
    'how many roubles' => ['на сколько рублей товара на полке', false],
    'how much money lies' => ['магазин 11 сколько денег лежит на полках', true],
    'sum of goods in the network' => ['какая сумма товаров в магазинах', false],
    'whole stock costs' => ['сколько стоит весь товар в магазине 11', true],
    'worth of goods on a sum' => ['сколько товара на сумму в магазине 11', true],
    'value of the balance' => ['какая стоимость остатков в магазине 11', true],
    'in the money terms' => ['товаров на витрине в деньгах', false],
    'capital letters' => ['Магазин 11: НА КАКУЮ СУММУ есть товары на полках?', true],
    'total sum of balances' => ['общая сумма остатков в магазине 11', true],
    'sum of the balance' => ['сумма остатка по магазину 11', true],
]);

test('a question about how much goods lies on the shelves is a question about quantity', function (string $question): void {
    expect(ShelfStockQuestion::kind($question, true))->toBe(ShelfStockQuestion::QUANTITY)
        ->and(ShelfStockQuestion::asksValue($question, true))->toBeFalse();
})->with([
    'goods' => ['магазин 11 сколько товаров на полках'],
    'units' => ['сколько единиц товара лежит на полках магазина 11'],
    'positions' => ['сколько позиций на витрине в магазине 11'],
    'most goods' => ['у какого магазина больше всего товара на полках'],
]);

test('a question about what lies on the shelves is a listing', function (string $question): void {
    expect(ShelfStockQuestion::kind($question, true))->toBe(ShelfStockQuestion::LISTING)
        ->and(ShelfStockQuestion::asksValue($question, true))->toBeFalse();
})->with([
    'what is there' => ['что есть на полках в магазине 11'],
    'which goods lie' => ['какой товар лежит на полках магазина 11'],
    'show goods' => ['покажи товары на полках в магазине 11'],
]);

test('questions about sales, purchases and movement of goods are not questions about the shelf', function (string $question): void {
    expect(ShelfStockQuestion::kind($question, true))->toBeNull();
})->with([
    'sold for a sum' => ['на какую сумму продали товаров в магазине 11'],
    'revenue' => ['какая выручка магазина 11 на полках'],
    'purchased' => ['на какую сумму закупили товара в магазине 11'],
    'written off' => ['на какую сумму списали товара с полок магазина 11'],
    'returned' => ['на какую сумму вернули поставщику товара с полок'],
    'moved' => ['на какую сумму переместили товара с полок'],
    'goods sold on shelf' => ['сколько товаров продали на полках магазина 11'],
    'check' => ['на какую сумму товаров в чеке в магазине 11'],
    'dynamics' => ['как менялась сумма товаров на полках'],
]);

test('other questions about stock keep their own branches', function (string $question): void {
    expect(ShelfStockQuestion::kind($question, true))->toBeNull();
})->with([
    'dead stock' => ['на какую сумму залежавшегося товара в магазине 11'],
    'frozen money' => ['на какую сумму заморожены деньги в остатках магазина 11'],
    'shortage' => ['на какую сумму товара не хватает на полках магазина 11'],
    'turnover' => ['как оборачивается товар на полках магазина 11'],
    'frozen goods' => ['сколько замороженных пельменей на полках магазина 11'],
]);

test('questions that merely mention goods or a store are not taken for the shelf', function (string $question, bool $namesAPlace): void {
    expect(ShelfStockQuestion::kind($question, $namesAPlace))->toBeNull();
})->with([
    'price of a named product' => ['сколько стоит молоко в магазине 11', true],
    'size of the catalogue' => ['сколько товаров в каталоге', false],
    'goods with a threshold' => ['какие товары в магазине 11 на сумму больше 1000', true],
    'number of stores' => ['сколько у нас магазинов', false],
    'empty' => ['', false],
]);
