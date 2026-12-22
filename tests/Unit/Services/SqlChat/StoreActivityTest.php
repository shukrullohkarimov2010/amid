<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\FilterProbes;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\StoreActivity;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\TestCase;

/**
 * Магазин с остатками без единой продажи: об этом говорит код, в том числе когда запрос ничего не вернул.
 */
final class StoreActivityTest extends TestCase
{
    private function executor(bool $sells, int $positions): SqlExecutor
    {
        return new class($sells, $positions) implements SqlExecutor
        {
            public function __construct(private readonly bool $sells, private readonly int $positions) {}

            public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
            {
                $rows = match (true) {
                    str_contains($sql->sql, 'stock_coverage') => [['positions' => $this->positions, 'positive' => 106, 'negative' => 56]],
                    str_contains($sql->sql, 'first_day') => [['first_day' => '2026-09-07', 'last_day' => '2026-12-10']],
                    default => $this->sells ? [['date' => '2026-12-10']] : [],
                };

                return new SqlResult(array_keys($rows[0] ?? []), [], $rows, 0.01, false);
            }
        };
    }

    public function test_store_numbers_are_read_from_the_filters_only(): void
    {
        $this->assertSame([9], StoreActivity::numbersIn('SELECT x FROM stock_coverage AS c WHERE c.is_shortage = 1 AND c.store_number = 9'));
        $this->assertSame([5, 9], StoreActivity::numbersIn('SELECT x FROM sales WHERE store_number IN (5, 9)'));
        $this->assertSame([19], StoreActivity::numbersIn("SELECT x FROM sales WHERE store = 'Магазин Амид-19 (Ф5 ДушанбеЦУМ)'"));
        $this->assertSame([], StoreActivity::numbersIn('SELECT x FROM sales WHERE store_number != 9 AND store_number NOT IN (5) AND store_number IS NOT NULL'));
    }

    public function test_only_a_store_with_stock_and_no_sales_is_silent(): void
    {
        $validator = new FakeSqlValidator(views: ['sales']);

        $this->assertSame(162, (new StoreActivity($validator, $this->executor(false, 162)))->silent(9, null)['positions'] ?? null);
        $this->assertNull((new StoreActivity($validator, $this->executor(true, 162)))->silent(5, null));
        $this->assertNull((new StoreActivity($validator, $this->executor(false, 0)))->silent(77, null));
    }

    public function test_the_silent_store_is_explained_even_when_the_result_is_empty(): void
    {
        $probes = new FilterProbes(new FakeSqlValidator(views: ['sales']), $this->executor(false, 162), new FakeSqlCatalog);
        $plan = new SqlPlan('Что заканчивается в магазине 9.', 'SELECT sku FROM stock_coverage WHERE is_shortage = 1 AND store_number = 9', null, [], [], [], null, null);

        $notes = $probes->notes($plan, new ValidatedSql((string) $plan->sql, ['stock_coverage'], [], 200), new SqlResult(['sku'], [], [], 0.01, false), null, 'ru');

        $this->assertCount(1, $notes);
        $this->assertStringContainsString('По магазину №9', $notes[0]);
        $this->assertStringContainsString('нет ни одной продажи', $notes[0]);
        $this->assertStringContainsString('позиций 162', $notes[0]);
    }
}
