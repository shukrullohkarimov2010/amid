<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Калькулятор не должен стать обходным путём для выдуманных цифр.
 *
 * Инструмент, принимающий числа от модели, — это единственное место, где
 * галлюцинация могла бы вернуться назад под видом результата инструмента:
 * модель называет сумму аргументом, получает её в ответе вычисления, и
 * проверка происхождения такую цифру уже пропускает. Поэтому числа
 * в аргументах сверяются с результатами предыдущих вызовов ДО выполнения.
 *
 * Проверяется приватный executeToolWithGuard: именно он стоит между
 * моделью и инструментом на обоих путях — обычном и стриминговом.
 */
class CalculatorGroundingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, ToolCall>  $previousCalls
     * @return array<string, mixed>
     */
    private function callCalculator(array $arguments, array $previousCalls = [], string $query = 'вопрос'): array
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        $method = new ReflectionMethod(AgentService::class, 'executeToolWithGuard');
        $method->setAccessible(true);

        return $method->invoke(
            app(AgentService::class),
            new ToolCall('call_1', 'calculate', $arguments),
            $user,
            $previousCalls,
            $query,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, ToolCall>
     */
    private function previousResult(array $result): array
    {
        return [new ToolCall('call_0', 'run_pivot_query', ['measures' => ['revenue']], $result)];
    }

    public function test_a_number_from_nowhere_is_refused(): void
    {
        $result = $this->callCalculator([
            'expression' => 'revenue * 2',
            'values' => ['revenue' => 7500000],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('7500000', $result['error']);
    }

    public function test_a_number_returned_by_a_previous_tool_is_accepted(): void
    {
        $result = $this->callCalculator(
            [
                'expression' => 'revenue_july - revenue_june',
                'values' => ['revenue_july' => 7500000.0, 'revenue_june' => 5000000.0],
            ],
            $this->previousResult([
                'success' => true,
                'data' => [
                    'rows' => [
                        ['month' => '2026-07-01', 'revenue' => 7500000.0],
                        ['month' => '2026-06-01', 'revenue' => 5000000.0],
                    ],
                ],
            ]),
        );

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame(2500000.0, $result['data']['result']);
    }

    /**
     * Число из вопроса пользователя — законная величина: «что будет,
     * если продадим на 3 000 000» считается по его же условию.
     */
    public function test_a_number_from_the_users_question_is_accepted(): void
    {
        $result = $this->callCalculator(
            [
                'expression' => 'plan / 12',
                'values' => ['plan' => 3000000],
            ],
            [],
            'сколько это в месяц, если план 3000000 за год',
        );

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame(250000.0, $result['data']['result']);
    }

    /**
     * Константы пересчёта модель вправе писать сама: требовать источник
     * для «12 месяцев» означало бы запретить любое деление.
     */
    public function test_small_constants_do_not_need_a_source(): void
    {
        $result = $this->callCalculator(
            [
                'expression' => 'revenue / 30 * 7',
                'values' => ['revenue' => 300000.0],
            ],
            $this->previousResult([
                'success' => true,
                'data' => ['totals' => ['revenue' => 300000.0]],
            ]),
        );

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame(70000.0, $result['data']['result']);
    }

    /**
     * Округление при пересказе не должно ломать проверку: инструмент
     * вернул 1 234 567.89, модель передала 1 234 568 — это то же число.
     */
    public function test_a_rounded_repetition_of_a_returned_number_is_accepted(): void
    {
        $result = $this->callCalculator(
            [
                'expression' => 'revenue * 2',
                'values' => ['revenue' => 1234568],
            ],
            $this->previousResult([
                'success' => true,
                'data' => ['totals' => ['revenue' => 1234567.89]],
            ]),
        );

        $this->assertTrue($result['success'], $result['error'] ?? '');
    }

    /**
     * Аргументы предыдущих вызовов источником не считаются: иначе выдумку
     * можно было бы «отмыть», подставив её сперва в фильтр другого вызова.
     */
    public function test_a_number_smuggled_through_previous_arguments_is_refused(): void
    {
        $laundered = [new ToolCall(
            'call_0',
            'run_pivot_query',
            ['filters' => [['column' => 'revenue', 'operator' => 'gt', 'value' => 9900000]]],
            ['success' => true, 'data' => ['rows' => []]],
        )];

        $result = $this->callCalculator(
            [
                'expression' => 'revenue * 2',
                'values' => ['revenue' => 9900000],
            ],
            $laundered,
        );

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
    }
}
