<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Agent\QueryPlanner;
use App\Services\Analytics\MartOrigin;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\ChangeExplanationTool;
use App\Services\Tools\DataAvailabilityTool;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Три дефекта прогона на 268 вопросов, все в тексте, который инструмент отдаёт модели:
 * край рейтинга назван «противоположным» и читался как «худший», указание «называй один
 * показатель» стирало цену из вопроса «цена и остаток», адрес сервера БД уезжал в ответ.
 *
 * Лечится в коде инструментов, а не подсказками: любая модель, слабая или сильная,
 * пересказывает то, что ей отдали.
 */
final class ToolTextsNameWhatWasAskedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  list<array{match: string, rows: list<array<string, mixed>>}>  $routes
     */
    private function fakeClickHouse(array $routes): void
    {
        Http::fake(function (Request $request) use ($routes) {
            foreach ($routes as $route) {
                if (str_contains($request->body(), $route['match'])) {
                    return Http::response(implode("\n", array_map(
                        static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        $route['rows'],
                    )));
                }
            }

            return Http::response('');
        });
    }

    public function test_the_other_edge_of_an_ascending_ranking_is_named_the_greatest_value(): void
    {
        $this->fakeClickHouse([
            ['match' => 'd_warehouse', 'rows' => [
                ['d_warehouse' => 'Экспресс Барнаул Восточный', 'm_margin' => 1_488_582.02],
                ['d_warehouse' => 'Супермаркет Казань Центр', 'm_margin' => 4_000_000.0],
                ['d_warehouse' => 'Гипермаркет Москва Северный', 'm_margin' => 9_121_270.68],
            ]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['margin'], 'period' => 'last_30_days', 'dimensions' => ['warehouse'],
            'order_by' => 'margin', 'order_direction' => 'asc', 'limit' => 100,
        ]);

        $conclusion = $result['data']['conclusion'];

        $this->assertStringContainsString('Наименьшее значение — «Экспресс Барнаул Восточный»', $conclusion);
        $this->assertStringContainsString('Наибольшее значение — «Гипермаркет Москва Северный»', $conclusion);
        $this->assertStringNotContainsString('Противоположный', $conclusion);
    }

    public function test_the_other_edge_of_a_descending_ranking_is_named_the_least_value(): void
    {
        $this->fakeClickHouse([
            ['match' => 'd_warehouse', 'rows' => [
                ['d_warehouse' => 'Гипермаркет Москва Северный', 'm_margin' => 9_121_270.68],
                ['d_warehouse' => 'Экспресс Барнаул Восточный', 'm_margin' => 1_488_582.02],
            ]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['margin'], 'period' => 'last_30_days', 'dimensions' => ['warehouse'],
            'order_by' => 'margin', 'order_direction' => 'desc', 'limit' => 100,
        ]);

        $conclusion = $result['data']['conclusion'];

        $this->assertStringContainsString('Наибольшее значение — «Гипермаркет Москва Северный»', $conclusion);
        $this->assertStringContainsString('Наименьшее значение — «Экспресс Барнаул Восточный»', $conclusion);
    }

    public function test_a_question_about_several_measures_names_every_one_of_them(): void
    {
        $this->fakeClickHouse([
            ['match' => 'd_product_name', 'rows' => [
                ['d_product_name' => 'Сыр плавленый', 'm_quantity' => 9413.0, 'm_average_price' => 658.9],
            ]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'table' => 'stock', 'measures' => ['quantity', 'average_price'], 'dimensions' => ['product_name'],
            'order_by' => 'quantity', 'limit' => 30,
        ]);

        $guidance = $result['data']['answer_guidance'];

        $this->assertStringContainsString('Остаток', $guidance);
        $this->assertStringContainsString('Средняя цена', $guidance);
        $this->assertStringNotContainsString('другими показателями не подменяй. ', $guidance.' ');
    }

    public function test_the_availability_answer_names_the_bases_but_never_their_server_address(): void
    {
        Http::fake(fn () => Http::response('', 200));

        config(['services.one_c.base_url' => 'mysql://127.0.0.1:3300/one_c_supermarkets']);

        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willReturn([[
            'finished_at' => '2026-10-05 04:00:00',
            'source_base_url' => 'mysql://127.0.0.1:3300/one_c_supermarkets',
            'sales_rows' => 100,
        ]]);
        $this->app->instance(MartOrigin::class, new MartOrigin($warehouse));

        $user = User::factory()->create();
        $user->assignRole('marketer');

        $tool = app(ToolRegistry::class)->get('data_availability');
        $this->assertInstanceOf(DataAvailabilityTool::class, $tool);

        $body = json_encode($tool->execute([], $user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString('MySQL / MariaDB · one_c_supermarkets', (string) $body);
        $this->assertStringNotContainsString('127.0.0.1', (string) $body);
        $this->assertStringNotContainsString('3300', (string) $body);
        $this->assertStringNotContainsString('mysql://', (string) $body);
    }

    public function test_years_cut_by_the_data_bounds_are_named_incomplete_in_the_warning_the_app_appends(): void
    {
        $this->fakeClickHouse([
            ['match' => 'min(date) AS first_date', 'rows' => [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 1000]]],
            ['match' => 'max(updated_at) AS updated_at', 'rows' => [['updated_at' => '2026-09-28 03:00:00']]],
            ['match' => 'd_year', 'rows' => [
                ['d_year' => '2025-01-01', 'm_revenue' => 7_193_926_347.17],
                ['d_year' => '2026-01-01', 'm_revenue' => 5_458_065_490.73],
                ['d_year' => '2024-01-01', 'm_revenue' => 1_920_459_512.04],
            ]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period' => 'all_time', 'dimensions' => ['year'],
            'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 12,
        ]);

        $warning = (string) ($result['data']['period_warning'] ?? '');

        $this->assertStringContainsString('2024 — данные с 29.09.2024 по 31.12.2024', $warning);
        $this->assertStringContainsString('2026 — данные с 01.01.2026 по 28.09.2026', $warning);
        $this->assertStringNotContainsString('2025 —', $warning);
    }

    public function test_an_explicit_window_keeps_requested_dates_while_reporting_loaded_dates(): void
    {
        $this->fakeClickHouse([
            ['match' => 'min(date) AS first_date', 'rows' => [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 1000]]],
            ['match' => 'max(updated_at) AS updated_at', 'rows' => [['updated_at' => '2026-09-28 03:00:00']]],
            ['match' => 'm_revenue', 'rows' => [['m_revenue' => 203.8, 'source_row_count' => 7]]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2024-09-01', 'period_end' => '2024-09-30',
        ]);
        $this->assertSame('2024-09-01', $result['data']['requested_period']['start']);
        $this->assertSame('2024-09-29', $result['data']['period']['start']);
        $this->assertSame('2024-09-30', $result['data']['period']['end']);
        $this->assertStringContainsString('не полностью', $result['data']['period_warning']);
    }

    public function test_a_period_cut_by_the_question_itself_is_not_called_incomplete(): void
    {
        $this->fakeClickHouse([
            ['match' => 'min(date) AS first_date', 'rows' => [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 1000]]],
            ['match' => 'max(updated_at) AS updated_at', 'rows' => [['updated_at' => '2026-09-28 03:00:00']]],
            ['match' => 'd_month', 'rows' => [
                ['d_month' => '2026-03-01', 'm_revenue' => 100.0],
                ['d_month' => '2026-04-01', 'm_revenue' => 200.0],
            ]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['month'],
            'period_start' => '2026-03-01', 'period_end' => '2026-04-30',
        ]);

        $this->assertStringNotContainsString('Не весь период покрыт', (string) ($result['data']['period_warning'] ?? ''));
    }

    public function test_the_word_for_years_is_not_taken_for_a_product(): void
    {
        $plans = app(QueryPlanner::class)->planAll('выручка за 5 лет');

        $this->assertCount(1, $plans);
        $this->assertArrayNotHasKey('filters', $plans[0]->arguments);
        $this->assertSame(['revenue'], $plans[0]->arguments['measures']);
    }

    public function test_the_warehouses_without_stock_are_the_difference_of_two_lists_made_by_the_app(): void
    {
        Http::fake(function (Request $request) {
            $body = $request->body();

            $rows = match (true) {
                str_contains($body, 'SELECT DISTINCT warehouse AS name') => [
                    ['name' => 'Гипермаркет Север'], ['name' => 'Гипермаркет Юг'], ['name' => 'Экспресс Омск'],
                ],
                str_contains($body, 'quantity > 0') => [['d_warehouse' => 'Гипермаркет Север', 'm_quantity' => 10.0]],
                default => [['d_warehouse' => 'Гипермаркет Север', 'm_quantity' => 10.0], ['d_warehouse' => 'Гипермаркет Юг', 'm_quantity' => 0.0]],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });

        $result = app(PivotQueryTool::class)->execute([
            'table' => 'stock', 'measures' => ['quantity'], 'dimensions' => ['warehouse'], 'absent_in' => 'warehouse',
            'filters' => [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'сыр']],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['data']['warehouses_without_stock']);
        $this->assertSame(3, $result['data']['warehouses_total']);
        $this->assertSame(['Гипермаркет Юг', 'Экспресс Омск'], array_column($result['data']['rows'], 'warehouse'));
        $this->assertStringContainsString('нет на остатке на 2 из 3 складов', $result['data']['conclusion']);
    }

    public function test_the_absence_mode_refuses_to_run_without_a_named_product(): void
    {
        Http::fake(fn () => Http::response(''));

        $result = app(PivotQueryTool::class)->execute([
            'table' => 'stock', 'measures' => ['quantity'], 'dimensions' => ['warehouse'], 'absent_in' => 'warehouse',
        ]);

        $this->assertFalse($result['success']);
    }

    public function test_a_named_comparison_period_is_used_and_named_in_the_warning(): void
    {
        Http::fake(function (Request $request) {
            $body = $request->body();

            $rows = match (true) {
                str_contains($body, 'min(date) AS first_date') => [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 1000]],
                str_contains($body, "date >= '2026-08-01'") => [['item' => 'Напитки', 'rev_sum' => 100.0, 'qty_sum' => 10.0, 'mrg_sum' => 20.0]],
                str_contains($body, "date >= '2026-09-01'") => [['item' => 'Напитки', 'rev_sum' => 130.0, 'qty_sum' => 12.0, 'mrg_sum' => 25.0]],
                default => [],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });

        $result = app(ChangeExplanationTool::class)->execute([
            'measure' => 'revenue', 'dimension' => 'category',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'baseline_start' => '2026-08-01', 'baseline_end' => '2026-08-28',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('2026-08-01', $result['data']['baseline_period']['start']);
        $this->assertSame('2026-08-28', $result['data']['baseline_period']['end']);
        $this->assertSame(130.0, $result['data']['totals']['current']);
        $this->assertSame(100.0, $result['data']['totals']['baseline']);
        $this->assertStringContainsString('Сравниваются периоды: 01.09.2026 – 28.09.2026 и 01.08.2026 – 28.08.2026', $result['data']['period_warning']);
    }
}
