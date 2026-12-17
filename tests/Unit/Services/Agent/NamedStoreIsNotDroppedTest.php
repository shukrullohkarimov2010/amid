<?php

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\QueryMeaningGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Названный магазин не пропадает молча: нет отбора по магазину — нет и уверенного ответа.
 *
 * Название магазина, которого поиск не узнал («Ф1 Исфара2»), исчезало из запроса, и вопрос о магазине отвечался итогом по
 * всей сети. Проверка идёт по выполненному запросу, а не по тому, нашёл ли магазин поиск, поэтому ловит любое потерянное название.
 */
class NamedStoreIsNotDroppedTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    private function pivotCall(array $arguments): ToolCall
    {
        return new ToolCall('1', 'run_pivot_query', $arguments + ['measures' => ['revenue'], 'dimensions' => []], [
            'success' => true,
            'data' => ['table' => 'sales', 'measures' => ['revenue' => ['label' => 'Выручка']], 'dimensions' => [], 'rows' => [['revenue' => 100.0]]],
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function questions(): array
    {
        return [
            'название без кавычек потеряно' => ['выручка категории «Мука» в магазине Ф1 Исфара2 за октябрь', true],
            'название с цифрой потеряно' => ['сколько продал магазин Амид-18 за ноябрь', true],
            'магазин сети в целом' => ['выручка магазинов сети за ноябрь', false],
            'без названия магазина' => ['выручка за ноябрь', false],
            'слово магазин с предлогом' => ['лучший магазин по выручке за ноябрь', false],
        ];
    }

    #[DataProvider('questions')]
    public function test_a_named_store_without_a_store_filter_asks_for_clarification(string $question, bool $asks): void
    {
        $call = $this->pivotCall(['filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Мука']]]);

        $this->assertSame($asks, (new QueryMeaningGuard)->clarification($question, [$call]) !== null);
    }

    public function test_a_store_filter_in_the_query_is_enough(): void
    {
        $call = $this->pivotCall(['filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид-20 (Ф1 Исфара2)']]]);

        $this->assertNull((new QueryMeaningGuard)->clarification('выручка в магазине Ф1 Исфара2 за октябрь', [$call]));
    }

    public function test_a_named_month_must_be_the_window_of_the_query(): void
    {
        $november = [['column' => 'category', 'operator' => 'eq', 'value' => 'Мука']];
        $wrong = $this->pivotCall(['filters' => $november, 'period_start' => '2026-09-01', 'period_end' => '2026-11-30']);
        $right = $this->pivotCall(['filters' => $november, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        $withPeriod = static fn (ToolCall $call, string $start, string $end): ToolCall => new ToolCall($call->id, $call->name, $call->arguments, [
            'success' => true,
            'data' => $call->result['data'] + ['period' => ['start' => $start, 'end' => $end]],
        ]);

        $guard = new QueryMeaningGuard;

        $this->assertNotNull($guard->clarification('выручка категории «Мука» за ноябрь', [$withPeriod($wrong, '2026-09-01', '2026-11-30')]));
        $this->assertNull($guard->clarification('выручка категории «Мука» за ноябрь', [$withPeriod($right, '2026-11-01', '2026-11-30')]));
        $this->assertNull($guard->clarification('выручка категории «Мука» за последние 90 дней', [$withPeriod($wrong, '2026-09-01', '2026-11-30')]), 'названа длина окна, а не месяц');
    }
}
