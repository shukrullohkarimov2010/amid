<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Contracts\ProvidesStockRows;
use App\Models\OneCSetting;
use App\Services\Data\MartStockRows;
use App\Services\Tools\InventoryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Остатки читаются из витрины, а не выгружаются из 1С целиком.
 *
 * 1С публикует только метод stock/all, и разбор тянул ВЕСЬ склад на каждый
 * вопрос: 80 342 строки и 37,4 МБ за 1,4 секунды, после чего фильтровал
 * в PHP. При росте в десять раз это 370 МБ и пятнадцать секунд на вопрос,
 * при сотне — невозможно вовсе.
 *
 * Перед подменой источника сверены все 80 342 пары «артикул × склад»:
 * ни одного расхождения по количеству, ни одного по цене. Подмена меняет
 * скорость, а не числа, и рубежи ниже проверяют именно это.
 */
class StockFromTheMartTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Витрина с известным составом. Поля повторяют выдачу 1С: подменяется
     * источник, а не форма.
     */
    private function martWith(array $rows): void
    {
        $this->app->instance(ProvidesStockRows::class, new class($rows) implements ProvidesStockRows
        {
            public function __construct(private readonly array $stock) {}

            public function rows(): array
            {
                return $this->stock;
            }

            public function asOf(): ?string
            {
                return '2026-08-13 04:30:00';
            }
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function twoWarehouses(): array
    {
        return [
            [
                'warehouse' => 'Гипермаркет Юг', 'department' => 'Свежие продукты',
                'sku' => 'MILK-00001', 'name' => 'Молоко «Заря Полей» 1 л', 'category' => 'Молочные продукты',
                'stock' => 10.0, 'reserved' => 2.0, 'available' => 8.0, 'price' => 70.9,
            ],
            [
                'warehouse' => 'Гипермаркет Север', 'department' => 'Свежие продукты',
                'sku' => 'MILK-00001', 'name' => 'Молоко «Заря Полей» 1 л', 'category' => 'Молочные продукты',
                'stock' => 5.0, 'reserved' => 0.0, 'available' => 5.0, 'price' => 70.9,
            ],
            [
                'warehouse' => 'Гипермаркет Юг', 'department' => 'Напитки и табак',
                'sku' => 'DRNK-00001', 'name' => 'Лимонад «Аква Лайн» 0,33 л', 'category' => 'Напитки безалкогольные',
                'stock' => 0.0, 'reserved' => 0.0, 'available' => 0.0, 'price' => 60.9,
            ],
        ];
    }

    /**
     * Остаток по артикулу сводится по складам из витрины, и 1С при этом
     * не тревожится вовсе.
     */
    public function test_stock_by_sku_comes_from_the_mart(): void
    {
        $this->martWith($this->twoWarehouses());
        Http::fake(['*' => Http::response([], 500)]);

        $result = app(InventoryTool::class)->execute(['action' => 'stock_by_sku', 'sku' => 'MILK-00001']);

        $this->assertTrue($result['success'], 'остаток по артикулу не получен');
        $this->assertCount(2, $result['data']['warehouses']);
        $this->assertSame(15.0, (float) $result['data']['total_quantity']);
        $this->assertSame(13.0, (float) $result['data']['total_available']);

        Http::assertNothingSent();
    }

    /**
     * Счётчики магазина считает приложение, и закончившимся считается
     * нулевой остаток, а не «меньше единицы»: весовой товар живёт долями.
     */
    public function test_warehouse_counters_are_computed_from_the_mart(): void
    {
        $this->martWith($this->twoWarehouses());
        Http::fake(['*' => Http::response([], 500)]);

        $data = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Гипермаркет Юг',
        ])['data'];

        $this->assertSame(2, $data['total_skus']);
        $this->assertSame(1, $data['out_of_stock']);
        $this->assertSame(1, $data['in_stock']);
    }

    /**
     * Подпись обязана называть источник верно: витрина — копия, и обещать
     * вместо неё первоисточник нельзя.
     */
    public function test_the_answer_names_the_mart_and_its_freshness(): void
    {
        $this->martWith($this->twoWarehouses());
        Http::fake(['*' => Http::response([], 500)]);

        $data = app(InventoryTool::class)->execute(['action' => 'stock_by_sku', 'sku' => 'MILK-00001'])['data'];

        $this->assertStringContainsString('витрина', $data['data_source']);
        $this->assertSame('2026-08-13 04:30:00', $data['stock_as_of']);
    }

    /**
     * Край цены определён, а не случаен.
     *
     * У одного артикула цена разная по складам — у виски «Гвардейский»
     * их шесть, от 10 368,57 до 11 594,96. Прежде бралась цена первой
     * попавшейся строки, и «самый дорогой товар» зависел от порядка
     * выдачи источника: смена источника на витрину изменила ответ
     * с 10 368,57 на 11 260,49, не тронув ни одного числа в данных.
     */
    public function test_the_price_extreme_does_not_depend_on_row_order(): void
    {
        $rows = [
            [
                'warehouse' => 'Склад А', 'department' => 'Напитки и табак', 'sku' => 'ALCO-1',
                'name' => 'Виски', 'category' => 'Алкогольная продукция',
                'stock' => 1.0, 'reserved' => 0.0, 'available' => 1.0, 'price' => 900.0,
            ],
            [
                'warehouse' => 'Склад Б', 'department' => 'Напитки и табак', 'sku' => 'ALCO-1',
                'name' => 'Виски', 'category' => 'Алкогольная продукция',
                'stock' => 1.0, 'reserved' => 0.0, 'available' => 1.0, 'price' => 1500.0,
            ],
        ];

        Http::fake(['*' => Http::response([], 500)]);

        foreach ([$rows, array_reverse($rows)] as $order) {
            $this->martWith($order);

            $product = app(InventoryTool::class)->execute([
                'action' => 'all_products',
                'sort_by' => 'price_desc',
                'limit' => 1,
            ])['data']['products'][0];

            $this->assertSame(1500.0, (float) $product['price'], 'дорогой край обязан быть наибольшей ценой');
            $this->assertSame(900.0, (float) $product['price_min']);
        }
    }

    /**
     * Витрина, наполненная из другой 1С, остатков не даёт.
     *
     * Пока остатки читались из 1С живьём, вопрос «та ли это база» не стоял:
     * отвечала та, что подключена. Витрина — копия, и после смены адреса
     * на странице настроек она отвечает прежней базой, пока выгрузка
     * не прошла заново. Для остатка это хуже, чем для продаж: цифра
     * прошлой базы читается как текущая полка.
     *
     * Пустой список возвращает разбор к 1С — к той базе, что подключена.
     */
    public function test_a_mart_from_another_base_yields_no_stock(): void
    {
        OneCSetting::query()->update(['is_active' => false]);
        OneCSetting::query()->create([
            'base_url' => 'http://10.0.0.9:8180/other/hs',
            // Модель требует читающий метод проверки — это тоже барьер
            // против записи, и обходить его в тесте незачем.
            'test_method' => 'get',
            'verify_ssl' => true,
            'is_active' => true,
        ]);

        Cache::forget('analytics:mart-origin');

        $rows = app(MartStockRows::class)->rows();

        $this->assertSame([], $rows, 'остатки чужой базы отдавать нельзя');
    }

    /**
     * Пустая витрина откатывает разбор на 1С.
     *
     * Пустой ответ и «остатков нет» различить нельзя, и молча отвечать
     * по пустоте нельзя тем более.
     */
    public function test_an_empty_mart_falls_back_to_one_c(): void
    {
        $this->martWith([]);

        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => [
                    'items' => [
                        ['id' => '1', 'code' => '1', 'data' => 'магазин=Гипермаркет Юг;отдел=CHEM;товар=CHEM001;'
                            .'название=Шампунь;остаток=4;резерв=0;доступно=4;впути=0;цена=39,9'],
                    ],
                ],
            ]),
        ]);

        $result = app(InventoryTool::class)->execute(['action' => 'stock_by_sku', 'sku' => 'CHEM001']);

        $this->assertTrue($result['success'], 'откат на 1С не сработал');
        $this->assertSame(4.0, (float) $result['data']['total_quantity']);
        $this->assertSame('one-c', $result['data']['data_source']);
    }
}
