<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Models\OneCSetting;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\TableGroups;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Группы таблиц по смыслу: каждая таблица схемы в одной группе, наполнение берётся из витрины, непроверенное не выдаётся за «нет».
 */
class TableGroupsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @param  array<string, int>  $rows  таблица => число строк; таблиц, которых здесь нет, в витрине нет
     * @param  list<string>  $failOn  таблицы, на которых источник перестаёт отвечать
     */
    private function warehouse(array $rows, array $failOn = []): ClickHouseService
    {
        return new class($rows, $failOn) extends ClickHouseService
        {
            /** @var list<string> */
            public array $queries = [];

            /** @param array<string, int> $rows @param list<string> $failOn */
            public function __construct(private readonly array $rows, private readonly array $failOn)
            {
                parent::__construct();
            }

            public function readQuery(string $query): array
            {
                $this->queries[] = $query;
                preg_match('/FROM \S+\.(\w+)/', $query, $m);
                $table = $m[1];

                if (in_array($table, $this->failOn, true)) {
                    throw DataSourceUnavailableException::clickHouse('нет соединения', DataSourceUnavailableException::REASON_NETWORK);
                }

                if (! isset($this->rows[$table])) {
                    throw DataSourceUnavailableException::clickHouse('Table does not exist', DataSourceUnavailableException::REASON_SCHEMA_MISSING);
                }

                return str_contains($query, 'max(') ? [['d' => '2026-12-10']] : [['n' => $this->rows[$table]]];
            }
        };
    }

    private function tableGroups(ClickHouseService $warehouse): TableGroups
    {
        return new TableGroups(new AnalyticsSchema, $warehouse);
    }

    public function test_every_table_of_the_schema_is_in_exactly_one_group(): void
    {
        $schema = new AnalyticsSchema;
        $placed = [];

        foreach ($this->tableGroups($this->warehouse([]))->groups() as $group) {
            foreach ($group['tables'] as $table) {
                $placed[] = $table;
            }
        }

        $this->assertEqualsCanonicalizing($schema->tables(), $placed);
        $this->assertSame(array_unique($placed), $placed, 'таблица попала в две группы');
        $this->assertNotContains(TableGroups::OTHER, array_column($this->tableGroups($this->warehouse([]))->groups(), 'id'), 'в конфигурации остались таблицы без группы');
    }

    public function test_a_table_without_a_group_lands_in_other_instead_of_disappearing(): void
    {
        config(['semantic-layer.table_groups.sales.tables' => ['sales']]);

        $groups = $this->tableGroups($this->warehouse([]));
        $other = collect($groups->groups())->firstWhere('id', TableGroups::OTHER);

        $this->assertNotNull($other);
        $this->assertContains('orders', $other['tables']);
        $this->assertSame(TableGroups::OTHER, $groups->groupOf('orders'));
        $this->assertNull($groups->groupOf('нет_такой'));
    }

    public function test_unknown_tables_in_the_config_are_ignored(): void
    {
        config(['semantic-layer.table_groups.sales.tables' => ['sales', 'такой_таблицы_нет']]);

        $this->assertSame(['sales'], $this->tableGroups($this->warehouse([]))->groups()[0]['tables']);
    }

    public function test_the_snapshot_tells_present_empty_and_absent_tables_apart(): void
    {
        $snapshot = $this->tableGroups($this->warehouse(['sales' => 1200, 'orders' => 0]))->snapshot(fresh: true);
        $sales = collect($snapshot['groups'])->firstWhere('id', 'sales');
        $byName = collect($sales['tables'])->keyBy('name');

        $this->assertSame(TableGroups::PRESENT, $byName['sales']['state']);
        $this->assertSame(1200, $byName['sales']['rows']);
        $this->assertSame('2026-12-10', $byName['sales']['last_date']);
        $this->assertSame(TableGroups::EMPTY, $byName['orders']['state']);
        $this->assertSame(TableGroups::ABSENT, $byName['cash_shifts']['state']);
        $this->assertSame(TableGroups::PARTIAL, $sales['state']);
        $this->assertSame(1, $sales['present']);
        $this->assertSame(7, $sales['total']);
        $this->assertSame(TableGroups::ABSENT, collect($snapshot['groups'])->firstWhere('id', 'accounting')['state']);
    }

    public function test_the_panel_explains_empty_customer_orders_for_sql_server_only(): void
    {
        $tableGroups = $this->tableGroups($this->warehouse(['sales' => 12, 'orders' => 0]))->snapshot(fresh: true);
        $settings = new OneCSetting(['sql_driver' => 'sqlsrv']);

        $this->view('admin.one-c._groups', compact('tableGroups', 'settings'))
            ->assertSee('Суммы и статусы заказов клиентов не подключены к загрузке из SQL Server')
            ->assertSee('Движения товаров по заказам учитываются отдельно.');

        $this->view('admin.one-c._groups', compact('tableGroups'))
            ->assertDontSee('не подключены к загрузке из SQL Server')
            ->assertSee('пока нет строк');
    }

    public function test_an_unreachable_source_is_not_reported_as_a_missing_table_and_probing_stops(): void
    {
        $warehouse = $this->warehouse(['sales' => 5], failOn: ['orders']);
        $snapshot = $this->tableGroups($warehouse)->snapshot(fresh: true);
        $sales = collect($snapshot['groups'])->firstWhere('id', 'sales');
        $byName = collect($sales['tables'])->keyBy('name');

        $this->assertSame(TableGroups::PRESENT, $byName['sales']['state']);
        $this->assertSame(TableGroups::UNKNOWN, $byName['orders']['state']);
        $this->assertSame(TableGroups::UNKNOWN, $byName['cash_shifts']['state']);
        $this->assertSame(TableGroups::UNKNOWN, $sales['state']);
        $this->assertNotContains(TableGroups::ABSENT, array_column(array_merge(...array_column($snapshot['groups'], 'tables')), 'state'));
        // sales: два запроса (строки и дата), orders: один неудачный; дальше опрос прекращён.
        $this->assertCount(3, $warehouse->queries);
        $this->assertNull(Cache::get('semantic.table_groups'), 'непроверенный результат не должен запоминаться');
    }

    public function test_a_complete_snapshot_is_cached_and_reused(): void
    {
        $warehouse = $this->warehouse(['sales' => 5]);
        $groups = $this->tableGroups($warehouse);

        $groups->snapshot(fresh: true);
        $queries = count($warehouse->queries);
        $groups->snapshot();

        $this->assertCount($queries, $warehouse->queries);
        $this->assertNotNull($groups->cached());
        $groups->forget();
        $this->assertNull($groups->cached());
    }

    public function test_the_catalog_names_only_groups_with_available_tables(): void
    {
        $groups = $this->tableGroups($this->warehouse(['sales' => 5, 'stock' => 3]));
        $catalog = $groups->catalog($groups->snapshot(fresh: true));

        $this->assertSame(['sales', 'stock'], array_column($catalog, 'group'));
        $sales = $catalog[0]['tables'][0];
        $this->assertSame('sales', $sales['table']);
        $this->assertContains('Выручка', $sales['measures']);
        $this->assertSame(['sales'], array_column($catalog[0]['tables'], 'table'));
    }

    public function test_the_console_command_prints_groups_and_fails_when_something_was_not_checked(): void
    {
        $this->app->instance(ClickHouseService::class, $this->warehouse(['sales' => 5]));

        $this->artisan('semantic:groups')
            ->expectsOutputToContain('Продажи и покупатели')
            ->expectsOutputToContain('нет данных')
            ->assertSuccessful();

        Cache::flush();
        $this->app->instance(ClickHouseService::class, $this->warehouse(['sales' => 5], failOn: ['orders']));

        $this->artisan('semantic:groups')
            ->expectsOutputToContain('проверить не удалось')
            ->assertFailed();
    }
}
