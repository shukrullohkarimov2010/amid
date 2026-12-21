<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\SqlClauses;
use Tests\TestCase;

/**
 * Верхний уровень запроса по токенам: условия, их снятие, HAVING и хвост.
 */
final class SqlClausesTest extends TestCase
{
    private const SQL = "SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND positionCaseInsensitiveUTF8(product_name, 'горош') > 0 GROUP BY store HAVING total > 1000 ORDER BY total DESC LIMIT 5";

    public function test_separate_quantity_rankings_and_revenue_rankings_remain_valid(): void
    {
        $this->assertFalse(SqlClauses::ranksDifferentUnitsTogether(self::SQL));
        $this->assertFalse(SqlClauses::ranksDifferentUnitsTogether("SELECT product_name, unit, sum(quantity) AS qty FROM sales WHERE unit = 'кг' GROUP BY product_name, unit ORDER BY qty LIMIT 10"));
        $this->assertFalse(SqlClauses::ranksDifferentUnitsTogether('SELECT product_name, unit, row_number() OVER (PARTITION BY unit ORDER BY sum(quantity)) AS place FROM sales GROUP BY product_name, unit QUALIFY place <= 10 ORDER BY unit, place LIMIT 20'));
        $this->assertTrue(SqlClauses::ranksDifferentUnitsTogether('SELECT product_name, unit, sum(quantity) AS qty FROM sales GROUP BY product_name, unit ORDER BY sum(quantity) LIMIT 10'));
    }

    public function test_where_is_split_by_top_level_and_with_the_source_view(): void
    {
        $parsed = SqlClauses::parse(self::SQL);

        $this->assertSame('sales', $parsed['from']);
        $this->assertTrue($parsed['splittable']);
        $this->assertCount(3, $parsed['conditions']);
        $this->assertSame("date >= '2026-11-01'", $parsed['conditions'][0]['text']);
        $this->assertSame("positionCaseInsensitiveUTF8 ( product_name , 'горош' ) > 0", $parsed['conditions'][2]['text']);
    }

    public function test_between_is_one_condition_and_a_top_level_or_makes_where_unsplittable(): void
    {
        $between = SqlClauses::parse("SELECT count() AS n FROM sales WHERE date BETWEEN '2026-11-01' AND '2026-11-30' AND store_number = 5");
        $or = SqlClauses::parse('SELECT count() AS n FROM sales WHERE store_number = 5 OR store_number = 6');

        $this->assertCount(2, $between['conditions']);
        $this->assertFalse($or['splittable']);
        $this->assertNull(SqlClauses::withoutCondition('SELECT count() AS n FROM sales WHERE store_number = 5 OR store_number = 6', 0));
    }

    public function test_a_condition_can_be_removed_and_the_last_one_removes_where(): void
    {
        $without = SqlClauses::withoutCondition(self::SQL, 2);

        $this->assertStringNotContainsString('горош', (string) $without);
        $this->assertStringContainsString("WHERE (date >= '2026-11-01') AND (date < '2026-12-01') GROUP BY store", (string) $without);

        $single = SqlClauses::withoutCondition("SELECT count() AS n FROM sales WHERE category = 'x'", 0);
        $this->assertSame('SELECT count ( ) AS n FROM sales', $single);
    }

    public function test_having_and_the_tail_are_found_outside_subqueries(): void
    {
        $this->assertSame('total > 1000', SqlClauses::havingText(self::SQL));
        $this->assertStringNotContainsString('HAVING', (string) SqlClauses::withoutHaving(self::SQL));
        $this->assertStringEndsWith('GROUP BY store HAVING total > 1000', (string) SqlClauses::withoutTail(self::SQL));

        $sub = "SELECT avg(total) AS a FROM (SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' GROUP BY store ORDER BY total LIMIT 3)";
        $this->assertNull(SqlClauses::whereText($sub), 'WHERE внутри подзапроса не верхнего уровня');
        $this->assertNull(SqlClauses::parse($sub)['from'], 'источник — подзапрос, а не представление');
    }

    public function test_the_where_text_of_a_direct_view_query_is_returned_for_probes(): void
    {
        $this->assertSame("date >= '2026-11-01' AND date < '2026-12-01' AND positionCaseInsensitiveUTF8 ( product_name , 'горош' ) > 0", SqlClauses::whereText(self::SQL));
        $this->assertNull(SqlClauses::whereText('SELECT count() AS n FROM sales'));
        $this->assertNull(SqlClauses::parse('SELECT 1 FROM sales; DROP TABLE x'), 'не разбираемый запрос не режется');
    }

    public function test_the_from_clause_holds_the_sources_and_joins_without_the_filters_that_follow(): void
    {
        $join = "SELECT sum(p.amount) AS total FROM purchases AS p INNER JOIN (SELECT sku, max(unit) AS unit FROM products GROUP BY sku) AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' GROUP BY p.supplier HAVING total > 1";

        $this->assertSame('purchases AS p INNER JOIN ( SELECT sku , max ( unit ) AS unit FROM products GROUP BY sku ) AS pr ON p.sku = pr.sku', SqlClauses::fromClause($join));
        $this->assertSame('sales', SqlClauses::fromClause(self::SQL));
        $this->assertNull(SqlClauses::fromClause('SELECT 1 FROM sales; DROP TABLE x'));
    }
}
