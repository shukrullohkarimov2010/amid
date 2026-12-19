<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\DerivedArithmetic;
use App\Support\SafeCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Изменение показателя между двумя окнами досчитывает приложение, а не модель.
 *
 * Продолжение «а в октябре и на сколько процентов он изменился» даёт два результата — по окну на каждый. Разницу между
 * ними в результатах нет, а модели считать запрещено: без досчёта ответ называл бы два числа и молчал о проценте.
 * Окно, которое раньше во времени, — база, как бы ни был построен вопрос.
 */
class TwoWindowChangeTest extends TestCase
{
    private DerivedArithmetic $arithmetic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arithmetic = new DerivedArithmetic;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function window(string $start, string $end, float $value, string $measure = 'average_check', array $overrides = []): ToolCall
    {
        return new ToolCall(
            id: 'w'.$start,
            name: 'run_pivot_query',
            arguments: [],
            result: [
                'success' => true,
                'data' => array_merge([
                    'table' => 'sales',
                    'dimensions' => [],
                    'measures' => [$measure => ['label' => $measure === 'average_check' ? 'Средний чек' : 'Выручка', 'unit' => 'RUB']],
                    'totals' => [$measure => $value],
                    'period' => ['start' => $start, 'end' => $end, 'label' => 'x'],
                ], $overrides),
            ],
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function percentQuestions(): array
    {
        return [
            'на сколько процентов он изменился' => ['а в октябре и на сколько процентов он изменился?'],
            'насколько в процентах вырос' => ['и насколько в процентах он вырос'],
            'какой процент изменения' => ['а на сколько процентов изменился показатель'],
        ];
    }

    #[DataProvider('percentQuestions')]
    public function test_the_percent_runs_from_the_earlier_window_to_the_later_one(string $question): void
    {
        // Окно «о котором речь» стоит первым в вызовах, но база — ранний октябрь, а не порядок вызовов.
        foreach ([[$this->window('2026-10-01', '2026-10-31', 97.31), $this->window('2026-11-01', '2026-11-30', 102.11)],
            [$this->window('2026-11-01', '2026-11-30', 102.11), $this->window('2026-10-01', '2026-10-31', 97.31)]] as $calls) {
            $arguments = $this->arithmetic->forQuestion($question, $calls);

            $this->assertNotNull($arguments, $question);
            $this->assertSame('(b - a) / a * 100', $arguments['expression']);
            $this->assertSame(['a' => 97.31, 'b' => 102.11], $arguments['values']);
            $this->assertStringContainsString('01.10.2026–31.10.2026', $arguments['purpose']);
            $this->assertStringContainsString('01.11.2026–30.11.2026', $arguments['purpose']);

            $this->assertEqualsWithDelta(4.93, (new SafeCalculator)->evaluate($arguments['expression'], $arguments['values']), 0.01);
        }
    }

    public function test_without_a_word_about_percent_the_difference_is_in_units_of_the_measure(): void
    {
        $arguments = $this->arithmetic->forQuestion('а на сколько он изменился?', [$this->window('2026-10-01', '2026-10-31', 97.31), $this->window('2026-11-01', '2026-11-30', 102.11)]);

        $this->assertSame('b - a', $arguments['expression']);
    }

    public function test_it_stays_out_of_the_way_when_the_results_are_not_two_windows_of_one_measure(): void
    {
        $october = $this->window('2026-10-01', '2026-10-31', 97.31);

        // одно окно
        $this->assertNull($this->arithmetic->forQuestion('а на сколько он изменился?', [$october]));
        // два разных показателя
        $this->assertNull($this->arithmetic->forQuestion('а на сколько он изменился?', [$october, $this->window('2026-11-01', '2026-11-30', 5.0, 'revenue')]));
        // одно и то же окно дважды
        $this->assertNull($this->arithmetic->forQuestion('а на сколько он изменился?', [$october, $this->window('2026-10-01', '2026-10-31', 97.31)]));
        // результат с разрезом — не итог окна
        $this->assertNull($this->arithmetic->forQuestion('а на сколько он изменился?', [$october, $this->window('2026-11-01', '2026-11-30', 1.0, 'average_check', ['dimensions' => ['warehouse']])]));
        // вопрос не о разнице
        $this->assertNull($this->arithmetic->forQuestion('покажи за октябрь и ноябрь', [$october, $this->window('2026-11-01', '2026-11-30', 102.11)]));
    }

    public function test_a_zero_base_gives_no_percent(): void
    {
        $this->assertNull($this->arithmetic->forQuestion('на сколько процентов он изменился', [$this->window('2026-10-01', '2026-10-31', 0.0), $this->window('2026-11-01', '2026-11-30', 10.0)]));
    }
}
