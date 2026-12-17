<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Insights;

use App\Services\Insights\AnalysisBudget;
use App\Services\Insights\BudgetExhaustedException;
use App\Services\Insights\QueryPool;
use Tests\TestCase;

/**
 * Бюджет анализа (запросы, секунды, глубина) и пул запросов (один запрос — один раз, ключ с областью доступа).
 */
final class AnalysisBudgetAndPoolTest extends TestCase
{
    public function test_the_budget_comes_from_the_config_with_a_floor(): void
    {
        config(['semantic-layer.insights.budget' => ['max_queries' => 7, 'max_seconds' => 9, 'max_depth' => 2, 'groups_per_level' => 3, 'min_cumulative_share' => 0.7]]);

        $budget = AnalysisBudget::fromConfig();

        $this->assertSame(7, $budget->maxQueries);
        $this->assertSame(9.0, $budget->maxSeconds);
        $this->assertSame(2, $budget->maxDepth);
        $this->assertSame(3, $budget->groupsPerLevel);

        config(['semantic-layer.insights.budget' => ['max_queries' => 0, 'max_seconds' => 0]]);
        $this->assertSame(1, AnalysisBudget::fromConfig()->maxQueries, 'Нулевой бюджет — не «без бюджета» и не «без запросов».');
    }

    public function test_the_twelve_query_ceiling_is_refused_at_the_thirteenth(): void
    {
        $budget = new AnalysisBudget(maxQueries: 12);

        for ($query = 1; $query <= 12; $query++) {
            $budget->spend();
        }

        $this->assertFalse($budget->canSpend());
        $this->expectException(BudgetExhaustedException::class);

        try {
            $budget->spend();
        } finally {
            $this->assertSame(BudgetExhaustedException::QUERIES, $budget->exhaustedBy());
            $this->assertSame(12, $budget->queries());
        }
    }

    public function test_the_time_ceiling_uses_the_injected_clock(): void
    {
        $now = 100.0;
        $budget = new AnalysisBudget(maxQueries: 12, maxSeconds: 20.0, clock: static function () use (&$now): float {
            return $now;
        });

        $budget->spend();
        $now = 110.0;
        $this->assertTrue($budget->canSpend());
        $now = 120.5;
        $this->assertFalse($budget->canSpend());
        $this->assertSame(BudgetExhaustedException::TIME, $budget->exhaustionReason());
        $this->assertSame(20500, $budget->elapsedMilliseconds());

        $this->expectException(BudgetExhaustedException::class);
        $budget->spend();
    }

    public function test_what_was_not_checked_is_recorded_once_and_marks_the_result_truncated(): void
    {
        $budget = new AnalysisBudget;

        $this->assertFalse($budget->truncated());

        $budget->noteNotChecked('спуск до товаров');
        $budget->noteNotChecked('спуск до товаров');
        $budget->noteNotChecked('раскладка цена-объём');

        $this->assertTrue($budget->truncated());
        $this->assertSame(['спуск до товаров', 'раскладка цена-объём'], $budget->notChecked());
    }

    public function test_groups_to_descend_into_are_the_heaviest_up_to_the_cumulative_share(): void
    {
        $budget = new AnalysisBudget(groupsPerLevel: 5, minCumulativeShare: 0.8);

        $picked = $budget->groupsToDescendInto(['а' => -60.0, 'б' => 25.0, 'в' => -10.0, 'г' => 3.0, 'д' => 2.0]);

        $this->assertSame(['а', 'б'], $picked, '60 и 25 дают 85 % модуля вкладов — дальше раскрывать не нужно.');
        $this->assertSame([], $budget->groupsToDescendInto(['а' => 0.0]));
        $this->assertCount(2, (new AnalysisBudget(groupsPerLevel: 2, minCumulativeShare: 1.0))->groupsToDescendInto(['а' => 1.0, 'б' => 1.0, 'в' => 1.0]), 'Не больше groupsPerLevel.');
    }

    public function test_the_pool_runs_a_computation_once_and_repeats_are_free(): void
    {
        $budget = new AnalysisBudget(maxQueries: 2);
        $pool = new QueryPool($budget, 'all');
        $calls = 0;

        $first = $pool->remember('series', ['a' => 1], function () use (&$calls): array {
            $calls++;

            return [['x' => 1]];
        });
        $again = $pool->remember('series', ['a' => 1], function () use (&$calls): array {
            $calls++;

            return [['x' => 2]];
        });

        $this->assertSame($first, $again);
        $this->assertSame(1, $calls);
        $this->assertSame(1, $budget->queries(), 'Повтор бюджет не списывает.');
        $this->assertSame(1, $pool->executed());
        $this->assertCount(2, $pool->log());
        $this->assertTrue($pool->log()[1]['cached']);
        $this->assertSame('insight-2', $pool->lastId());
    }

    public function test_the_pool_key_includes_the_access_scope_hash(): void
    {
        $budget = new AnalysisBudget(maxQueries: 5);
        $wide = new QueryPool($budget, 'all');
        $narrow = new QueryPool($budget, 'abc123');
        $calls = 0;
        $compute = function () use (&$calls): array {
            $calls++;

            return [['x' => $calls]];
        };

        $wide->remember('series', ['a' => 1], $compute);
        $narrow->remember('series', ['a' => 1], $compute);

        $this->assertSame(2, $calls, 'Результат под одной областью не отдаётся под другой.');
    }

    public function test_a_repeat_is_refused_only_for_new_queries_when_the_budget_is_spent(): void
    {
        $budget = new AnalysisBudget(maxQueries: 1);
        $pool = new QueryPool($budget, 'all');

        $pool->remember('series', ['a' => 1], static fn (): array => [['x' => 1]]);

        $this->assertSame([['x' => 1]], $pool->remember('series', ['a' => 1], static fn (): array => [['x' => 9]]), 'Уже полученное доступно и после исчерпания бюджета.');

        $this->expectException(BudgetExhaustedException::class);
        $pool->remember('series', ['a' => 2], static fn (): array => []);
    }
}
