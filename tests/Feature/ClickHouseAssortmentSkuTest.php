<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\ClickHouseAssortment;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Поиск артикула по коду работает по ЖИВОЙ витрине.
 *
 * SQL здесь новый — LIKE по префиксу артикула — и подставная витрина в
 * остальных тестах его не проверяет: Http::fake отвечает на любой текст,
 * включая тот, который ClickHouse отверг бы с ошибкой синтаксиса или типов.
 * Ровно так однажды три инструмента не работали вовсе при 563 зелёных
 * тестах — см. mocked-warehouse-hides-sql-errors в памяти.
 *
 * Тест пропускается, когда витрина не поднята.
 */
class ClickHouseAssortmentSkuTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
            $this->markTestSkipped('Витрина не поднята — искать артикул не по чему.');
        }
    }

    /**
     * Код без дефиса и без ведущих нулей находит настоящий артикул.
     *
     * Тестовые данные генерируются форматом «{PREFIX}-%05d»: артикулы
     * реально выглядят как «CHEM-00001», а пользователь чаще всего печатает
     * их без дефиса и без нулей — «CHEM001». Строковое сравнение таких
     * кодов не найдёт никогда, хотя это один и тот же артикул.
     */
    public function test_a_code_without_padding_finds_the_real_article(): void
    {
        $assortment = app(ClickHouseAssortment::class);

        // Артикул берётся из самой витрины: в ней лежат то сгенерированные «CHEM-00001»,
        // то настоящие коды подключённой базы, и тест не должен знать, какие именно.
        $real = $this->latinArticleFromTheMart();

        // SQL поиска выполняется по живой витрине всегда, даже когда подходящего артикула нет:
        // ради этой проверки тест и существует.
        $this->assertNull($assortment->matchingSku('ZZQ999999'));

        if ($real === null) {
            $this->markTestSkipped('В витрине нет артикулов вида «ПРЕФИКС-00001» с латинским префиксом — искать по коду нечего.');
        }

        preg_match('/^([A-Za-z]{2,8})[\s\-]?0*(\d{1,6})$/', $real, $m);

        $this->assertSame($real, $assortment->matchingSku($m[1].$m[2]));
        $this->assertSame($real, $assortment->matchingSku(strtolower($m[1]).'-'.$m[2]));
        $this->assertSame($real, $assortment->matchingSku($m[1].' '.str_pad($m[2], 5, '0', STR_PAD_LEFT)));
    }

    /**
     * Первый действующий артикул витрины вида «ПРЕФИКС-ЧИСЛО» с латинским префиксом.
     */
    private function latinArticleFromTheMart(): ?string
    {
        $table = app(AnalyticsSchema::class)->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE);

        $rows = app(ClickHouseService::class)->readQuery(
            "SELECT sku AS value FROM {$table} WHERE is_active = 1 AND match(sku, '^[A-Za-z]{2,8}-[0-9]{1,6}$') ORDER BY sku LIMIT 1",
        );

        $value = (string) ($rows[0]['value'] ?? '');

        return $value !== '' ? $value : null;
    }

    /**
     * Код за пределами загруженного диапазона честно не находится —
     * витрина не подставляет ближайший артикул вместо точного совпадения.
     */
    public function test_a_code_outside_the_loaded_range_is_not_found(): void
    {
        $this->assertNull(app(ClickHouseAssortment::class)->matchingSku('CHEM999999'));
    }

    /**
     * Слово, не похожее на код артикула, не запускает поиск вовсе.
     */
    public function test_a_word_with_no_digits_is_not_a_sku_code(): void
    {
        $this->assertNull(app(ClickHouseAssortment::class)->matchingSku('молоко'));
    }
}
