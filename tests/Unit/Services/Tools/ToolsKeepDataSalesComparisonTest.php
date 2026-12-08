<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\SalesAnalyticsTool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Период вне загруженных данных — это «данных нет», а не ноль.
 *
 * Живой прогон (Q073): «на сколько процентов выручка этой недели выше, чем на прошлой» отвечал «0 %,
 * за обе недели 0», потому что обе недели (16–29 ноября) лежат за последней загруженной датой (15 ноября).
 * Эталон — две последние полные загруженные недели: 2–8 ноября → 9–15 ноября, +2,93 %.
 */
class ToolsKeepDataSalesComparisonTest extends TestCase
{
    /** Выручка по первому дню периода: так фальшивая витрина отдаёт разные числа разным окнам. */
    private const REVENUE_BY_START = [
        '2026-11-09' => 34007117.5,
        '2026-11-02' => 33039487.76,
        '2026-11-01' => 72389443.85,
        '2026-10-01' => 65023758.07,
    ];

    /** @var list<string> */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-03');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function tool(?string $last = '2026-11-15', ?string $first = '2026-09-17', float $comparisonRevenue = -1.0): SalesAnalyticsTool
    {
        $test = $this;

        $warehouse = new class($test, $last, $first, $comparisonRevenue) extends ClickHouseService
        {
            public function __construct(private readonly ToolsKeepDataSalesComparisonTest $test, private readonly ?string $last, private readonly ?string $first, private readonly float $forcedComparisonRevenue) {}

            public function readQuery(string $query): array
            {
                $this->test->record($query);

                if (str_contains($query, 'min(date)')) {
                    return $this->last === null ? [] : [['first_date' => $this->first, 'last_date' => $this->last, 'rows' => 100]];
                }

                if (str_contains($query, 'period_label')) {
                    return $this->test->comparisonRows($query, $this->forcedComparisonRevenue);
                }

                if (str_contains($query, 'GROUP BY name, sku')) {
                    return [['name' => 'Сахар', 'sku' => 'A1', 'revenue' => 100.0, 'quantity' => 5.0]];
                }

                if (str_contains($query, 'sum(revenue) AS total')) {
                    return [['group_key' => '2026-11-15', 'total' => 5504312.96]];
                }

                return [['updated_at' => '2026-11-15 07:50:03']];
            }
        };

        $this->app->instance(ClickHouseService::class, $warehouse);
        $this->app->instance(DataFreshnessProbe::class, new DataFreshnessProbe($warehouse, new AnalyticsSchema));
        $this->app->instance(PeriodResolver::class, new PeriodResolver(new DataFreshnessProbe($warehouse, new AnalyticsSchema)));

        $health = $this->createMock(ClickHouseHealthCheck::class);
        $health->method('isAvailable')->willReturn(true);

        return new SalesAnalyticsTool($health);
    }

