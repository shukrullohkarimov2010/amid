<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Data\OneCService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Номер документа продажи обязан дойти из 1С до витрины.
 *
 * Это единственное поле, связывающее строки одного чека, и потому
 * единственная опора анализа корзины. Его потеря не вызывает ошибки:
 * витрина принимает пустую строку, все продажи сливаются в одну покупку,
 * и любая пара товаров начинает выглядеть купленной вместе.
 *
 * Ровно так оно и терялось: 1С отдавала номер, ETL ждал его под тем же
 * именем, а нормализация ответа между ними до него не доносила. Проверка
 * идёт по всей цепочке, потому что каждое звено по отдельности выглядело
 * исправным.
 */
class SalesDocumentIdPipelineTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $sales
     */
    private function fakeOneCSales(array $sales): void
    {
        Http::fake([
            '*' => Http::response(['sales' => $sales]),
        ]);
    }

    /**
     * Обычный JSON-ответ сервиса продаж.
     */
    public function test_document_id_survives_the_json_response(): void
    {
        $this->fakeOneCSales([[
            'date' => '2026-08-01',
            'sku' => 'LM-100',
            'name' => 'Лимонад Дюшес 1,5 л',
            'quantity' => 2,
            'revenue' => 240,
            'cost' => 120,
            'document_id' => 'ЧЕК-000123',
        ]]);

        $facts = app(OneCService::class)->getSalesFacts('2026-08-01', '2026-08-01');

        $this->assertTrue($facts['success']);
        $this->assertSame('ЧЕК-000123', $facts['facts'][0]['document_id']);
    }

    /**
     * 1С у разных заказчиков называет поле по-разному — поддержаны варианты,
     * иначе выгрузка «работает», а корзина остаётся пустой.
     *
     * @return array<string, array{string}>
     */
    public static function documentKeys(): array
    {
        return [
            'document_id' => ['document_id'],
            'document' => ['document'],
            'документ' => ['документ'],
            'чек' => ['чек'],
            'Number' => ['Number'],
        ];
    }

    #[DataProvider('documentKeys')]
    public function test_document_id_is_recognised_under_every_supported_key(string $key): void
    {
        $this->fakeOneCSales([[
            'date' => '2026-08-01',
            'sku' => 'LM-100',
            'quantity' => 1,
            'revenue' => 120,
            $key => 'ЧЕК-777',
        ]]);

        $facts = app(OneCService::class)->getSalesFacts('2026-08-01', '2026-08-01');

        $this->assertSame('ЧЕК-777', $facts['facts'][0]['document_id'], "Ключ {$key} не распознан.");
    }

    /**
     * Второй формат ответа 1С — строка «ключ=значение».
     */
    public function test_document_id_survives_the_key_value_format(): void
    {
        $this->fakeOneCSales([[
            'data' => 'дата=2026-08-01;товар=LM-100;название=Лимонад;количество=2;'
                .'выручка=240;себестоимость=120;документ=ЧЕК-000123',
        ]]);

        $facts = app(OneCService::class)->getSalesFacts('2026-08-01', '2026-08-01');

        $this->assertTrue($facts['success']);
        $this->assertSame('ЧЕК-000123', $facts['facts'][0]['document_id']);
    }

    /**
     * Отсутствие номера в источнике — не повод падать: выгрузка обязана
     * пройти, а о непригодности данных сообщит уже basket_analysis.
     */
    public function test_a_missing_document_id_becomes_an_empty_string(): void
    {
        $this->fakeOneCSales([[
            'date' => '2026-08-01',
            'sku' => 'LM-100',
            'quantity' => 1,
            'revenue' => 120,
        ]]);

        $facts = app(OneCService::class)->getSalesFacts('2026-08-01', '2026-08-01');

        $this->assertSame('', $facts['facts'][0]['document_id']);
    }

    /**
     * Ключ, под которым ETL кладёт значение в витрину, должен совпадать
     * с ключом, который отдаёт нормализация. Расхождение имён — ровно тот
     * дефект, который уже случился, и он не виден ни по одной из сторон.
     */
    public function test_the_etl_reads_the_same_key_the_service_produces(): void
    {
        $этл = file_get_contents(base_path('app/Console/Commands/EtlOneCToClickHouse.php'));

        $this->assertStringContainsString(
            "'document_id' => \$sale['document_id']",
            (string) $этл,
            'ETL перестал читать document_id из результата нормализации.',
        );
    }
}
