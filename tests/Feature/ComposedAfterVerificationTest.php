<?php

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Verification\AnswerExtractor;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Испорченный расчёт и ответ по памяти — разные исходы.
 *
 * Ответ, где половина чисел из витрины, а одно дописано моделью, — это
 * испорченный расчёт: считать успели, испортили пересказ. Вместо него
 * верно поставить готовую фразу инструмента. Живой вопрос «какой день
 * недели самый прибыльный» терялся именно так в двух прогонах из трёх:
 * суббота названа верно, а следом дописано «что на 489 799,77 ₽ больше,
 * чем у вторника» — числа, которого нет нигде, при настоящей разнице
 * 6 880 247,49. Ответом приходило «У меня нет данных» при полных данных.
 *
 * Ответ, где из витрины не взято ни одного числа, — это ответ по памяти,
 * и подменять его нельзя: спросивший обязан увидеть, что ответа нет.
 * Иначе выдуманный совет о закупке молча превратится в сводку продаж.
 */
class ComposedAfterVerificationTest extends TestCase
{
    /**
     * @param  array<int, mixed>  $toolCalls
     */
    private function mostlyGrounded(string $content, array $toolCalls): bool
    {
        $method = new ReflectionMethod(AgentService::class, 'mostlyGrounded');
        $method->setAccessible(true);

        return $method->invoke(app(AgentService::class), $content, $toolCalls, 'какой день недели самый прибыльный');
    }

    /**
     * @return array<int, mixed>
     */
    private function callWithNumbers(): array
    {
        return [new ToolCall('call_1', 'run_pivot_query', [], [
            'success' => true,
            'data' => [
                'rows' => [
                    ['weekday' => 'Суббота', 'margin' => 15126331.05],
                    ['weekday' => 'Вторник', 'margin' => 8246083.56],
                ],
                'totals' => ['margin' => 75459400.66],
            ],
        ])];
    }

    public function test_one_invented_number_among_sourced_ones_is_a_spoiled_retelling(): void
    {
        $answer = 'Суббота с маржой 15 126 331,05 ₽, что на 489 799,77 ₽ больше, '
            .'чем у Вторника — 8 246 083,56 ₽.';

        $this->assertTrue($this->mostlyGrounded($answer, $this->callWithNumbers()));
    }

    public function test_an_answer_with_no_sourced_number_is_memory(): void
    {
        $answer = 'Рекомендую закупить 500 упаковок лимонада: спрос растёт на 15% в год.';

        $this->assertFalse($this->mostlyGrounded($answer, $this->callWithNumbers()));
    }

    /**
     * Текст без чисел подменять нечем и незачем.
     */
    public function test_an_answer_without_numbers_is_not_composed(): void
    {
        $this->assertFalse($this->mostlyGrounded('Данных недостаточно.', $this->callWithNumbers()));
    }

    /**
     * Извлечение чисел из ответа — то же самое, которым пользуется рубеж.
     */
    public function test_the_numbers_are_read_the_same_way_as_by_the_guard(): void
    {
        $numbers = (new AnswerExtractor)->extractNumbers('Суббота: 15 126 331,05 ₽ против 8 246 083,56 ₽.');

        $this->assertContains(15126331.05, array_values($numbers));
        $this->assertContains(8246083.56, array_values($numbers));
    }
}