    public function record(string $query): void
    {
        $this->seen[] = $query;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function comparisonRows(string $query, float $forcedComparisonRevenue): array
    {
        preg_match_all("/date >= '(\d{4}-\d{2}-\d{2})'/", $query, $starts);
        $current = (float) (self::REVENUE_BY_START[$starts[1][0] ?? ''] ?? 0.0);
        $comparison = $forcedComparisonRevenue >= 0 ? $forcedComparisonRevenue : (float) (self::REVENUE_BY_START[$starts[1][1] ?? ''] ?? 0.0);

        return [
            ['revenue' => $current, 'margin' => $current * 0.26, 'period_label' => 'current'],
            ['revenue' => $comparison, 'margin' => $comparison * 0.26, 'period_label' => 'comparison'],
        ];
    }

    public function test_last_week_against_the_week_before_is_no_data_not_zero(): void
    {
        $result = $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week']);
        $data = $result['data'];

        $this->assertTrue($result['success']);
        $this->assertTrue($data['no_data_for_period']);
        $this->assertSame('2026-11-15', $data['data_last_available_date']);
        $this->assertStringContainsString('прошлая неделя', $data['requested_period']);
        $this->assertStringContainsString('23 по 29 ноября', $data['requested_period']);
    }

    public function test_no_zero_figures_are_left_at_the_top_level_of_the_empty_answer(): void
    {
        $data = $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week'])['data'];

        foreach (['current', 'comparison', 'changes', 'current_period', 'comparison_period'] as $key) {
            $this->assertArrayNotHasKey($key, $data, "Поле {$key} превращает пустоту в ноль.");
        }

        $this->assertFalse($data['requested_periods']['current_period']['covered']);
        $this->assertFalse($data['requested_periods']['comparison_period']['covered']);
    }

    public function test_the_empty_answer_carries_the_guidance_not_to_name_zero(): void
    {
        $data = $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week'])['data'];

        $this->assertStringContainsString('Не называй ноль', $data['answer_guidance']);
        $this->assertStringContainsString('2026-11-15', $data['answer_guidance']);
        $this->assertStringContainsString('latest_loaded_comparison', $data['answer_guidance']);
    }

    public function test_latest_loaded_comparison_is_the_last_two_full_weeks(): void
    {
        $loaded = $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week'])['data']['latest_loaded_comparison'];

        $this->assertSame(['start' => '2026-11-09', 'end' => '2026-11-15'], $loaded['current_period']);
        $this->assertSame(['start' => '2026-11-02', 'end' => '2026-11-08'], $loaded['comparison_period']);
        $this->assertSame(34007117.5, $loaded['current']['revenue']);
        $this->assertSame(33039487.76, $loaded['comparison']['revenue']);
        $this->assertSame(2.93, $loaded['changes']['revenue_pct']);
    }

    public function test_the_loaded_periods_are_named_in_words(): void
    {
        $loaded = $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week'])['data']['latest_loaded_comparison'];

        $this->assertStringContainsString('с 9 по 15 ноября 2026', $loaded['period_labels']['current']);
        $this->assertStringContainsString('с 2 по 8 ноября 2026', $loaded['period_labels']['comparison']);
        $this->assertStringContainsString('полных загруженных недель', $loaded['label']);
    }

    public function test_the_week_is_cut_on_a_sunday_when_data_ends_midweek(): void
    {
        $loaded = $this->tool('2026-11-12')->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week'])['data']['latest_loaded_comparison'];

        $this->assertSame(['start' => '2026-11-02', 'end' => '2026-11-08'], $loaded['current_period']);
        $this->assertSame(['start' => '2026-10-26', 'end' => '2026-11-01'], $loaded['comparison_period']);
    }

    public function test_this_month_against_the_previous_is_compared_on_equal_stretches(): void
    {
        $data = $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'this_month'])['data'];

