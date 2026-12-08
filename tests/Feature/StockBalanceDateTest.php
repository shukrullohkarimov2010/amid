<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Остатки названы датой, на которую они действительны, а не временем загрузки.
 *
 * Время загрузки — «когда выгрузка записала строки»: остатки, загруженные
 * утром, описывают вчерашний вечер, и «остатки на сегодня» по этому полю
 * были бы ложью. Дата приходит из источника.
 */
final class StockBalanceDateTest extends TestCase
{
    private function probe(?string $balanceDate, bool $columnExists = true): DataFreshnessProbe
    {
        Cache::flush();

        $warehouse = new class($balanceDate, $columnExists) extends ClickHouseService
        {
            public function __construct(private readonly ?string $balanceDate, private readonly bool $columnExists) {}

            public function readQuery(string $query): array
            {
                if (str_contains($query, 'max(period)')) {
                    if (! $this->columnExists) {
                        throw DataSourceUnavailableException::clickhouse('Unknown identifier period');
                    }

                    return [['balance_date' => $this->balanceDate]];
                }

                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 100]];
                }

                return [['updated_at' => '2026-10-01 07:50:03']];
            }
        };

        return new DataFreshnessProbe($warehouse, new AnalyticsSchema);
    }

    public function test_the_balance_date_is_reported_apart_from_the_load_time(): void
    {
        $freshness = $this->probe('2026-09-28')->probe();

        $this->assertSame('2026-09-28', $freshness['stock_balance_date']);
        $this->assertSame('2026-10-01 07:50:03', $freshness['stock_updated_at']);
    }

    public function test_a_mart_without_the_column_still_reports_everything_else(): void
    {
        $freshness = $this->probe(null, columnExists: false)->probe();

        $this->assertNull($freshness['stock_balance_date']);
        $this->assertTrue($freshness['available']);
        $this->assertSame('2026-09-28', $freshness['sales_last_date']);
    }

    public function test_an_empty_date_is_not_a_date(): void
    {
        $this->assertNull($this->probe('1970-01-01')->probe()['stock_balance_date']);
    }

    public function test_the_stock_table_describes_the_column(): void
    {
        $schema = new AnalyticsSchema;

        $this->assertTrue($schema->hasColumn(AnalyticsSchema::TABLE_STOCK, 'period'));
        $this->assertSame('date', $schema->columnType(AnalyticsSchema::TABLE_STOCK, 'period'));
    }
}
