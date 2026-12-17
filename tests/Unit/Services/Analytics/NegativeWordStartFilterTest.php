<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\DTO\Analytics\AnalyticsFilter;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\PivotQueryTool;
use App\Support\WordStart;
use Tests\TestCase;

/**
 * Отрицательный отбор по началу слова («выручка без табака и лимонада», P-NLP-01).
 *
 * Правило границы слова общее с `word_starts`; отбор ставится там же и под той же областью доступа. «Без А и Б» исключает
 * наименование с любым из слов, «без сока яблочного» (`not_words_start`) — только наименование, где есть все слова.
 */
final class NegativeWordStartFilterTest extends TestCase
{
    private function compiler(): QueryCompiler
    {
        return new QueryCompiler(new AnalyticsSchema);
    }

    private function filter(string $operator, string|array $value): AnalyticsFilter
    {
        return AnalyticsFilter::fromArray(['column' => 'product_name', 'operator' => $operator, 'value' => $value], new AnalyticsSchema, 'sales');
    }

    /**
     * Что исключил бы отбор по условию в SQL, воспроизведённому на PHP: те же шаблоны, что уходят в `match()`.
     *
     * @param  list<string>  $words
     */
    private function excludes(string $operator, array $words, string $name): bool
    {
        $hits = array_map(
            static fn (string $word): bool => preg_match('/'.str_replace('/', '\/', WordStart::pattern(mb_strtolower($word))).'/u', mb_strtolower($name)) === 1,
            $words,
        );

        return $operator === 'not_word_starts' ? in_array(true, $hits, true) : ! in_array(false, $hits, true);
    }

    public function test_one_word_is_excluded_from_the_start_of_a_word_only(): void
    {
        $where = $this->compiler()->compileWhere('sales', null, [$this->filter('not_word_starts', 'сок')]);

        $this->assertStringContainsString('NOT (match(lowerUTF8(product_name), ', $where);
        $this->assertTrue($this->excludes('not_word_starts', ['сок'], 'Сок яблочный «Добрый» 1 л'));
        $this->assertFalse($this->excludes('not_word_starts', ['сок'], 'Лаваш «Колосок» 650 г'), 'Внутри слова — не начало слова.');
    }

    public function test_a_list_excludes_a_name_with_any_of_the_words(): void
    {
        $where = $this->compiler()->compileWhere('sales', null, [$this->filter('not_word_starts', ['табак', 'лимонад'])]);

        $this->assertSame(1, substr_count($where, 'NOT ('));
        $this->assertStringContainsString(' OR match(lowerUTF8(product_name), ', $where);
        $this->assertTrue($this->excludes('not_word_starts', ['табак', 'лимонад'], 'Табак трубочный «Вишня»'));
        $this->assertTrue($this->excludes('not_word_starts', ['табак', 'лимонад'], 'Лимонад «Дюшес» 0,5 л'));
        $this->assertFalse($this->excludes('not_word_starts', ['табак', 'лимонад'], 'Хлеб белый нарезной'));
    }

    public function test_all_words_must_be_present_to_exclude_with_not_words_start(): void
    {
        $where = $this->compiler()->compileWhere('sales', null, [$this->filter('not_words_start', ['сок', 'яблочн'])]);

        $this->assertStringContainsString(' AND match(lowerUTF8(product_name), ', $where);
        $this->assertTrue($this->excludes('not_words_start', ['сок', 'яблочн'], 'Сок яблочный «Добрый» 1 л'));
        $this->assertFalse($this->excludes('not_words_start', ['сок', 'яблочн'], 'Сок вишнёвый «Добрый» 1 л'));
        $this->assertFalse($this->excludes('not_words_start', ['сок', 'яблочн'], 'Яблоки красные'));
    }

    public function test_the_arity_is_checked(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        $this->filter('not_words_start', 'сок');
    }

    public function test_the_operators_are_for_text_columns_only(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        AnalyticsFilter::fromArray(['column' => 'revenue', 'operator' => 'not_word_starts', 'value' => 'сок'], new AnalyticsSchema, 'sales');
    }

    public function test_the_operators_are_in_the_tool_contract(): void
    {
        $this->assertContains('not_word_starts', AnalyticsFilter::OPERATORS);
        $this->assertContains('not_words_start', AnalyticsFilter::OPERATORS);

        $operators = app(PivotQueryTool::class)->definition()->inputSchema['properties']['filters']['items']['properties']['operator']['enum'] ?? [];

        $this->assertContains('not_word_starts', $operators);
    }

    public function test_the_exclusion_sits_next_to_the_access_scope_in_the_same_where(): void
    {
        $where = AccessScope::run(new AccessScope(['Игрушки'], ['Магазин 1']), fn (): string => $this->compiler()->compileWhere('sales', null, [$this->filter('not_word_starts', ['табак'])]));

        $this->assertStringContainsString('NOT (match(lowerUTF8(product_name), ', $where);
        $this->assertStringContainsString("category IN ('Игрушки')", $where);
        $this->assertStringContainsString("warehouse IN ('Магазин 1')", $where);
        $this->assertStringContainsString(CategoryScope::marker(), $where);
    }

    public function test_a_pivot_query_with_the_exclusion_reaches_the_mart_and_passes_its_guard(): void
    {
        $sent = [];
        $warehouse = new class($sent) extends ClickHouseService
        {
            /** @param  list<string>  $sent */
            public function __construct(public array &$sent) {}

            public function readQuery(string $query): array
            {
                AccessScope::assertScoped($query);
                $this->sent[] = $query;
                if (str_contains($query, 'AS available_rows')) {
                    return [['available_rows' => 1000, 'period_rows' => 900]];
                }
                if (str_contains($query, 'AS source_row_count')) {
                    return [['m_revenue' => 0, 'source_row_count' => 0]];
                }

                return str_contains($query, 'min(date)') ? [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]] : [];
            }
        };
        $schema = new AnalyticsSchema;
        $tool = new PivotQueryTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));
        $result = $tool->execute([
            'table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_30_days',
            'filters' => [['column' => 'product_name', 'operator' => 'not_word_starts', 'value' => ['табак', 'лимонад']]],
        ]);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $main = array_values(array_filter($sent, static fn (string $q): bool => str_contains($q, 'NOT (match(lowerUTF8(product_name)')));
        $this->assertNotEmpty($main);
        $this->assertSame('empty_filter', $result['data']['diagnosis']);
        $this->assertSame([], $result['data']['totals']);
        $this->assertCount(1, array_filter($sent, static fn (string $sql): bool => str_contains($sql, 'AS available_rows')));
    }
}
