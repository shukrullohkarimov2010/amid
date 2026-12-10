<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\ChartSpecBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Выбор типа графика и данных для него.
 *
 * Правило проверяется тестом именно потому, что оно правило, а не решение
 * модели: предсказуемость здесь и была причиной отказаться от выбора моделью.
 */
class ChartSpecBuilderTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function specFor(array $rows, string $key = 'rows'): ?array
    {
        return (new ChartSpecBuilder)->build([
            new ToolCall(id: '1', name: 'get_sales', arguments: [], result: [
                'success' => true,
                'data' => [$key => $rows],
            ]),
        ]);
    }

    public function test_the_row_number_is_not_drawn_as_a_measure_next_to_revenue(): void
    {
        $spec = $this->specFor([
            ['name_label' => 'Мясо говядина СП', 'rank' => 1, 'revenue' => 8335071.04],
            ['name_label' => 'Колбаса полукопченая', 'rank' => 2, 'revenue' => 2617701.07],
            ['name_label' => 'Торты (все) СП', 'rank' => 3, 'revenue' => 2160144.07],
        ]);

        $this->assertSame(['revenue'], array_column($spec['datasets'], 'label'));
    }

    /**
     * Инструмент сам называет, что рисовать и чем подписывать.
     *
     * Без этого сборщик брал первый попавшийся набор строк, и на живом
     * ответе о свойствах товара график вышел из служебной таблицы:
     * «values_count», «recognized_skus», «coverage_percent» — семь рядов
     * разной природы под английскими именами, а товаров на картинке
     * не было вовсе.
     */
    public function test_a_tool_can_name_the_rows_and_the_label_column(): void
    {
        $spec = (new ChartSpecBuilder)->build([
            new ToolCall(id: '1', name: 'analyze_product_attributes', arguments: [], result: [
                'success' => true,
                'data' => [
                    // Служебная таблица идёт первой — и всё равно
                    // не должна попасть на график.
                    'attributes' => [
                        ['attribute' => 'volume', 'values_count' => 6, 'coverage_percent' => 82.4],
                        ['attribute' => 'flavour', 'values_count' => 4, 'coverage_percent' => 34.2],
                    ],
                    'top_products' => [
                        ['sku' => 'DRNK-1', 'product_name' => 'Лимонад «Аква Лайн» 0,33 л', 'revenue' => 650566.91],
                        ['sku' => 'DRNK-2', 'product_name' => 'Сок «Родник Плюс» 1 л', 'revenue' => 320460.23],
                    ],
                    'chart_rows' => 'top_products',
                    'chart_label' => 'product_name',
                ],
            ]),
        ]);

        $this->assertSame('product_name', $spec['label_field']);
        $this->assertSame('Лимонад «Аква Лайн» 0,33 л', $spec['labels'][0]);
        $this->assertSame(['revenue'], array_column($spec['datasets'], 'label'));
    }

    /**
     * Повторяющийся ряд отбрасывается: «value» у разбора свойств — тот же
     * показатель под служебным именем, и на графике выходили два
     * одинаковых столбца, один из которых подписан латиницей.
     */
    public function test_a_duplicate_series_is_dropped(): void
    {
        $spec = $this->specFor([
            ['sku' => 'A-1', 'revenue' => 100.0, 'value' => 100.0],
            ['sku' => 'A-2', 'revenue' => 200.0, 'value' => 200.0],
        ]);

        $this->assertSame(['revenue'], array_column($spec['datasets'], 'label'));
    }

    public function test_a_date_column_makes_it_a_line(): void
    {
        $spec = $this->specFor([
            ['date' => '2026-08-01', 'revenue' => 100.0],
            ['date' => '2026-08-02', 'revenue' => 140.0],
        ]);

        $this->assertSame('line', $spec['type']);
        $this->assertSame(['2026-08-01', '2026-08-02'], $spec['labels']);
        $this->assertSame([100.0, 140.0], $spec['datasets'][0]['data']);
    }

    /**
     * Разрезы витрины подписываются, каким бы именем ни назывались.
     *
     * Поле подписи выбиралось по списку имён — date, department, sku,
     * warehouse, name, code, — а витрина отдаёт разрезы как category,
     * product_name, month. Совпадения не находилось, спецификация выходила
     * пустой, и панель показателей молчала на любой вопрос «по категориям»
     * или «топ товаров»: данные были, графика не было.
     *
     * Проверяется именно то, что список имён больше ни на что не влияет.
     */
    public function test_any_non_numeric_column_can_label_the_points(): void
    {
        foreach (['category', 'product_name', 'partner', 'item'] as $field) {
            $spec = $this->specFor([
                [$field => 'Первая', 'revenue' => 100.0],
                [$field => 'Вторая', 'revenue' => 140.0],
                [$field => 'Третья', 'revenue' => 90.0],
            ]);

            $this->assertNotNull($spec, "разрез «{$field}» остался без графика");
            $this->assertSame($field, $spec['label_field']);
            $this->assertFalse($spec['label_is_time']);
        }
    }

    /**
     * Разрез по времени приходит колонкой с именем шага, а не «date».
     */
    public function test_a_time_grain_column_is_recognised_as_a_time_axis(): void
    {
        $spec = $this->specFor([
            ['month' => '2026-06-01', 'revenue' => 100.0],
            ['month' => '2026-07-01', 'revenue' => 140.0],
        ]);

        $this->assertSame('line', $spec['type']);
        $this->assertTrue($spec['label_is_time']);
    }

    public function test_few_categories_with_one_measure_become_a_doughnut(): void
    {
        $spec = $this->specFor([
            ['department' => 'CHEM', 'revenue' => 10959.7],
            ['department' => 'HOME', 'revenue' => 11533.75],
            ['department' => 'FOOD', 'revenue' => 7344.67],
        ]);

        $this->assertSame('doughnut', $spec['type'], 'Доли на трёх категориях читаются кольцом.');
    }

    public function test_several_measures_become_a_bar_chart(): void
    {
        $spec = $this->specFor([
            ['department' => 'CHEM', 'revenue' => 10959.7, 'profit' => 4083.1],
            ['department' => 'HOME', 'revenue' => 11533.75, 'profit' => 3840.15],
        ]);

        $this->assertSame('bar', $spec['type']);
        $this->assertCount(2, $spec['datasets']);
        $this->assertSame(['revenue', 'profit'], array_column($spec['datasets'], 'label'));
    }

    /**
     * Деньги и штуки — разные оси.
     *
     * Цена в 11 260 рядом с остатком в 34 растягивала общую ось так, что
     * столбцы остатков вырождались в линию у нуля: график выглядел пустым,
     * хотя данные в нём были. Выбросить цену нельзя — по ней задают вопрос
     * «самый дорогой товар», — поэтому единица измерения едет в описание,
     * а клиент разводит наборы по осям.
     */
    public function test_money_and_counts_are_marked_as_different_units(): void
    {
        $spec = $this->specFor([
            ['sku' => 'MILK-00001', 'stock' => 0.0, 'reserved' => 0.0, 'price' => 68.58],
            ['sku' => 'MILK-00002', 'stock' => 34.0, 'reserved' => 2.0, 'price' => 190.89],
        ], 'items');

        $units = array_combine(
            array_column($spec['datasets'], 'label'),
            array_column($spec['datasets'], 'unit'),
        );

        $this->assertSame(
            ['stock' => 'count', 'reserved' => 'count', 'price' => 'money'],
            $units,
        );
    }

    public function test_many_categories_stay_a_bar_chart(): void
    {
        $rows = [];
        foreach (range(1, 8) as $i) {
            $rows[] = ['department' => 'D'.$i, 'revenue' => $i * 100.0];
        }

        $this->assertSame('bar', $this->specFor($rows)['type'], 'Восемь долей в кольце нечитаемы.');
    }

    /**
     * Артикул не показатель.
     *
     * Артикул из одних цифр попал бы в столбцы наравне с выручкой и выглядел
     * бы как настоящая величина.
     */
    public function test_identifier_columns_are_never_plotted(): void
    {
        $spec = $this->specFor([
            ['sku' => '1001', 'name' => 'Товар А', 'quantity' => 12.0],
            ['sku' => '1002', 'name' => 'Товар Б', 'quantity' => 8.0],
        ]);

        $this->assertSame(['quantity'], array_column($spec['datasets'], 'label'));
    }

    /**
     * Подпись обязана различать строки.
     *
     * В выдаче по товарам есть и отдел, и артикул. Отдел стоит в списке
     * раньше — и на графике повторялся, потому что один отдел приходится
     * на десяток товаров: столбцы с одинаковыми подписями невозможно
     * сопоставить с данными.
     */
    public function test_the_label_field_must_tell_rows_apart(): void
    {
        $spec = $this->specFor([
            ['sku' => 'ALCO-00699', 'name' => 'Виски А', 'department' => 'Напитки и табак', 'price' => 10368.57],
            ['sku' => 'ALCO-00203', 'name' => 'Виски Б', 'department' => 'Напитки и табак', 'price' => 10184.03],
            ['sku' => 'ALCO-00114', 'name' => 'Виски В', 'department' => 'Напитки и табак', 'price' => 9900.0],
        ]);

        $this->assertSame('sku', $spec['label_field'], 'Подписью взят отдел, одинаковый у всех строк.');
        $this->assertSame(count($spec['labels']), count(array_unique($spec['labels'])));
    }

    public function test_a_repeating_field_is_still_used_when_nothing_is_unique(): void
    {
        $spec = $this->specFor([
            ['department' => 'CHEM', 'revenue' => 10.0],
            ['department' => 'CHEM', 'revenue' => 20.0],
        ]);

        $this->assertSame('department', $spec['label_field'], 'Панель обязана собраться и на неуникальных подписях.');
    }

    public function test_a_single_row_is_not_a_chart(): void
    {
        $this->assertNull(
            $this->specFor([['department' => 'CHEM', 'revenue' => 100.0]]),
            'График из одной точки не сообщает ничего, чего не сказала бы цифра.',
        );
    }

    public function test_a_failed_tool_result_yields_no_chart(): void
    {
        $spec = (new ChartSpecBuilder)->build([
            new ToolCall(id: '1', name: 'get_sales', arguments: [], result: [
                'success' => false,
                'error' => 'Источник недоступен',
                'code' => 'data_source_unavailable',
            ]),
        ]);

        $this->assertNull($spec, 'По неудачному вызову рисовать нечего.');
    }

    public function test_no_tool_calls_yield_no_chart(): void
    {
        $this->assertNull((new ChartSpecBuilder)->build([]));
    }

    /**
     * Набор записей ищется по форме, а не по имени ключа.
     *
     * Инструменты называют его по-разному — rows, products, items, — и
     * список имён разошёлся бы с ними при первом же новом инструменте.
     */
    public function test_the_row_set_is_found_by_shape_not_by_key_name(): void
    {
        $spec = $this->specFor([
            ['department' => 'CHEM', 'revenue' => 10.0],
            ['department' => 'HOME', 'revenue' => 20.0],
        ], key: 'какое_угодно_имя');

        $this->assertNotNull($spec);
        $this->assertSame(['CHEM', 'HOME'], $spec['labels']);
    }

    /**
     * Подпись «показано 38 из 300» брала счётчик соседнего списка позиций (items_total) для графика по складам.
     * Счётчик X_total описывает перечень, рядом с которым стоит X_shown.
     */
    public function test_a_neighbouring_lists_total_is_not_the_population_of_this_chart(): void
    {
        $rows = [
            ['warehouse' => 'Склад А', 'stock_value' => 300.0],
            ['warehouse' => 'Склад Б', 'stock_value' => 200.0],
            ['warehouse' => 'Склад В', 'stock_value' => 100.0],
        ];

        $foreign = (new ChartSpecBuilder)->build([new ToolCall(id: '1', name: 'inventory_analytics', arguments: [], result: [
            'success' => true,
            'data' => ['rows' => $rows, 'items_shown' => 25, 'items_total' => 300],
        ])]);

        $own = (new ChartSpecBuilder)->build([new ToolCall(id: '1', name: 'inventory_analytics', arguments: [], result: [
            'success' => true,
            'data' => ['rows' => $rows, 'items_shown' => 3, 'items_total' => 300],
        ])]);

        $this->assertNull($foreign['sample_of']);
        $this->assertSame(300, $own['sample_of']);
    }
}
