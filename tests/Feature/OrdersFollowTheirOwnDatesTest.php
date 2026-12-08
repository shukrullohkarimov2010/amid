<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Заказы лежат в витрине со своим ходом, не совпадающим с продажами.
 *
 * Последний день заказов — 13 августа, продаж — 28 сентября. Окно «последние 30 дней» по границам
 * продаж попадало в пустоту, и вопрос о заказах отвечался «заказов за период нет — это достоверный
 * результат» при 176 796 заказах в таблице; «самый крупный заказ» отвечался нулём.
 */
final class OrdersFollowTheirOwnDatesTest extends TestCase
{
    private function resolver(): PeriodResolver
    {
        Cache::flush();
        Carbon::setTestNow('2026-09-30');

        $warehouse = new class extends ClickHouseService
        {
            public function __construct() {}

            public function readQuery(string $query): array
            {
                if (str_contains($query, 'first_date') && str_contains($query, 'analytics.orders')) {
                    return [['first_date' => '2023-08-14', 'last_date' => '2026-08-13']];
                }

                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 100]];
                }

                return [['updated_at' => '2026-10-01 07:50:03']];
            }
        };

        return new PeriodResolver(new DataFreshnessProbe($warehouse, new AnalyticsSchema));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_window_of_orders_ends_on_the_last_day_of_orders(): void
    {
        $period = $this->resolver()->forDataset('orders')->resolve('last_30_days');

        $this->assertSame('2026-08-13', $period['end']);
        $this->assertSame('2026-07-15', $period['start']);
    }

    public function test_the_window_of_sales_is_untouched(): void
    {
        $period = $this->resolver()->resolve('last_30_days');

        $this->assertSame('2026-09-28', $period['end']);
    }

    public function test_the_whole_time_of_orders_is_the_range_of_the_orders_table(): void
    {
        $period = $this->resolver()->forDataset('orders')->resolve('all_time');

        $this->assertSame(['2023-08-14', '2026-08-13'], [$period['start'], $period['end']]);
    }

    public function test_the_whole_time_of_sales_is_still_the_range_of_sales(): void
    {
        $period = $this->resolver()->resolve('all_time');

        $this->assertSame(['2024-09-29', '2026-09-28'], [$period['start'], $period['end']]);
    }
}
