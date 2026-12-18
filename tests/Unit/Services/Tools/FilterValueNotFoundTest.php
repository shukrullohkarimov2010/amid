<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Agent\SubjectResolver;
use App\Services\Tools\FilterValueResolver;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Отбор по названию, которого нет в данных, не должен превращаться в ноль.
 *
 * Живой дефект банка вопросов (Q026): отбор category = «молочка» вернул выручку 0 и долю 0 %, и ответ
 * гласил «доля молочки в выручке сети — 0 %» при настоящих 3,77 % у «Молочных продуктов».
 */
final class FilterValueNotFoundTest extends TestCase
{
    private const CATEGORIES = [
        'Алкогольная продукция', 'Бакалея', 'Бытовая химия', 'Гигиена и красота', 'Детское питание',
        'Замороженные продукты', 'Кондитерские изделия', 'Корма для животных', 'Кулинария и готовая еда',
        'Молочные продукты', 'Мясо и птица', 'Напитки безалкогольные', 'Овощи и фрукты', 'Рыба и морепродукты',
        'Табачная продукция', 'Товары для дома', 'Хлеб и выпечка', 'Чай и кофе',
    ];

    /** @var list<string> SQL всех запросов к витрине в порядке отправки */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->queries = [];
    }

    /**
     * @param  array<string, list<string>>  $known  колонка => значения, которые вернёт запрос DISTINCT
     * @param  callable(string): ?list<array<string, mixed>>|null  $answer  ответ на прочие запросы
     */
    private function fakeClickHouse(array $known, ?callable $answer = null): void
    {
        Http::fake(function (Request $request) use ($known, $answer) {
            $body = $request->body();
            $this->queries[] = $body;

            if (preg_match('/SELECT DISTINCT (\w+) AS value FROM/', $body, $m) === 1) {
                $rows = array_map(static fn (string $value): array => ['value' => $value], $known[$m[1]] ?? []);
            } else {
                $rows = match (true) {
                    str_contains($body, 'min(date) AS first_date') => [['first_date' => '2025-01-01', 'last_date' => '2026-09-28', 'rows' => 1000]],
                    str_contains($body, 'max(updated_at) AS updated_at') => [['updated_at' => '2026-09-28 03:00:00']],
                    default => $answer !== null ? ($answer($body) ?? []) : [['m_revenue' => 100.0]],
                };
            }

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function callTool(array $filters, array $extra = []): array
    {
        return app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'filters' => $filters,
        ] + $extra)['data'];
    }

    /**
     * Выполнялся ли основной запрос с агрегатом, а не только справочные.
     */
    private function aggregateWasRun(): bool
    {
        foreach ($this->queries as $sql) {
            if (str_contains($sql, 'm_revenue')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function spellingsOfRealCategories(): array
    {
        $cases = [];

        foreach (self::CATEGORIES as $category) {
            $cases[$category.': как есть'] = [$category, $category];
            $cases[$category.': нижний регистр'] = [mb_strtolower($category), $category];
            $cases[$category.': верхний регистр'] = [mb_strtoupper($category), $category];
            $cases[$category.': кавычки и пробелы'] = ['  «'.str_replace(' ', '  ', $category).'»  ', $category];
        }

        return $cases;
    }

    #[DataProvider('spellingsOfRealCategories')]
    public function test_an_existing_category_is_filtered_by_its_canonical_spelling_as_before(string $written, string $canonical): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => $written]]);

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertArrayNotHasKey('filter_resolutions', $data);
        $this->assertArrayNotHasKey('filters_not_found', $data);
        $this->assertSame(100.0, $data['totals']['revenue']);
        $this->assertTrue($this->aggregateWasRun());
        $this->assertStringContainsString("category = '{$canonical}'", implode("\n", $this->queries));
    }

    /**
     * Найдено живым чатом: модель передала магазин «34мкр», в данных «Магазин Амид-12 (34 мкр.)», и ответ гласил «Расчёт не
     * выполнялся: значения «34мкр» в данных нет». Однозначное название приводится к записи данных; двусмысленное не угадывается.
     */
    public function test_a_store_written_glued_or_loosely_is_resolved_when_it_is_unambiguous(): void
    {
        $stores = ['Магазин Амид-12 (34 мкр.)', 'Магазин Амид-13 (8 мкр.)', 'Магазин Амид-17 (8мкр-Миёна)', 'Магазин Амид- 8 (Спутник)'];
        $this->fakeClickHouse(['warehouse' => $stores]);

        $data = $this->callTool([['column' => 'warehouse', 'operator' => 'eq', 'value' => '34мкр']]);

        $this->assertArrayNotHasKey('filters_not_found', $data);
        $this->assertSame('Магазин Амид-12 (34 мкр.)', $data['filter_resolutions'][0]['resolved'] ?? null);
        $this->assertStringContainsString("warehouse = 'Магазин Амид-12 (34 мкр.)'", implode("\n", $this->queries));
        $this->assertTrue($this->aggregateWasRun());

        $this->queries = [];
        $ambiguous = $this->callTool([['column' => 'warehouse', 'operator' => 'eq', 'value' => '8мкр']]);

        $this->assertArrayHasKey('filters_not_found', $ambiguous, 'два магазина на 8 мкр.: название не угадывается');
    }

    public function test_yo_and_ye_are_the_same_letter(): void
    {
        $this->fakeClickHouse(['warehouse' => ['Гипермаркет Орёл Новый']]);

        $data = $this->callTool([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'гипермаркет орел новый']]);

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertStringContainsString("warehouse = 'Гипермаркет Орёл Новый'", implode("\n", $this->queries));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function colloquialNames(): array
    {
        return [
            'молочка' => ['молочка', 'Молочные продукты'],
            'Молочка с большой буквы' => ['Молочка', 'Молочные продукты'],
            'мясо' => ['мясо', 'Мясо и птица'],
            'овощи' => ['овощи', 'Овощи и фрукты'],
            'алкоголь' => ['алкоголь', 'Алкогольная продукция'],
            'химия' => ['химия', 'Бытовая химия'],
            'сладости' => ['сладости', 'Кондитерские изделия'],
            'заморозка' => ['заморозка', 'Замороженные продукты'],
            'хлеб' => ['хлеб', 'Хлеб и выпечка'],
            'табак' => ['табак', 'Табачная продукция'],
            'сигареты' => ['сигареты', 'Табачная продукция'],
            'напитки' => ['напитки', 'Напитки безалкогольные'],
            'корма' => ['корма', 'Корма для животных'],
            'кулинария' => ['кулинария', 'Кулинария и готовая еда'],
        ];
    }

    #[DataProvider('colloquialNames')]
    public function test_a_colloquial_category_is_resolved_and_the_resolution_is_reported(string $spoken, string $canonical): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => $spoken]]);

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertSame([['column' => 'category', 'requested' => $spoken, 'resolved' => $canonical]], $data['filter_resolutions']);
        $this->assertStringContainsString("«{$spoken}» → «{$canonical}»", $data['answer_guidance']);
        $this->assertStringContainsString("category = '{$canonical}'", implode("\n", $this->queries));
        $this->assertSame(100.0, $data['totals']['revenue']);
    }

    public function test_the_q026_share_is_counted_for_the_resolved_category_not_for_zero(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES], static fn (string $body): array => [[
            'm_revenue' => str_contains($body, "category = 'Молочные продукты'") ? 10_046_335.96 : 266_435_639.07,
        ]]);

        $data = $this->callTool(
            [['column' => 'category', 'operator' => 'eq', 'value' => 'молочка']],
            ['share_of_whole' => true],
        );

        $this->assertSame(3.77, $data['rows'][0]['share_of_whole_percent']);
        $this->assertSame(266_435_639.07, $data['whole_totals']['revenue']);
        $this->assertSame('Молочные продукты', $data['filter_resolutions'][0]['resolved']);
    }

    public function test_an_unknown_category_runs_no_query_and_returns_no_zeros(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = $this->callTool(
            [['column' => 'category', 'operator' => 'eq', 'value' => 'Космические корабли']],
            ['share_of_whole' => true],
        );

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame([], $data['rows']);
        $this->assertSame(0, $data['row_count']);
        $this->assertArrayNotHasKey('totals', $data);
        $this->assertArrayNotHasKey('whole_totals', $data);
        $this->assertFalse($this->aggregateWasRun());
        $this->assertStringContainsString('Не называй ноль', $data['answer_guidance']);
        $this->assertStringContainsString('Космические корабли', $data['conclusion']);
    }

    public function test_few_categories_are_listed_in_full(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $missing = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => 'Космические корабли']])['filters_not_found'][0];

        $this->assertSame('category', $missing['column']);
        $this->assertSame('Космические корабли', $missing['requested']);
        $this->assertSame(18, $missing['available_count']);
        $this->assertSame(self::CATEGORIES, $missing['available_values']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nearMisses(): array
    {
        return [
            'молочная продукция' => ['молочная продукция', 'Молочные продукты'],
            'кондитерка' => ['кондитерка', 'Кондитерские изделия'],
            'замороженка' => ['замороженка', 'Замороженные продукты'],
            'Молочные продукты с опечаткой' => ['Молочные продкты', 'Молочные продукты'],
            'мясные изделия' => ['мясо птица рыба', 'Мясо и птица'],
        ];
    }

    #[DataProvider('nearMisses')]
    public function test_suggestions_name_the_closest_existing_value_first(string $requested, string $expectedFirst): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => $requested]]);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame($expectedFirst, $data['filters_not_found'][0]['suggestions'][0]);
        $this->assertLessThanOrEqual(5, count($data['filters_not_found'][0]['suggestions']));
        $this->assertStringContainsString($expectedFirst, $data['conclusion']);
    }

    public function test_a_multiword_phrase_is_not_silently_replaced_by_a_loosely_related_category(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => 'продукты питания']]);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertArrayNotHasKey('filter_resolutions', $data);
    }

    public function test_a_list_with_some_missing_values_runs_for_the_found_ones_and_names_the_rest(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = $this->callTool([['column' => 'category', 'operator' => 'in', 'value' => ['Мясо и птица', 'молочка', 'Фантастика']]]);

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertSame('Фантастика', $data['filters_not_found'][0]['requested']);
        $this->assertSame('молочка', $data['filter_resolutions'][0]['requested']);
        $this->assertStringContainsString("category IN ('Мясо и птица', 'Молочные продукты')", implode("\n", $this->queries));
        $this->assertStringContainsString('«Фантастика»', $data['answer_guidance']);
        $this->assertTrue($this->aggregateWasRun());
    }

    public function test_a_list_with_nothing_found_is_not_run(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = $this->callTool([['column' => 'category', 'operator' => 'in', 'value' => ['Фантастика', 'Детективы']]]);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertCount(2, $data['filters_not_found']);
        $this->assertFalse($this->aggregateWasRun());
    }

    public function test_one_missing_filter_blocks_the_query_even_if_another_filter_is_fine(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES, 'warehouse' => ['Супермаркет Казань Северный']]);

        $data = $this->callTool([
            ['column' => 'category', 'operator' => 'eq', 'value' => 'Мясо и птица'],
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Атлантида'],
        ]);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame('warehouse', $data['filters_not_found'][0]['column']);
        $this->assertFalse($this->aggregateWasRun());
    }

    public function test_an_unknown_warehouse_is_not_found_and_a_real_one_works(): void
    {
        $warehouses = ['Гипермаркет Москва Северный', 'Супермаркет Москва Восточный', 'Экспресс Москва Парковый', 'Супермаркет Казань Северный'];
        $this->fakeClickHouse(['warehouse' => $warehouses]);

        $missing = $this->callTool([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Атлантида']]);

        $this->assertTrue($missing['filter_value_not_found']);
        $this->assertSame([], $missing['filters_not_found'][0]['suggestions']);

        $found = $this->callTool([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'супермаркет казань северный']]);

        $this->assertArrayNotHasKey('filter_value_not_found', $found);
        $this->assertStringContainsString("warehouse = 'Супермаркет Казань Северный'", implode("\n", $this->queries));
    }

    public function test_a_city_instead_of_a_warehouse_name_offers_the_matching_warehouses(): void
    {
        $warehouses = ['Гипермаркет Москва Северный', 'Супермаркет Москва Восточный', 'Экспресс Москва Парковый', 'Супермаркет Казань Северный'];
        $this->fakeClickHouse(['warehouse' => $warehouses]);

        $data = $this->callTool([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Москва']]);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertEqualsCanonicalizing(
            ['Гипермаркет Москва Северный', 'Супермаркет Москва Восточный', 'Экспресс Москва Парковый'],
            $data['filters_not_found'][0]['suggestions'],
        );
        $this->assertStringContainsString('contains', $data['answer_guidance']);
    }

    public function test_many_values_are_counted_but_not_listed(): void
    {
        $warehouses = array_map(static fn (int $n): string => 'Магазин '.$n, range(1, 40));
        $this->fakeClickHouse(['warehouse' => $warehouses]);

        $missing = $this->callTool([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Атлантида']])['filters_not_found'][0];

        $this->assertSame(40, $missing['available_count']);
        $this->assertArrayNotHasKey('available_values', $missing);
    }

    public function test_the_unit_of_the_nomenclature_is_checked_too(): void
    {
        $this->fakeClickHouse(['unit' => ['кг', 'шт']], static fn (): array => [['m_sku_count' => 7]]);

        $data = app(PivotQueryTool::class)->execute([
            'table' => 'nomenclature', 'measures' => ['sku_count'],
            'filters' => [['column' => 'unit', 'operator' => 'eq', 'value' => 'литр']],
        ])['data'];

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame(['кг', 'шт'], $data['filters_not_found'][0]['available_values']);
    }

    public function test_the_filters_of_other_semantics_are_not_checked(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $filters = [
            ['column' => 'product_name', 'operator' => 'eq', 'value' => 'Несуществующий товар'],
            ['column' => 'sku', 'operator' => 'eq', 'value' => 'ZZZ-00001'],
            ['column' => 'document_id', 'operator' => 'eq', 'value' => 'DOC-0'],
            ['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'молок'],
            ['column' => 'category', 'operator' => 'ne', 'value' => 'молочка'],
            ['column' => 'category', 'operator' => 'contains', 'value' => 'молоч'],
        ];

        $data = $this->callTool($filters);

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertArrayNotHasKey('filter_resolutions', $data);
        $this->assertTrue($this->aggregateWasRun());

        foreach ($this->queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/SELECT DISTINCT (product_name|sku|document_id) AS value/', $sql);
        }

        $all = implode("\n", $this->queries);
        $this->assertStringContainsString("product_name = 'Несуществующий товар'", $all);
        $this->assertStringContainsString("category != 'молочка'", $all);
    }

    public function test_a_value_that_cannot_be_checked_leaves_the_query_as_it_was(): void
    {
        // Справочник пуст или витрина ответила не тем: проверять не по чему, отбор идёт как прежде.
        $this->fakeClickHouse(['category' => []]);

        $data = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => 'Космические корабли']]);

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertStringContainsString("category = 'Космические корабли'", implode("\n", $this->queries));
    }

    public function test_the_list_of_values_is_read_once_per_call(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $this->callTool([['column' => 'category', 'operator' => 'in', 'value' => ['Мясо и птица', 'Бакалея', 'Чай и кофе']]]);

        $distinct = array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, 'SELECT DISTINCT category AS value'));

        $this->assertCount(1, $distinct);
    }

    public function test_the_absent_in_mode_checks_the_category_too(): void
    {
        $this->fakeClickHouse(['category' => self::CATEGORIES]);

        $data = app(PivotQueryTool::class)->execute([
            'table' => 'stock', 'measures' => ['quantity'], 'absent_in' => 'warehouse',
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Космические корабли']],
        ])['data'];

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame('stock', $data['table']);
    }

    public function test_normalize_ignores_case_yo_quotes_and_spaces(): void
    {
        $this->assertSame('молочные продукты', FilterValueResolver::normalize('  «Молочные   Продукты». '));
        $this->assertSame('орел', FilterValueResolver::normalize('Орёл'));
        $this->assertSame('кока-кола', FilterValueResolver::normalize('"Кока-Кола"'));
        $this->assertSame('', FilterValueResolver::normalize('  «» '));
    }

    /**
     * Разговорные названия берутся из словаря SubjectResolver, а не из копии: каждое слово словаря обязано
     * разрешаться в категорию, чьё название начинается с его значения.
     */
    public function test_every_word_of_the_subject_resolver_dictionary_resolves_to_its_category(): void
    {
        $aliases = (new ReflectionClassConstant(SubjectResolver::class, 'CATEGORY_ALIASES'))->getValue();
        $this->assertNotEmpty($aliases);

        foreach ($aliases as $word => $categoryStart) {
            $this->fakeClickHouse(['category' => self::CATEGORIES]);
            Cache::flush();

            $data = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => $word]]);

            $this->assertArrayNotHasKey('filter_value_not_found', $data, "Слово словаря «{$word}» не разрешилось.");
            $this->assertStringStartsWith($categoryStart, $data['filter_resolutions'][0]['resolved'], "Слово «{$word}» разрешилось не в «{$categoryStart}…».");
        }
    }

    public function test_missing_sales_count_is_scoped_to_active_stores_and_checked_category(): void
    {
        $this->fakeClickHouse(['category' => ['Крупы 5%']], static fn (string $sql): ?array => str_contains($sql, 'countIf(') ? [
            ['warehouse' => 'Первый', 'matches_count' => 0], ['warehouse' => 'Второй', 'matches_count' => 8],
        ] : null);
        $args = ['measures' => ['orders_count'], 'dimensions' => ['warehouse'], 'missing_sales' => true,
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Крупы 5%']],
            'period_start' => '2026-09-01', 'period_end' => '2026-09-28'];
        $result = app(PivotQueryTool::class)->execute($args);
        $this->assertSame([['warehouse' => 'Первый', 'orders_count' => 0]], $result['data']['rows']);
        $this->assertSame(2, $result['data']['stores_checked']);
        $this->assertStringContainsString("countIf(category = 'Крупы 5%')", implode("\n", $this->queries));
        $this->assertStringContainsString('GROUP BY warehouse', implode("\n", $this->queries));
        $args['filters'][0]['operator'] = 'ne';
        $this->assertFalse(app(PivotQueryTool::class)->execute($args)['success']);
    }

    public function test_mean_uses_distinct_sales_days_and_keeps_the_total(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => [['m_revenue' => 200, 'm_days_count' => 3, 'source_row_count' => 20]]);
        $result = app(PivotQueryTool::class)->execute(['measures' => ['revenue', 'days_count'], 'daily_mean' => true,
            'period_start' => '2026-09-01', 'period_end' => '2026-09-28']);
        $this->assertSame(66.67, $result['data']['rows'][0]['revenue_per_day']);
        $this->assertEquals(200, $result['data']['totals']['revenue']);
        $this->assertStringContainsString('uniqExact(date)', implode("\n", $this->queries));
    }

    public function test_ratio_is_in_requested_order_and_never_divides_by_zero(): void
    {
        $args = ['measures' => ['revenue'], 'dimensions' => ['category'], 'ratio_in_order' => true,
            'filters' => [['column' => 'category', 'operator' => 'in', 'value' => ['Крупы', 'Соки']]],
            'period_start' => '2026-09-01', 'period_end' => '2026-09-28'];
        $this->fakeClickHouse(['category' => ['Соки', 'Крупы']], static fn (string $sql): array => [
            ['d_category' => 'Соки', 'm_revenue' => 200], ['d_category' => 'Крупы', 'm_revenue' => 0],
        ]);
        $this->assertEquals(0, app(PivotQueryTool::class)->execute($args)['data']['ratio']);
        $args['filters'][0]['value'] = ['Соки', 'Крупы'];
        $this->assertArrayNotHasKey('ratio', app(PivotQueryTool::class)->execute($args)['data']);
    }

    public function test_last_page_is_not_a_new_ranking_or_denominator(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => match (true) {
            str_contains($sql, 'AS n FROM') => [['n' => 6]],
            str_contains($sql, 'd_category') => [['d_category' => 'A', 'm_revenue' => 20]],
            default => [['m_revenue' => 400]],
        });
        $data = $this->callTool([], ['dimensions' => ['category'], 'offset' => 5, 'limit' => 5]);
        $this->assertTrue($data['truncated']);
        $this->assertEquals(400, $data['totals']['revenue']);
        $this->assertEquals(5, $data['rows'][0]['share_percent']);
        $this->assertEquals(6, $data['rows_in_selection']);
        $this->assertStringNotContainsString('Наибольшее', $data['conclusion']);
    }

    public function test_null_measure_does_not_become_zero(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => [['m_revenue' => null, 'source_row_count' => 4]]);
        $this->assertNull($this->callTool([])['totals']['revenue']);
    }

    public function test_daily_mean_rounds_only_after_division(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => [['m_revenue' => 1.009, 'm_days_count' => 2, 'source_row_count' => 4]]);
        $data = app(PivotQueryTool::class)->execute(['measures' => ['revenue', 'days_count'], 'daily_mean' => true,
            'period_start' => '2026-09-01', 'period_end' => '2026-09-28'])['data'];
        $this->assertEquals(1.01, $data['totals']['revenue']);
        $this->assertEquals(0.50, $data['rows'][0]['revenue_per_day']);
    }

    public function test_sums_use_unrounded_group_values(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => [
            ['d_category' => 'A', 'm_revenue' => 3.004], ['d_category' => 'B', 'm_revenue' => 2.004],
        ]);
        $this->assertEquals(5.01, $this->callTool([], ['dimensions' => ['category']])['totals']['revenue']);
    }

    public function test_single_fixed_group_and_joint_axes_are_not_named_as_overall_leaders(): void
    {
        $this->fakeClickHouse(['category' => ['Чай']], static fn (string $sql): array => [
            ['d_category' => 'Чай', 'd_warehouse' => 'A', 'm_revenue' => 25],
        ]);
        foreach ([['category'], ['category', 'warehouse']] as $dimensions) {
            $result = $this->callTool([['column' => 'category', 'operator' => 'eq', 'value' => 'Чай']], ['dimensions' => $dimensions]);
            $this->assertStringNotContainsString('Наибольшее', $result['conclusion']);
            $this->assertEquals(25, $result['totals']['revenue']);
        }
    }

    public function test_joint_breakdown_reports_each_amount_with_both_group_keys(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => [
            ['d_category' => 'Чай', 'd_warehouse' => 'Север', 'm_revenue' => 250],
            ['d_category' => 'Чай', 'd_warehouse' => 'Юг', 'm_revenue' => 150],
        ]);
        $data = $this->callTool([], ['dimensions' => ['category', 'warehouse']]);
        $this->assertStringContainsString('Чай → Север — выручка 250,00', $data['conclusion']);
        $this->assertStringContainsString('Чай → Юг — выручка 150,00', $data['conclusion']);
        $this->assertStringNotContainsString('Наибольшее', $data['conclusion']);
    }

    public function test_each_week_carries_all_asked_measures_in_the_conclusion(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => [
            ['d_week' => '2026-09-07', 'm_revenue' => 250.23, 'm_margin' => 41.12],
            ['d_week' => '2026-09-14', 'm_revenue' => 155, 'm_margin' => 0],
        ]);
        $data = app(PivotQueryTool::class)->execute(['measures' => ['revenue', 'margin'],
            'dimensions' => ['week'], 'order_by' => 'week', 'order_direction' => 'asc', 'list_measures' => true,
            'period_start' => '2026-09-07', 'period_end' => '2026-09-20'])['data'];
        $this->assertStringContainsString('выручка 250,23; маржа 41,12', $data['conclusion']);
        $this->assertStringContainsString('выручка 155,00; маржа 0,00', $data['conclusion']);
    }

    public function test_translated_totals_use_the_metric_labels_and_integer_receipts(): void
    {
        $this->fakeClickHouse([], static fn (string $sql): array => [
            ['m_revenue' => 155.22, 'm_orders_count' => 21, 'source_row_count' => 100],
        ]);
        foreach (['en' => ['Revenue', 'Number of receipts'], 'tg' => ['Даромад', 'Шумораи чекҳо']] as $locale => [$money, $count]) {
            app()->setLocale($locale);
            $data = app(PivotQueryTool::class)->execute(['measures' => ['revenue', 'orders_count'],
                'summary_measures' => ['orders_count'], 'period_start' => '2026-09-07', 'period_end' => '2026-09-20'])['data'];
            $this->assertStringContainsString($money.' — 155', $data['conclusion']);
            $this->assertStringContainsString($count.' — 21.', $data['conclusion']);
            $this->assertStringNotContainsString('шт.', $data['conclusion']);
        }
    }
}
