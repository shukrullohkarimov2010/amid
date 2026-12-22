<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\SqlPlan;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\TestCase;

/**
 * Валюта и единицы берутся из каталога по колонке представления, а не со слов модели.
 */
final class ColumnMeaningsTest extends TestCase
{
    /**
     * @param  list<array{name: string, source: string|null, kind: string|null, title: string|null}>  $columns
     * @return array<string, ColumnMeaning>
     */
    private function resolve(array $columns, SqlResult $result): array
    {
        $plan = new SqlPlan('Что-то.', 'SELECT 1', null, [], [], $columns, null, null);

        return (new ColumnMeanings(new FakeSqlCatalog))->resolve($plan, $result, new ValidatedSql('SELECT 1', ['sales'], [], 200));
    }

    public function test_a_money_column_gets_the_catalog_currency_through_its_source(): void
    {
        $result = new SqlResult(['total'], ['Float64'], [['total' => 5]], 0.1, false);
        $meanings = $this->resolve([['name' => 'total', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка']], $result);

        $this->assertSame(ColumnMeaning::MONEY, $meanings['total']->kind);
        $this->assertSame('сомони', $meanings['total']->currency);
        $this->assertSame('Выручка', $meanings['total']->title);
    }

    public function test_a_column_named_like_a_view_column_is_recognised_without_a_source(): void
    {
        $result = new SqlResult(['quantity'], ['Float64'], [['quantity' => 5]], 0.1, false);
        $meanings = $this->resolve([], $result);

        $this->assertSame(ColumnMeaning::QUANTITY, $meanings['quantity']->kind);
        $this->assertSame('шт', $meanings['quantity']->unit);
        $this->assertNull($meanings['quantity']->currency);
    }

    public function test_money_declared_by_the_model_without_a_catalog_source_still_gets_the_chains_currency_not_a_ruble(): void
    {
        $result = new SqlResult(['avg_price'], ['Float64'], [['avg_price' => 5]], 0.1, false);
        $meanings = $this->resolve([['name' => 'avg_price', 'source' => null, 'kind' => 'money', 'title' => null]], $result);

        $this->assertSame(ColumnMeaning::MONEY, $meanings['avg_price']->kind);
        $this->assertSame('сомони', $meanings['avg_price']->currency);
    }

    public function test_a_number_without_any_source_has_no_unit_and_no_currency(): void
    {
        $result = new SqlResult(['ratio'], ['Float64'], [['ratio' => 2.5]], 0.1, false);
        $meanings = $this->resolve([], $result);

        $this->assertSame(ColumnMeaning::NUMBER, $meanings['ratio']->kind);
        $this->assertNull($meanings['ratio']->currency);
        $this->assertNull($meanings['ratio']->unitLabel());
    }

    public function test_a_text_column_cannot_be_money_whatever_the_model_says(): void
    {
        $result = new SqlResult(['store'], ['String'], [['store' => 'Амид-5']], 0.1, false);
        $meanings = $this->resolve([['name' => 'store', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => null]], $result);

        $this->assertSame(ColumnMeaning::LABEL, $meanings['store']->kind);
        $this->assertNull($meanings['store']->currency);
    }

    public function test_dates_and_month_strings_are_time_columns(): void
    {
        $result = new SqlResult(['day', 'month'], ['Date', 'String'], [['day' => '2026-11-01', 'month' => '2026-11']], 0.1, false);
        $meanings = $this->resolve([], $result);

        $this->assertSame(ColumnMeaning::DATE, $meanings['day']->kind);
        $this->assertSame(ColumnMeaning::DATE, $meanings['month']->kind);
    }

    public function test_a_count_of_objects_never_takes_the_unit_of_the_quantity_column_it_was_taken_from(): void
    {
        $result = new SqlResult(['products_total', 'stock_quantity'], ['UInt64', 'Float64'], [['products_total' => 58, 'stock_quantity' => 884]], 0.1, false);

        $meanings = $this->resolve([
            ['name' => 'products_total', 'source' => 'sales.quantity', 'kind' => 'count', 'title' => 'Товаров в расчёте'],
            ['name' => 'stock_quantity', 'source' => 'sales.quantity', 'kind' => 'quantity', 'title' => 'Остаток'],
        ], $result);

        $this->assertSame(ColumnMeaning::COUNT, $meanings['products_total']->kind);
        $this->assertNull($meanings['products_total']->unit, '58 товаров — не 58 штук');
        $this->assertSame('шт', $meanings['stock_quantity']->unit);
    }

    public function test_the_hour_of_a_sale_is_an_axis_not_a_quantity(): void
    {
        $result = new SqlResult(['hour'], ['Nullable(UInt8)'], [['hour' => 17]], 0.1, false);
        $meanings = $this->resolve([['name' => 'hour', 'source' => null, 'kind' => 'number', 'title' => null]], $result);

        $this->assertSame(ColumnMeaning::LABEL, $meanings['hour']->kind);
        $this->assertSame('Час', $meanings['hour']->title);
    }
}
