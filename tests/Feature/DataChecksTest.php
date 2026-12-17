<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\KnowsTheStores;
use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Models\UserCategory;
use App\Models\UserStoreScope;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataChecks;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\Provenance;
use App\Services\Analytics\QueryCompiler;
use App\Services\Analytics\SemanticLayer;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\PivotQueryTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeAllStores;
use Tests\TestCase;

/**
 * Реестр проверок качества данных (C4, C7): себестоимость, условные слои остатка, отрицательные остатки, внутренние
 * поставщики, новые магазины. Пороги, списки и фразы оговорок читаются из слоя, а не из кода; проверка, не пройденная
 * так, что вывод нельзя подавать как факт, снимает с вывода этот статус.
 */
final class DataChecksTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    public array $queries = [];

    /**
     * Ответы на запросы проверок: ключ — признак запроса, значение — строка результата, строки либо исключение.
     *
     * @var array<string, array<string, mixed>|\Throwable|list<array<string, mixed>>>
     */
    public array $facts = [];

    /** @var array<string, list<string>> значения разрезов основного запроса */
    public array $dimensionValues = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        Carbon::setTestNow('2026-12-04');
        config(['chat.virtual_stock.min_quantity' => 9000, 'chat.virtual_stock.genuine_categories' => ['Расходники']]);
        $this->facts = [];
        $this->dimensionValues = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function warehouse(): ClickHouseService
    {
        $test = $this;

        return new class($test) extends ClickHouseService
        {
            public function __construct(private readonly DataChecksTest $test) {}

            public function readQuery(string $query): array
            {
                AccessScope::assertScoped($query);
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
                $this->test->queries[] = $query;

                foreach ($this->test->facts as $needle => $answer) {
                    if (str_contains($query, $needle)) {
                        if ($answer instanceof \Throwable) {
                            throw $answer;
                        }

                        return array_is_list($answer) ? $answer : [$answer];
                    }
                }

                if (str_contains($query, 'min(date)') && ! str_contains($query, 'AS first_date')) {
                    return [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]];
                }

                if (str_starts_with($query, 'SELECT ') && preg_match_all('/\bAS\s+((?:d|m)_\w+)/', $query, $found) > 0) {
                    return $this->test->mainRows($found[1]);
                }

                return [];
            }
        };
    }

    /**
     * Строки основного запроса: у каждого разреза — свои значения, у каждого показателя — число.
     *
     * @param  list<string>  $aliases
     * @return list<array<string, mixed>>
     */
    public function mainRows(array $aliases): array
    {
        $dimension = null;

        foreach ($aliases as $alias) {
            if (str_starts_with($alias, 'd_')) {
                $dimension = $alias;
            }
        }

        $values = $dimension === null ? [null] : ($this->dimensionValues[$dimension] ?? ['Значение']);
        $rows = [];

        foreach ($values as $position => $value) {
            $row = [];

            foreach ($aliases as $alias) {
                $row[$alias] = str_starts_with($alias, 'd_') ? ($alias === $dimension ? $value : 'Значение') : 1000.0 - $position * 100;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function pivot(ClickHouseService $warehouse): PivotQueryTool
    {
        $schema = new AnalyticsSchema;

        return new PivotQueryTool(
            $schema,
            new QueryCompiler($schema),
            new PeriodResolver,
            $warehouse,
            new DataFreshnessProbe($warehouse, $schema),
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function ask(array $arguments, ?User $user = null): array
    {
        $this->queries = [];
        $user ??= $this->admin();

        return $this->pivot($this->warehouse())->execute($arguments, $user);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function margin(): array
    {
        return ['table' => 'sales', 'measures' => ['margin'], 'dimensions' => ['product_name'], 'period' => 'last_30_days'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function check(array $result, string $id): ?array
    {
        foreach ($result['provenance']['checks'] ?? [] as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }

        return null;
    }

    /**
     * Ответ на запрос проверки себестоимости: доля выручки без себестоимости задана числами.
     *
     * @return array<string, float|int>
     */
    private function costRow(float $revenue, float $uncostedRevenue, int $lines = 20000, int $uncostedLines = 768): array
    {
        return [
            'revenue_sum' => $revenue,
            'uncosted_revenue' => $uncostedRevenue,
            'costed_revenue' => $revenue - $uncostedRevenue,
            'costed_margin' => ($revenue - $uncostedRevenue) * 0.2,
            'line_count' => $lines,
            'uncosted_lines' => $uncostedLines,
        ];
    }

    // -------------------------------------------------------------------------------------------------------------
    // Реестр в слое
    // -------------------------------------------------------------------------------------------------------------

    public function test_the_registry_lives_in_the_layer_with_thresholds_and_phrases_in_three_languages(): void
    {
        $layer = new SemanticLayer(new AnalyticsSchema);

        $this->assertSame(['partial_last_day', 'stale_mart', 'zero_cost', 'new_store'], $layer->checksFor('sales'));
        $this->assertSame(['stale_mart', 'virtual_stock', 'negative_stock'], $layer->checksFor('stock'));
        $this->assertSame(['stale_mart', 'internal_suppliers'], $layer->checksFor('purchases'));

        $this->assertTrue($layer->checkBlocksConclusion('zero_cost'));
        $this->assertTrue($layer->checkBlocksConclusion('virtual_stock'));
        $this->assertFalse($layer->checkBlocksConclusion('negative_stock'));
        $this->assertFalse($layer->checkBlocksConclusion('internal_suppliers'));
        $this->assertFalse($layer->checkBlocksConclusion('no_such_check'));

        foreach (['zero_cost', 'virtual_stock', 'negative_stock', 'internal_suppliers', 'new_store'] as $id) {
            foreach (['ru', 'tg', 'en'] as $language) {
                $this->assertNotSame('', $layer->caveatText($id, $language), $id.'/'.$language);
            }
        }

        // Язык без перевода — русская фраза, неизвестная проверка — пусто.
        $this->assertSame($layer->caveatText('zero_cost', 'ru'), $layer->caveatText('zero_cost', 'fr'));
        $this->assertSame('', $layer->caveatText('no_such_check'));
        $this->assertSame(0.30, $layer->checkSetting('zero_cost', 'fail_share'));
    }

    public function test_the_metrics_of_a_result_carry_the_caveat_phrases_for_every_language(): void
    {
        $result = $this->ask($this->margin());
        $metric = $result['provenance']['metrics'][0];

        $this->assertSame('margin', $metric['id']);
        $this->assertContains('zero_cost', $metric['caveats']);
        $this->assertSame(['ru', 'tg', 'en'], array_keys($metric['caveat_texts']['zero_cost']));
        $this->assertStringContainsString('маржа равна выручке', $metric['caveat_texts']['zero_cost']['ru']);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Себестоимость (DATA-017)
    // -------------------------------------------------------------------------------------------------------------

    public function test_a_margin_answer_names_the_share_of_revenue_without_cost(): void
    {
        // Живые числа аудита: 28,5 млн из 345,0 млн выручки — строки без себестоимости.
        $this->facts['AS uncosted_revenue'] = $this->costRow(345_000_000.0, 28_500_000.0, 771_571 + 20_000_000, 771_571);

        $result = $this->ask($this->margin());
        $check = $this->check($result, 'zero_cost');

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('warn', $check['status']);
        $this->assertSame('flagged', $check['handled']);
        $this->assertSame(['margin'], $check['affects']);
        $this->assertStringContainsString('8,3 %', $check['detail']);
        $this->assertStringContainsString('По строкам с известной себестоимостью', $check['detail']);
        $this->assertStringContainsString('Проверка данных «zero_cost»', $result['data']['answer_guidance']);
        $this->assertSame([], $result['provenance']['conclusion_blocked_by']);
        $this->assertArrayNotHasKey('conclusion_is_fact', $result['data'], 'Предупреждение не снимает статус факта.');
        $this->assertSame(0.0826, round($result['data']['data_checks'][0]['facts']['uncosted_revenue_share'], 4));
    }

    public function test_a_margin_over_mostly_uncosted_rows_is_not_presented_as_a_fact(): void
    {
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 450_000.0, 1000, 480);

        $result = $this->ask($this->margin());
        $check = $this->check($result, 'zero_cost');

        $this->assertSame('fail', $check['status']);
        $this->assertSame('blocks_conclusion', $check['severity']);
        $this->assertSame(['zero_cost'], $result['provenance']['conclusion_blocked_by']);
        $this->assertFalse($result['data']['conclusion_is_fact']);
        $this->assertStringStartsWith('Вывод не подтверждён данными', $result['data']['conclusion']);
        $this->assertStringContainsString('ВАЖНО: проверка данных не пройдена (zero_cost)', $result['data']['answer_guidance']);
    }

    public function test_complete_costs_pass_without_a_caveat(): void
    {
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 0.0, 1000, 0);

        $result = $this->ask($this->margin());
        $check = $this->check($result, 'zero_cost');

        $this->assertSame('pass', $check['status']);
        $this->assertSame('none', $check['handled']);
        $this->assertStringNotContainsString('Проверка данных «zero_cost»', $result['data']['answer_guidance']);
    }

    public function test_the_thresholds_come_from_the_layer(): void
    {
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 450_000.0, 1000, 480);

        config(['semantic-layer.checks.zero_cost.fail_share' => 0.9]);
        $relaxed = $this->check($this->ask($this->margin()), 'zero_cost');

        config(['semantic-layer.checks.zero_cost.warn_share' => 0.6, 'semantic-layer.checks.zero_cost.fail_share' => 0.9]);
        $quiet = $this->check($this->ask($this->margin()), 'zero_cost');

        $this->assertSame('warn', $relaxed['status']);
        $this->assertSame('pass', $quiet['status']);
        $this->assertStringContainsString('ниже порога', $quiet['detail']);
    }

    public function test_the_cost_ratio_is_taken_from_the_layer_into_the_query(): void
    {
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 0.0, 1000, 0);
        config(['semantic-layer.checks.zero_cost.cost_ratio' => 0.05]);

        $this->ask($this->margin());

        $sent = array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'AS uncosted_revenue')));
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('abs(cost) <= abs(revenue) * 0.05', $sent[0]);
    }

    public function test_a_severity_of_warns_never_takes_the_fact_status_away(): void
    {
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 900_000.0, 1000, 900);
        config(['semantic-layer.checks.zero_cost.severity' => 'warns']);

        $result = $this->ask($this->margin());

        $this->assertSame('fail', $this->check($result, 'zero_cost')['status']);
        $this->assertSame([], $result['provenance']['conclusion_blocked_by']);
        $this->assertArrayNotHasKey('conclusion_is_fact', $result['data']);
    }

    public function test_a_question_that_does_not_touch_cost_pays_no_extra_query(): void
    {
        $result = $this->ask(['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['product_name'], 'period' => 'last_30_days']);

        $this->assertTrue($result['success'] ?? false);
        $this->assertNull($this->check($result, 'zero_cost'));
        $this->assertSame([], array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'uncosted'))));
    }

    public function test_an_unreachable_source_makes_the_check_say_it_was_not_run(): void
    {
        $this->facts['AS uncosted_revenue'] = DataSourceUnavailableException::clickHouseTimeout();

        $result = $this->ask($this->margin());
        $check = $this->check($result, 'zero_cost');

        $this->assertTrue($result['success'] ?? false, 'Ответ на сам вопрос не страдает.');
        $this->assertSame('warn', $check['status']);
        $this->assertStringContainsString('не проведена', $check['detail']);
        $this->assertStringContainsString('timeout', $check['detail']);
        $this->assertSame([], $result['provenance']['conclusion_blocked_by'], 'Непроведённая проверка не объявляет число ложным.');
    }

    public function test_the_cost_check_runs_inside_the_store_scope(): void
    {
        $directory = new FakeAllStores;
        $this->app->instance(KnowsTheStores::class, $directory);
        $user = User::factory()->create();
        $user->assignRole('marketer');
        UserStoreScope::factory()->city('Берёзовка')->create(['user_id' => $user->id]);
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 0.0, 1000, 0);

        $result = $this->ask($this->margin(), $user);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $sent = array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'AS uncosted_revenue')));
        $this->assertCount(1, $sent);
        $this->assertStringContainsString("warehouse IN ('Лавка Север- 1 (Ф1 Берёзовка1)', 'Лавка Север- 2 (Ф2 Берёзовка2)')", $sent[0]);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Условные слои остатка (DATA-012)
    // -------------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function stockValue(): array
    {
        return ['table' => 'stock', 'measures' => ['stock_value'], 'dimensions' => ['warehouse']];
    }

    /**
     * @return array<string, float|int>
     */
    private function stockRow(float $virtualValue = 642_300_000.0, float $total = 829_500_000.0, int $negativeRows = 0): array
    {
        return [
            'row_count' => 100000,
            'units_sum' => 5_000_000.0,
            'value_sum' => $total,
            'virtual_rows' => $virtualValue > 0 ? 3000 : 0,
            'virtual_units' => $virtualValue / 10,
            'virtual_value' => $virtualValue,
            'negative_rows' => $negativeRows,
            'negative_units' => -535_078.0 * min(1, $negativeRows),
            'negative_value' => -1_200_000.0 * min(1, $negativeRows),
        ];
    }

    /**
     * @return list<string>
     */
    private function mainStockQueries(): array
    {
        return array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'AS m_stock_value')));
    }

    public function test_stock_is_read_without_virtual_layers_by_default_and_the_exclusion_is_named(): void
    {
        $this->facts['AS virtual_rows'] = $this->stockRow();

        $result = $this->ask($this->stockValue());
        $check = $this->check($result, 'virtual_stock');

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        $main = $this->mainStockQueries();
        $this->assertNotEmpty($main);

        foreach ($main as $query) {
            $this->assertStringContainsString('NOT (quantity >= 9000 AND warehouse IN (SELECT DISTINCT warehouse FROM analytics.sales', $query);
            $this->assertStringContainsString("category NOT IN ('Расходники')", $query);
        }

        $this->assertSame('pass', $check['status']);
        $this->assertSame('excluded', $check['handled']);
        $this->assertStringContainsString('исключён условный остаток 1С', $check['detail']);
        $this->assertStringContainsString('77,4 %', $check['detail']);
        $this->assertSame([], $result['provenance']['conclusion_blocked_by']);
        $this->assertStringContainsString('Проверка данных «virtual_stock»', $result['data']['answer_guidance']);
    }

    public function test_the_virtual_layer_threshold_is_the_one_from_the_config(): void
    {
        config(['chat.virtual_stock.min_quantity' => 5000]);
        $this->facts['AS virtual_rows'] = $this->stockRow();

        $this->ask($this->stockValue());

        foreach ($this->mainStockQueries() as $query) {
            $this->assertStringContainsString('NOT (quantity >= 5000 AND', $query);
        }
    }

    public function test_a_disabled_rule_leaves_stock_as_it_was(): void
    {
        config(['chat.virtual_stock.min_quantity' => 0]);

        $result = $this->ask($this->stockValue());
        $check = $this->check($result, 'virtual_stock');

        foreach ($this->mainStockQueries() as $query) {
            $this->assertStringNotContainsString('quantity >=', $query);
        }

        $this->assertSame('pass', $check['status']);
        $this->assertStringContainsString('отключено', $check['detail']);
    }

    public function test_virtual_layers_kept_on_request_make_a_dominant_total_not_a_fact(): void
    {
        $this->facts['AS virtual_rows'] = $this->stockRow();

        $result = $this->ask($this->stockValue() + ['include_virtual_stock' => true]);
        $check = $this->check($result, 'virtual_stock');

        foreach ($this->mainStockQueries() as $query) {
            $this->assertStringNotContainsString('NOT (quantity >=', $query);
        }

        $this->assertSame('fail', $check['status']);
        $this->assertSame('flagged', $check['handled']);
        $this->assertSame(['virtual_stock'], $result['provenance']['conclusion_blocked_by']);
        $this->assertFalse($result['data']['conclusion_is_fact']);
    }

    public function test_a_small_virtual_share_kept_on_request_is_only_a_warning(): void
    {
        $this->facts['AS virtual_rows'] = $this->stockRow(virtualValue: 20_000_000.0);

        $result = $this->ask($this->stockValue() + ['include_virtual_stock' => true]);

        $this->assertSame('warn', $this->check($result, 'virtual_stock')['status']);
        $this->assertSame([], $result['provenance']['conclusion_blocked_by']);
    }

    public function test_only_virtual_layers_can_be_asked_for_directly(): void
    {
        $this->facts['AS virtual_rows'] = $this->stockRow();

        $result = $this->ask($this->stockValue() + ['filters' => [['column' => 'virtual_stock_layer', 'operator' => 'eq', 'value' => 1]]]);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        foreach ($this->mainStockQueries() as $query) {
            $this->assertStringContainsString('(quantity >= 9000 AND warehouse IN (', $query);
            $this->assertStringNotContainsString('NOT (quantity >=', $query);
        }
    }

    public function test_the_virtual_rule_subquery_carries_the_category_and_store_scope(): void
    {
        $directory = new FakeAllStores;
        $this->app->instance(KnowsTheStores::class, $directory);
        $user = User::factory()->create();
        $user->assignRole('category-manager');
        UserCategory::factory()->create(['user_id' => $user->id, 'category' => 'Игрушки']);
        UserStoreScope::factory()->city('Липовка')->create(['user_id' => $user->id]);
        $this->facts['AS virtual_rows'] = $this->stockRow();

        // Витрина-проверка отказывает любому запросу, где обращений к таблицам больше, чем условий области.
        $result = $this->ask($this->stockValue(), $user);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $main = $this->mainStockQueries();
        $this->assertNotEmpty($main);
        $this->assertStringContainsString("FROM analytics.sales WHERE (category IN ('Игрушки')", $main[0]);
        $this->assertStringContainsString("warehouse IN ('Лавка Юг- 3 (Ф3 Липовка1)')", $main[0]);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Отрицательные остатки
    // -------------------------------------------------------------------------------------------------------------

    public function test_negative_stock_rows_are_named_and_stay_in_the_total(): void
    {
        $this->facts['AS virtual_rows'] = $this->stockRow(virtualValue: 0.0, total: 100_000_000.0, negativeRows: 3405);

        $result = $this->ask($this->stockValue());
        $check = $this->check($result, 'negative_stock');

        $this->assertSame('warn', $check['status']);
        $this->assertSame('flagged', $check['handled']);
        $this->assertStringContainsString('3405 строк с отрицательным количеством', $check['detail']);
        $this->assertSame('warns', $check['severity']);
        $this->assertSame([], $result['provenance']['conclusion_blocked_by']);
    }

    public function test_no_negative_rows_pass(): void
    {
        $this->facts['AS virtual_rows'] = $this->stockRow(virtualValue: 0.0, total: 100_000_000.0, negativeRows: 0);

        $result = $this->ask($this->stockValue());

        $this->assertSame('pass', $this->check($result, 'negative_stock')['status']);
        $this->assertSame('pass', $this->check($result, 'virtual_stock')['status']);
        $this->assertSame('none', $this->check($result, 'virtual_stock')['handled']);
    }

    public function test_both_stock_checks_share_one_query(): void
    {
        $this->facts['AS virtual_rows'] = $this->stockRow();

        $this->ask($this->stockValue());

        $this->assertCount(1, array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'AS virtual_rows')));
    }

    // -------------------------------------------------------------------------------------------------------------
    // Внутренние поставщики (DATA-018)
    // -------------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function purchases(): array
    {
        return ['table' => 'purchases', 'measures' => ['purchase_amount'], 'dimensions' => ['supplier'], 'period' => 'last_30_days'];
    }

    public function test_internal_suppliers_are_named_from_the_layer_and_their_share_is_disclosed(): void
    {
        $this->facts['AS internal_sum'] = ['amount_sum' => 297_700_000.0, 'internal_sum' => 13_800_000.0];
        $this->dimensionValues['d_supplier'] = ['Внешний поставщик', 'Амид РЦ'];

        $result = $this->ask($this->purchases());
        $check = $this->check($result, 'internal_suppliers');

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('warn', $check['status']);
        $this->assertSame('flagged', $check['handled']);
        $this->assertStringContainsString('4,6 %', $check['detail']);
        $this->assertStringContainsString('Амид РЦ', $check['detail']);
        $this->assertStringContainsString('перемещение внутри компании', $check['detail']);
    }

    public function test_the_list_of_internal_suppliers_is_configuration_not_code(): void
    {
        config(['semantic-layer.checks.internal_suppliers.names' => ['Склад Холдинга']]);
        $this->facts['AS internal_sum'] = ['amount_sum' => 100.0, 'internal_sum' => 10.0];
        $this->dimensionValues['d_supplier'] = ['Склад Холдинга', 'Амид РЦ'];

        $result = $this->ask($this->purchases());

        $sent = array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'AS internal_sum')));
        $this->assertCount(1, $sent);
        $this->assertStringContainsString("supplier IN ('Склад Холдинга')", $sent[0]);
        $this->assertStringNotContainsString('Амид РЦ', $sent[0]);

        $report = (string) ($result['data']['supplier_report'] ?? '');
        $this->assertStringContainsString('«Склад Холдинга» — внутренний распределительный центр.', $report);
        $this->assertStringNotContainsString('«Амид РЦ» — внутренний', $report);
    }

    public function test_a_tiny_internal_share_is_not_a_caveat(): void
    {
        $this->facts['AS internal_sum'] = ['amount_sum' => 1_000_000.0, 'internal_sum' => 1_000.0];

        $result = $this->ask($this->purchases());

        $this->assertSame('pass', $this->check($result, 'internal_suppliers')['status']);
    }

    public function test_a_purchase_result_without_amounts_is_not_checked(): void
    {
        $result = $this->ask(['table' => 'purchases', 'measures' => ['quantity'], 'dimensions' => ['supplier'], 'period' => 'last_30_days']);

        $this->assertNull($this->check($result, 'internal_suppliers'));
    }

    // -------------------------------------------------------------------------------------------------------------
    // Новые магазины
    // -------------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function byStore(): array
    {
        return ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'period' => 'last_30_days'];
    }

    public function test_a_recently_opened_store_is_named_in_a_store_breakdown(): void
    {
        $this->facts['AS first_date FROM'] = [
            ['warehouse' => 'Лавка А', 'first_date' => '2026-09-05'],
            ['warehouse' => 'Лавка Б', 'first_date' => '2026-10-20'],
            ['warehouse' => 'Лавка В', 'first_date' => '2026-09-10'],
        ];

        $result = $this->ask($this->byStore());
        $check = $this->check($result, 'new_store');

        $this->assertSame('warn', $check['status']);
        $this->assertSame('flagged', $check['handled']);
        $this->assertStringContainsString('Лавка Б (первая продажа 2026-10-20)', $check['detail']);
        $this->assertStringNotContainsString('Лавка А', $check['detail'], 'Магазин с начала витрины не новый.');
        $this->assertStringNotContainsString('Лавка В', $check['detail'], 'Первая продажа в пределах допуска от начала витрины — не открытие.');
    }

    public function test_the_age_limit_comes_from_the_layer(): void
    {
        $this->facts['AS first_date FROM'] = [
            ['warehouse' => 'Лавка А', 'first_date' => '2026-09-05'],
            ['warehouse' => 'Лавка Б', 'first_date' => '2026-10-20'],
        ];
        config(['semantic-layer.checks.new_store.min_days' => 30]);

        $check = $this->check($this->ask($this->byStore()), 'new_store');

        $this->assertSame('pass', $check['status']);
    }

    public function test_the_check_is_for_store_breakdowns_only(): void
    {
        $this->facts['AS first_date FROM'] = [['warehouse' => 'Лавка Б', 'first_date' => '2026-10-20']];

        $result = $this->ask(['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['product_name'], 'period' => 'last_30_days']);

        $this->assertNull($this->check($result, 'new_store'));
        $this->assertSame([], array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'AS first_date FROM'))));
    }

    public function test_only_the_asked_store_is_judged(): void
    {
        $this->facts['AS first_date FROM'] = [
            ['warehouse' => 'Лавка А', 'first_date' => '2026-09-05'],
            ['warehouse' => 'Лавка Б', 'first_date' => '2026-10-20'],
        ];

        $result = $this->ask($this->byStore() + ['filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Лавка А']]]);

        $this->assertSame('pass', $this->check($result, 'new_store')['status']);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Правило C7 и provenance
    // -------------------------------------------------------------------------------------------------------------

    public function test_only_a_failed_blocking_check_blocks_a_conclusion(): void
    {
        $checks = [
            ['id' => 'zero_cost', 'status' => 'fail', 'blocks_conclusion' => true],
            ['id' => 'negative_stock', 'status' => 'fail', 'blocks_conclusion' => false],
            ['id' => 'virtual_stock', 'status' => 'warn', 'blocks_conclusion' => true],
            ['id' => 'new_store', 'status' => 'pass', 'blocks_conclusion' => false],
        ];

        $this->assertSame(['zero_cost'], DataChecks::blocking($checks));
        $this->assertSame([], DataChecks::blocking([]));
    }

    public function test_the_provenance_carries_checks_without_the_raw_facts(): void
    {
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 100_000.0, 1000, 80);

        $result = $this->ask($this->margin());
        $check = $this->check($result, 'zero_cost');

        $this->assertSame(['id', 'status', 'handled', 'detail', 'affects', 'severity'], array_keys($check));
        $this->assertArrayHasKey('facts', $result['data']['data_checks'][0]);
    }

    public function test_the_partial_day_check_stays_first_for_old_consumers(): void
    {
        $this->facts['AS uncosted_revenue'] = $this->costRow(1_000_000.0, 100_000.0, 1000, 80);

        $provenance = Provenance::build('run_pivot_query', [
            'table' => 'sales',
            'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'days' => 30],
            'data_complete_through' => '2026-12-03',
            'data_partial_days' => [],
            'data_checks' => [['id' => 'zero_cost', 'status' => 'pass', 'handled' => 'none', 'detail' => 'ok', 'affects' => ['margin'], 'severity' => 'blocks_conclusion', 'facts' => []]],
        ]);

        $this->assertSame('partial_last_day', $provenance['checks'][0]['id']);
        $this->assertSame('zero_cost', $provenance['checks'][1]['id']);
        $this->assertSame(Provenance::SCHEMA, $provenance['schema']);
        $this->assertSame([], $provenance['conclusion_blocked_by']);
    }

    public function test_an_empty_result_runs_no_checks(): void
    {
        $this->facts['SELECT sum(revenue) AS revenue_sum'] = [];

        $warehouse = new class extends ClickHouseService
        {
            public function __construct() {}

            public function readQuery(string $query): array
            {
                return str_contains($query, 'min(date)') ? [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]] : [];
            }
        };

        $result = $this->pivot($warehouse)->execute($this->margin(), $this->admin());

        $this->assertArrayNotHasKey('data_checks', $result['data'] ?? []);
    }
}
