<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OneCSetting;
use App\Services\Analytics\MartLoader;
use App\Services\Analytics\MartMismatchException;
use App\Services\Analytics\MartSync;
use App\Services\Data\ExchangeMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeClickHouseWarehouse;
use Tests\Support\FakeExchangeRows;
use Tests\TestCase;

/**
 * Замена витрины: в ней оказывается всё, что было в источнике, — и это проверено.
 *
 * Прежняя выгрузка очищала витрину и заливала поверх: часы чат отвечал по
 * половине данных, обрыв на день семьсот двадцатый означал начало заново, а
 * потерянная строка обнаруживалась только сверкой вручную. Здесь закреплено
 * обратное: боевая витрина не меняется, пока не сошлось всё; день сверяется
 * сразу после заливки; оборванная выгрузка продолжается, а не начинается заново.
 */
class MartLoaderKeepsAllDataTest extends TestCase
{
    use RefreshDatabase;

    private FakeExchangeRows $source;

    private FakeClickHouseWarehouse $warehouse;

    private MartSync $sync;

    private OneCSetting $settings;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->sync = new MartSync;
        $this->warehouse = new FakeClickHouseWarehouse;
        $this->source = new FakeExchangeRows;

        $this->settings = OneCSetting::create([
            'base_url' => 'http://localhost/1c/hs', 'test_method' => 'GET', 'verify_ssl' => true, 'sql_driver' => 'mysql',
            'mysql_host' => '127.0.0.1', 'mysql_port' => 3300, 'mysql_database' => 'shop', 'is_active' => true,
        ]);

        $this->source->tables = [
            'Catalog_Nomenclature' => [
                ['Ref_Key' => 'k1', 'Code' => 'MILK-1', 'Description' => 'Молоко', 'Category' => 'Молочные', 'Unit' => 'шт', 'Price' => 100.5],
                ['Ref_Key' => 'k2', 'Code' => 'BREAD-1', 'Description' => 'Хлеб', 'Category' => 'Хлеб', 'Unit' => 'шт', 'Price' => 50.0],
            ],
            'Register_StockBalances' => [
                ['Id' => 1, 'Nomenclature_Key' => 'k1', 'Warehouse' => 'Север', 'Quantity' => 10.0, 'Period' => '2026-09-30'],
                ['Id' => 2, 'Nomenclature_Key' => 'k2', 'Warehouse' => 'Юг', 'Quantity' => 4.5, 'Period' => '2026-09-30'],
            ],
            'Document_SalesLines' => [
                $this->sale('2026-09-01', 'MILK-1', 2, 201.0, 150.0, 1),
                $this->sale('2026-09-01', 'BREAD-1', 1, 50.0, 30.0, 2),
                // Две одинаковые по содержанию строки — настоящие, не ошибка: обе должны дойти.
                $this->sale('2026-09-02', 'MILK-1', 1, 100.5, 75.0, 3),
                $this->sale('2026-09-02', 'MILK-1', 1, 100.5, 75.0, 4),
                $this->sale('2026-09-03', 'BREAD-1', 3, 150.0, 90.0, 5),
            ],
            'Catalog_Stores' => [
                ['Code' => 'S1', 'Description' => 'Север', 'City' => 'Омск', 'Format' => 'Экспресс', 'Area_M2' => 1200.5, 'Opened' => '2016-04-11', 'IsDistributionCenter' => 0],
                ['Code' => 'DC', 'Description' => 'РЦ', 'City' => 'Тюмень', 'Format' => 'РЦ', 'Area_M2' => 42000, 'Opened' => '', 'IsDistributionCenter' => 1],
            ],
        ];

