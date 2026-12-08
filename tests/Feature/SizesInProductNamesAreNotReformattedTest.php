<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Agent\AgentService;
use ReflectionClass;
use Tests\TestCase;

/**
 * «Гель для стирки Persil 2,145л» выходил в ответе как «Persil 2 145,000л»: число с тремя знаками после запятой
 * читалось как тысячи с разделителем, и объём в названии товара менялся в тысячу раз.
 */
final class SizesInProductNamesAreNotReformattedTest extends TestCase
{
    private function format(string $text): string
    {
        $agent = app(AgentService::class);
        $method = (new ReflectionClass($agent))->getMethod('formatNumbersForReading');
        $method->setAccessible(true);

        return (string) $method->invoke($agent, $text);
    }

    public function test_a_size_glued_to_its_unit_stays_as_written(): void
    {
        $text = 'Гель для стирки Persil 2,145л, Absolut 2,75л, порошок Tide 9кг и молоко 500мл.';

        $this->assertSame($text, $this->format($text));
    }

    public function test_money_next_to_such_a_name_is_still_formatted(): void
    {
        $result = $this->format('Гель Persil 2,145л принёс 13861683.8 RUB.');

        $this->assertStringContainsString('Persil 2,145л', $result);
        $this->assertStringContainsString("13\u{00A0}861\u{00A0}683,8", $result);
    }
}
