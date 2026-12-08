<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\CalculatorTool;
use PHPUnit\Framework\TestCase;

/**
 * Поведение калькулятора как инструмента.
 *
 * Проверка происхождения чисел живёт уровнем выше (CalculatorGroundingTest);
 * здесь — то, как инструмент отвечает на неверный вызов. Ошибку читает
 * модель, поэтому она обязана быть исправимой: код invalid_query и текст,
 * называющий причину, а не общий отказ.
 */
class CalculatorToolTest extends TestCase
{
    private CalculatorTool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tool = new CalculatorTool;
    }

    public function test_it_returns_the_result_and_the_inputs_it_used(): void
    {
        $result = $this->tool->execute([
            'expression' => 'revenue / days',
            'values' => ['revenue' => 300000.0, 'days' => 30],
            'purpose' => 'средняя выручка в день',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(10000.0, $result['data']['result']);
        $this->assertSame('средняя выручка в день', $result['data']['purpose']);
        // Входные значения возвращаются вместе с итогом: без них число
        // невозможно перепроверить, а ответ агента обязан быть проверяемым.
        $this->assertSame(['revenue' => 300000.0, 'days' => 30.0], $result['data']['values']);
    }

    public function test_precision_is_honoured_and_capped(): void
    {
        $result = $this->tool->execute([
            'expression' => '10 / 3',
            'precision' => 99,
        ]);

        $this->assertSame(6, $result['data']['precision']);
        $this->assertSame(3.333333, $result['data']['result']);
    }

    /**
     * Полная точность нужна для следующего шага вычисления: цепочка
     * округлённых значений расходится с итогом, который видит пользователь.
     */
    public function test_the_unrounded_result_is_returned_too(): void
    {
        $result = $this->tool->execute(['expression' => '10 / 3']);

        $this->assertSame(3.33, $result['data']['result']);
        $this->assertEqualsWithDelta(3.3333333, $result['data']['result_exact'], 0.0000001);
    }

    public function test_a_missing_expression_is_an_invalid_query(): void
    {
        $result = $this->tool->execute([]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
    }

    /**
     * Строка вместо числа означает, что модель передала свой пересказ,
     * а не значение из результата инструмента.
     */
    public function test_a_non_numeric_value_is_refused(): void
    {
        $result = $this->tool->execute([
            'expression' => 'revenue * 2',
            'values' => ['revenue' => 'примерно миллион'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('не является числом', $result['error']);
    }

    public function test_a_broken_expression_explains_itself_to_the_model(): void
    {
        $result = $this->tool->execute(['expression' => 'revenue * ']);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertNotSame('', $result['error']);
    }

    public function test_the_tool_is_read_only(): void
    {
        $this->assertTrue($this->tool->isReadOnly());
        $this->assertFalse($this->tool->authorized(null));
    }
}
