<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\DTO\Analytics\PivotSpec;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ReadOnlyQueryGuard;
use Tests\TestCase;

/**
 * Компилятор — третий рубеж защиты: он физически не умеет обращаться
 * к тому, чего нет в AnalyticsSchema.
 */
class QueryCompilerTest extends TestCase
{
    private AnalyticsSchema $schema;

    private QueryCompiler $compiler;

    private PeriodResolver $periods;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = new AnalyticsSchema;
        $this->compiler = new QueryCompiler($this->schema);
        $this->periods = new PeriodResolver;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function compile(array $arguments): string
    {
        return $this->compiler->compile(
            PivotSpec::fromArray($arguments, $this->schema, $this->periods),
        );
    }

    public function test_it_compiles_a_grouped_query(): void
    {
        $sql = $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'period_start' => '2026-01-01',
            'period_end' => '2026-01-31',
            'limit' => 10,
        ]);

        $this->assertStringContainsString('sum(revenue) AS m_revenue', $sql);
        $this->assertStringContainsString('category AS d_category', $sql);
        $this->assertStringContainsString("date >= '2026-01-01'", $sql);
        $this->assertStringContainsString("date <= '2026-01-31'", $sql);
        $this->assertStringContainsString('GROUP BY d_category', $sql);
        $this->assertStringContainsString('LIMIT 10', $sql);
    }

    public function test_every_compiled_query_passes_the_read_only_guard(): void
    {
        $sql = $this->compile([
            'table' => 'sales',
            'measures' => ['revenue', 'margin_percent', 'average_check'],
            'dimensions' => ['month', 'category', 'warehouse'],
            'filters' => [
                ['column' => 'warehouse', 'operator' => 'in', 'value' => ['Основной', 'Юг']],
                ['column' => 'quantity', 'operator' => 'gte', 'value' => 5],
            ],
            'period' => 'last_quarter',
        ]);

        $this->assertTrue((new ReadOnlyQueryGuard)->isReadOnly($sql));
    }

    public function test_it_rejects_an_unknown_table(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);
        $this->expectExceptionMessageMatches('/отсутствует в витрине/u');

        $this->compile(['table' => 'users', 'measures' => ['revenue']]);
    }

    public function test_it_rejects_an_invented_measure_and_lists_the_valid_ones(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);
        // Сообщение возвращается модели — она должна увидеть допустимые значения.
        $this->expectExceptionMessageMatches('/revenue/u');

        $this->compile(['table' => 'sales', 'measures' => ['profit_forecast']]);
    }

    public function test_it_rejects_an_invented_dimension(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['manager'],
        ]);
    }

    public function test_it_rejects_a_filter_on_an_unknown_column(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'filters' => [['column' => 'secret_column', 'operator' => 'eq', 'value' => 'x']],
        ]);
    }

    /**
     * Значение фильтра — всегда данные. Даже полностью враждебная строка
     * попадает в запрос только как экранированный литерал.
     */
    public function test_it_neutralises_injection_attempts_in_filter_values(): void
    {
        $sql = $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'filters' => [[
                'column' => 'category',
                'operator' => 'eq',
                'value' => "х'; DROP TABLE analytics.sales; --",
            ]],
            'period' => 'last_month',
        ]);

        $this->assertStringContainsString("\\'; DROP TABLE analytics.sales; --'", $sql);
        $this->assertTrue((new ReadOnlyQueryGuard)->isReadOnly($sql));
    }

    public function test_it_rejects_a_text_operator_on_a_numeric_column(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'filters' => [['column' => 'revenue', 'operator' => 'contains', 'value' => '100']],
        ]);
    }

    public function test_it_caps_the_row_limit(): void
    {
        $sql = $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['sku'],
            'limit' => 999999,
        ]);

        $this->assertStringContainsString('LIMIT '.PivotSpec::MAX_LIMIT, $sql);
    }

    public function test_it_rejects_more_dimensions_than_allowed(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['category', 'warehouse', 'sku', 'product_name'],
        ]);
    }

    /**
     * Для DateTime-колонки верхняя граница должна быть строгой и сдвинутой
     * на сутки, иначе заказы, созданные позже полуночи последнего дня,
     * молча выпадут из отчёта.
     */
    public function test_it_uses_a_half_open_interval_for_datetime_columns(): void
    {
        $sql = $this->compile([
            'table' => 'orders',
            'measures' => ['orders_count'],
            'period_start' => '2026-03-01',
            'period_end' => '2026-03-31',
        ]);

        $this->assertStringContainsString("created_at >= '2026-03-01 00:00:00'", $sql);
        $this->assertStringContainsString("created_at < '2026-04-01 00:00:00'", $sql);
    }

    /**
     * У справочника номенклатуры нет дат. Молча проигнорировать период
     * нельзя: агент сообщил бы пользователю период, которого в расчёте не было.
     */
    public function test_it_rejects_a_period_for_a_table_without_dates(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);
        $this->expectExceptionMessageMatches('/не содержит даты/u');

        $this->compile([
            'table' => 'nomenclature',
            'measures' => ['sku_count'],
            'period' => 'last_month',
        ]);
    }

    public function test_it_rejects_sorting_by_a_column_that_was_not_selected(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        $this->compile([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'order_by' => 'margin',
        ]);
    }

    public function test_it_omits_grouping_when_no_dimensions_are_requested(): void
    {
        $sql = $this->compile(['table' => 'sales', 'measures' => ['revenue']]);

        $this->assertStringNotContainsString('GROUP BY', $sql);
        $this->assertStringNotContainsString('ORDER BY', $sql);
    }

    /**
     * «Штучные товары» — отбор, которого нет колонкой: количество у весовых товаров — килограммы, и ранжирование
     * «по штукам» без него состояло бы из одних весовых (0,32 кг). Отбор принимает только да или нет и никогда не
     * становится разрезом.
     */
    public function test_the_piece_goods_filter_is_a_subquery_on_the_table_itself(): void
    {
        $sql = $this->compile([
            'table' => 'sales',
            'measures' => ['quantity'],
            'dimensions' => ['product_name'],
            'filters' => [['column' => 'piece_goods', 'operator' => 'eq', 'value' => 1]],
        ]);

        $this->assertStringContainsString('sku NOT IN (SELECT sku FROM analytics.sales WHERE quantity != floor(quantity))', $sql);

        $not = $this->compile([
            'table' => 'sales',
            'measures' => ['quantity'],
            'filters' => [['column' => 'piece_goods', 'operator' => 'eq', 'value' => 0]],
        ]);

        $this->assertStringContainsString('NOT (sku NOT IN (', $not);
    }

    public function test_the_piece_goods_filter_cannot_be_compared_or_grouped_by(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        $this->compile([
            'table' => 'sales',
            'measures' => ['quantity'],
            'filters' => [['column' => 'piece_goods', 'operator' => 'gt', 'value' => 5]],
        ]);
    }

    /**
     * DATA-004: подзапрос внутри производного отбора обращается к sales сам, и без метки области категорийному
     * менеджеру такой отбор отклоняла проверка («запрос не содержит ограничения»). Класс: любой производный отбор
     * с подзапросом к таблице витрины несёт то же условие по категориям, что и основной запрос.
     */
    public function test_derived_filter_subqueries_carry_the_category_scope(): void
    {
        $cases = [
            'piece_goods' => [
                ['table' => 'sales', 'measures' => ['quantity'], 'dimensions' => ['product_name'], 'filters' => [['column' => 'piece_goods', 'operator' => 'eq', 'value' => 1]]],
                'WHERE quantity != floor(quantity) AND (category IN (',
            ],
            'unsold_in_period' => [
                ['table' => 'nomenclature', 'measures' => ['sku_count'], 'filters' => [['column' => 'unsold_in_period', 'operator' => 'between', 'value' => ['2026-09-01', '2026-09-30']]]],
                "AND date <= '2026-09-30' AND (category IN (",
            ],
        ];

        foreach ($cases as $filter => [$arguments, $subqueryScope]) {
            $sql = CategoryScope::run(['Игрушки'], fn (): string => $this->compile($arguments));

            $this->assertStringContainsString($subqueryScope, $sql, $filter);
            $this->assertSame(substr_count($sql, CategoryScope::marker()), substr_count(strtolower($sql), 'analytics.'), $filter.': у каждого обращения к таблице своё условие');

            CategoryScope::run(['Игрушки'], function () use ($sql): void {
                CategoryScope::assertScoped($sql);
            });
        }
    }

    public function test_derived_filter_subqueries_are_unchanged_without_a_scope(): void
    {
        $sql = $this->compile(['table' => 'sales', 'measures' => ['quantity'], 'filters' => [['column' => 'piece_goods', 'operator' => 'eq', 'value' => 1]]]);
        $range = $this->compile(['table' => 'nomenclature', 'measures' => ['sku_count'], 'filters' => [['column' => 'unsold_in_period', 'operator' => 'between', 'value' => ['2026-09-01', '2026-09-30']]]]);

        $this->assertStringContainsString('WHERE quantity != floor(quantity))', $sql);
        $this->assertStringContainsString("AND date <= '2026-09-30')", $range);
        $this->assertStringNotContainsString('category-scope', $sql.$range);
    }

    public function test_a_derived_filter_is_not_a_dimension(): void
    {
        $this->assertFalse($this->schema->hasDimension('sales', 'piece_goods'));
        $this->assertArrayNotHasKey('piece_goods', $this->schema->columns('sales'));
    }

    public function test_ties_in_a_ranking_are_ordered_by_the_dimensions(): void
    {
        $sql = $this->compile([
            'table' => 'sales',
            'measures' => ['quantity'],
            'dimensions' => ['product_name'],
            'order_by' => 'quantity',
            'order_direction' => 'asc',
        ]);

        $this->assertStringContainsString('ORDER BY m_quantity ASC NULLS LAST, d_product_name ASC', $sql);
    }
}
