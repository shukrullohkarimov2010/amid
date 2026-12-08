<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Contracts\ProvidesStockRows;
use App\Models\User;
use App\Services\Tools\InventoryTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Остатки в разрезе торгового объекта.
 *
 * Регрессия отсюда дошла до пользователя: на вопрос «сколько позиций в
 * Казани» чат ответил «0 позиций, данные по товарам отсутствуют». Склад в
 * данных называется «Гипермаркет Казань», фильтр сравнивал названия строго,
 * ноль строк возвращался как успех — и модель добросовестно пересказала
 * пустоту как факт о складе.
 */
class InventoryToolWarehouseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ответ 1С в её собственном формате: строка «ключ=значение;…» внутри
     * поля data. Склады названы так же, как в реальной выгрузке.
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
                        ['id' => '1', 'code' => '1', 'data' => 'магазин=Гипермаркет Казань;отдел=CHEM;товар=CHEM001;название=Шампунь;остаток=66;резерв=7;доступно=59;впути=0;цена=39,9'],
                        ['id' => '2', 'code' => '2', 'data' => 'магазин=Гипермаркет Казань;отдел=MILK;товар=MILK001;название=Йогурт;остаток=0;резерв=0;доступно=0;впути=0;цена=59,9'],
                        ['id' => '3', 'code' => '3', 'data' => 'магазин=Гипермаркет Казань;отдел=MILK;товар=MILK007;название=Сыр весовой;остаток=0,4;резерв=0;доступно=0,4;впути=0;цена=1099'],
                        ['id' => '4', 'code' => '4', 'data' => 'магазин=Гипермаркет Краснодар;отдел=CHEM;товар=CHEM001;название=Шампунь;остаток=12;резерв=0;доступно=12;впути=0;цена=39,9'],
                        ['id' => '5', 'code' => '5', 'data' => 'магазин=РЦ Центральный;отдел=MILK;товар=MILK001;название=Йогурт;остаток=201;резерв=21;доступно=180;впути=0;цена=59,9'],
                    ],
                ],
            ]),
        ]);
    }

    /**
     * Пользователь говорит «Казань», в данных — «Гипермаркет Казань».
     *
     * Это ровно тот случай, который выдавал ноль позиций.
     */
    public function test_partial_warehouse_name_resolves_to_the_real_one(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Казань',
        ]);

        $this->assertTrue($result['success'], 'Остатки склада не получены.');
        $this->assertSame('Гипермаркет Казань', $result['data']['warehouse']);
        $this->assertSame(3, $result['data']['total_skus'], 'Позиции склада не найдены по частичному названию.');
    }

    /**
     * Второй половине вопроса — «сколько закончилось» — обязан отвечать
     * счётчик инструмента. Считать по выдаче нельзя: она урезана лимитом.
     */
    public function test_out_of_stock_is_counted_by_the_tool(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Казань',
        ]);

        // Закончилась одна позиция. Весовые 0,4 в наличии — порог «меньше
        // единицы» приписал бы складу дефицит, которого нет.
        $this->assertSame(1, $result['data']['out_of_stock']);
        $this->assertSame(2, $result['data']['in_stock']);
        $this->assertSame(
            ['MILK001'],
            array_column($result['data']['out_of_stock_examples'], 'sku'),
            'В списке закончившихся оказался товар, который есть в наличии.',
        );
    }

    /**
     * Примеров именно несколько.
     *
     * Двадцать нулевых строк рядом с полной выдачей модель приняла за весь
     * склад и заявила, что закончилось всё. Ответ на вопрос — счётчик;
     * примеры нужны только чтобы назвать пару артикулов.
     */
    public function test_out_of_stock_examples_stay_a_short_sample(): void
    {
        $rows = [];
        foreach (range(1, 30) as $i) {
            $rows[] = [
                'id' => (string) $i,
                'code' => (string) $i,
                'data' => sprintf(
                    'магазин=Гипермаркет Казань;отдел=MILK;товар=MILK%03d;название=Товар;остаток=0;резерв=0;доступно=0;впути=0;цена=10',
                    $i,
                ),
            ];
        }

        $this->readStockFromOneC();
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['items' => $rows]])]);

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Казань',
        ]);

        $this->assertSame(30, $result['data']['out_of_stock'], 'Счётчик обязан считать всё, а не примеры.');
        $this->assertCount(5, $result['data']['out_of_stock_examples']);
    }

    /**
     * Весовой товар 1С отдаёт дробным остатком («0,4»).
     *
     * Разбор приводил остаток к int, и 0,4 кг сыра превращались в ноль:
     * позиция в наличии оказывалась закончившейся. Целые остатки при этом
     * обязаны остаться целыми — лишняя дробная часть в ответе выглядит как
     * точность, которой в источнике нет.
     */
    public function test_fractional_stock_is_not_truncated_to_zero(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Казань',
        ]);

        $stock = array_column($result['data']['items'], 'stock', 'sku');

        $this->assertSame(0.4, $stock['MILK007'], 'Дробный остаток обнулён разбором.');
        $this->assertSame(66, $stock['CHEM001'], 'Целый остаток стал дробным.');
    }

    public function test_other_warehouses_do_not_leak_into_the_answer(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Казань',
        ]);

        $skus = array_column($result['data']['items'], 'sku');
        sort($skus);

        $this->assertSame(['CHEM001', 'MILK001', 'MILK007'], $skus);
    }

    /**
     * Несовпавшее название — отказ со списком реальных складов.
     *
     * Пустая выдача здесь недопустима: модель прочитала бы её как «на складе
     * ничего нет» и сообщила бы об этом пользователю как о факте.
     */
    public function test_unknown_warehouse_returns_the_list_of_real_ones(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Владивосток',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code'], 'Неизвестный склад выдан за отказ источника.');
        $this->assertStringContainsString('Гипермаркет Казань', $result['error']);
        $this->assertStringContainsString('РЦ Центральный', $result['error']);
    }

    /**
     * Частичное название, подходящее нескольким складам, — тоже отказ.
     *
     * Молча взять первого кандидата значило бы ответить про один магазин
     * там, где спросили про сеть, и ответ выглядел бы достоверным.
     */
    public function test_ambiguous_warehouse_name_is_refused_with_candidates(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Гипермаркет',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('Гипермаркет Казань', $result['error']);
        $this->assertStringContainsString('Гипермаркет Краснодар', $result['error']);
    }

    /**
     * Точное совпадение сильнее частичного: иначе склад, название которого
     * вложено в другое, превращался бы в неоднозначность.
     */
    public function test_exact_name_wins_over_partial_matches(): void
    {
        $this->readStockFromOneC();

        Http::fake([
            '*' => Http::response([
                'success' => true,
                'data' => [
                    'items' => [
                        ['id' => '1', 'code' => '1', 'data' => 'магазин=Гипермаркет Юг;отдел=CHEM;товар=CHEM001;название=Шампунь;остаток=5;резерв=0;доступно=5;впути=0;цена=39,9'],
                        ['id' => '2', 'code' => '2', 'data' => 'магазин=Гипермаркет Юг-2;отдел=CHEM;товар=CHEM001;название=Шампунь;остаток=7;резерв=0;доступно=7;впути=0;цена=39,9'],
                    ],
                ],
            ]),
        ]);

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'гипермаркет  юг',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('Гипермаркет Юг', $result['data']['warehouse']);
    }

    public function test_missing_warehouse_is_a_query_error_not_a_source_failure(): void
    {
        $result = app(InventoryTool::class)->execute(['action' => 'stock_by_warehouse']);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
    }

    /**
     * Роль без ограничений поднимает потолок, а не отменяет его.
     *
     * Администратор спросил «сколько позиций в Казани», лимит не передавался,
     * и инструмент отдал модели весь склад построчно — шесть тысяч строк.
     * Ответить по счётчикам она уже не смогла: вместо ответа пересказывала
     * выдачу, сбилась на английский и потратила на это минуту.
     */
    public function test_the_unlimited_role_still_gets_a_bounded_answer(): void
    {
        $rows = [];
        foreach (range(1, 300) as $i) {
            $rows[] = [
                'id' => (string) $i,
                'code' => (string) $i,
                'data' => sprintf(
                    'магазин=Гипермаркет Казань;отдел=MILK;товар=MILK%03d;название=Товар;остаток=%d;резерв=0;доступно=%d;впути=0;цена=10',
                    $i,
                    $i,
                    $i,
                ),
            ];
        }

        $this->readStockFromOneC();
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['items' => $rows]])]);

        // Право data.unlimited живёт в наборе ролей, и без него потолок
        // проверялся бы на обычной роли — то есть не проверялся бы вовсе.
        $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->assertTrue($admin->can('data.unlimited'), 'Роль без ограничений не получила своё право.');

        $tool = app(InventoryTool::class);
        $query = ['action' => 'stock_by_warehouse', 'warehouse' => 'Казань'];

        // Без запрошенного лимита перечень не нужен: на вопрос отвечают счётчики.
        $default = $tool->execute($query, $admin);
        $this->assertSame(300, $default['data']['total_skus'], 'Счётчик обязан видеть все строки.');
        $this->assertSame(20, $default['data']['returned']);

        // Запрошенный перечень отдаётся, но в пределах потолка.
        $requested = $tool->execute($query + ['limit' => 1000], $admin);
        $this->assertSame(200, $requested['data']['returned']);
    }

    /**
     * Урезанная выдача обязана оставаться отличимой от полной: иначе одна
     * строка будет выдана за весь склад.
     */
    public function test_counters_survive_the_row_limit(): void
    {
        $this->fakeStockResponse();

        $result = app(InventoryTool::class)->execute([
            'action' => 'stock_by_warehouse',
            'warehouse' => 'Казань',
            'limit' => 1,
        ]);

        $this->assertCount(1, $result['data']['items']);
        $this->assertSame(1, $result['data']['returned']);
        $this->assertSame(3, $result['data']['total_skus']);
        $this->assertSame(1, $result['data']['out_of_stock']);
    }
}
