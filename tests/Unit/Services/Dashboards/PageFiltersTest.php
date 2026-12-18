<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Dashboards;

use App\Exceptions\UnknownFilterNameException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Dashboards\FilterNames;
use App\Services\Dashboards\PageFilters;
use App\Services\Dashboards\WidgetSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Фильтры страницы дашборда: период, магазин, категория на все виджеты сразу.
 *
 * Фильтр не меняет сохранённый дашборд и не расширяет права: он накладывается на спецификацию перед расчётом, там, где не мешает
 * замыслу автора, а где мешает — называется «не применён».
 */
class PageFiltersTest extends TestCase
{
    private function filters(): PageFilters
    {
        $assortment = new FakeAssortment(categories: ['Колы', 'Горошек консервированный'], warehouses: ['Магазин Амид- 5 (19 мкр.)', 'Магазин Амид- 8 (Спутник)', 'Магазин Амид-13 (8 мкр.)']);
        $schema = new AnalyticsSchema;

        return new PageFilters(new FilterNames($assortment), new WidgetSpec($schema), $schema);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function spec(array $arguments = []): array
    {
        return ['title' => 'Выручка', 'tool' => 'run_pivot_query', 'chart_type' => 'auto', 'arguments' => $arguments + ['measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_30_days']];
    }

    public function test_nothing_set_changes_nothing(): void
    {
        $filters = $this->filters()->parse([]);
        $result = $this->filters()->apply($this->spec(), $filters);

        $this->assertTrue($this->filters()->isEmpty($filters));
        $this->assertSame($this->spec(), $result['spec']);
        $this->assertSame([], $result['applied']);
    }

    public function test_the_period_store_and_category_are_laid_over_a_widget_that_has_none_of_them(): void
    {
        $parsed = $this->filters()->parse(['period' => 'last_month', 'store' => 'магазина 8', 'category' => 'колы']);
        $result = $this->filters()->apply($this->spec(['dimensions' => ['product_name']]), $parsed);
        $arguments = $result['spec']['arguments'];

        $this->assertSame('last_month', $arguments['period']);
        $this->assertContains(['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 8 (Спутник)'], $arguments['filters']);
        $this->assertContains(['column' => 'category', 'operator' => 'eq', 'value' => 'Колы'], $arguments['filters']);
        $this->assertSame(['период', 'магазин', 'категория'], $result['applied']);
        $this->assertSame([], $result['skipped']);
    }

    public function test_a_widget_that_compares_stores_or_categories_is_not_narrowed_to_one_row(): void
    {
        $parsed = $this->filters()->parse(['store' => 'магазин 5', 'category' => 'колы']);

        $byStore = $this->filters()->apply($this->spec(['dimensions' => ['warehouse']]), $parsed);
        $this->assertSame(['категория'], $byStore['applied']);
        $this->assertSame(['магазин: виджет сравнивает магазины'], $byStore['skipped']);

        $byCategory = $this->filters()->apply($this->spec(['dimensions' => ['category']]), $parsed);
        $this->assertSame(['магазин'], $byCategory['applied']);
        $this->assertSame(['категория: виджет сравнивает категории'], $byCategory['skipped']);
    }

    public function test_a_custom_period_is_two_dates_and_replaces_a_named_one(): void
    {
        $parsed = $this->filters()->parse(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        $arguments = $this->filters()->apply($this->spec(), $parsed)['spec']['arguments'];

        $this->assertSame('2026-11-01', $arguments['period_start']);
        $this->assertSame('2026-11-30', $arguments['period_end']);
        $this->assertArrayNotHasKey('period', $arguments);
    }

    public function test_what_the_author_fixed_stays_and_is_named_as_not_applied(): void
    {
        $fixed = $this->spec(['period' => null, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'filters' => [
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 5 (19 мкр.)'],
            ['column' => 'category', 'operator' => 'eq', 'value' => 'Колы'],
        ]]);
        unset($fixed['arguments']['period']);
        $parsed = $this->filters()->parse(['period' => 'last_week', 'store' => 'магазин 8', 'category' => 'горошка']);

        $result = $this->filters()->apply($fixed, $parsed);

        $this->assertSame('2026-10-01', $result['spec']['arguments']['period_start'], 'даты автора не заменены');
        $this->assertCount(2, $result['spec']['arguments']['filters'], 'магазин и категория автора не дополнены');
        $this->assertSame([], $result['applied']);
        $this->assertCount(3, $result['skipped']);
    }

    public function test_stock_has_no_period_and_keeps_the_store_and_category_filters(): void
    {
        $stock = ['title' => 'Остаток', 'tool' => 'run_pivot_query', 'chart_type' => 'auto', 'arguments' => ['table' => 'stock', 'measures' => ['quantity'], 'dimensions' => []]];
        $result = $this->filters()->apply($stock, $this->filters()->parse(['period' => 'yesterday', 'store' => 'магазин 5']));

        $this->assertArrayNotHasKey('period', $result['spec']['arguments']);
        $this->assertSame(['магазин'], $result['applied']);
        $this->assertSame(['период: у остатков периода нет'], $result['skipped']);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function badInput(): array
    {
        return [
            'неизвестный период' => [['period' => 'next_decade'], 'Такого периода нет'],
            'свой период без дат' => [['period' => 'custom'], 'двумя датами'],
            'конец раньше начала' => [['period' => 'custom', 'from' => '2026-11-30', 'to' => '2026-11-01'], 'раньше его начала'],
            'не дата' => [['period' => 'custom', 'from' => '31.02.2026', 'to' => '2026-11-01'], 'двумя датами'],
            'слишком длинный' => [['period' => 'custom', 'from' => '2000-01-01', 'to' => '2026-11-01'], 'пяти лет'],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('badInput')]
    public function test_bad_input_is_refused_with_a_sentence(array $query, string $expected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        $this->filters()->parse($query);
    }

    public function test_an_unknown_store_or_category_is_refused_with_suggestions_not_applied_silently(): void
    {
        $this->expectException(UnknownFilterNameException::class);

        $this->filters()->parse(['store' => 'магазин 77']);
    }

    public function test_the_query_and_the_description_carry_only_what_is_set(): void
    {
        $parsed = $this->filters()->parse(['store' => 'магазин 5']);

        $this->assertSame(['store' => 'Магазин Амид- 5 (19 мкр.)'], $this->filters()->query($parsed));
        $this->assertSame('магазин: Магазин Амид- 5 (19 мкр.)', $this->filters()->describe($parsed));
    }
}
