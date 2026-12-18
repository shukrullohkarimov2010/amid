<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\AgentService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Кассовая лента чека и двусмысленные числа проходят чистку ответа без искажений.
 *
 * Найдено на ответе «покажи чек»: чистка схлопывала выравнивающие пробелы ленты, «разряды для чтения» превращали штрихкод
 * в названии товара в «4 670 082 521 319», а вес «35,836» — в «35 836» (в тысячу раз больше).
 */
class ReceiptTapeSurvivesCleaningTest extends TestCase
{
    private function invokePrivate(string $method, string $text): string
    {
        $reflection = new ReflectionMethod(AgentService::class, $method);
        $reflection->setAccessible(true);

        return (string) $reflection->invoke(app(AgentService::class), $text);
    }

    public function test_numbers_inside_a_receipt_block_are_not_regrouped(): void
    {
        $tape = "```receipt\n  1. Товар 90г 4670082521319\n  350 ед. × 12,85      4497.49\n```";
        $result = $this->invokePrivate('formatNumbersForReading', $tape."\nИтого 24660.89");

        $this->assertStringContainsString($tape, $result);
        $this->assertStringContainsString('Итого 24'."\u{00A0}".'660,89', $result);
    }

    public function test_one_comma_and_three_digits_stay_as_written(): void
    {
        $result = $this->invokePrivate('formatNumbersForReading', 'Остаток 35,836 кг, всего 1234567 шт.');

        $this->assertStringContainsString('35,836', $result);
        $this->assertStringNotContainsString('35'."\u{00A0}".'836', $result);
        $this->assertStringContainsString('1'."\u{00A0}".'234'."\u{00A0}".'567', $result);
    }

    public function test_spaces_that_align_a_receipt_survive_the_field_name_cleaning(): void
    {
        $tape = "```receipt\n   ИТОГО             24 660,89\n   350 ед. × 12,85     4 497,49\n```";

        $this->assertSame($tape, $this->invokePrivate('stripFieldNames', $tape));
        $this->assertStringContainsString('   ИТОГО             24 660,89', $this->invokePrivate('stripFieldNames', "Текст  с  пробелами\n".$tape));
        $this->assertStringContainsString('Текст с пробелами', $this->invokePrivate('stripFieldNames', "Текст  с  пробелами\n".$tape));
    }
}
