<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use ReflectionClass;
use Tests\TestCase;

/**
 * Ответ про марки и вкусы всегда говорит, как они определены: полей марки и вкуса в данных нет, и от правила зависит, как читать рейтинг.
 */
final class PropertyRuleNotesTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    private function note(string $answer, array $arguments, bool $found = true): string
    {
        $call = new ToolCall('1', 'analyze_product_attributes', $arguments, ['success' => true, 'data' => ['found' => $found]]);
        $agent = app(AgentService::class);
        $method = (new ReflectionClass($agent))->getMethod('withPropertyRuleNotes');

        return (string) $method->invoke($agent, $answer, [$call]);
    }

    public function test_a_brand_answer_gets_the_rule_the_brand_was_read_by(): void
    {
        $result = $this->note('Лидер — «Добрый».', ['query' => 'сок', 'attributes' => ['brand']]);

        $this->assertStringStartsWith('Лидер — «Добрый».', $result);
        $this->assertStringContainsString('Как определена марка', $result);
        $this->assertStringContainsString('по порядку слов', $result);
    }

    public function test_the_rule_is_not_repeated_when_the_answer_already_has_it(): void
    {
        $answer = "Лидер — «Добрый».\n\n*Как определена марка:* по кавычкам.";

        $this->assertSame($answer, $this->note($answer, ['query' => 'сок', 'attributes' => ['brand']]));
    }

    public function test_a_flavour_answer_gets_the_rule_the_flavour_was_read_by(): void
    {
        $result = $this->note('Лидер — яблоко.', ['query' => 'сок', 'attributes' => ['flavour']]);

        $this->assertStringContainsString('Как определён вкус', $result);
        $this->assertStringContainsString('первому найденному в словаре', $result);
        $this->assertStringNotContainsString('Как определена марка', $result);
    }

    public function test_an_answer_about_other_properties_is_left_alone(): void
    {
        $this->assertSame('Лидер — 1 л.', $this->note('Лидер — 1 л.', ['query' => 'сок', 'attributes' => ['volume']]));
        $this->assertSame('Продаж нет.', $this->note('Продаж нет.', ['query' => 'сок', 'attributes' => ['brand']], found: false));
    }
}