        $this->assertTrue($data['no_data_for_period']);
        $this->assertSame(['start' => '2026-11-01', 'end' => '2026-11-15'], $data['latest_loaded_comparison']['current_period']);
        $this->assertSame(['start' => '2026-10-01', 'end' => '2026-10-15'], $data['latest_loaded_comparison']['comparison_period']);
        $this->assertStringContainsString('не до конца', $data['latest_loaded_comparison']['period_labels']['current']);
    }

    public function test_a_finished_month_is_compared_with_the_full_month_before(): void
    {
        $data = $this->tool('2026-10-31', '2026-08-01')->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'this_month'])['data'];

        $this->assertSame(['start' => '2026-10-01', 'end' => '2026-10-31'], $data['latest_loaded_comparison']['current_period']);
        $this->assertSame(['start' => '2026-09-01', 'end' => '2026-09-30'], $data['latest_loaded_comparison']['comparison_period']);
    }

    public function test_no_comparison_is_made_up_when_the_data_is_too_short(): void
    {
        $data = $this->tool('2026-11-15', '2026-11-05')->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week'])['data'];

        $this->assertTrue($data['no_data_for_period']);
        $this->assertNull($data['latest_loaded_comparison']);
    }

    public function test_two_loaded_periods_are_compared_as_before(): void
    {
        $result = $this->tool()->execute([
            'metric' => 'comparison',
            'period_start' => '2026-11-09',
            'period_end' => '2026-11-15',
            'compare_start' => '2026-11-02',
            'compare_end' => '2026-11-08',
        ]);
        $data = $result['data'];

        $this->assertArrayNotHasKey('no_data_for_period', $data);
        $this->assertArrayNotHasKey('latest_loaded_comparison', $data);
        $this->assertSame(2.93, $data['changes']['revenue_pct']);
        $this->assertSame(['start' => '2026-11-09', 'end' => '2026-11-15'], $data['current_period']);
        $this->assertSame('2026-11-15', $data['data_last_available_date']);
        $this->assertArrayNotHasKey('period_warning', $data);
    }

    public function test_today_is_taken_at_the_last_loaded_day_and_says_so(): void
    {
        $data = $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'today'])['data'];

        $this->assertArrayNotHasKey('no_data_for_period', $data);
        $this->assertSame(['start' => '2026-11-15', 'end' => '2026-11-15'], $data['current_period']);
        $this->assertSame('сегодня', $data['period_adjustment']['requested']);
        $this->assertSame(18, $data['period_adjustment']['shift_days']);
    }

    public function test_a_comparison_base_before_the_first_loaded_date_is_not_a_zero_percent(): void
    {
        $data = $this->tool()->execute([
            'metric' => 'comparison',
            'period_start' => '2026-11-09',
            'period_end' => '2026-11-15',
            'compare_period' => 'same_period_last_year',
        ])['data'];

        $this->assertTrue($data['no_data_for_period']);
        $this->assertArrayNotHasKey('latest_loaded_comparison', $data);
        $this->assertSame(34007117.5, $data['current_period_only']['revenue']);
        $this->assertSame('2026-09-17', $data['earliest_loaded_date']);
        $this->assertStringContainsString('период сравнения', $data['requested_period']);
    }

    public function test_a_zero_base_inside_the_data_gives_no_percent_instead_of_zero(): void
    {
        $data = $this->tool(comparisonRevenue: 0.0)->execute([
            'metric' => 'comparison',
            'period_start' => '2026-11-09',
            'period_end' => '2026-11-15',
            'compare_start' => '2026-11-02',
            'compare_end' => '2026-11-08',
        ])['data'];

        $this->assertNull($data['changes']['revenue_pct']);
        $this->assertNull($data['changes']['margin_pct']);
        $this->assertArrayHasKey('pct_note', $data['changes']);
        $this->assertNull($data['comparison']['margin_percent']);
    }

    public function test_revenue_for_a_week_beyond_the_data_gives_no_zero_total(): void
    {
        $data = $this->tool()->execute(['metric' => 'revenue', 'period' => 'this_week'])['data'];

        $this->assertTrue($data['no_data_for_period']);
        $this->assertArrayNotHasKey('total', $data);
        $this->assertSame('2026-11-09', $data['latest_loaded_period']['start']);
        $this->assertSame('2026-11-15', $data['latest_loaded_period']['end']);
        $this->assertSame(5504312.96, $data['latest_loaded_period']['data']['total']);
    }

    public function test_top_products_beyond_the_data_is_no_data_with_the_last_loaded_period(): void
    {
        $data = $this->tool()->execute(['metric' => 'top_products', 'period' => 'this_month'])['data'];

        $this->assertTrue($data['no_data_for_period']);
        $this->assertArrayNotHasKey('products', $data);
        $this->assertSame('Сахар', $data['latest_loaded_period']['data']['products'][0]['name']);
        $this->assertSame('2026-11-01', $data['latest_loaded_period']['start']);
    }

    public function test_a_period_before_the_first_loaded_date_is_no_data_without_a_fallback(): void
    {
        $data = $this->tool()->execute(['metric' => 'summary', 'period_start' => '2025-01-01', 'period_end' => '2025-01-31'])['data'];

        $this->assertTrue($data['no_data_for_period']);
        $this->assertSame('2026-09-17', $data['earliest_loaded_date']);
        $this->assertArrayNotHasKey('latest_loaded_period', $data);
        $this->assertStringContainsString('она начинается с 2026-09-17', $data['answer_guidance']);
    }

    public function test_a_period_inside_the_data_is_computed_as_before(): void
    {
        $result = $this->tool()->execute(['metric' => 'revenue', 'period_start' => '2026-11-01', 'period_end' => '2026-11-15']);
        $data = $result['data'];

        $this->assertArrayNotHasKey('no_data_for_period', $data);
        $this->assertSame(5504312.96, $data['total']);
        $this->assertSame('2026-11-15', $data['data_last_available_date']);
    }

    public function test_a_period_hanging_over_the_last_date_is_computed_with_a_warning(): void
    {
        $data = $this->tool()->execute(['metric' => 'revenue', 'period_start' => '2026-11-10', 'period_end' => '2026-11-30'])['data'];

        $this->assertArrayNotHasKey('no_data_for_period', $data);
        $this->assertStringContainsString('загружен не полностью', $data['period_warning']);
        $this->assertStringContainsString('2026-11-15', $data['period_warning']);
    }

    public function test_without_known_bounds_the_tool_counts_as_before(): void
    {
        $data = $this->tool(null)->execute(['metric' => 'revenue', 'period_start' => '2026-12-01', 'period_end' => '2026-12-03'])['data'];

        $this->assertArrayNotHasKey('no_data_for_period', $data);
        $this->assertArrayHasKey('total', $data);
    }

    public function test_the_empty_answer_never_queries_the_empty_period_for_a_comparison(): void
    {
        $this->seen = [];
        $this->tool()->execute(['metric' => 'comparison', 'compare_period' => 'previous_period', 'period' => 'last_week']);

        $comparisons = array_values(array_filter($this->seen, static fn (string $q): bool => str_contains($q, 'period_label')));

        $this->assertCount(1, $comparisons);
        $this->assertStringNotContainsString('2026-11-23', $comparisons[0]);
        $this->assertStringContainsString("date >= '2026-11-09'", $comparisons[0]);
    }
}
