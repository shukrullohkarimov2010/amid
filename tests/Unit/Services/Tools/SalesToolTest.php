<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\SalesTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Продажи из 1С.
 *
 * Тесты воспроизводят три вопроса, ради которых инструмент и написан:
 * выручка и прибыль отдела за дату, отдел с наибольшей выручкой, количество
 * проданного товара за дату. Проверяются посчитанные значения, а не факт
 * вызова: считает инструмент, и ошибка в его арифметике дойдёт до
 * пользователя как достоверный факт.
 */
class SalesToolTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ответ 1С в её house-формате: строка «ключ=значение» в поле data,
     * дробная часть через запятую — ровно как в работающем stock/all.
     */
    private function fakeSales(): void
    {
        $rows = [
            'дата=2026-08-03;магазин=S01;отдел=CHEM;товар=CHEM001;название=Шампунь Head & Shoulders 400 мл;количество=12;выручка=478,8;себестоимость=300',
            'дата=2026-08-03;магазин=S02;отдел=CHEM;товар=CHEM001;название=Шампунь Head & Shoulders 400 мл;количество=8;выручка=319,2;себестоимость=200',
            'дата=2026-08-03;магазин=S01;отдел=CHEM;товар=CHEM007;название=Порошок Ariel Color 3 кг;количество=2;выручка=185,8;себестоимость=140',
            'дата=2026-08-03;магазин=S01;отдел=HOME;товар=HOME001;название=Сковорода 24 см;количество=10;выручка=1199;себестоимость=800',
        ];

        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => [
                    'items' => array_map(
                        static fn (string $row, int $i): array => ['id' => (string) $i, 'data' => $row],
                        $rows,
                        array_keys($rows),
                    ),
                ],
            ]),
        ]);
    }

    /** «Какую выручку и прибыль получил отдел химии 3 августа 2026 года?» */
    public function test_department_revenue_and_profit_for_a_single_day(): void
    {
        $this->fakeSales();

        $result = app(SalesTool::class)->execute([
            'date_from' => '2026-08-03',
            'date_to' => '2026-08-03',
            'group_by' => 'department',
            'department' => 'CHEM',
        ]);

        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['data']['rows']);

        $chem = $result['data']['rows'][0];
        $this->assertSame('CHEM', $chem['department']);
        $this->assertSame(983.8, $chem['revenue'], 'Выручка отдела просуммирована неверно.');
        $this->assertSame(640.0, $chem['cost']);
        $this->assertSame(343.8, $chem['profit'], 'Прибыль должна быть выручкой минус себестоимость.');
    }

    /** «Какой отдел получил самую большую выручку 3 августа 2026 года?» */
    public function test_top_department_is_chosen_by_the_tool(): void
    {
        $this->fakeSales();

        $result = app(SalesTool::class)->execute([
            'date_from' => '2026-08-03',
            'date_to' => '2026-08-03',
            'group_by' => 'department',
            'sort_by' => 'revenue_desc',
            'limit' => 1,
        ]);

        $this->assertCount(1, $result['data']['rows']);
        $this->assertSame('HOME', $result['data']['rows'][0]['department']);
        $this->assertSame(1199.0, $result['data']['rows'][0]['revenue']);

        // Урезанная выдача обязана оставаться отличимой от полной.
        $this->assertSame(2, $result['data']['total_rows']);
        $this->assertSame(1, $result['data']['returned']);
    }

    /** «Сколько шампуня CHEM001 продали 3 августа 2026 года?» */
    public function test_quantity_sold_for_a_single_product(): void
    {
        $this->fakeSales();

        $result = app(SalesTool::class)->execute([
            'date_from' => '2026-08-03',
            'date_to' => '2026-08-03',
            'group_by' => 'product',
            'sku' => 'CHEM001',
        ]);

        $this->assertCount(1, $result['data']['rows']);

        $row = $result['data']['rows'][0];
        $this->assertSame('CHEM001', $row['sku']);
        $this->assertSame(20.0, $row['quantity'], 'Количество не сложено по магазинам.');
        $this->assertSame(798.0, $row['revenue']);
    }

    /**
     * Неопубликованный сервис — не то же самое, что отсутствие продаж.
     *
     * Смешение этих двух исходов и есть кратчайший путь к выдуманным
     * цифрам: «продаж не было» звучит как факт и принимается без сомнений.
     */
    public function test_missing_service_is_reported_as_unavailable_not_as_zero_sales(): void
    {
        Http::fake(['*' => Http::response('Service Unavailable', 503)]);

        $result = app(SalesTool::class)->execute([
            'date_from' => '2026-08-03',
            'date_to' => '2026-08-03',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('data_source_unavailable', $result['code']);
    }

    public function test_empty_period_is_a_truthful_answer_not_a_failure(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['items' => []]])]);

        $result = app(SalesTool::class)->execute([
            'date_from' => '2020-01-01',
            'date_to' => '2020-01-01',
        ]);

        $this->assertTrue($result['success'], 'Отсутствие продаж выдано за сбой источника.');
        $this->assertSame([], $result['data']['rows']);
    }

    public function test_unknown_department_returns_the_list_of_real_ones(): void
    {
        $this->fakeSales();

        $result = app(SalesTool::class)->execute([
            'date_from' => '2026-08-03',
            'date_to' => '2026-08-03',
            'department' => 'химия',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('CHEM', $result['error']);
        $this->assertStringContainsString('HOME', $result['error']);
    }

    public function test_plain_json_rows_are_accepted_too(): void
    {
        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => ['sales' => [
                    ['date' => '2026-08-03', 'department' => 'CHEM', 'sku' => 'CHEM001', 'quantity' => 5, 'revenue' => 199.5, 'cost' => 120],
                ]],
            ]),
        ]);

        $result = app(SalesTool::class)->execute([
            'date_from' => '2026-08-03',
            'date_to' => '2026-08-03',
            'group_by' => 'department',
        ]);

        $this->assertSame(199.5, $result['data']['rows'][0]['revenue']);
        $this->assertSame(79.5, $result['data']['rows'][0]['profit']);
    }

    public function test_a_malformed_period_is_a_query_error(): void
    {
        $result = app(SalesTool::class)->execute(['date_from' => '3 августа', 'date_to' => '3 августа']);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
    }
}
