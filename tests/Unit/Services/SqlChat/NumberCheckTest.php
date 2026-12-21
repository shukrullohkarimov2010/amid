<?php

declare(strict_types=1);

use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\NumberCheck;
use Tests\TestCase;

uses(TestCase::class);

it('verifies the unit, precision and sign against the matching column', function (string $text, bool $valid): void {
    $meanings = [
        'amount' => new ColumnMeaning('amount', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
        'delta' => new ColumnMeaning('delta', 'Изменение', ColumnMeaning::PERCENT, null, null),
        'days' => new ColumnMeaning('days', 'Дней с продажами', ColumnMeaning::COUNT, null, null),
        'weight' => new ColumnMeaning('weight', 'Вес', ColumnMeaning::QUANTITY, null, 'кг'),
        'pieces' => new ColumnMeaning('pieces', 'Количество', ColumnMeaning::QUANTITY, null, 'шт'),
    ];
    $row = ['amount' => 19.90, 'delta' => -19.872, 'days' => 16, 'weight' => 720.125, 'pieces' => 30];
    $result = new SqlResult(array_keys($row), array_fill(0, 5, 'Float64'), [$row], 0.1, false);
    $checked = (new NumberCheck)->check($text, $result, $meanings, 'Продажи за 30 дней', 1, 'ru');
    expect($checked['bad'] === [])->toBe($valid);
})->with([
    ['Снижение на 19,87 %', true],
    ['Выручка выросла на 19,87 %', false],
    ['Изменение −19,87 %', true],
    ['Изменение +19,87 %', false],
    ['Изменение 19,90 %', false],
    ['Выручка 19,87 сомони', false],
    ['Продажи были 30 дней', false],
    ['Продажи были 16 дней', true],
    ['Поступило 30 кг', false],
    ['Поступило 30 шт и 720,125 кг', true],
    ['В выборке 30 магазинов', false],
]);
