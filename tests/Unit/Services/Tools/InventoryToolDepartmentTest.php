<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Contracts\ProvidesStockRows;
use App\Services\Tools\InventoryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Остатки в разрезе отдела.
 *
 * 1С отдаёт отдел кодом в каждой строке stock/all, но метода фильтрации
 * не публикует, поэтому разбор и сведение живут на стороне приложения —
 * и обязаны быть проверены здесь, а не только глазами в чате.
 */
class InventoryToolDepartmentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ответ 1С в её собственном формате: строка «ключ=значение;…» внутри
     * поля data. Тест намеренно повторяет его дословно — расхождение
     * разбора с реальным форматом уже один раз обнуляло выдачу.
     */
    /**
     * Читать остатки из 1С, а не из витрины.
     *
     * Остатки берутся из витрины, и здесь она намеренно пуста: эти тесты
     * проверяют разбор формата 1С и откат на неё. Пустой источник — ровно
     * тот случай, когда откат обязан сработать.
     */
    private function readStockFromOneC(): void
    {
        $this->app->instance(ProvidesStockRows::class, new class implements ProvidesStockRows
        {
            public function rows(): array
            {
                return [];
            }

            public function asOf(): ?string
            {
                return null;
            }
        });
    }

    private function fakeStockResponse(): void
    {
        $this->readStockFromOneC();

        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => [
                    'items' => [
                        ['id' => '1', 'code' => '1', 'data' => 'магазин=S01;отдел=CHEM;товар=CHEM001;название=Шампунь Head & Shoulders 400 мл;остаток=66;резерв=7;доступно=59;впути=14;цена=39,9'],
                        ['id' => '2', 'code' => '2', 'data' => 'магазин=S02;отдел=CHEM;товар=CHEM001;название=Шампунь Head & Shoulders 400 мл;остаток=63;резерв=1;доступно=62;впути=0;цена=39,9'],
                        ['id' => '3', 'code' => '3', 'data' => 'магазин=S01;отдел=FOOD;товар=FOOD001;название=Хлеб Бородинский;остаток=10;резерв=0;доступно=10;впути=0;цена=20,5'],
                    ],
                ],
            ]),
        ]);
    }

    public function test_department_stock_is_aggregated_per_product(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_department',
            'department' => 'CHEM',
        ]);

        $this->assertTrue($result['success'], 'Остатки отдела не получены.');
        $this->assertSame('CHEM', $result['data']['department']);

        // Две строки по разным складам — один товар, а не два.
        $this->assertSame(1, $result['data']['total_skus']);

        $product = $result['data']['products'][0];
        $this->assertSame('CHEM001', $product['sku']);
        $this->assertSame(39.9, $product['price']);
        $this->assertSame(129.0, $product['total_stock'], 'Остаток не просуммирован по складам.');
        $this->assertSame(121.0, $product['total_available']);
        $this->assertCount(2, $product['warehouses']);
    }

    /**
     * Итог по отделу обязан приходить готовым числом.
     *
     * Вопрос «сколько осталось остатков по отделу» — вопрос об итоге, а
     * перечень товаров уходит модели урезанным. Пока итога не было, модель
     * складывала показанную выборку, и ответ блокировался проверкой
     * происхождения: полученной суммы не было ни в одном источнике,
     * а пользователь при живой 1С видел «у меня нет данных».
     */
    public function test_the_department_total_is_computed_by_the_application(): void
    {
        $this->fakeStockResponse();

        $data = app(InventoryTool::class)->execute([
            'action' => 'stock_by_department',
            'department' => 'CHEM',
        ])['data'];

        // 66 + 63 = 129 остатка, доступно 59 + 62 = 121, резерв 8.
        $this->assertSame(129.0, $data['totals']['total_stock']);
        $this->assertSame(121.0, $data['totals']['total_available']);
        $this->assertSame(8.0, $data['totals']['total_reserved']);

        // 129 × 39,9 — считает приложение, а не модель.
        $this->assertSame(5147.1, $data['totals']['stock_value']);
        $this->assertSame(1, $data['totals']['stock_value_positions']);

        $this->assertSame(1, $data['totals']['positions']);
        $this->assertSame(1, $data['totals']['in_stock_positions']);
        $this->assertSame(0, $data['totals']['out_of_stock_positions']);
    }

    /**
     * Те же числа обязаны быть во фразе: модель пересказывает предложение
     * охотнее, чем собирает его из полей.
     */
    public function test_the_summary_sentence_carries_the_same_totals(): void
    {
        $this->fakeStockResponse();

        $summary = app(InventoryTool::class)->execute([
            'action' => 'stock_by_department',
            'department' => 'CHEM',
        ])['data']['summary'];

        $this->assertStringContainsString('всего позиций: 1', $summary);
        $this->assertStringContainsString('суммарный остаток по всем складам: 129', $summary);
        $this->assertStringContainsString('доступно: 121', $summary);
        $this->assertStringContainsString('5147.10', $summary);
        $this->assertStringContainsString('позиций с ценой: 1 из 1', $summary);
    }

    public function test_other_departments_do_not_leak_into_the_answer(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_department',
            'department' => 'FOOD',
        ]);

        $skus = array_column($result['data']['products'], 'sku');

        $this->assertSame(['FOOD001'], $skus, 'В выдачу отдела попал чужой товар.');
    }

    /**
     * Пользователь говорит «отдел химии», а в данных лежит код CHEM.
     *
     * Несовпадение обязано возвращать список существующих кодов и признак
     * ошибки запроса. Пустой результат здесь недопустим: модель прочитала
     * бы его как «в отделе ничего нет» и уверенно сообщила бы об этом.
     */
    /**
     * «Какие есть отделы» — вопрос, на который был обязан отвечать инструмент.
     *
     * Отвечать было нечем: для складов такое действие есть, для отделов его
     * не было. Модель бралась за ассортимент, перечня отделов там не находила
     * и досочиняла итоги — «~3 670 единиц», «5000 позиций», — после чего
     * проверка происхождения чисел отвергала ответ целиком, и пользователь
     * видел «у меня нет данных» при полностью доступном источнике.
     */
    public function test_the_list_of_departments_is_answered_by_the_tool(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute(['action' => 'all_departments']);

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['data']['total_departments']);
        $this->assertSame(
            [['department' => 'CHEM', 'total_skus' => 1], ['department' => 'FOOD', 'total_skus' => 1]],
            $result['data']['departments'],
            'Число позиций по отделу обязан считать инструмент, а не модель.',
        );
    }

    /**
     * Перечень обязан совпадать с тем, по чему потом можно отфильтровать.
     *
     * Список из одного источника и фильтр по другому разошлись бы, и вопрос
     * «покажи товары отдела X» после «какие есть отделы» получал бы отказ
     * по названию, которое инструмент сам же и назвал.
     */
    public function test_every_listed_department_can_be_filtered_by(): void
    {
        $this->fakeStockResponse();

        $tool = app(InventoryTool::class);

        foreach ($tool->execute(['action' => 'all_departments'])['data']['departments'] as $department) {
            $result = $tool->execute([
                'action' => 'stock_by_department',
                'department' => $department['department'],
            ]);

            $this->assertTrue($result['success'], "Отдел «{$department['department']}» назван, но не находится.");
            $this->assertSame($department['total_skus'], $result['data']['total_skus']);
        }
    }

    /**
     * Пользователь говорит «свежие», в данных — «Свежие продукты».
     *
     * Строгое сравнение отвечало отказом на название, которое инструмент
     * сам же и вернул в перечне.
     */
    public function test_partial_department_name_resolves_to_the_real_one(): void
    {
        $this->readStockFromOneC();

        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => [
                    'items' => [
                        ['id' => '1', 'code' => '1', 'data' => 'магазин=S01;отдел=Свежие продукты;товар=MILK001;название=Молоко;остаток=10;резерв=0;доступно=10;впути=0;цена=70'],
                        ['id' => '2', 'code' => '2', 'data' => 'магазин=S01;отдел=Напитки и табак;товар=DRNK001;название=Сок;остаток=5;резерв=0;доступно=5;впути=0;цена=90'],
                    ],
                ],
            ]),
        ]);

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_department',
            'department' => 'свежие',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('Свежие продукты', $result['data']['department']);
    }

    public function test_unknown_department_returns_the_list_of_real_ones(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_department',
            'department' => 'химия',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code'], 'Неизвестный отдел выдан за отказ источника.');
        $this->assertStringContainsString('CHEM', $result['error']);
        $this->assertStringContainsString('FOOD', $result['error']);
    }

    public function test_department_matching_ignores_case(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_department',
            'department' => 'chem',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('CHEM', $result['data']['department']);
    }

    public function test_missing_department_is_a_query_error_not_a_source_failure(): void
    {
        $result = app(InventoryTool::class)->execute(['action' => 'stock_by_department']);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
    }

    public function test_all_products_spans_every_department(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute(['action' => 'all_products']);

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['data']['total_skus']);
        $this->assertSame(
            ['CHEM001', 'FOOD001'],
            array_column($result['data']['products'], 'sku'),
        );
    }

    /**
     * Сортировка и отбор — работа инструмента, а не модели.
     *
     * Получив весь ассортимент, модель принималась сводить его в таблицу с
     * собственными итогами; посчитанных ею чисел нет в данных инструмента,
     * и проверка происхождения отклоняла ответ целиком. Когда в выдаче ровно
     * то, о чём спросили, складывать нечего.
     */
    public function test_superlative_is_answered_by_the_tool_not_by_arithmetic(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'all_products',
            'sort_by' => 'price_desc',
            'limit' => 1,
        ]);

        $this->assertCount(1, $result['data']['products']);
        $this->assertSame('CHEM001', $result['data']['products'][0]['sku']);
        $this->assertSame(39.9, $result['data']['products'][0]['price']);

        // Урезанная выдача обязана оставаться отличимой от полной, иначе
        // одна строка будет выдана за весь ассортимент.
        $this->assertSame(2, $result['data']['total_skus']);
        $this->assertSame(1, $result['data']['returned']);
    }

    /**
     * Инструмент не имеет права подставлять дату от себя.
     *
     * 1С не присылает ни даты, ни времени ни в одном методе, а инструменты
     * подставляли now() и подписывали его «данные 1С» — выгрузка недельной
     * давности выглядела сегодняшней. Дата в выдаче возможна только тогда,
     * когда источник её действительно прислал.
     */
    public function test_tool_never_stamps_its_own_date(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute(['action' => 'all_products']);

        $flat = json_encode($result, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('data_freshness', $flat, 'Инструмент вернул собственную дату.');
        $this->assertStringNotContainsString(
            now()->format('d.m.Y'),
            $flat,
            'В выдаче оказалась сегодняшняя дата, которой не было в данных источника.',
        );
    }

    public function test_cheapest_ordering_is_the_exact_inverse(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'all_products',
            'sort_by' => 'price_asc',
            'limit' => 1,
        ]);

        $this->assertSame('FOOD001', $result['data']['products'][0]['sku']);
    }
}
