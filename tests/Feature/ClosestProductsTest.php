<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\ClosestProducts;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Tests\TestCase;

/**
 * Ближайшие товары ищутся по ЖИВОЙ витрине: SQL здесь собирается из шаблонов слов,
 * и подставная витрина приняла бы любой его текст, включая отвергаемый ClickHouse.
 *
 * Тест пропускается, когда витрина не поднята.
 */
class ClosestProductsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
            $this->markTestSkipped('Витрина не поднята — искать ближайшие товары не по чему.');
        }
    }

    public function test_a_single_word_has_nothing_to_relax(): void
    {
        $this->assertSame([], app(ClosestProducts::class)->for(['ramis']));
    }

    public function test_a_brand_that_does_not_exist_gets_no_neighbours(): void
    {
        $this->assertSame([], app(ClosestProducts::class)->for(['zzqxv', 'гель', '5л']));
    }

    public function test_the_size_is_relaxed_first_and_the_brand_is_kept(): void
    {
        // Бренд и слово берутся из самой витрины: тест не должен знать, какие товары в ней лежат.
        $name = (string) (app(ClickHouseService::class)->readQuery(
            'SELECT name FROM '.app(AnalyticsSchema::class)->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE)
            .' WHERE is_active = 1 AND match(name, \'^[A-Za-zА-Яа-я]{4,} [A-Za-zА-Яа-я]{4,} \') LIMIT 1',
        )[0]['name'] ?? '');

        if ($name === '') {
            $this->markTestSkipped('В справочнике нет названия из двух слов.');
        }

        [$first, $second] = explode(' ', mb_strtolower($name));

        $found = app(ClosestProducts::class)->for([$first, $second, '987654л']);

        $this->assertNotSame([], $found);

        foreach ($found as $candidate) {
            $this->assertStringContainsString(mb_substr($first, 0, 4), mb_strtolower($candidate));
        }
    }

    public function test_neighbours_that_sold_come_first_by_revenue(): void
    {
        $clickHouse = app(ClickHouseService::class);
        $sales = app(AnalyticsSchema::class)->qualifiedName(AnalyticsSchema::TABLE_SALES);

        // Самое продаваемое наименование с общим словом берётся независимым запросом: тест не знает, что лежит в витрине.
        $top = (string) ($clickHouse->readQuery(
            "SELECT product_name AS name FROM {$sales} WHERE positionCaseInsensitiveUTF8(product_name, 'гель') > 0 GROUP BY product_name ORDER BY sum(revenue) DESC, product_name LIMIT 1",
        )[0]['name'] ?? '');

        if ($top === '') {
            $this->markTestSkipped('В продажах нет наименований со словом «гель».');
        }

        $found = app(ClosestProducts::class)->for(['гель', '987654л']);

        $this->assertSame($top, $found[0] ?? null);
    }
}
