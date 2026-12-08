<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\SalesAnalyticsTool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SalesAnalyticsToolTest extends TestCase
{
    public function test_throws_exception_when_clickhouse_is_unavailable(): void
    {
        $healthCheck = $this->createMock(ClickHouseHealthCheck::class);
        $healthCheck->method('isAvailable')
            ->willReturn(false);

        $tool = new SalesAnalyticsTool($healthCheck);

        $this->expectException(DataSourceUnavailableException::class);
        $this->expectExceptionMessage('Источник данных временно недоступен');

        $tool->execute(['metric' => 'revenue']);
    }

    public function test_returns_error_when_query_fails(): void
    {
        $healthCheck = $this->createMock(ClickHouseHealthCheck::class);
        $healthCheck->method('isAvailable')
            ->willReturn(true);

        $tool = new SalesAnalyticsTool($healthCheck);

        // Mock the ClickHouse service to return null (query failure)
        // This requires mocking the app() helper
        $this->mock(ClickHouseService::class)
            ->shouldReceive('query')
            ->andReturn(null);

        $this->expectException(DataSourceUnavailableException::class);

        $tool->execute(['metric' => 'revenue']);
    }

    /**
     * Прогон 03.10.2026: «на сколько изменилась выручка» отвечало «снизилась на 6,56 %»,
     * сравнивая 1–30 сентября (данные кончаются 28-го) с 1–31 августа. На равных отрезках
     * выручка выросла на 4,2 %, и соседний инструмент так и отвечал: два противоположных
     * вывода на один вопрос.
     */
    public function test_last_month_is_cut_at_the_data_and_compared_with_a_period_of_the_same_length(): void
    {
        Carbon::setTestNow('2026-10-03');
        Cache::flush();

        $warehouse = new class extends ClickHouseService
        {
            /** @var list<string> */
            public array $seen = [];

            public function __construct() {}

            public function readQuery(string $query): array
            {
                $this->seen[] = $query;

                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 100]];
                }

                if (str_contains($query, 'period_label')) {
                    return [
                        ['revenue' => 567.0, 'margin' => 147.0, 'period_label' => 'current'],
                        ['revenue' => 544.0, 'margin' => 141.0, 'period_label' => 'comparison'],
                    ];
                }

                return [['updated_at' => '2026-10-01 07:50:03']];
            }
        };

        $this->app->instance(ClickHouseService::class, $warehouse);
        $this->app->instance(PeriodResolver::class, new PeriodResolver(new DataFreshnessProbe($warehouse, new AnalyticsSchema)));

        $healthCheck = $this->createMock(ClickHouseHealthCheck::class);
        $healthCheck->method('isAvailable')->willReturn(true);

        $result = (new SalesAnalyticsTool($healthCheck))->execute(['metric' => 'comparison', 'period' => 'last_month']);

        $comparison = collect($warehouse->seen)->first(static fn (string $query): bool => str_contains($query, 'period_label'));

        $this->assertNotNull($comparison, 'Сравнение не дошло до витрины.');
        $this->assertStringContainsString("date >= '2026-09-01' AND date <= '2026-09-28'", $comparison);
        $this->assertStringContainsString("date >= '2026-08-04' AND date <= '2026-08-31'", $comparison);
        $this->assertStringNotContainsString('2026-09-30', $comparison, 'Период вышел за последнюю загруженную дату.');
        $this->assertTrue($result['success'] ?? false);
    }

    /**
     * Прогон 120 вопросов: «рост в сентябре по сравнению с августом» сравнивал сентябрь с предыдущими 28 днями,
     * а ответ называл это ростом к августу. Явный период сравнения задаётся датами и от скользящего окна не зависит.
     */
    public function test_an_explicit_comparison_period_replaces_the_previous_window(): void
    {
        Carbon::setTestNow('2026-10-03');
        Cache::flush();

        $warehouse = new class extends ClickHouseService
        {
            /** @var list<string> */
            public array $seen = [];

            public function __construct() {}

            public function readQuery(string $query): array
            {
                $this->seen[] = $query;

                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 100]];
                }

                if (str_contains($query, 'period_label')) {
                    return [
                        ['revenue' => 567.0, 'margin' => 147.0, 'period_label' => 'current'],
                        ['revenue' => 545.0, 'margin' => 141.0, 'period_label' => 'comparison'],
                    ];
                }

                return [['updated_at' => '2026-10-01 07:50:03']];
            }
        };

        $this->app->instance(ClickHouseService::class, $warehouse);

        $healthCheck = $this->createMock(ClickHouseHealthCheck::class);
        $healthCheck->method('isAvailable')->willReturn(true);
        $tool = new SalesAnalyticsTool($healthCheck);

        $result = $tool->execute([
            'metric' => 'comparison',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-28',
            'compare_start' => '2026-08-01',
            'compare_end' => '2026-08-28',
        ]);

        $query = collect($warehouse->seen)->first(static fn (string $q): bool => str_contains($q, 'period_label'));

        $this->assertStringContainsString("date >= '2026-08-01' AND date <= '2026-08-28'", $query);
        $this->assertStringNotContainsString('2026-08-04', $query);
        $this->assertSame(['start' => '2026-08-01', 'end' => '2026-08-28'], $result['data']['comparison_period']);

        $half = $tool->execute(['metric' => 'comparison', 'period_start' => '2026-09-01', 'period_end' => '2026-09-28', 'compare_start' => '2026-08-01']);

        $this->assertFalse($half['success'] ?? true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}
