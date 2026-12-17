<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\Analytics\PivotSpec;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\CategoryScope;
use App\Services\Tools\ChangeExplanationTool;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\TrendAnalysisTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PDO;
use Tests\TestCase;

/**
 * «Сколько магазинов продали меньше 10 млн» и «какая доля сети приходится на Москву» считает запрос к витрине, а не
 * модель по показанным строкам: на прогоне 50 вопросов обе модели называли 5 магазинов при шести подошедших.
 */
final class ThresholdFactsInPivotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function compile(array $arguments): string
    {
        $schema = new AnalyticsSchema;

        return (new QueryCompiler($schema))->compile(PivotSpec::fromArray($arguments, $schema, new PeriodResolver));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function compileCount(array $arguments, bool $withThreshold = true): string
    {
        $schema = new AnalyticsSchema;

        return (new QueryCompiler($schema))->compileCount(PivotSpec::fromArray($arguments, $schema, new PeriodResolver), $withThreshold);
    }

    /**
     * @param  callable(string): ?list<array<string, mixed>>  $answer  тело запроса → строки ответа или null
     */
    private function fakeClickHouse(callable $answer): void
    {
        Http::fake(function (Request $request) use ($answer) {
            $body = $request->body();

            $rows = match (true) {
                str_contains($body, 'min(date) AS first_date') => [['first_date' => '2025-01-01', 'last_date' => '2026-09-28', 'rows' => 1000]],
                str_contains($body, 'max(updated_at) AS updated_at') => [['updated_at' => '2026-09-28 03:00:00']],
                default => $answer($body) ?? [],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }

    public function test_inclusive_bounds_are_having_conditions_with_the_bound_included(): void
    {
        $sql = $this->compile([
            'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'materiality' => [['measure' => 'revenue', 'at_least' => 8_000_000, 'at_most' => 10_000_000]],
        ]);

        $this->assertStringContainsString('HAVING sum(revenue) >= 8000000 AND sum(revenue) <= 10000000', $sql);
    }

    public function test_above_average_of_an_additive_measure_is_compared_with_the_mean_of_the_groups(): void
    {
        $sql = $this->compile([
            'measures' => ['revenue'], 'dimensions' => ['date'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'materiality' => [['measure' => 'revenue', 'above_average' => true]],
        ]);

        $this->assertStringContainsString('HAVING sum(revenue) > (SELECT avg(v) FROM (SELECT sum(revenue) AS v FROM', $sql);
        $this->assertStringContainsString('GROUP BY date)', $sql);
    }

    public function test_above_average_of_a_ratio_is_compared_with_the_value_of_the_whole_selection(): void
    {
        $sql = $this->compile([
            'measures' => ['average_check'], 'dimensions' => ['warehouse'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'materiality' => [['measure' => 'average_check', 'above_average' => true]],
        ]);

        $this->assertStringNotContainsString('avg(v)', $sql);
        $this->assertMatchesRegularExpression('/HAVING .* > \(SELECT .* FROM analytics\.sales WHERE .*\)$/s', preg_replace('/ ORDER BY.*$/s', '', $sql));
    }

    public function test_the_unit_price_filter_divides_the_row_revenue_by_its_quantity(): void
    {
        $sql = $this->compile([
            'measures' => ['revenue'], 'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
            'filters' => [['column' => 'unit_price', 'operator' => 'gt', 'value' => 1000]],
        ]);

        $this->assertStringContainsString('(revenue / nullIf(quantity, 0) > 1000)', $sql);
    }

    public function test_the_check_total_filter_sums_the_whole_document_in_the_same_period(): void
    {
        $sql = $this->compile([
            'measures' => ['orders_count'], 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'filters' => [['column' => 'check_total', 'operator' => 'gt', 'value' => 1000]],
        ]);

        $this->assertStringContainsString(
            "(document_id IN (SELECT document_id FROM analytics.sales WHERE date >= '2026-10-01' AND date <= '2026-10-31' GROUP BY document_id HAVING round(sum(revenue), 2) > 1000))",
            $sql,
        );
    }

    public function test_the_check_count_compares_receipt_totals_in_the_selected_store_day_and_category_scope(): void
    {
        config(['services.clickhouse.database' => 'analytics']);

        $database = new PDO('sqlite::memory:');
        $database->exec("ATTACH DATABASE ':memory:' AS analytics");
        $database->exec('CREATE TABLE analytics.sales (date TEXT, warehouse TEXT, category TEXT, document_id TEXT, revenue REAL)');
        $insert = $database->prepare('INSERT INTO analytics.sales VALUES (?, ?, ?, ?, ?)');

        foreach ([
            ['2026-12-03', 'Амид-4', 'Напитки', 'above', 650],
            ['2026-12-03', 'Амид-4', 'Напитки', 'above', 600],
            ['2026-12-03', 'Амид-4', 'Напитки', 'at-limit', 500],
            ['2026-12-03', 'Амид-4', 'Напитки', 'at-limit', 700],
            ['2026-12-03', 'Амид-4', 'Напитки', 'other-store', 600],
            ['2026-12-03', 'Амид-18', 'Напитки', 'other-store', 900],
            ['2026-12-03', 'Амид-4', 'Напитки', 'other-day', 800],
            ['2026-12-04', 'Амид-4', 'Напитки', 'other-day', 800],
            ['2026-12-03', 'Амид-4', 'Напитки', 'other-category', 500],
            ['2026-12-03', 'Амид-4', 'Сладости', 'other-category', 900],
        ] as $sale) {
            $insert->execute($sale);
        }

        $arguments = [
            'measures' => ['orders_count'], 'period_start' => '2026-12-03', 'period_end' => '2026-12-03',
            'filters' => [
                ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Амид-4'],
                ['column' => 'check_total', 'operator' => 'gt', 'value' => 1200],
            ],
        ];

        $sql = CategoryScope::run(['Напитки'], function () use ($arguments): string {
            $sql = $this->compile($arguments);
            CategoryScope::assertScoped($sql);

            return $sql;
        });

        $count = $database->query(str_replace('uniqExact(document_id)', 'count(DISTINCT document_id)', $sql))->fetchColumn();
        $this->assertSame(1, $count);

        $unrestrictedSql = $this->compile($arguments);
        $unrestrictedCount = $database->query(str_replace('uniqExact(document_id)', 'count(DISTINCT document_id)', $unrestrictedSql))->fetchColumn();
        $this->assertSame(2, $unrestrictedCount);
    }

    public function test_the_weekend_filter_is_saturday_and_sunday(): void
    {
        $sql = $this->compile([
            'measures' => ['orders_count'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'filters' => [['column' => 'is_weekend', 'operator' => 'eq', 'value' => 1]],
        ]);

        $this->assertStringContainsString('(toDayOfWeek(date) IN (6, 7))', $sql);
    }

    public function test_the_count_query_counts_every_group_not_the_shown_ones(): void
    {
        $arguments = [
            'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'limit' => 5, 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'materiality' => [['measure' => 'revenue', 'max_value' => 10_000_000]],
        ];

        $with = $this->compileCount($arguments);
        $without = $this->compileCount($arguments, false);

        $this->assertStringStartsWith('SELECT count() AS n FROM (SELECT', $with);
        $this->assertStringContainsString('HAVING sum(revenue) < 10000000', $with);
        $this->assertStringNotContainsString('LIMIT 5', $with);
        $this->assertStringNotContainsString('HAVING', $without);
    }

    public function test_a_threshold_brings_the_exact_number_of_matching_rows_and_both_denominators(): void
    {
        $this->fakeClickHouse(static function (string $body): ?array {
            if (str_contains($body, 'count() AS n') && str_contains($body, 'HAVING')) {
                return [['n' => 8]];
            }

            if (str_contains($body, 'count() AS n')) {
                return [['n' => 40]];
            }

            if (str_contains($body, 'GROUP BY d_warehouse')) {
                return [
                    ['d_warehouse' => 'Экспресс Барнаул Восточный', 'm_revenue' => 5_773_005.68],
                    ['d_warehouse' => 'Экспресс Владивосток Речной', 'm_revenue' => 6_923_586.27],
                ];
            }

            return [['m_revenue' => 62_719_685.43]];
        });

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'order_by' => 'revenue', 'order_direction' => 'asc', 'limit' => 100,
            'materiality' => [['measure' => 'revenue', 'max_value' => 10_000_000]],
        ])['data'];

        $this->assertSame(8, $data['rows_matching_threshold']);
        $this->assertSame(40, $data['rows_before_threshold']);
        $this->assertSame(8, $data['rows_in_selection']);
        $this->assertStringStartsWith('Условию отвечают 8 из 40 позиций', $data['conclusion']);
        $this->assertStringContainsString('назови 8', $data['answer_guidance']);
    }

    public function test_the_average_the_rows_were_compared_with_is_named(): void
    {
        $this->fakeClickHouse(static function (string $body): ?array {
            if (str_contains($body, 'count() AS n')) {
                return [['n' => str_contains($body, 'HAVING') ? 12 : 28]];
            }

            if (str_starts_with($body, 'SELECT avg(v)')) {
                return [['avg(v)' => 20_268_929.53]];
            }

            if (str_contains($body, 'GROUP BY d_date')) {
                return [['d_date' => '2026-09-26', 'm_revenue' => 25_352_978.04]];
            }

            return [['m_revenue' => 279_622_985.98]];
        });

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['date'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'order_by' => 'revenue', 'limit' => 100,
            'materiality' => [['measure' => 'revenue', 'above_average' => true]],
        ])['data'];

        $this->assertSame(12, $data['rows_matching_threshold']);
        $this->assertSame(28, $data['rows_before_threshold']);
        $this->assertArrayHasKey('threshold_reference', $data);
    }

    public function test_no_threshold_means_no_threshold_facts(): void
    {
        $this->fakeClickHouse(static fn (string $body): array => [['d_warehouse' => 'Магазин', 'm_revenue' => 1.0]]);

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
        ])['data'];

        $this->assertArrayNotHasKey('rows_matching_threshold', $data);
    }

    public function test_the_share_of_the_selection_in_the_whole_is_computed_by_the_tool(): void
    {
        $this->fakeClickHouse(static function (string $body): ?array {
            // Запрос «целого» — без отбора по складу; числитель — с отбором.
            return str_contains($body, 'warehouse IN')
                ? [['m_revenue' => 108_350_273.12]]
                : [['m_revenue' => 567_530_026.89]];
        });

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'filters' => [['column' => 'warehouse', 'operator' => 'in', 'value' => ['Гипермаркет Москва Северный', 'Экспресс Москва Парковый']]],
            'share_of_whole' => true,
        ])['data'];

        $this->assertSame(19.09, $data['rows'][0]['share_of_whole_percent']);
        $this->assertSame(567_530_026.89, $data['whole_totals']['revenue']);
        $this->assertStringContainsString('19,09', $data['conclusion']);
    }

    public function test_a_period_before_the_first_loaded_date_returns_no_zero_and_names_the_start(): void
    {
        $this->fakeClickHouse(static fn (string $body): array => [['m_revenue' => 0.0]]);

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2023-02-01', 'period_end' => '2023-02-28',
        ])['data'];

        $this->assertTrue($data['no_data_for_period']);
        $this->assertSame('2025-01-01', $data['earliest_loaded_date']);
        $this->assertArrayNotHasKey('totals', $data);
        $this->assertArrayNotHasKey('rows', $data);
        $this->assertStringContainsString('Не называй ноль', $data['answer_guidance']);
    }

    public function test_a_period_inside_the_data_is_answered_as_usual(): void
    {
        $this->fakeClickHouse(static fn (string $body): array => [['m_revenue' => 5.0]]);

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
        ])['data'];

        $this->assertArrayNotHasKey('no_data_for_period', $data);
        $this->assertSame(5.0, $data['totals']['revenue']);
    }

    public function test_the_trend_names_the_months_between_which_the_change_is_counted(): void
    {
        $this->fakeClickHouse(static fn (string $body): array => [
            ['bucket' => '2025-09-01', 'value' => 33_391_037.63],
            ['bucket' => '2025-10-01', 'value' => 627_133_325.02],
            ['bucket' => '2025-11-01', 'value' => 644_075_103.38],
            ['bucket' => '2026-08-01', 'value' => 607_365_360.67],
            ['bucket' => '2026-09-01', 'value' => 567_530_026.89],
        ]);

        $data = app(TrendAnalysisTool::class)->execute([
            'measure' => 'revenue', 'grain' => 'month', 'period_start' => '2025-09-29', 'period_end' => '2026-09-28',
        ])['data'];

        $this->assertSame('октябрь 2025', $data['summary']['first_complete_period']);
        $this->assertSame('август 2026', $data['summary']['last_complete_period']);
        $this->assertStringContainsString('(октябрь 2025 → август 2026): -3,15%', $data['conclusion']);
        $this->assertStringContainsString('Последний полный шаг — август 2026', $data['conclusion']);
        $this->assertStringContainsString('Последний шаг окна (сентябрь 2026) неполный', $data['conclusion']);
    }

    public function test_the_comparison_always_names_both_periods_even_when_the_base_was_not_asked_for(): void
    {
        $tool = app(ChangeExplanationTool::class);
        $method = new \ReflectionMethod($tool, 'withComparisonNote');
        $current = ['start' => '2026-09-01', 'end' => '2026-09-28', 'label' => 'x', 'days' => 28];
        $baseline = ['start' => '2026-08-04', 'end' => '2026-08-31', 'label' => 'y', 'days' => 28];

        $unnamed = $method->invoke($tool, [], $current, $baseline, false)['period_warning'];
        $named = $method->invoke($tool, [], $current, ['start' => '2026-08-01', 'end' => '2026-08-28'] + $baseline, true)['period_warning'];

        $this->assertSame('Сравниваются периоды: 01.09.2026 – 28.09.2026 и 04.08.2026 – 31.08.2026 (предыдущий отрезок такой же длины, 28 дн.).', $unnamed);
        $this->assertSame('Сравниваются периоды: 01.09.2026 – 28.09.2026 и 01.08.2026 – 28.08.2026.', $named);
    }

    public function test_without_a_selection_there_is_no_share_to_compute(): void
    {
        $this->fakeClickHouse(static fn (string $body): array => [['m_revenue' => 567_530_026.89]]);

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28', 'share_of_whole' => true,
        ])['data'];

        $this->assertArrayNotHasKey('whole_totals', $data);
    }
}
