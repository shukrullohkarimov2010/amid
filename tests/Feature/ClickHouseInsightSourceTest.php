<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\StoreScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Insights\AnalysisBudget;
use App\Services\Insights\Data\ClickHouseInsightSource;
use App\Services\Insights\Data\InsightQuery;
use App\Services\Insights\QueryPool;
use Tests\TestCase;

/**
 * SQL, который движок причин отправляет в витрину: область доступа стоит в каждом запросе, запрос только читает,
 * названий магазинов и таблиц в тексте нет, показатель обязан быть суммой по строкам.
 */
final class ClickHouseInsightSourceTest extends TestCase
{
    /** @var list<string> */
    private array $sql = [];

    private function source(?string $metricRows = null): ClickHouseInsightSource
    {
        $test = $this;
        $warehouse = new class($test) extends ClickHouseService
        {
            public function __construct(private readonly ClickHouseInsightSourceTest $test) {}

            public function readQuery(string $query): array
            {
                AccessScope::assertScoped($query);
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
                $this->test->record($query);

                return [];
            }
        };

        $pool = new QueryPool(new AnalysisBudget, AccessScope::active()->hash, 'sql', $warehouse);

        return new ClickHouseInsightSource(app(AnalyticsSchema::class), app(QueryCompiler::class), $pool);
    }

    public function record(string $query): void
    {
        $this->sql[] = $query;
    }

    private function query(string $purpose, array $groupBy, string $metric = 'revenue', array $restrict = [], array $cells = [], int $limit = 0): InsightQuery
    {
        return new InsightQuery(
            $purpose,
            $metric,
            $groupBy,
            ['current' => ['start' => '2026-12-07', 'end' => '2026-12-13'], 'basis' => ['start' => '2026-11-30', 'end' => '2026-12-06']],
            $restrict,
            $cells,
            $limit,
        );
    }

    public function test_every_read_carries_the_store_and_category_scope_and_only_reads(): void
    {
        $scope = new AccessScope(['Группа A'], ['Точка 01', 'Точка 02']);

        AccessScope::run($scope, function (): void {
            $source = $this->source();
            $source->dailySeries($this->query('series_store', ['store']));
            $source->windowTotals($this->query('drill', ['store', 'category'], restrict: ['store' => ['Точка 01']]));
            $source->itemSums($this->query('items', ['item']));
        });

        $this->assertCount(3, $this->sql);

        foreach ($this->sql as $sql) {
            $this->assertStringContainsString(StoreScope::marker(), $sql, 'Метка прав по магазинам в каждом запросе.');
            $this->assertStringStartsWith('SELECT', $sql);
            $this->assertStringNotContainsString('INSERT', $sql);
        }
    }

    public function test_the_text_names_no_store_and_narrowing_never_widens_the_scope(): void
    {
        AccessScope::run(new AccessScope(null, ['Точка 01']), function (): void {
            $source = $this->source();
            $source->windowTotals($this->query('drill', ['category'], restrict: ['store' => ['Точка 09']]));
        });

        $sql = $this->sql[0];

        $this->assertStringContainsString("'Точка 09'", $sql, 'Сужение вопроса — отдельное условие И.');
        $this->assertStringContainsString("'Точка 01'", $sql, 'А область доступа остаётся в запросе рядом с ним: расширить права сужением нельзя.');
        $this->assertStringContainsString(' AND ', $sql);
    }

    public function test_the_blank_group_label_turns_back_into_an_empty_string(): void
    {
        AccessScope::run(AccessScope::unrestricted(), function (): void {
            $this->source()->windowTotals($this->query('drill', ['category'], restrict: ['category' => ['(не задано)']]));
        });

        $this->assertStringContainsString("IN ('')", $this->sql[0]);
    }

    public function test_cells_of_the_descent_are_combined_with_or_inside_one_condition(): void
    {
        AccessScope::run(AccessScope::unrestricted(), function (): void {
            $this->source()->windowTotals($this->query('cells', ['store', 'category', 'item'], cells: [
                ['store' => 'Точка 01', 'category' => 'Группа A'],
                ['store' => 'Точка 02', 'category' => 'Группа B'],
            ], limit: 120));
        });

        $this->assertStringContainsString(' OR ', $this->sql[0]);
        $this->assertStringContainsString('LIMIT 120', $this->sql[0]);
    }

    public function test_a_measure_that_is_not_a_plain_sum_is_refused(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        AccessScope::run(AccessScope::unrestricted(), function (): void {
            $this->source()->dailySeries($this->query('series_store', ['store'], 'average_check'));
        });
    }

    public function test_a_read_without_any_grouping_is_refused_instead_of_summing_silently(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        AccessScope::run(AccessScope::unrestricted(), function (): void {
            $this->source()->windowTotals($this->query('drill', []));
        });
    }

    public function test_the_same_read_twice_costs_one_query(): void
    {
        AccessScope::run(AccessScope::unrestricted(), function (): void {
            $source = $this->source();
            $source->dailySeries($this->query('series_store', ['store']));
            $source->dailySeries($this->query('series_store', ['store']));
        });

        $this->assertCount(1, $this->sql);
    }
}
