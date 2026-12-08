<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\NomenclatureTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Итоги по найденному набору товаров.
 *
 * Модели складывать запрещено — её собственный итог не проходит проверку
 * происхождения и обнуляет ответ целиком. Поэтому на вопрос «сколько всего
 * доступно шампуней» она перечисляла товары по одному, а итог назвать не
 * могла. Считает инструмент, и его арифметика проверяется здесь.
 */
class NomenclatureTotalsTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSearch(): void
    {
        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => [
                    'products' => [
                        [
                            'id' => 'CHEM001', 'sku' => 'CHEM001', 'name' => 'Шампунь Head & Shoulders 400 мл',
                            'total_stock' => 233,
                            'warehouses' => [
                                ['code' => 'S01', 'stock' => 59], ['code' => 'S02', 'stock' => 62],
                                ['code' => 'S03', 'stock' => 54], ['code' => 'S04', 'stock' => 58],
                            ],
                        ],
                        [
                            'id' => 'CHEM002', 'sku' => 'CHEM002', 'name' => 'Шампунь Pantene Pro-V 400 мл',
                            'total_stock' => 155,
                            'warehouses' => [
                                ['code' => 'S01', 'stock' => 35], ['code' => 'S02', 'stock' => 25],
                                ['code' => 'S03', 'stock' => 33], ['code' => 'S04', 'stock' => 62],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
    }

    public function test_totals_are_computed_over_the_whole_result(): void
    {
        $this->fakeSearch();

        $result = app(NomenclatureTool::class)->execute(['query' => 'шампунь']);

        $totals = $result['data']['totals'];

        $this->assertSame(2, $totals['products']);
        $this->assertSame(388.0, $totals['sums']['total_stock'], '233 + 155 сложены неверно.');
        $this->assertSame(
            ['S01' => ['stock' => 94.0], 'S02' => ['stock' => 87.0], 'S03' => ['stock' => 87.0], 'S04' => ['stock' => 120.0]],
            $totals['sums_by_warehouse'],
            'Итоги по магазинам не сходятся с построчными значениями.',
        );
    }

    /**
     * Поле источника не переименовывается.
     *
     * 1С называет эту величину total_stock; показать её пользователю под
     * другим именем значило бы показать то, чего в 1С не написано.
     */
    public function test_totals_keep_the_field_name_of_the_source(): void
    {
        $this->fakeSearch();

        $result = app(NomenclatureTool::class)->execute(['query' => 'шампунь']);

        $this->assertArrayHasKey('total_stock', $result['data']['totals']['sums']);
    }

    /**
     * Новое числовое поле источника попадает в итоги само.
     *
     * 1С уже дважды меняла состав ответа — последним появилось available_stock,
     * и именно про доступное количество спрашивал пользователь. С заранее
     * выписанным списком полей итог молча остался бы неполным ровно там,
     * где его и ждали.
     */
    public function test_a_field_the_source_adds_later_is_summed_without_a_code_change(): void
    {
        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => ['products' => [
                    ['sku' => 'X1', 'name' => 'Товар', 'total_stock' => 10, 'available_stock' => 7, 'совсем_новое_поле' => 3],
                    ['sku' => 'X2', 'name' => 'Товар', 'total_stock' => 20, 'available_stock' => 15, 'совсем_новое_поле' => 5],
                ]],
            ]),
        ]);

        $sums = app(NomenclatureTool::class)->execute(['query' => 'товар'])['data']['totals']['sums'];

        $this->assertSame(30.0, $sums['total_stock']);
        $this->assertSame(22.0, $sums['available_stock']);
        $this->assertSame(8.0, $sums['совсем_новое_поле'], 'Новое поле источника не попало в итоги.');

        // Артикул из одних цифр не должен превратиться в бессмысленную сумму.
        $this->assertArrayNotHasKey('sku', $sums);
        $this->assertArrayNotHasKey('name', $sums);
    }

    public function test_no_invented_date_in_the_result(): void
    {
        $this->fakeSearch();

        $result = app(NomenclatureTool::class)->execute(['query' => 'шампунь']);

        $this->assertStringNotContainsString('data_freshness', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString(now()->format('d.m.Y'), json_encode($result, JSON_UNESCAPED_UNICODE));
    }
}