        // Боевая витрина до выгрузки: старые данные с меткой.
        $this->warehouse->tables = [
            'sales' => [['date' => '2020-01-01', 'sku' => 'OLD', 'revenue' => 1.0]],
            'stock' => [['sku' => 'OLD']],
            'nomenclature' => [['sku' => 'OLD']],
            'stores' => [['code' => 'OLD']],
        ];
    }

    /** @return array<string, mixed> */
    private function sale(string $day, string $sku, float $quantity, float $amount, float $cost, int $id): array
    {
        return [
            'Period' => $day, 'Code' => $sku, 'Description' => $sku.' товар', 'Category' => 'Кат', 'Warehouse' => 'Север',
            'Document_Number' => 'D-'.$id, 'Quantity' => $quantity, 'Amount' => $amount, 'Cost' => $cost, 'Id' => $id,
        ];
    }

    /** @param  list<string>|null  $entities */
    private function replace(?array $entities = null, int $batchDays = 7): array
    {
        $loader = (new MartLoader($this->source, $this->source, new ExchangeMapping($this->source), $this->warehouse, $this->sync))->batchingDays($batchDays);

        return $loader->replace($this->settings, $entities ?? MartLoader::ENTITIES);
    }

    public function test_everything_in_the_source_reaches_the_warehouse(): void
    {
        $report = $this->replace();

        $this->assertCount(5, $this->warehouse->tables['sales']);
        $this->assertSame(2, count($this->warehouse->tables['nomenclature']));
        $this->assertSame(2, count($this->warehouse->tables['stock']));
        $this->assertSame(2, count($this->warehouse->tables['stores']));
        $this->assertEqualsWithDelta(602.0, array_sum(array_column($this->warehouse->tables['sales'], 'revenue')), 0.001);

        $this->assertTrue($report['verified']);
        $this->assertSame(5, $report['entities']['sales']['rows']);
        $this->assertStringContainsString('5 продаж', $report['summary']);
        $this->assertNull($this->sync->checkpoint(), 'После полной выгрузки докачивать нечего.');
    }

    public function test_identical_lines_are_both_kept(): void
    {
        $this->replace();

        $second = array_values(array_filter($this->warehouse->tables['sales'], static fn (array $row): bool => $row['date'] === '2026-09-02'));

        $this->assertCount(2, $second, 'Одинаковые по содержанию строки продаж настоящие — удалять их нельзя.');
        $this->assertSame([3, 4], array_column($second, 'line_id'), 'По идентификатору строки различимы.');
    }

    public function test_the_live_warehouse_is_untouched_until_everything_matches(): void
    {
        $seen = [];
        $this->source->onStream = function () use (&$seen): void {
            $seen[] = count($this->warehouse->tables['sales']);
        };

        $this->replace();

        // Пока шла заливка, в боевой таблице лежали прежние данные целиком.
        $this->assertNotEmpty($seen);
        $this->assertSame([1], array_values(array_unique($seen)));
        // А прежние данные остались рядом — до следующей выгрузки.
        $this->assertSame('OLD', $this->warehouse->tables['sales_prev'][0]['sku']);
        $this->assertArrayNotHasKey('sales_new', $this->warehouse->tables);
    }

    public function test_a_lost_row_stops_the_load_and_the_live_warehouse_stays_whole(): void
    {
        $this->warehouse->loseRowOnInsert = 99;

        try {
            $this->replace();
            $this->fail('Загрузка с потерянной строкой прошла.');
        } catch (MartMismatchException $exception) {
            $this->assertStringContainsString('2026-09-01', $exception->getMessage());
            $this->assertStringContainsString('строк в источнике', $exception->getMessage());
            $this->assertStringContainsString('не подменена', $exception->getMessage());
        }

        $this->assertSame('OLD', $this->warehouse->tables['sales'][0]['sku'], 'Боевая витрина подменена несверенными данными.');
        $this->assertNotContains('EXCHANGE', array_map(static fn (string $sql): string => strtok($sql, ' '), $this->warehouse->commands));
    }

    public function test_a_day_that_glitched_once_is_reloaded_and_then_matches(): void
    {
        $this->warehouse->loseRowOnInsert = 1;

        $this->replace();

        $this->assertCount(5, $this->warehouse->tables['sales']);
        $this->assertSame(2, $this->source->streamedDays['2026-09-01'], 'Сбойный день перезаливается один раз.');
    }

    public function test_an_interrupted_load_continues_from_the_last_checked_day(): void
    {
        $this->source->failOnDay = '2026-09-03';

        try {
            $this->replace(null, 2);
            $this->fail('Обрыв источника не остановил выгрузку.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('оборвалось', $exception->getMessage());
        }

        $checkpoint = $this->sync->checkpoint();
        $this->assertSame('2026-09-02', $checkpoint['sales_day']);
        $this->assertSame('OLD', $this->warehouse->tables['sales'][0]['sku']);

        $this->source->failOnDay = null;
        $streamed = [];
        $this->source->onStream = static function (string $sql) use (&$streamed): void {
            $streamed[] = $sql;
        };

        $this->replace(null, 2);

        $this->assertCount(5, $this->warehouse->tables['sales']);
        $this->assertSame(1, $this->source->streamedDays['2026-09-01'], 'Сверенный день прочитан заново.');
        $this->assertSame(1, $this->source->streamedDays['2026-09-02'], 'Сверенный день прочитан заново.');
        $this->assertSame([], array_filter($streamed, static fn (string $sql): bool => str_contains($sql, 'Catalog_Nomenclature')), 'Справочник, уже сверенный, загружен второй раз.');
    }

    public function test_a_load_of_another_database_does_not_continue_the_old_one(): void
    {
        $this->source->failOnDay = '2026-09-03';

        try {
            $this->replace();
        } catch (\RuntimeException) {
        }

        $this->settings->update(['mysql_database' => 'another_shop']);
        $this->source->failOnDay = null;

        $this->replace();

        $this->assertSame(2, $this->source->streamedDays['2026-09-01'], 'Выгрузка другой базы продолжила чужую контрольную точку.');
    }

    public function test_a_source_without_line_ids_still_loads(): void
    {
        $this->source->tables['Document_SalesLines'] = array_map(static function (array $row): array {
            unset($row['Id']);

            return $row;
        }, $this->source->tables['Document_SalesLines']);

        $report = $this->replace();

        $this->assertCount(5, $this->warehouse->tables['sales']);
        $this->assertArrayNotHasKey('line_id', $this->warehouse->tables['sales'][0]);
        $this->assertFalse($report['entities']['sales']['line_id']);
    }

    public function test_missing_stores_are_reported_and_do_not_stop_the_rest(): void
    {
        unset($this->source->tables['Catalog_Stores']);

        $report = $this->replace();

        $this->assertCount(5, $this->warehouse->tables['sales']);
        $this->assertSame('OLD', $this->warehouse->tables['stores'][0]['code'], 'Магазины, которых нет в источнике, не должны затирать прежние.');
        $this->assertStringContainsString('магазинов', implode(' ', $report['warnings']));
    }

    public function test_stock_rows_without_a_product_are_not_lost_silently(): void
    {
        $this->source->tables['Register_StockBalances'][] = ['Id' => 3, 'Nomenclature_Key' => 'нет-такого', 'Warehouse' => 'Юг', 'Quantity' => 7.0, 'Period' => '2026-09-30'];

        try {
            $this->replace();
            $this->fail('Остаток без товара в справочнике пропал молча.');
        } catch (MartMismatchException $exception) {
            $this->assertStringContainsString('остатки', $exception->getMessage());
        }

        $this->assertSame('OLD', $this->warehouse->tables['stock'][0]['sku']);
    }

    public function test_every_column_and_table_of_the_source_reaches_the_warehouse(): void
    {
        $this->source->tables['Catalog_Nomenclature'][0]['IsFolder'] = 'true';
        $this->source->tables['Catalog_Nomenclature'][1]['IsFolder'] = 0;
        $this->source->tables['Catalog_Stores'][0]['Ref_Key'] = 'store-1';
        $this->source->tables['Catalog_Stores'][1]['Ref_Key'] = 'store-2';
        $this->source->tables['Catalog_Departments'] = [
            ['Ref_Key' => 'd1', 'Code' => 'D1', 'Description' => 'Молочный'],
            ['Ref_Key' => 'd2', 'Code' => 'D2', 'Description' => 'Хлебный'],
        ];

        $report = $this->replace();

        $catalog = $this->warehouse->tables['nomenclature'];
        $this->assertSame(['k1', 'k2'], array_column($catalog, 'ref_key'));
        $this->assertSame([1, 0], array_column($catalog, 'is_folder'), 'Признак папки читается и словом, и числом.');

        $stock = $this->warehouse->tables['stock'];
        $this->assertSame([1, 2], array_column($stock, 'line_id'));
        $this->assertSame(['2026-09-30', '2026-09-30'], array_column($stock, 'period'));

        $this->assertSame(['store-1', 'store-2'], array_column($this->warehouse->tables['stores'], 'ref_key'));
        $this->assertSame(['Молочный', 'Хлебный'], array_column($this->warehouse->tables['department_list'], 'name'));
        $this->assertSame(['d1', 'd2'], array_column($this->warehouse->tables['department_list'], 'ref_key'));

        $this->assertTrue($report['coverage']['complete']);
        $this->assertStringContainsString('Все таблицы и колонки источника загружены', $report['summary']);
        $this->assertStringContainsString('2 отделов', $report['summary']);
    }

    public function test_what_the_load_does_not_bring_is_named_in_the_report(): void
    {
        $this->source->tables['Catalog_Departments'] = [['Ref_Key' => 'd1', 'Code' => 'D1', 'Description' => 'Молочный']];
        $this->source->tables['Audit_Log'] = [['Id' => 1, 'Text' => 'x']];
        $this->source->tables['Catalog_Nomenclature'][0]['Barcode'] = '4600000000001';
        $this->source->tables['Catalog_Nomenclature'][1]['Barcode'] = '4600000000002';

        $report = $this->replace();

        $this->assertFalse($report['coverage']['complete']);
        $this->assertSame(['Audit_Log'], $report['coverage']['tables_not_loaded']);
        $this->assertSame(['Barcode'], $report['coverage']['columns_not_loaded']['Catalog_Nomenclature']);
        $this->assertStringContainsString('Не загружено: таблицы Audit_Log; колонки Catalog_Nomenclature: Barcode.', $report['summary']);
        $this->assertTrue($report['verified'], 'Строки при этом сверены — это разные вопросы.');
    }

    /** @return list<array<string, mixed>> */
    private function liveDay(string $day): array
    {
        return array_values(array_filter($this->warehouse->tables['sales'], static fn (array $row): bool => $row['date'] === $day));
    }

    private function refresh(string $from, string $to): array
    {
        $loader = new MartLoader($this->source, $this->source, new ExchangeMapping($this->source), $this->warehouse, $this->sync);

        return $loader->refreshSales($this->settings, new \DateTimeImmutable($from), new \DateTimeImmutable($to));
    }

    private function staleLiveDays(): void
    {
        $this->warehouse->tables['sales'] = [
            ['date' => '2026-09-01', 'sku' => 'KEEP', 'revenue' => 5.0, 'quantity' => 1.0, 'cost' => 1.0],
            ['date' => '2026-09-02', 'sku' => 'STALE', 'revenue' => 9.0, 'quantity' => 1.0, 'cost' => 1.0],
            ['date' => '2026-09-04', 'sku' => 'GONE', 'revenue' => 7.0, 'quantity' => 1.0, 'cost' => 1.0],
        ];
    }

    public function test_a_refreshed_window_replaces_only_its_days_with_the_source_rows(): void
    {
        $this->staleLiveDays();

        $result = $this->refresh('2026-09-02', '2026-09-04');

        $this->assertSame(['KEEP'], array_column($this->liveDay('2026-09-01'), 'sku'), 'День вне окна не должен меняться.');
        $this->assertCount(2, $this->liveDay('2026-09-02'));
        $this->assertSame([3, 4], array_column($this->liveDay('2026-09-02'), 'line_id'), 'Номер строки источника сохраняется и при обновлении.');
        $this->assertCount(1, $this->liveDay('2026-09-03'));
        $this->assertSame([], $this->liveDay('2026-09-04'), 'День, опустевший в источнике, опустевает и в витрине.');
        $this->assertSame(3, $result['rows']);
        $this->assertSame(['20260902', '20260903'], $this->warehouse->replacedPartitions);
        $this->assertArrayNotHasKey('sales_stage', $this->warehouse->tables, 'Промежуточная таблица убирается за собой.');
    }

    public function test_an_interrupted_refresh_never_leaves_a_half_loaded_day(): void
    {
        $this->staleLiveDays();
        $this->source->failOnDay = '2026-09-03';

        try {
            $this->refresh('2026-09-02', '2026-09-03');
            $this->fail('Обрыв источника не остановил обновление.');
        } catch (\RuntimeException) {
        }

        // Первый день заменён целиком, второй не тронут вовсе. Половины дня нет нигде.
        $this->assertCount(2, $this->liveDay('2026-09-02'));
        $this->assertArrayNotHasKey('sales_stage', $this->warehouse->tables);
        $this->assertSame(['20260902'], $this->warehouse->replacedPartitions);
    }

    public function test_a_day_that_does_not_match_the_source_is_not_put_into_the_warehouse(): void
    {
        $this->staleLiveDays();
        $this->warehouse->loseRowOnInsert = 3;

        try {
            $this->refresh('2026-09-02', '2026-09-02');
            $this->fail('Несошедшийся день попал в витрину.');
        } catch (MartMismatchException $exception) {
            $this->assertStringContainsString('2026-09-02', $exception->getMessage());
            $this->assertStringContainsString('не тронута', $exception->getMessage());
        }

        $this->assertSame(['STALE'], array_column($this->liveDay('2026-09-02'), 'sku'), 'Боевой день остался прежним, а не наполовину новым.');
        $this->assertSame([], $this->warehouse->replacedPartitions);
    }

    public function test_a_day_that_glitched_once_is_reloaded_before_it_replaces_the_live_one(): void
    {
        $this->staleLiveDays();
        $this->warehouse->loseRowOnInsert = 1;

        $this->refresh('2026-09-02', '2026-09-02');

        $this->assertCount(2, $this->liveDay('2026-09-02'));
        $this->assertSame(['20260902'], $this->warehouse->replacedPartitions);
    }

    public function test_a_source_without_the_catalogue_columns_is_still_refreshed(): void
    {
        $this->staleLiveDays();
        $this->source->tables['Document_SalesLines'] = array_map(static function (array $row): array {
            unset($row['Id']);

            return $row;
        }, $this->source->tables['Document_SalesLines']);

        $this->refresh('2026-09-02', '2026-09-02');

        $this->assertCount(2, $this->liveDay('2026-09-02'));
        $this->assertArrayNotHasKey('line_id', $this->liveDay('2026-09-02')[0]);
    }

    public function test_a_source_with_no_sales_loads_an_empty_period(): void
    {
        $this->source->tables['Document_SalesLines'] = [];
        $this->source->tables['Document_SalesLines'][] = $this->sale('2026-09-01', 'X', 1, 1.0, 1.0, 1);
        $this->source->tables['Document_SalesLines'] = [];

        $report = $this->replace(['nomenclature', 'stock']);

        $this->assertSame(2, $report['entities']['nomenclature']['rows']);
        $this->assertSame('OLD', $this->warehouse->tables['sales'][0]['sku'], 'Не выгружавшаяся сущность не должна меняться.');
    }
}
