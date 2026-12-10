<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\ToolCall;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\ProductGroups;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\VerifiedLine;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\CategoryScope;
use App\Services\Tools\PivotQueryTool;
use App\Support\ProductPackage;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Разговоры 08.12: на «напитки» отвечал «Лёд для напитков», на «фрукты» — выручка всей сети,
 * литров и упаковки не называлось, а овощи считались не в килограммах.
 */
final class ProductGroupAnswersTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-09-30');

        Http::fake(fn () => Http::response(json_encode(['first_date' => '2026-06-01', 'last_date' => '2026-09-28', 'rows' => 1000])));

        $assortment = new FakeAssortment(
            names: ['Напиток Кола 1,5л п/б', 'Сок Добрый 1л т/п', 'Яблоко кг Крепсон', 'Банан кг', 'Лёд для напитков 1кг'],
            categories: ['Колы', 'Сок т/п', 'Сок с/б', 'Энергетик', 'Яблоко', 'Банан', 'Лёд для напитков', 'Напитки, соки для здорого питания'],
            categoryOfStem: ['яблок' => 'Яблоко', 'банан' => 'Банан'],
            warehouses: ['Гипермаркет Москва Северный', 'Супермаркет Омск Заречный'],
        );

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, ?string, ?string, ?string}>
     */
    public static function names(): array
    {
        return [
            'литры и пластик' => ['Газированный напиток RC 1,5л Кола п/б', null, '1,5 л', ProductPackage::PLASTIC],
            'миллилитры и стекло' => ['Минеральная вода Borjomi 500мл с/б', null, '500 мл', ProductPackage::GLASS],
            'асептический картон' => ['Сок Добрый 1л Яблочный т/п', null, '1 л', ProductPackage::CARTON],
            'картон «т/пак»' => ['Молоко Lactel 1л т/пак', null, '1 л', ProductPackage::CARTON],
            'банка' => ['Энергетик XL 250мл ж/б', null, '250 мл', ProductPackage::CAN],
            'граммы в стаканчике' => ['Йогурт 100гр клубника стаканчик', null, '100 г', ProductPackage::CUP],
            'упаковка по категории' => ['Сок Фруто няня 200мл Яблоко', 'Сок т/п', '200 мл', ProductPackage::CARTON],
            'пометка в названии главнее категории' => ['Сок 1л с/б', 'Сок т/п', '1 л', ProductPackage::GLASS],
            'две фасовки через дробь' => ['Йогурт 170/200гр Рохати чон', null, '170/200 г', null],
            'ничего не указано' => ['Газированный напиток Coca-Cola .', 'Колы', null, null],
        ];
    }

    #[DataProvider('names')]
    public function test_size_and_packaging_are_read_from_the_name(string $name, ?string $category, ?string $size, ?string $packaging): void
    {
        $this->assertSame($size, ProductPackage::size($name));
        $this->assertSame($packaging, ProductPackage::packaging($name, $category));
    }

    public function test_a_pack_weight_is_not_taken_for_selling_by_the_kilogram(): void
    {
        $this->assertTrue(ProductPackage::soldByKilogram('Картофель кг 721 "ранний"'));
        $this->assertFalse(ProductPackage::soldByKilogram('Картофель 3кг'));
        $this->assertSame(3000.0, ProductPackage::grams('Картофель 3кг'));
        $this->assertNull(ProductPackage::grams('Йогурт 170/200гр'));
    }

    public function test_group_words_name_categories_and_not_words_in_product_names(): void
    {
        $keys = static fn (string $question): array => array_column(ProductGroups::namedIn($question), 'key');

        $this->assertSame(['drinks'], $keys('сколько напитков продали'));
        $this->assertSame(['soda', 'juice'], $keys('что лучше газированные напитки или соки'));
        $this->assertSame(['fruits'], $keys('сколько фруктов продали'));
        $this->assertSame([], $keys('лёд для напитков'));
        $this->assertSame([], $keys('консервированные овощи'));
        $this->assertSame([], $keys('яблочный сок вкусы'));
        $this->assertSame(ProductPackage::GLASS, ProductGroups::packagingNamedIn('в стеклянной бутылке'));
        $this->assertSame(ProductPackage::CARTON, ProductGroups::packagingNamedIn('в асептической упаковке'));
    }

    public function test_drinks_are_planned_over_their_categories_without_ice(): void
    {
        $plan = $this->planner->planAll('топ 10 напитков за август')[0];

        $this->assertSame([['column' => 'category', 'operator' => 'in', 'value' => ['Колы', 'Сок т/п', 'Сок с/б', 'Энергетик']]], $plan->arguments['filters']);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertStringContainsString('мл или литры', (string) $plan->focus);
    }

    public function test_fruits_are_planned_by_kind_in_quantity(): void
    {
        $plan = $this->planner->planAll('сколько фруктов продали за август')[0];

        $this->assertSame(['quantity', 'revenue'], $plan->arguments['measures']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame(['Яблоко', 'Банан'], $plan->arguments['filters'][0]['value']);
    }

    public function test_how_much_does_not_replace_a_named_measure_with_quantity(): void
    {
        foreach (['сколько прибыли принесли напитки за август', 'сколько прябили принесли напитки за август', 'сколько чеков с напитками за август'] as $question) {
            $this->assertNotSame(['quantity', 'revenue'], $this->planner->planAll($question)[0]->arguments['measures'], $question);
        }

        $this->assertSame(['quantity', 'revenue'], $this->planner->planAll('сколько напитков продали за август')[0]->arguments['measures']);
    }

    public function test_stock_of_drinks_is_not_the_stock_of_ice_for_drinks(): void
    {
        $plan = $this->planner->planAll('остатки напитков')[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame(['Колы', 'Сок т/п', 'Сок с/б', 'Энергетик'], $plan->arguments['filters'][0]['value']);
        $this->assertNotContains('revenue', $this->planner->planAll('сколько напитков на складе')[0]->arguments['measures']);
    }

    public function test_a_reply_about_stock_stays_on_the_stock_of_the_same_goods(): void
    {
        $plan = $this->planner->planAll('а по магазинам?', null, 'остатки напитков')[0];

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame(['warehouse'], $plan->arguments['dimensions']);
        $this->assertSame(['quantity', 'reserved', 'available'], $plan->arguments['measures']);
    }

    public function test_the_litres_query_keeps_the_category_limit_of_the_user(): void
    {
        $this->fakeGoods([['goods_name' => 'Напиток 1л п/б', 'goods_category' => 'Колы', 'goods_quantity' => 1, 'goods_fractions' => 0]]);

        CategoryScope::run(['Колы'], fn (): array => $this->pivot('Колы'));

        $goodsQueries = Http::recorded(static fn (Request $request): bool => str_contains($request->body(), 'goods_name'));

        $this->assertCount(1, $goodsQueries);
        $this->assertStringContainsString(CategoryScope::marker(), $goodsQueries->first()[0]->body());
    }

    /**
     * @return array<string, array{string, string, list<string>, list<string>}>
     */
    public static function followUps(): array
    {
        return [
            'выручка' => ['сколько фруктов продали за август', 'выручку в сомони', ['revenue'], ['category']],
            'по сортам' => ['сколько фруктов продали за август', 'разбивку по сортам', ['quantity', 'revenue'], ['product_name']],
            'по магазинам' => ['сколько фруктов продали за август', 'а по магазинам?', ['quantity', 'revenue'], ['warehouse']],
            'по неделям' => ['сколько фруктов продали за август', 'динамику по неделям', ['quantity', 'revenue'], ['week']],
        ];
    }

    /**
     * @param  list<string>  $measures
     * @param  list<string>  $dimensions
     */
    #[DataProvider('followUps')]
    public function test_an_answer_to_the_clarifying_question_keeps_the_goods_and_the_period(string $previous, string $reply, array $measures, array $dimensions): void
    {
        $plan = $this->planner->planAll($reply, null, $previous)[0];

        $this->assertSame($measures, $plan->arguments['measures']);
        $this->assertSame($dimensions, $plan->arguments['dimensions']);
        $this->assertSame(['Яблоко', 'Банан'], $plan->arguments['filters'][0]['value']);
        $this->assertSame('2026-08-01', $plan->arguments['period_start']);
        $this->assertSame('2026-08-31', $plan->arguments['period_end']);
    }

    public function test_a_packaging_reply_narrows_the_same_drinks(): void
    {
        $plan = $this->planner->planAll('а в стеклянной бутылке?', null, 'топ 10 напитков за август')[0];

        $columns = array_column($plan->arguments['filters'], null, 'column');

        $this->assertSame(ProductPackage::GLASS, $columns['packaging']['value']);
        $this->assertContains('Колы', $columns['category']['value']);
        $this->assertSame('2026-08-01', $plan->arguments['period_start']);
        $this->assertSame(10, $plan->arguments['limit']);
        $this->assertSame(5, $this->planner->planAll('а в стекле?', null, 'топ 5 напитков за август')[0]->arguments['limit']);
    }

    public function test_the_packaging_filter_looks_at_the_name_and_then_at_the_category(): void
    {
        $filter = AnalyticsFilter::fromArray(['column' => 'packaging', 'operator' => 'eq', 'value' => ProductPackage::CARTON], new AnalyticsSchema, AnalyticsSchema::TABLE_SALES);

        $sql = (new QueryCompiler(new AnalyticsSchema))->compileWhere(AnalyticsSchema::TABLE_SALES, null, [$filter]);

        $this->assertStringContainsString('match(lowerUTF8(product_name)', $sql);
        $this->assertStringContainsString('match(lowerUTF8(category)', $sql);
        $this->assertStringContainsString('AND NOT match(lowerUTF8(product_name)', $sql);
    }

    public function test_the_tool_lists_every_pack_size_on_its_own(): void
    {
        $this->fakeGoods([
            ['goods_name' => 'Напиток 1,5л п/б', 'goods_category' => 'Колы', 'goods_quantity' => 10, 'goods_fractions' => 0],
            ['goods_name' => 'Напиток 500мл ж/б', 'goods_category' => 'Колы', 'goods_quantity' => 30, 'goods_fractions' => 0],
            ['goods_name' => 'Напиток 0,5л с/б', 'goods_category' => 'Колы', 'goods_quantity' => 5, 'goods_fractions' => 0],
            ['goods_name' => 'Напиток 100гр стакан', 'goods_category' => 'Колы', 'goods_quantity' => 4, 'goods_fractions' => 0],
        ]);

        $data = $this->pivot('Колы');

        $this->assertSame(
            "*По объёмам и упаковке:*\n"
            ."- 500 мл — 35 шт (жестяная банка 30, стекло 5)\n"
            ."- 1,5 л — 10 шт (пластиковая бутылка)\n"
            .'- 100 г — 4 шт (стакан)',
            $data['answer_appendix'],
        );
        $this->assertSame(['500 мл', '1,5 л', '100 г'], array_column($data['package_summary']['by_size'], 'size'));
        $this->assertStringContainsString('По объёмам: 500 мл — 35 шт', $data['conclusion']);
        $this->assertStringContainsString('Общий объём — 32,5 л (по 45 шт', $data['conclusion']);
    }

    public function test_rare_pack_sizes_are_put_into_one_line(): void
    {
        $this->fakeGoods(array_map(static fn (int $number): array => [
            'goods_name' => 'Напиток '.($number * 10).'мл п/б', 'goods_category' => 'Колы', 'goods_quantity' => 100 - $number, 'goods_fractions' => 0,
        ], range(11, 25)));

        $data = $this->pivot('Колы');

        $this->assertCount(12, $data['package_summary']['by_size']);
        $this->assertStringEndsWith('- другие объёмы (3) — 228 шт', $data['answer_appendix']);
    }

    public function test_the_tool_counts_produce_in_kilograms_apart_from_pieces(): void
    {
        $this->fakeGoods([
            ['goods_name' => 'Яблоко кг Крепсон', 'goods_category' => 'Яблоко', 'goods_quantity' => 12.5, 'goods_fractions' => 3],
            ['goods_name' => 'Яблоко 3кг', 'goods_category' => 'Яблоко', 'goods_quantity' => 2, 'goods_fractions' => 0],
            ['goods_name' => 'Яблоко в ланчике 6шт', 'goods_category' => 'Яблоко', 'goods_quantity' => 5, 'goods_fractions' => 0],
            ['goods_name' => 'Яблоко нав 934', 'goods_category' => 'Яблоко', 'goods_quantity' => 1.5, 'goods_fractions' => 1],
        ]);

        $data = $this->pivot('Яблоко');

        $this->assertSame(20.0, $data['weight_summary']['total_kilograms']);
        $this->assertSame(5.0, $data['weight_summary']['total_pieces_without_weight']);
        $this->assertStringStartsWith('Вес: всего 20 кг.', $data['conclusion']);
        $this->assertStringContainsString('Уточните, что показать подробнее', $data['clarify_question']);
        $this->assertSame('*Всего по весу:* 20 кг; ещё 5 шт упаковок без веса в названии.', $data['answer_appendix']);
    }

    public function test_the_clarifying_question_is_added_to_the_answer_once(): void
    {
        $question = 'Уточните, что показать подробнее: разбивку по магазинам?';
        $calls = [new ToolCall('c1', 'run_pivot_query', [], ['success' => true, 'data' => ['clarify_question' => $question]])];
        config(['chat.verified_line' => false]);

        $this->assertSame($question, app(VerifiedLine::class)->tailFor($calls, 'Ответ.'));
        $this->assertSame('', app(VerifiedLine::class)->tailFor($calls, "Ответ.\n\n".$question));
    }

    public function test_the_app_writes_litres_and_packaging_under_the_models_answer(): void
    {
        config(['chat.verified_line' => false]);
        $call = static fn (string $id, string $title): ToolCall => new ToolCall($id, 'run_pivot_query', [], [
            'success' => true, 'data' => ['answer_appendix' => '*По объёмам и упаковке:*', 'appendix_title' => $title],
        ]);
        $line = app(VerifiedLine::class);

        $this->assertSame('*По объёмам и упаковке:*', $line->tailFor([$call('c1', 'Колы')], 'Ответ модели.'));
        $this->assertStringContainsString('**Сок т/п**', $line->tailFor([$call('c1', 'Колы'), $call('c2', 'Сок т/п')], 'Ответ модели.'));
        // Ответ из готового вывода инструмента уже содержит разбивку.
        $this->assertSame('', $line->tailFor([$call('c1', 'Колы')], 'Продано 1 шт. По объёмам: 1 л — 1 шт (стекло).'));
    }

    /**
     * @return array<string, mixed>
     */
    private function pivot(string $category): array
    {
        return app(PivotQueryTool::class)->execute([
            'measures' => ['quantity'], 'dimensions' => [], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => $category]],
        ])['data'];
    }

    /**
     * @param  list<array<string, mixed>>  $goods
     */
    private function fakeGoods(array $goods): void
    {
        Http::swap(new Factory);
        Http::fake(function (Request $request) use ($goods) {
            $sql = $request->body();

            $rows = match (true) {
                str_contains($sql, 'goods_name') => $goods,
                str_contains($sql, 'min(date) AS first_date') => [['first_date' => '2026-06-01', 'last_date' => '2026-09-28', 'rows' => 1000]],
                str_contains($sql, 'max(updated_at)') => [['updated_at' => '2026-09-28 03:00:00']],
                str_contains($sql, 'DISTINCT') => [['value' => $goods[0]['goods_category']]],
                default => [['m_quantity' => array_sum(array_column($goods, 'goods_quantity'))]],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }
}
