<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OneCSetting;
use App\Services\Data\ExchangeMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeExchangeSchema;
use Tests\TestCase;

/**
 * Сверка соответствия «обменная база — витрина».
 *
 * Соответствие описано настройкой, а описание может разойтись с базой:
 * колонку переименовали, таблицу не создали, обмен поменяли. Выгрузка,
 * читающая «что нашлось», такого расхождения не заметит — она положит
 * в витрину пустые поля, и ответы поверх них будут выглядеть настоящими:
 * число есть, происхождение честное, отношения к делу никакого.
 *
 * Поэтому проверка стоит до выгрузки и падает закрыто.
 */
final class ExchangeMappingTest extends TestCase
{
    use RefreshDatabase;

    private function settings(): OneCSetting
    {
        return OneCSetting::create([
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => true,
            'mysql_host' => '127.0.0.1',
            'mysql_port' => 3300,
            'mysql_database' => 'one_c_probe',
            'mysql_username' => 'one_c_reader',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function mappingWith(array $tables): ExchangeMapping
    {
        // Подставная схема, а не заглушка от Mockery: класс пробы объявлен
        // final, и подменить его нельзя. Контракт ReadsExchangeSchema
        // существует ровно ради этого — тем же приёмом, что и справочник
        // витрины с его FakeAssortment.
        return new ExchangeMapping(new FakeExchangeSchema($tables));
    }

    public function test_a_matching_schema_passes(): void
    {
        $mapping = $this->mappingWith([
            'Catalog_Nomenclature' => ['Ref_Key', 'Code', 'Description', 'Category', 'Unit', 'Price'],
            'Register_StockBalances' => ['Nomenclature_Key', 'Warehouse', 'Quantity', 'Period'],
        ]);

        $this->assertTrue($mapping->verify($this->settings(), 'nomenclature')['ok']);
        $this->assertTrue($mapping->verify($this->settings(), 'stock')['ok']);
    }

    public function test_a_missing_column_is_named(): void
    {
        $mapping = $this->mappingWith([
            'Catalog_Nomenclature' => ['Ref_Key', 'Code', 'Description', 'Category', 'Unit'],
        ]);

        $check = $mapping->verify($this->settings(), 'nomenclature');

        $this->assertFalse($check['ok']);
        $this->assertContains('Price', $check['missing_columns']);
    }

    public function test_a_missing_table_is_reported_as_such(): void
    {
        $check = $this->mappingWith([])->verify($this->settings(), 'sales');

        $this->assertFalse($check['ok']);
        $this->assertTrue($check['missing_table']);
    }

    /**
     * Ключ соединения ищется в справочнике, а не в регистре.
     *
     * Первая редакция искала `Ref_Key` в таблице остатков — там его нет
     * и быть не должно. Проверка честно докладывала о нехватке колонки,
     * которой в этой таблице не полагается, и выгрузка не начиналась
     * из-за придуманного требования.
     */
    public function test_the_join_key_is_looked_up_in_the_catalogue(): void
    {
        $withKey = $this->mappingWith([
            'Catalog_Nomenclature' => ['Ref_Key', 'Code', 'Description', 'Category', 'Unit', 'Price'],
            'Register_StockBalances' => ['Nomenclature_Key', 'Warehouse', 'Quantity', 'Period'],
        ]);

        $this->assertTrue($withKey->verify($this->settings(), 'stock')['ok']);

        // Тот же регистр, но в справочнике нет ключа — вот это уже беда.
        $withoutKey = $this->mappingWith([
            'Catalog_Nomenclature' => ['Code', 'Description', 'Category', 'Unit', 'Price'],
            'Register_StockBalances' => ['Nomenclature_Key', 'Warehouse', 'Quantity', 'Period'],
        ]);

        $check = $withoutKey->verify($this->settings(), 'stock');

        $this->assertFalse($check['ok']);
        $this->assertStringContainsString('Ref_Key', implode(' ', $check['missing_columns']));
    }

    /**
     * Регистр букв в именах колонок не решает исхода.
     *
     * MySQL на Windows отдаёт имена так, как их записал создатель таблицы,
     * на Linux — как есть. Соответствие не должно зависеть от того,
     * на какой системе стоит обменная база.
     */
    public function test_letter_case_does_not_decide_the_outcome(): void
    {
        $mapping = $this->mappingWith([
            'Catalog_Nomenclature' => ['ref_key', 'code', 'description', 'category', 'unit', 'price'],
        ]);

        $this->assertTrue($mapping->verify($this->settings(), 'nomenclature')['ok']);
    }
}
