<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Agent\AbsentProductCheck;
use App\Services\Agent\AgentService;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\ProductPhraseAudit;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\VerifiedLine;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\ToolRegistry;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Прогон 08.12.2026: отсутствующий товар отвечался цифрами другого товара, а названный товар в вопросах о поставках
 * молча терялся, и ответ приходил суммой по всей сети.
 */
final class AbsentGoodsAnswersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-12-08');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $categories  строки «категория, сколько названий, сколько из них начинается со слова»
     */
    private function mart(array $categories, int $branded = 1): ClickHouseService
    {
        return new class($categories, $branded) extends ClickHouseService
        {
            public function __construct(private readonly array $categories, private readonly int $branded) {}

            public function readQuery(string $query): array
            {
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);

                return match (true) {
                    str_contains($query, 'AS branded') => [['matched' => 5, 'branded' => $this->branded]],
                    str_contains($query, 'AS matched') => $this->categories,
                    str_contains($query, 'arraySlice(groupArray(name)') => [['category' => 'Чипсы', 'samples' => 'Чипсы Лейс Лобстер', 'revenue' => 100]],
                    default => [['name' => 'Чипсы Лейс Лобстер']],
                };
            }
        };
    }

    private function llm(string $reply, int &$calls = 0): LLMDriver
    {
        return new class($reply, $calls) implements LLMDriver
        {
            public function __construct(private readonly string $reply, private int &$calls) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $this->calls++;

                return new LLMResponse(content: $this->reply, toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield $this->reply;
            }
        };
    }

    private function check(ClickHouseService $mart, LLMDriver $llm): AbsentProductCheck
    {
        return new AbsentProductCheck($mart, new AnalyticsSchema, $llm, new SubjectResolver(new FakeAssortment));
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     */
    private function plan(array $filters): QueryPlan
    {
        return new QueryPlan('run_pivot_query', ['measures' => ['revenue'], 'filters' => $filters], 'Считаю', 'проверка');
    }

    private function lobsterPlan(): QueryPlan
    {
        return $this->plan([['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'лобстер']]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lobsterCategories(): array
    {
        return [
            ['category' => 'Чипсы', 'matched' => 4, 'direct' => 0, 'samples' => 'Чипсы Лейс Лобстер'],
            ['category' => 'Морепродукты', 'matched' => 1, 'direct' => 1, 'samples' => 'Лобстер хвосты'],
        ];
    }

    public function test_a_word_that_only_names_other_goods_is_answered_with_no_such_product(): void
    {
        $result = $this->check($this->mart($this->lobsterCategories()), $this->llm('{"categories": [], "flavor": [1], "accessory": []}'))
            ->review('продажи лобстеров за ноябрь', [$this->lobsterPlan()]);

        $this->assertStringContainsString('Такого товара нет', (string) $result['answer']);
        $this->assertStringContainsString('есть такой вкус', (string) $result['answer']);
        $this->assertStringContainsString('• Чипсы — Чипсы Лейс Лобстер', (string) $result['answer']);
    }

    public function test_a_store_limited_user_gets_the_check_over_their_stores_only(): void
    {
        $seen = [];
        $mart = new class($this->lobsterCategories(), $seen) extends ClickHouseService
        {
            public function __construct(private readonly array $categories, private array &$seen) {}

            public function readQuery(string $query): array
            {
                $this->seen[] = $query;

                return match (true) {
                    str_contains($query, 'AS branded') => [['matched' => 5, 'branded' => 1]],
                    str_contains($query, 'AS matched') => $this->categories,
                    str_contains($query, 'arraySlice(groupArray(name)') => [['category' => 'Чипсы', 'samples' => 'Чипсы Лейс Лобстер', 'revenue' => 100]],
                    default => [['name' => 'Чипсы Лейс Лобстер']],
                };
            }
        };

        AccessScope::run(
            new AccessScope(null, ['Магазин А']),
            fn (): array => $this->check($mart, $this->llm('{"categories": [], "flavor": [1], "accessory": []}'))
                ->review('продажи лобстеров за ноябрь', [$this->lobsterPlan()]),
        );

        $sales = array_values(array_filter($seen, static fn (string $query): bool => str_contains($query, 'sum(revenue)')));

        $this->assertNotEmpty($sales, 'проверка читала продажи');

        foreach ($sales as $query) {
            $this->assertStringContainsString("warehouse IN ('Магазин А')", $query, 'чтение продаж идёт по магазинам пользователя');
        }
    }

    public function test_a_word_that_merely_coincides_is_not_mentioned_at_all(): void
    {
        $result = $this->check($this->mart($this->lobsterCategories()), $this->llm('{"categories": [], "flavor": [], "accessory": []}'))
            ->review('продажи лобстеров за ноябрь', [$this->lobsterPlan()]);

        $this->assertSame('Такого товара нет: по запросу «лобстеров» самого товара в данных не найдено.', $result['answer']);
    }

    public function test_a_thing_made_for_the_goods_is_offered_by_name_without_a_list(): void
    {
        $result = $this->check($this->mart($this->lobsterCategories()), $this->llm('{"categories": [], "flavor": [], "accessory": [1]}'))
            ->review('продажи лобстеров за ноябрь', [$this->lobsterPlan()]);

        $this->assertStringContainsString('Если нужны именно они, напишите название, например «Чипсы Лейс Лобстер».', (string) $result['answer']);
        $this->assertStringNotContainsString('•', (string) $result['answer']);
    }

    public function test_only_the_categories_holding_the_product_itself_are_counted_and_the_rest_are_named(): void
    {
        $result = $this->check($this->mart($this->lobsterCategories()), $this->llm('{"categories": [2], "flavor": [1]}'))
            ->review('продажи лобстеров за ноябрь', [$this->lobsterPlan()]);

        $this->assertNull($result['answer']);
        $this->assertSame(
            ['column' => 'category', 'operator' => 'in', 'value' => ['Морепродукты']],
            $result['plans'][0]->arguments['filters'][1],
        );
        $this->assertStringContainsString('в расчёт они не вошли', (string) $result['note']);
        $this->assertStringContainsString('• Чипсы — ', (string) $result['note']);
    }

    public function test_a_word_that_starts_every_name_needs_no_verdict(): void
    {
        $calls = 0;
        $mart = $this->mart([['category' => 'Морепродукты', 'matched' => 3, 'direct' => 3, 'samples' => 'Лобстер хвосты']]);
        $plan = $this->lobsterPlan();

        $result = $this->check($mart, $this->llm('{"categories": []}', $calls))->review('продажи лобстеров', [$plan]);

        $this->assertSame(0, $calls);
        $this->assertSame([$plan], $result['plans']);
        $this->assertNull($result['answer']);
    }

    public function test_an_unreadable_verdict_leaves_the_calculation_as_it_was(): void
    {
        $plan = $this->lobsterPlan();

        $result = $this->check($this->mart($this->lobsterCategories()), $this->llm('не знаю'))->review('продажи лобстеров', [$plan]);

        $this->assertSame(['answer' => null, 'plans' => [$plan], 'note' => null], $result);
    }

    public function test_a_category_meant_for_something_else_is_not_the_asked_thing(): void
    {
        $check = $this->check($this->mart([]), $this->llm(''));
        $plan = $this->plan([['column' => 'category', 'operator' => 'eq', 'value' => 'Корм для кошек']]);

        $this->assertStringContainsString('Такого товара нет', (string) $check->review('продажи кошек за ноябрь', [$plan])['answer']);
        $this->assertNull($check->review('продажи корма для кошек за ноябрь', [$plan])['answer']);
        $this->assertNull($check->review('что продали для кошек за ноябрь', [$plan])['answer']);
    }

    public function test_a_brand_dropped_from_the_filter_is_not_silently_replaced(): void
    {
        $plan = $this->plan([['column' => 'product_name', 'operator' => 'words_start', 'value' => ['пепперони', 'пицц']]]);

        $result = $this->check($this->mart([], branded: 0), $this->llm(''))->review('сколько продали пепперони пиццы Додо', [$plan]);

        $this->assertStringContainsString('Додо', (string) $result['answer']);
        $this->assertStringContainsString('Такого товара нет', (string) $result['answer']);
    }

    public function test_the_note_about_other_goods_is_written_under_the_answer(): void
    {
        $tail = app(VerifiedLine::class)->tailFor(
            [new ToolCall('c1', 'run_pivot_query', [], ['success' => true, 'data' => ['presence_note' => '*Слово есть и в других товарах*']])],
            'Выручка 10.',
        );

        $this->assertStringContainsString('*Слово есть и в других товарах*', $tail);
    }

    private function planner(): QueryPlanner
    {
        Http::fake(fn () => Http::response(json_encode(['first_date' => '2026-09-06', 'last_date' => '2026-12-04', 'rows' => 1000])));

        $assortment = new FakeAssortment(
            names: ['Банан кг', 'Шампунь Head 400 мл', 'Шампунь Elseve 400 мл', 'Шампунь Чистая линия 250 мл', 'Мотоцикл 1', 'Мотоцикл 2', 'Мотоцикл 3'],
            categories: ['Банан', 'Молоко пастеризованное', 'Хлеб белый'],
            categoryOfStem: ['банан' => 'Банан'],
            warehouses: ['Магазин Амид- 4 (Шелкокомбинат)'],
        );

        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );
    }

    public function test_goods_named_in_a_purchase_question_are_filtered(): void
    {
        $plan = $this->planner()->planAll('сколько закупили шампуня за ноябрь')[0];

        $this->assertSame('purchases', $plan->arguments['table']);
        $this->assertSame(
            [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'шампун']],
            $plan->arguments['filters'],
        );
    }

    public function test_goods_returned_to_suppliers_are_not_taken_for_a_supplier_name(): void
    {
        $plan = $this->planner()->planAll('сколько вернули поставщикам бананов')[0];

        $this->assertSame('supplier_returns', $plan->arguments['table']);
        $this->assertSame([['column' => 'category', 'operator' => 'eq', 'value' => 'Банан']], $plan->arguments['filters']);
    }

    public function test_moved_goods_are_counted_in_transfers_and_not_in_sales(): void
    {
        $this->assertSame('transfers', $this->planner()->planAll('сколько переместили бананов за ноябрь')[0]->arguments['table']);
    }

    public function test_two_goods_joined_by_and_are_both_counted(): void
    {
        $plans = $this->planner()->planAll('выручка по молоку и хлебу за ноябрь');

        $this->assertCount(2, $plans);
    }

    public function test_unknown_goods_in_a_purchase_question_do_not_become_the_total(): void
    {
        $planner = $this->planner();

        $this->assertSame([], $planner->planAll('сколько закупили ноутбуков за ноябрь'));
        $this->assertSame('ноутбуков', $planner->missingEntity('сколько закупили ноутбуков за ноябрь'));
    }

    public function test_the_model_cannot_drop_goods_that_the_question_names_as_its_object(): void
    {
        config(['chat.product_phrase_audit' => true]);
        $planner = $this->planner();
        $question = 'сколько продали мотоциклов за ноябрь';
        $plans = $planner->planAll($question);

        $audited = (new ProductPhraseAudit($this->llm('{"product": null}'), $planner))
            ->apply($plans, $question, [['role' => 'user', 'content' => $question]], null, null, []);

        $this->assertEquals($plans, $audited);
    }

    public function test_a_question_about_stock_value_is_answered_by_the_calculation_itself(): void
    {
        $method = (new ReflectionClass(AgentService::class))->getMethod('stockValueAnswer');
        $agent = (new ReflectionClass(AgentService::class))->newInstanceWithoutConstructor();
        $calls = [new ToolCall('c1', 'inventory_analytics', [], ['success' => true, 'data' => [
            'appendix_title' => 'Стоимость запаса', 'answer_appendix' => 'Без условного остатка: 10.',
        ]])];

        $this->assertSame('Без условного остатка: 10.', $method->invoke($agent, 'стоимость остатков по магазинам', $calls));
        $this->assertNull($method->invoke($agent, 'какие остатки по магазинам', $calls));
    }

    /**
     * Витрина для проверки потерянного товара: сколько названий начинается со слова вопроса.
     */
    private function martWithNames(int $named): ClickHouseService
    {
        return new class($named) extends ClickHouseService
        {
            public function __construct(private readonly int $named) {}

            public function readQuery(string $query): array
            {
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);

                return match (true) {
                    str_contains($query, 'AS named_0') => [['named_0' => $this->named, 'grouped_0' => 0]],
                    str_contains($query, 'AS matched') => [['category' => 'Игрушки', 'matched' => 2, 'direct' => 0, 'samples' => 'Игрушка Ноутбук']],
                    str_contains($query, 'arraySlice(groupArray(name)') => [['category' => 'Игрушки', 'samples' => 'Игрушка Ноутбук', 'revenue' => 10]],
                    default => [['name' => 'Игрушка Ноутбук']],
                };
            }
        };
    }

    public function test_goods_that_are_nowhere_in_the_data_are_not_answered_with_the_total(): void
    {
        $result = $this->check($this->martWithNames(0), $this->llm('{"goods": ["ноутбуков"]}'))
            ->review('продажи ноутбуков за ноябрь', [$this->plan([])]);

        $this->assertSame('Такого товара нет: по запросу «ноутбуков» самого товара в данных не найдено.', $result['answer']);
    }

    public function test_an_ordinary_word_the_model_does_not_call_goods_leaves_the_plan_alone(): void
    {
        $plan = $this->plan([]);

        $result = $this->check($this->martWithNames(0), $this->llm('{"goods": []}'))->review('сколько наторговали ноутбуков', [$plan]);

        $this->assertNull($result['answer']);
        $this->assertSame([$plan], $result['plans']);
    }

    public function test_goods_found_in_one_or_two_names_are_checked_instead_of_being_dropped(): void
    {
        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $categories = str_contains($messages[0]['content'], '"categories"');

                return new LLMResponse(content: $categories ? '{"categories": []}' : '{"goods": ["ноутбуков"]}', toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield '';
            }
        };

        $result = $this->check($this->martWithNames(2), $llm)->review('продажи ноутбуков за ноябрь', [$this->plan([])]);

        $this->assertSame('Такого товара нет: по запросу «ноутбуков» самого товара в данных не найдено.', $result['answer']);
    }

    public function test_words_of_the_question_itself_are_never_taken_for_goods(): void
    {
        $calls = 0;
        $plan = $this->plan([]);

        $result = $this->check($this->martWithNames(0), $this->llm('{"goods": ["категории"]}', $calls))
            ->review('прибыльные категории за ноябрь', [$plan]);

        $this->assertSame(0, $calls);
        $this->assertSame([$plan], $result['plans']);
    }

    public function test_the_administrator_reads_all_data(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $tools = app(ToolRegistry::class)->all();
        $closed = array_filter($tools, static fn ($tool): bool => ! $tool->authorized($admin));

        $this->assertNotSame([], $tools);
        $this->assertSame([], array_keys($closed));
        $this->assertNull(CategoryScope::forUser($admin));
    }
}
