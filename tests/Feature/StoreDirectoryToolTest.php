<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\StoreDirectoryTool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Справочник магазинов отвечает числами из справочника и считает приложение.
 *
 * Витрина подставная: справочник и продажи по складам приходят готовыми
 * строками, а проверяется то, что делает с ними инструмент — отбор по тексту
 * вопроса, порядок, итоги, выручка на метр и то, что не совпало.
 */
final class StoreDirectoryToolTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $stores;

    /** @var list<array<string, mixed>> */
    private array $sales;

    /** @var list<array<string, mixed>> */
    private array $departments;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Carbon::setTestNow('2026-09-30');

        $this->stores = [
            $this->store('S1', 'Гипермаркет Москва Северный', 'Москва', 'Гипермаркет', 7000, '2017-04-26'),
            $this->store('S2', 'Супермаркет Москва Заречный', 'Москва', 'Супермаркет', 2800, '2023-11-28'),
            $this->store('S3', 'Экспресс Москва Парковый', 'Москва', 'Экспресс', 1000, '2019-06-07'),
            $this->store('S4', 'Гипермаркет Омск Северный', 'Омск', 'Гипермаркет', 7200, null),
            $this->store('S5', 'Супермаркет Нижний Новгород Заречный', 'Нижний Новгород', 'Супермаркет', 3600, '2022-12-28'),
            $this->store('DC1', 'РЦ Центральный', 'Домодедово', 'Распределительный центр', 42000, '2012-05-01', true),
        ];

        $this->sales = [
            ['warehouse' => 'Гипермаркет Москва Северный', 'revenue' => '7000000', 'margin' => '1750000', 'revenue_with_cost' => '7000000', 'quantity' => '90'],
            ['warehouse' => 'Супермаркет Москва Заречный', 'revenue' => '2520000', 'margin' => '700000', 'revenue_with_cost' => '2520000', 'quantity' => '40'],
            ['warehouse' => 'Экспресс Москва Парковый', 'revenue' => '5000000', 'margin' => '1300000', 'revenue_with_cost' => '4000000', 'quantity' => '30'],
            ['warehouse' => 'Гипермаркет Омск Северный', 'revenue' => '3600000', 'margin' => '900000', 'revenue_with_cost' => '3600000', 'quantity' => '50'],
            // Склад, которого нет в справочнике: его продажи не должны пропасть из отчёта.
            ['warehouse' => 'Склад Неизвестный', 'revenue' => '100000', 'margin' => '10000', 'revenue_with_cost' => '100000', 'quantity' => '1'],
        ];

        $this->departments = [
            ['code' => 'FRESH', 'name' => 'Свежие продукты', 'ref_key' => 'a'],
            ['code' => 'GROC', 'name' => 'Бакалея', 'ref_key' => 'b'],
        ];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function store(string $code, string $name, string $city, string $format, float $area, ?string $opened, bool $center = false): array
    {
        return [
            'code' => $code, 'name' => $name, 'city' => $city, 'format' => $format,
            'area_m2' => $area, 'opened' => $opened, 'is_distribution_center' => $center ? 1 : 0,
        ];
    }

    private function tool(): StoreDirectoryTool
    {
        $test = $this;

        $warehouse = new class($test) extends ClickHouseService
        {
            public function __construct(private readonly StoreDirectoryToolTest $test) {}

            public function readQuery(string $query): array
            {
                return $this->test->answer($query);
            }
        };

        $schema = new AnalyticsSchema;

        return new StoreDirectoryTool(
            $schema,
            new QueryCompiler($schema),
            new PeriodResolver,
            $warehouse,
            new DataFreshnessProbe($warehouse, $schema),
        );
    }

    /** @return list<array<string, mixed>> */
    public function answer(string $query): array
    {
        return match (true) {
            str_contains($query, '.department_list') => $this->departments,
            str_contains($query, '.stores') => $this->stores,
            str_contains($query, 'GROUP BY warehouse') => $this->sales,
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private function callTool(array $arguments): array
    {
        $result = $this->tool()->execute($arguments);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));

        return $result['data'];
    }

    public function test_the_stores_are_counted_without_the_distribution_centers_and_the_centers_are_named(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'сколько у нас магазинов']);

        $this->assertSame(5, $data['count']);
        $this->assertSame(21600.0, $data['total_area_m2']);
        $this->assertSame(4320.0, $data['average_area_m2']);
        $this->assertSame('РЦ Центральный', $data['distribution_centers_not_counted'][0]['name']);
    }

    public function test_a_city_is_found_in_any_case(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'какие магазины в Москве']);

        $this->assertSame(['Москва'], $data['scope']['cities']);
        $this->assertSame(3, $data['count']);
        $this->assertSame(10800.0, $data['total_area_m2']);
    }

    public function test_a_compound_city_is_found(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'магазины в Нижнем Новгороде']);

        $this->assertSame(1, $data['count']);
        $this->assertSame('Супермаркет Нижний Новгород Заречный', $data['stores'][0]['name']);
    }

    public function test_a_format_and_a_city_narrow_each_other(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'сколько гипермаркетов в Москве']);

        $this->assertSame(1, $data['count']);
        $this->assertSame(['Гипермаркет'], $data['scope']['formats']);
    }

    public function test_a_named_store_is_the_only_store_asked_about(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'какая площадь у гипермаркета Москва Северный']);

        $this->assertSame(1, $data['count']);
        $this->assertSame(7000.0, $data['total_area_m2']);
        $this->assertSame('named', $data['scope']['kind']);
    }

    public function test_the_distribution_centers_are_asked_about_by_name_of_the_format(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'какие распределительные центры есть']);

        $this->assertSame('distribution_centers', $data['scope']['kind']);
        $this->assertSame(1, $data['count']);
        $this->assertArrayNotHasKey('distribution_centers_not_counted', $data);
    }

    public function test_the_biggest_and_the_oldest_come_from_the_directory(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'какой магазин самый большой', 'order_by' => 'area', 'order_direction' => 'desc', 'limit' => 1]);

        $this->assertSame('Гипермаркет Омск Северный', $data['largest']['name']);
        $this->assertSame('Гипермаркет Омск Северный', $data['stores'][0]['name']);
        $this->assertCount(1, $data['stores']);
        $this->assertSame('Гипермаркет Москва Северный', $data['oldest']['name']);
    }

    public function test_a_store_without_an_opening_date_is_neither_the_oldest_nor_the_newest(): void
    {
        $data = $this->callTool(['action' => 'list', 'question' => 'магазины в Омске', 'order_by' => 'opened', 'order_direction' => 'asc']);

        $this->assertNull($data['oldest']);
        $this->assertNull($data['newest']);
        $this->assertNull($data['stores'][0]['opened']);
    }

    public function test_sales_per_square_metre_are_computed_by_the_application(): void
    {
        $data = $this->callTool(['action' => 'performance', 'question' => 'выручка на метр', 'period' => 'last_30_days']);

        $this->assertSame(4, $data['stores_with_sales']);
        $this->assertSame(18120000.0, $data['total_revenue']);

        // Экспресс: 5 000 000 / 1000 = 5000 за метр — лучше крупных магазинов.
        $this->assertSame('Экспресс Москва Парковый', $data['groups'][0]['store']);
        $this->assertSame(5000.0, $data['groups'][0]['revenue_per_m2']);
        $this->assertSame(1, $data['groups'][0]['rank']);
        $this->assertSame(['Экспресс Москва Парковый', 'Гипермаркет Москва Северный', 'Супермаркет Москва Заречный', 'Гипермаркет Омск Северный'], array_column($data['groups'], 'store'));
    }

    public function test_the_sales_of_a_warehouse_missing_from_the_directory_are_named(): void
    {
        $data = $this->callTool(['action' => 'performance', 'question' => 'выручка на метр', 'period' => 'last_30_days']);

        $this->assertSame([['warehouse' => 'Склад Неизвестный', 'revenue' => 100000.0]], $data['warehouses_not_in_directory']);
        $this->assertSame(['Супермаркет Нижний Новгород Заречный'], $data['stores_without_sales']);
    }

    public function test_grouping_by_city_divides_the_revenue_of_the_city_by_the_area_of_its_stores(): void
    {
        $data = $this->callTool(['action' => 'performance', 'question' => 'выручка на метр', 'group_by' => 'city', 'period' => 'last_30_days']);

        $moscow = collect($data['groups'])->firstWhere('city', 'Москва');

        $this->assertSame(3, $moscow['stores']);
        $this->assertSame(10800.0, $moscow['area_m2']);
        $this->assertSame(14520000.0, $moscow['revenue']);
        $this->assertSame(round(14520000 / 10800, 2), $moscow['revenue_per_m2']);
        // У Паркового у 1 000 000 выручки себестоимости нет: процент считается от остальной выручки.
        $this->assertSame(round(100 * 3750000 / 13520000, 2), $moscow['margin_percent']);
    }

    public function test_the_worst_end_of_the_ranking_is_available(): void
    {
        $data = $this->callTool(['action' => 'performance', 'question' => 'выручка на метр', 'order_direction' => 'asc', 'period' => 'last_30_days']);

        // 3 600 000 / 7200 = 500 за метр — самое низкое значение.
        $this->assertSame('Гипермаркет Омск Северный', $data['groups'][0]['store']);
        $this->assertSame(500.0, $data['groups'][0]['revenue_per_m2']);
    }

    public function test_a_format_limits_the_sales_to_its_stores(): void
    {
        $data = $this->callTool(['action' => 'performance', 'question' => 'выручка гипермаркетов на метр', 'group_by' => 'format', 'period' => 'last_30_days']);

        $this->assertSame(10600000.0, $data['total_revenue']);
        $this->assertSame(14200.0, $data['total_area_m2']);
        $this->assertCount(1, $data['groups']);
    }

    public function test_an_empty_directory_is_not_zero_stores(): void
    {
        $this->stores = [];

        $data = $this->callTool(['action' => 'list', 'question' => 'сколько магазинов']);

        $this->assertFalse($data['found']);
        $this->assertStringContainsString('не загружен', $data['conclusion']);
    }

    public function test_a_period_without_sales_is_not_zero_revenue(): void
    {
        $this->sales = [];

        $data = $this->callTool(['action' => 'performance', 'question' => 'выручка на метр', 'period' => 'last_30_days']);

        $this->assertFalse($data['found']);
        $this->assertStringContainsString('продаж нет', $data['conclusion']);
    }

    public function test_the_department_directory_is_listed(): void
    {
        $data = $this->callTool(['action' => 'departments']);

        $this->assertSame(2, $data['count']);
        $this->assertSame('Свежие продукты', $data['departments'][0]['name']);
    }

    public function test_the_tool_is_read_only(): void
    {
        $this->assertTrue($this->tool()->isReadOnly());
    }

    public function test_absent_department_directory_does_not_mean_zero_departments(): void
    {
        $this->departments = [];
        $data = $this->callTool(['action' => 'departments']);
        $this->assertSame('data_gap', $data['status']);
        $this->assertNull($data['mapped_count']);
        $this->assertArrayNotHasKey('count', $data);
        $this->assertStringContainsString('определить нельзя', $data['conclusion']);
    }
}
