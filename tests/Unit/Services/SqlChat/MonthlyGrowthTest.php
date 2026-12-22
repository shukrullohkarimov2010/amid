<?php

declare(strict_types=1);

use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\MonthlyGrowth;
use App\Services\SqlChat\TopicCheck;
use Tests\TestCase;

uses(TestCase::class);

$months = ['month' => new ColumnMeaning('month', 'Месяц', ColumnMeaning::DATE, null, null), 'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null)];
$series = new SqlResult(['month', 'revenue'], [], [
    ['month' => '2026-09-01', 'revenue' => 4954453.22],
    ['month' => '2026-10-01', 'revenue' => 5356529.82],
    ['month' => '2026-11-01', 'revenue' => 6174604.61],
], 0.1, false);

it('counts the percentages a growth question needs', function () use ($months, $series): void {
    $line = MonthlyGrowth::line('какой рост категории фров за три месяца', $series, $months, '2026-09-01', '2026-11-30', 'ru');

    expect($line)->toBe('Изменение к предыдущему месяцу: октябрь — +8,1%, ноябрь — +15,3%. За весь отрезок (сентябрь → ноябрь): +24,6%.');
});

it('counts the growth of the measure that was asked and names it', function () use ($months): void {
    $meanings = $months + ['quantity' => new ColumnMeaning('quantity', 'Продано, кг', ColumnMeaning::QUANTITY, null, 'кг')];
    $result = new SqlResult(['month', 'revenue', 'quantity'], [], [
        ['month' => '2026-10-01', 'revenue' => 100.0, 'quantity' => 400.0],
        ['month' => '2026-11-01', 'revenue' => 130.0, 'quantity' => 300.0],
    ], 0.1, false);
    $line = static fn (string $question): ?string => MonthlyGrowth::line($question, $result, $meanings, '2026-10-01', '2026-11-30', 'ru');

    expect($line('как изменились продажи бананов в кг'))->toBe('Изменение «Продано, кг» к предыдущему месяцу: ноябрь — −25,0%.')
        ->and($line('какой рост выручки'))->toBe('Изменение «Выручка» к предыдущему месяцу: ноябрь — +30,0%.');
});

it('does not compare an unfinished month with a full one', function () use ($months, $series): void {
    expect(MonthlyGrowth::line('динамика выручки по месяцам', $series, $months, '2026-09-01', '2026-11-21', 'ru'))
        ->toContain('октябрь — +8,1%')->not->toContain('ноябрь');
});

it('adds nothing when growth is not asked or the table is not a monthly series', function () use ($months, $series): void {
    $ranked = ['store' => new ColumnMeaning('store', 'Магазин', ColumnMeaning::LABEL, null, null)] + $months;

    expect(MonthlyGrowth::line('выручка за три месяца', $series, $months, '2026-09-01', '2026-11-30', 'ru'))->toBeNull()
        ->and(MonthlyGrowth::line('рост по магазинам', $series, $ranked, '2026-09-01', '2026-11-30', 'ru'))->toBeNull();
});

it('drops a claim about the biggest percent when the list was cut by another measure', function (): void {
    $meanings = [
        'category' => new ColumnMeaning('category', 'Категория', ColumnMeaning::LABEL, null, null),
        'change' => new ColumnMeaning('change', 'Изменение', ColumnMeaning::MONEY, 'сомони', null),
        'percent' => new ColumnMeaning('percent', 'Изменение, %', ColumnMeaning::PERCENT, null, null),
    ];
    $result = new SqlResult(array_keys($meanings), [], [
        ['category' => 'Колы', 'change' => -900, 'percent' => -13],
        ['category' => 'Мясо', 'change' => -500, 'percent' => -3],
        ['category' => 'Яйца сюрприз', 'change' => -100, 'percent' => -62],
    ], 0.1, false);
    $text = "Сильнее всего по сумме упали Колы (-13%).\n\nВ процентах крупнее всех снижение у «Яйца сюрприз» (-62%).\n\nЧто можно сделать:\n- Проверить «Яйца сюрприз», где падение в процентах самое большое.";

    expect(TopicCheck::withoutOutsideExtremes($text, $result, $meanings))->toBe('Сильнее всего по сумме упали Колы (-13%).')
        ->and(TopicCheck::withoutOutsideExtremes('Из этих категорий в процентах сильнее всего упали яйца.', $result, $meanings))->toContain('яйца');
});
