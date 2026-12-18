<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCategory;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\ReceiptLookupTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Показ чека: сам чек и его товары, а не число чеков.
 *
 * Найдено живым вопросом «покажи мне один чек на сумму больше 1500, что за товары покупал»: ответом шло «3044» — число
 * чеков. Инструмент выбирает чек по названному правилу, считает сумму чека по его позициям и честно говорит, сколько
 * подходящих чеков было, а ограниченной роли показывает только её позиции.
 */
class ReceiptLookupToolTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    public array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Carbon::setTestNow('2026-12-10 12:00:00');
    }

    private function user(string $role, string ...$categories): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findByName($role));

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
        }

        return $user;
    }

    /**
     * Витрина с заготовленными ответами: отказывает запросу без условия по категориям, как настоящая проверка.
     *
     * @param  list<array<string, mixed>>  $receipts
     * @param  list<array<string, mixed>>  $lines
     */
    private function tool(array $receipts, array $lines, int $matched): ReceiptLookupTool
    {
        $test = $this;

        $warehouse = new class($test, $receipts, $lines, $matched) extends ClickHouseService
        {
            /** @param list<array<string, mixed>> $receipts @param list<array<string, mixed>> $lines */
            public function __construct(private readonly ReceiptLookupToolTest $test, private readonly array $receipts, private readonly array $lines, private readonly int $matched) {}

            public function readQuery(string $query): array
            {
                CategoryScope::assertScoped($query);
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
                $this->test->queries[] = $query;

                return match (true) {
                    str_contains($query, 'min(date)') && ! str_contains($query, 'document_id') => [['first_date' => '2026-09-05', 'last_date' => '2026-12-09', 'rows' => 1000]],
                    str_contains($query, 'AS day, count() AS lines') && ! str_contains($query, 'document_id') => [],
                    str_contains($query, 'SELECT count() AS n FROM (SELECT document_id') => [['n' => $this->matched]],
                    str_contains($query, 'GROUP BY document_id, product_name') => $this->lines,
                    str_contains($query, 'GROUP BY document_id') => $this->receipts,
                    default => [],
                };
            }
        };

        $schema = new AnalyticsSchema;

        return new ReceiptLookupTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function oneReceipt(): array
    {
        return [
            [['document_id' => 'abc-1', 'day' => '2026-12-09', 'store' => 'Магазин Амид- 6 (Бунафша)', 'total' => '2400.5', 'lines' => '3']],
            [
                ['document_id' => 'abc-1', 'product_name' => 'Сыр', 'quantity' => '2', 'revenue' => '1500.5'],
                ['document_id' => 'abc-1', 'product_name' => 'Конфеты весовые', 'quantity' => '35.836', 'revenue' => '900'],
            ],
        ];
    }

    public function test_it_shows_the_receipt_with_its_products_and_the_exact_numbers(): void
    {
        [$receipts, $lines] = $this->oneReceipt();
        $tool = $this->tool($receipts, $lines, 3044);

        $result = $tool->execute(['total_gt' => 1500, 'period' => 'last_30_days', 'limit' => 1], $this->user('admin'));

        $this->assertTrue($result['success']);
        $data = $result['data'];
        $this->assertTrue($data['found']);
        $this->assertSame(3044, $data['matched_receipts']);
        $this->assertSame('abc-1', $data['receipts'][0]['document_id']);
        $this->assertSame(2400.5, $data['receipts'][0]['total']);
        $this->assertSame(35.836, $data['receipts'][0]['lines'][1]['quantity'], 'вес не округляется до сотых');
        $conclusion = $data['conclusion'];
        $this->assertStringContainsString("```receipt\n", $conclusion, 'чек — кассовая лента в блоке receipt');
        $this->assertStringContainsString('№ abc-1', $conclusion);
        $this->assertStringContainsString('Дата: 09.12.2026', $conclusion);
        $this->assertStringContainsString('МАГАЗИН АМИД- 6 (БУНАФША)', $conclusion);
        $this->assertMatchesRegularExpression('/35,84 ед\. × 25,\d{2}\s+900,00\n/u', $conclusion);
        $this->assertMatchesRegularExpression('/ИТОГО\s+2\s?400,50/u', $conclusion);
        $this->assertStringContainsString('3 044', $conclusion);
        $this->assertStringContainsString('больше 1 500', $conclusion);
        $this->assertStringContainsString('ближе всего к названному порогу', $conclusion);
        $this->assertTrue($data['catalog_answer'], 'текст чека — сам ответ: модель его не пересказывает');
        $this->assertSame(25.11, $data['receipts'][0]['lines'][1]['unit_price'], 'цена за единицу: сумма ÷ количество');
        preg_match('/```receipt\n(.*?)\n```/su', $conclusion, $tape);

        foreach (explode("\n", $tape[1] ?? '') as $line) {
            $this->assertLessThanOrEqual(36, mb_strlen($line), 'строка ленты не шире окна чата');
        }
        $this->assertDoesNotMatchRegularExpression('/\d,\d{3}(?!\d)/u', $data['conclusion'], 'запятая и ровно три цифры читаются как разряды тысяч');
        $this->assertTrue($data['catalog_answer'], 'текст чека — сам ответ: модель его не пересказывает');
        $this->assertStringContainsString('3 044', $data['conclusion']);
        $this->assertStringContainsString('больше 1 500', $data['conclusion']);
        $this->assertStringContainsString('ближе всего к названному порогу', $data['conclusion']);
    }

    public function test_a_longer_request_lists_the_rest_in_one_line_each_and_shows_products_only_for_the_first_five(): void
    {
        $receipts = [];

        foreach (range(1, 7) as $n) {
            $receipts[] = ['document_id' => "doc-{$n}", 'day' => '2026-12-09', 'store' => 'Магазин Амид- 6 (Бунафша)', 'total' => (string) (3000 - $n), 'lines' => '2'];
        }

        $lines = array_map(static fn (int $n): array => ['document_id' => "doc-{$n}", 'product_name' => "Товар {$n}", 'quantity' => '1', 'revenue' => (string) (3000 - $n)], range(1, 5));
        $result = $this->tool($receipts, $lines, 77)->execute(['total_gt' => 1500, 'period' => 'last_30_days', 'limit' => 7], $this->user('admin'));

        $data = $result['data'];
        $this->assertCount(7, $data['receipts']);
        $this->assertTrue($data['receipts'][4]['with_lines']);
        $this->assertFalse($data['receipts'][5]['with_lines']);
        $this->assertStringContainsString('Остальные подходящие чеки', $data['conclusion']);
        $this->assertStringContainsString('(чек doc-7)', $data['conclusion']);
        $this->assertStringContainsString('Товар 5', $data['conclusion']);
        $this->assertStringNotContainsString('Товар 6', $data['conclusion']);
    }

    /**
     * Найдено живым вопросом «покажи топ 5 больших чек и что за товары покупал»: отвечалось числом чеков и популярными товарами.
     * Рейтинг по размеру берёт чеки по сумме, а не по близости к порогу, и показывает товары каждого из пяти.
     */
    public function test_a_ranking_takes_the_largest_or_smallest_receipts_by_total_and_says_so(): void
    {
        [$receipts, $lines] = $this->oneReceipt();
        $tool = $this->tool($receipts, $lines, 3044);

        $largest = $tool->execute(['order' => 'largest', 'limit' => 5, 'period' => 'last_30_days'], $this->user('admin'));
        $select = collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'GROUP BY document_id') && str_contains($q, 'LIMIT 5'));
        $this->assertNotNull($select);
        $this->assertStringContainsString('ORDER BY total DESC, day DESC, document_id ASC LIMIT 5', $select);
        $this->assertStringNotContainsString('abs(total', $select);
        $this->assertStringContainsString('самый крупный', $largest['data']['selection_rule'].' '.$tool->execute(['order' => 'largest', 'period' => 'last_30_days'], $this->user('admin'))['data']['selection_rule']);

        $this->queries = [];
        $smallest = $tool->execute(['order' => 'smallest', 'limit' => 2, 'period' => 'last_30_days'], $this->user('admin'));
        $select = collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'LIMIT 2'));
        $this->assertStringContainsString('ORDER BY total ASC, day DESC, document_id ASC LIMIT 2', (string) $select);
        $this->assertStringContainsString('самых мелких', $smallest['data']['selection_rule']);

        $this->queries = [];
        $tool->execute(['order' => 'nonsense', 'total_gt' => 1500, 'period' => 'last_30_days'], $this->user('admin'));
        $this->assertNotNull(collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'ORDER BY abs(total - 1500)')), 'неизвестный порядок — прежнее правило');
    }

    public function test_the_threshold_and_the_selection_rule_reach_the_query(): void
    {
        [$receipts, $lines] = $this->oneReceipt();
        $tool = $this->tool($receipts, $lines, 1);

        $tool->execute(['total_gte' => 100, 'total_lt' => 5000, 'period' => 'last_30_days', 'warehouse' => 'Магазин Амид- 6 (Бунафша)'], $this->user('admin'));

        $select = collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'ORDER BY abs(total'));
        $this->assertNotNull($select);
        $this->assertStringContainsString('HAVING round(sum(revenue), 2) >= 100 AND round(sum(revenue), 2) < 5000', $select);
        // Между порогами 100 и 5000 чек выбирается ближе всего к середине диапазона (2550), при равенстве — более поздний.
        $this->assertStringContainsString('ORDER BY abs(total - 2550) ASC, day DESC, document_id ASC LIMIT 1', $select);
        $this->assertStringContainsString("warehouse = 'Магазин Амид- 6 (Бунафша)'", $select);
        $this->assertStringContainsString("document_id != ''", $select);
    }

    /**
     * Найдено по живому ответу: «один чек на сумму больше 1500» показал самый крупный чек дня (24 660,89). Спрашивали
     * обычный чек чуть выше порога, поэтому берётся ближайший к порогу.
     */
    public function test_a_threshold_picks_the_receipt_closest_to_it_not_the_biggest(): void
    {
        [$receipts, $lines] = $this->oneReceipt();
        $tool = $this->tool($receipts, $lines, 3044);

        $tool->execute(['total_gt' => 1500, 'period' => 'last_30_days'], $this->user('admin'));
        $above = collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'ORDER BY abs(total'));
        $this->assertStringContainsString('ORDER BY abs(total - 1500) ASC, day DESC, document_id ASC', (string) $above);

        $this->queries = [];
        $tool->execute(['total_lt' => 300, 'period' => 'last_30_days'], $this->user('admin'));
        $below = collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'ORDER BY abs(total'));
        $this->assertStringContainsString('HAVING round(sum(revenue), 2) < 300', (string) $below);
        $this->assertStringContainsString('ORDER BY abs(total - 300) ASC', (string) $below);

        $this->queries = [];
        $tool->execute(['period' => 'last_30_days'], $this->user('admin'));
        $this->assertNotNull(collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'round(avg(total), 2)')), 'без порога — ближайший к среднему чеку');
    }

    public function test_several_stores_are_an_in_list_and_one_store_an_equality(): void
    {
        [$receipts, $lines] = $this->oneReceipt();
        $tool = $this->tool($receipts, $lines, 1);

        $tool->execute(['total_gt' => 100, 'period' => 'last_30_days', 'warehouses' => ['Магазин Амид- 5 (19 мкр.)', 'Магазин Амид- 8 (Спутник)']], $this->user('admin'));
        $select = collect($this->queries)->first(fn (string $q): bool => str_contains($q, 'ORDER BY abs(total'));

        $this->assertStringContainsString("warehouse IN ('Магазин Амид- 5 (19 мкр.)', 'Магазин Амид- 8 (Спутник)')", (string) $select);
    }

    public function test_no_matching_receipt_is_an_honest_empty_answer_not_a_made_up_one(): void
    {
        $result = $this->tool([], [], 0)->execute(['total_gt' => 999999, 'period' => 'last_30_days'], $this->user('admin'));

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['found']);
        $this->assertSame(0, $result['data']['matched_receipts']);
        $this->assertStringContainsString('нет', $result['data']['conclusion']);
        $this->assertStringContainsString('не описывай покупки по памяти', $result['data']['conclusion']);
    }

    public function test_a_category_manager_sees_only_his_categories_in_both_queries(): void
    {
        [$receipts, $lines] = $this->oneReceipt();
        $tool = $this->tool($receipts, $lines, 2);
        $manager = $this->user('category-manager', 'Игрушки');

        $this->assertTrue($tool->authorized($manager), 'инструмент доказан тестом и открыт ограниченной роли');

        $result = AccessScope::runFor($manager, fn (): array => $tool->execute(['total_gt' => 1500, 'period' => 'last_30_days'], $manager));

        $this->assertTrue($result['success']);
        $receiptQueries = array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'document_id')));
        $this->assertNotSame([], $receiptQueries);

        foreach ($receiptQueries as $query) {
            $this->assertStringContainsString("category IN ('Игрушки')", $query);
        }
    }

    public function test_a_role_without_analytics_cannot_use_it(): void
    {
        $this->assertFalse($this->tool([], [], 0)->authorized($this->user('client')));
    }
}
