<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Data\ClickHouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Окно «что залежалось» для строки склада или магазина в таблице залежавшегося.
 *
 * Живой вопрос «какие товары залежались» отвечал артикулами без единого слова о том, где они лежат.
 */
final class StoreDeadStockTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Cache::put('analytics:data-freshness', [
            'sales_first_date' => '2026-09-06',
            'sales_last_date' => '2026-12-04',
            'sales_rows' => 100,
            'stock_updated_at' => null,
            'stock_balance_date' => null,
            'lag_days' => 0,
            'checked_at' => '2026-12-04 10:00:00',
            'available' => true,
        ], 300);
    }

    private function user(string $role = 'admin'): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  ответ на перечень залежавшегося
     * @param  list<array<string, mixed>>  $virtualRows  ответ на запрос об исключённом условном остатке 1С
     */
    private function mart(array $rows, array $virtualRows = []): void
    {
        $mart = $this->createMock(ClickHouseService::class);
        $mart->method('readQuery')->willReturnCallback(function (string $sql) use ($rows, $virtualRows): array {
            $this->queries[] = $sql;

            return str_contains($sql, 'virtual_pairs') ? $virtualRows : $rows;
        });
        $this->app->instance(ClickHouseService::class, $mart);
    }

    /** @return list<string> запросы перечня: без запроса об условном остатке */
    private function listQueries(): array
    {
        return array_values(array_filter($this->queries, static fn (string $sql): bool => ! str_contains($sql, 'virtual_pairs')));
    }

    /** @return array<string, string> */
    private function body(): array
    {
        return ['store' => 'Центральный склад', 'start' => '2026-09-06', 'end' => '2026-12-04'];
    }

    public function test_it_lists_what_lies_there_with_the_price_only_where_it_is_known(): void
    {
        $this->mart([
            ['sku' => 'A', 'product_name' => 'Сетка мешок', 'category' => 'Хозтовары', 'available' => '2500', 'stock_value' => '0'],
            ['sku' => 'B', 'product_name' => 'Язык говяжий', 'category' => 'Мясо', 'available' => '10', 'stock_value' => '1900'],
        ]);

        $response = $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), $this->body())->assertOk();

        $response->assertJsonPath('store', 'Центральный склад')
            ->assertJsonPath('period.start', '2026-09-06')
            ->assertJsonPath('data_last', '2026-12-04')
            ->assertJsonPath('items.0.product', 'Сетка мешок')
            ->assertJsonPath('items.0.unit_cost', null)
            ->assertJsonPath('items.0.value', null)
            ->assertJsonPath('items.1.unit_cost', 190)
            ->assertJsonPath('items.1.value', 1900)
            ->assertJsonPath('totals.positions', 2)
            ->assertJsonPath('totals.quantity', 2510)
            ->assertJsonPath('totals.value', 1900);

        $this->assertStringContainsString('НИ В ОДНОМ магазине', (string) $response->json('method'));
    }

    public function test_when_no_price_is_known_the_total_value_is_absent_not_zero(): void
    {
        $this->mart([['sku' => 'A', 'product_name' => 'Сетка', 'category' => 'К', 'available' => '5', 'stock_value' => '0']]);

        $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), $this->body())
            ->assertOk()
            ->assertJsonPath('totals.value', null);
    }

    public function test_the_query_takes_the_exact_store_and_goods_unsold_everywhere_in_the_period(): void
    {
        $this->mart([]);

        $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), [
            'store' => "Магазин О'Хара",
            'start' => '2026-11-01',
            'end' => '2026-11-30',
        ])->assertOk()->assertJsonPath('items', [])->assertJsonPath('totals.positions', 0);

        $this->assertCount(1, $this->listQueries());
        $sql = $this->listQueries()[0];
        $this->assertStringContainsString("warehouse = 'Магазин О\\'Хара'", $sql);
        $this->assertStringContainsString("date >= '2026-11-01' AND date <= '2026-11-30'", $sql);
        $this->assertStringContainsString('HAVING sum(quantity) <> 0', $sql, 'товар, проданный где-то в сети, залежавшимся не считается');
        $this->assertStringContainsString('st.stock_available > 0', $sql);
        $this->assertStringContainsString('sum(quantity * unit_cost)', $sql, 'стоимость залежавшегося — по себестоимости, а не по цене продажи');
    }

    public function test_only_the_first_rows_are_sent_but_the_totals_count_all(): void
    {
        $rows = [];

        for ($i = 1; $i <= 350; $i++) {
            $rows[] = ['sku' => "S{$i}", 'product_name' => "Товар {$i}", 'category' => 'К', 'available' => '1', 'stock_value' => '0'];
        }

        $this->mart($rows);

        $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), $this->body())
            ->assertOk()
            ->assertJsonCount(300, 'items')
            ->assertJsonPath('totals.positions', 350)
            ->assertJsonPath('totals.shown', 300);
    }

    public function test_the_list_leaves_out_the_virtual_1c_layer_and_the_exclusion_is_disclosed(): void
    {
        $this->mart(
            [['sku' => 'B', 'product_name' => 'Сетка', 'category' => 'Хозтовары', 'available' => '7', 'stock_value' => '0']],
            [['virtual_pairs' => '12', 'virtual_articles' => '9', 'virtual_units' => '119950.5']],
        );

        $response = $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), $this->body())->assertOk();

        $response->assertJsonPath('totals.positions', 1)
            ->assertJsonPath('totals.virtual_excluded.positions', 12)
            ->assertJsonPath('totals.virtual_excluded.articles', 9)
            ->assertJsonPath('totals.virtual_excluded.quantity', 119950.5);

        $this->assertStringContainsString('Условный остаток 1С', (string) $response->json('method'));
        $this->assertStringContainsString('от 9 000 ед.', (string) $response->json('totals.virtual_excluded.rule'));

        $listSql = $this->listQueries()[0];
        $this->assertStringContainsString('NOT (quantity >= 9000 AND warehouse IN (SELECT DISTINCT warehouse FROM', $listSql, 'условный слой в перечень не попадает');
        $this->assertStringContainsString("category NOT IN ('Хозяйственные товары для расхода Магазинов', 'Драже')", $listSql, 'расходники не исключаются');

        $disclosureSql = collect($this->queries)->first(static fn (string $sql): bool => str_contains($sql, 'virtual_pairs'));
        $this->assertStringContainsString("warehouse = 'Центральный склад'", $disclosureSql);
        $this->assertStringContainsString('HAVING sum(quantity) <> 0', $disclosureSql, 'исключено только то, что не продано нигде в сети');
    }

    public function test_the_rule_can_be_switched_off_and_then_nothing_is_excluded(): void
    {
        config(['chat.virtual_stock.min_quantity' => 0]);
        $this->mart([['sku' => 'B', 'product_name' => 'Торт', 'category' => 'Торты', 'available' => '10000', 'stock_value' => '0']]);

        $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), $this->body())
            ->assertOk()
            ->assertJsonPath('totals.positions', 1)
            ->assertJsonPath('totals.virtual_excluded.positions', 0);

        $this->assertCount(1, $this->queries, 'при отключённом правиле запроса об условном остатке нет');
        $this->assertStringNotContainsString('quantity >= ', $this->queries[0]);
    }

    public function test_the_input_is_validated_and_a_guest_has_no_access(): void
    {
        $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), [])->assertStatus(422)->assertJsonValidationErrors(['store', 'start', 'end']);
        auth()->logout();
        $this->postJson(route('chat.store-dead-stock'), $this->body())->assertUnauthorized();
    }

    public function test_a_user_without_the_warehouse_right_is_refused_and_nothing_is_read(): void
    {
        $this->mart([]);

        $this->actingAs($this->user('client'))->postJson(route('chat.store-dead-stock'), $this->body())->assertForbidden();
        $this->assertSame([], $this->queries);
    }

    public function test_an_unavailable_source_is_reported_plainly(): void
    {
        $mart = $this->createMock(ClickHouseService::class);
        $mart->method('readQuery')->willThrowException(DataSourceUnavailableException::clickHouse());
        $this->app->instance(ClickHouseService::class, $mart);

        $this->actingAs($this->user())->postJson(route('chat.store-dead-stock'), $this->body())
            ->assertStatus(503)
            ->assertJsonPath('message', 'Источник данных временно недоступен. Повторите попытку позже.');
    }

    public function test_an_uploaded_file_is_not_answered_from_the_mart(): void
    {
        $user = $this->user();
        UploadedDataset::factory()->create(['user_id' => $user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);
        $this->mart([]);

        $this->actingAs($user)->postJson(route('chat.store-dead-stock'), $this->body())->assertStatus(409);
        $this->assertSame([], $this->queries);
    }
}
