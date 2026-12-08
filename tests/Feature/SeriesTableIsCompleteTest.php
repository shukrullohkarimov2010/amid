<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use ReflectionClass;
use Tests\TestCase;

/**
 * «Таблица выручки по неделям за ноябрь»: инструмент вернул пять недель, модель выписала три и дала итог за все пять.
 * Недостающие точки ряда приложение дописывает само, из результата инструмента.
 */
final class SeriesTableIsCompleteTest extends TestCase
{
    private function trendCall(bool $success = true): ToolCall
    {
        return new ToolCall('1', 'analyze_trend', [], [
            'success' => $success,
            'data' => [
                'measure_label' => 'Выручка',
                'points' => [
                    ['period' => '2026-11-02', 'value' => 20122082.53],
                    ['period' => '2026-11-09', 'value' => 26461519.17],
                    ['period' => '2026-11-16', 'value' => 25508502.96],
                    ['period' => '2026-11-23', 'value' => 25701472.88],
                    ['period' => '2026-11-30', 'value' => 3809707.78],
                ],
                'summary' => ['partial_periods' => ['2026-11-30']],
            ],
        ]);
    }

    private function complete(string $answer, ToolCall $call): string
    {
        $agent = app(AgentService::class);
        $method = (new ReflectionClass($agent))->getMethod('withCompleteSeries');
        $method->setAccessible(true);

        return (string) $method->invoke($agent, $answer, [$call]);
    }

    public function test_a_table_that_lost_weeks_is_followed_by_the_full_series(): void
    {
        $answer = "Итого: 101 603 285,32.\n\n| Неделя | Выручка |\n|---|---:|\n| 02.11.2026 | 20 122 082,53 |\n| 09.11.2026 | 26 461 519,17 |\n| 23.11.2026 | 25 701 472,88 |";

        $result = $this->complete($answer, $this->trendCall());

        $this->assertStringStartsWith($answer, $result);
        $this->assertStringContainsString('Полный ряд (5)', $result);
        $this->assertStringContainsString('| 16.11.2026 | 25 508 502,96 |', $result);
        $this->assertStringContainsString('| 30.11.2026 (неполный) | 3 809 707,78 |', $result);
    }

    public function test_a_complete_table_is_left_alone(): void
    {
        $answer = "| Неделя | Выручка |\n|---|---:|\n| 02.11.2026 | 1 |\n| 09.11.2026 | 2 |\n| 16.11.2026 | 3 |\n| 23.11.2026 | 4 |\n| 30.11.2026 | 5 |";

        $this->assertSame($answer, $this->complete($answer, $this->trendCall()));
    }

    public function test_an_answer_without_a_period_table_is_left_alone(): void
    {
        $text = 'Выручка за ноябрь выросла.';
        $summary = "| Показатель | Значение |\n|---|---:|\n| Лучшая | 26 461 519,17 |";

        $this->assertSame($text, $this->complete($text, $this->trendCall()));
        $this->assertSame($summary, $this->complete($summary, $this->trendCall()));
    }

    public function test_a_failed_call_adds_nothing(): void
    {
        $answer = "| Неделя | Выручка |\n|---|---:|\n| 02.11.2026 | 1 |";

        $this->assertSame($answer, $this->complete($answer, $this->trendCall(false)));
    }
}
