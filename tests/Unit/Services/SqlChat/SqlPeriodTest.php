<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\SqlPeriod;
use App\Services\SqlChat\SqlPlan;
use PHPUnit\Framework\TestCase;

/**
 * Период, названный моделью, обязан совпадать с датами в её запросе.
 */
final class SqlPeriodTest extends TestCase
{
    private function plan(string $sql, ?array $period): SqlPlan
    {
        return new SqlPlan('Что-то считаем.', $sql, $period, [], [], [], null, null);
    }

    public function test_dates_are_found_in_quotes_only_sorted_and_unique(): void
    {
        $sql = "SELECT 1 FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND x = '2026-11-01' AND y = 2026-13-40 AND z = '2026-13-40'";

        $this->assertSame(['2026-11-01', '2026-12-01'], SqlPeriod::datesIn($sql));
    }

    public function test_a_matching_period_passes_with_an_exclusive_or_inclusive_end(): void
    {
        $november = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null];

        $this->assertNull(SqlPeriod::mismatch($this->plan("SELECT 1 WHERE date >= '2026-11-01' AND date < '2026-12-01'", $november), null));
        $this->assertNull(SqlPeriod::mismatch($this->plan("SELECT 1 WHERE date BETWEEN '2026-11-01' AND '2026-11-30'", $november), null));
    }

    public function test_two_compared_windows_pass_as_their_union(): void
    {
        $union = ['start' => '2026-10-01', 'end' => '2026-11-30', 'named' => null];
        $sql = "SELECT 1 WHERE (date >= '2026-10-01' AND date < '2026-11-01') OR (date >= '2026-11-01' AND date < '2026-12-01')";

        $this->assertNull(SqlPeriod::mismatch($this->plan($sql, $union), null));
    }

    public function test_the_last_day_cannot_be_lost_or_counted_twice(): void
    {
        $period = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null];
        foreach (["< '2026-11-30'", "<= '2026-12-01'"] as $end) {
            $plan = $this->plan("SELECT 1 WHERE date >= '2026-11-01' AND date {$end}", $period);
            $this->assertNotNull(SqlPeriod::mismatch($plan, null));
        }
    }

    public function test_the_model_naming_november_but_writing_october_is_caught(): void
    {
        $mismatch = SqlPeriod::mismatch($this->plan("SELECT 1 WHERE date >= '2026-10-01' AND date < '2026-11-01'", ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null]), null);

        $this->assertNotNull($mismatch);
        $this->assertFalse($mismatch['hard']);
        $this->assertStringContainsString('2026-10-01', $mismatch['message']);
    }

    public function test_a_period_without_dates_in_the_query_and_dates_without_a_period_are_both_caught(): void
    {
        $this->assertNotNull(SqlPeriod::mismatch($this->plan('SELECT sum(revenue) FROM sales', ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null]), null));
        $this->assertNotNull(SqlPeriod::mismatch($this->plan("SELECT 1 WHERE date >= '2026-11-01'", null), null));
        $this->assertNull(SqlPeriod::mismatch($this->plan('SELECT sum(quantity) FROM stock', null), null));
    }

    public function test_the_period_chosen_on_the_panel_is_binding_and_cannot_be_softened(): void
    {
        $override = ['start' => '2026-11-27', 'end' => '2026-12-03'];
        $wrong = SqlPeriod::mismatch($this->plan("SELECT 1 WHERE date >= '2026-11-01' AND date < '2026-12-01'", ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null]), $override);
        $right = SqlPeriod::mismatch($this->plan("SELECT 1 WHERE date >= '2026-11-27' AND date < '2026-12-04'", ['start' => '2026-11-27', 'end' => '2026-12-03', 'named' => null]), $override);

        $this->assertTrue($wrong['hard']);
        $this->assertNull($right);
    }

    public function test_the_derived_period_follows_the_dates_of_the_query(): void
    {
        $this->assertSame(
            ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null],
            SqlPeriod::derivedFrom("SELECT 1 WHERE date >= '2026-11-01' AND date < '2026-12-01'"),
        );
        $this->assertNull(SqlPeriod::derivedFrom('SELECT 1'));
    }
}
