<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Tools\AttributeAnalysisTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Разбор ассортимента по свойствам.
 *
 * Проверка построена на выборке, где ответ известен заранее: продажи
 * заданы так, что различия объясняются объёмом и не объясняются вкусом.
 * Инструмент обязан прийти к тому же выводу числами — тогда за ним можно
 * оставить право отвечать на вопрос «на что смотрит покупатель».
 *
 * Отдельно проверяется обратное: при слабых или нераспознанных признаках
 * инструмент говорит, что вывода нет, вместо правдоподобного объяснения.
 */
class AttributeAnalysisToolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @param  array<int, array<string, mixed>>  $products
     */
    private function fakeClickHouse(array $products): void
    {
        Http::fake(function (Request $request) use ($products) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date) AS first_date')) {
                return Http::response(json_encode([
                    'first_date' => '2025-01-01',
                    'last_date' => '2026-08-09',
                    'rows' => 120000,
                ], JSON_THROW_ON_ERROR));
            }

            if (str_contains($sql, 'max(updated_at) AS updated_at')) {
                return Http::response(json_encode(['updated_at' => '2026-08-09 03:15:00'], JSON_THROW_ON_ERROR));
            }

            if (str_contains($sql, 'any(product_name) AS item_name')) {
                return Http::response(implode("\n", array_map(
                    static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    $products,
                )));
            }

            return Http::response('');
        });
    }

    /**
     * Восемь лимонадов: четыре по 0,5 л продаются вдесятеро хуже четырёх
     * по 1,5 л, а вкусы распределены между объёмами поровну. Значит, объём
     * объясняет почти весь разброс, вкус — почти ничего.
     *
     * @return array<int, array<string, mixed>>
     */
    private function lemonades(): array
    {
        $rows = [];

        $catalog = [
            ['Лимонад вишнёвый Освежай 0,5 л', 10000.0],
            ['Лимонад лимонный Газировка №1 0,5 л', 12000.0],
            ['Лимонад грушевый Лимонадный Дом 0,5 л', 11000.0],
            ['Лимонад мятный Освежай 0,5 л', 9000.0],
            ['Лимонад вишнёвый Освежай 1,5 л', 90000.0],
            ['Лимонад лимонный Газировка №1 1,5 л', 95000.0],
            ['Лимонад грушевый Лимонадный Дом 1,5 л', 88000.0],
            ['Лимонад мятный Освежай 1,5 л', 92000.0],
        ];

        foreach ($catalog as $index => [$name, $revenue]) {
            $rows[] = [
                'sku' => 'DRINK-'.($index + 1),
                'item_name' => $name,
                'item_category' => 'Напитки безалкогольные',
                'total_revenue' => $revenue,
                'total_quantity' => $revenue / 100,
                'orders_count' => 200 + $index,
            ];
        }

        return $rows;
    }

    private function tool(): AttributeAnalysisTool
    {
        return app(AttributeAnalysisTool::class);
    }

    public function test_it_measures_which_property_explains_the_sales_spread(): void
    {
        $this->fakeClickHouse($this->lemonades());

        $result = $this->tool()->execute(['query' => 'лимонад']);

        $this->assertTrue($result['success'], $result['error'] ?? '');

        $data = $result['data'];
        $byAttribute = array_column($data['attributes'], null, 'attribute');

        $this->assertSame(8, $data['products_analyzed']);

        // Объём объясняет разброс почти целиком.
        $this->assertGreaterThan(80.0, $byAttribute['volume']['explains_percent']);
        $this->assertSame(2, $byAttribute['volume']['values_count']);
        $this->assertSame(100.0, $byAttribute['volume']['coverage_percent']);

        // Вкус — почти ничего: у каждого вкуса есть и дорогой, и дешёвый товар.
        $this->assertLessThan(20.0, $byAttribute['flavour']['explains_percent']);

        // Рейтинг обязан ставить объём выше вкуса — это и есть ответ
        // на вопрос «на что смотрят: на вкус или на миллилитры».
        $this->assertSame('volume', $data['ranking'][0]['attribute']);
        $this->assertStringContainsString('Объём', $data['conclusion']);
    }

    /**
     * «Какие это напитки» — вопрос о перечне, и перечень обязан быть
     * из витрины, а не из памяти модели.
     */
    public function test_it_returns_the_products_behind_the_conclusion(): void
    {
        $this->fakeClickHouse($this->lemonades());

        $data = $this->tool()->execute(['query' => 'лимонад', 'limit' => 3])['data'];

        $this->assertCount(3, $data['top_products']);
        $this->assertSame('Лимонад лимонный Газировка №1 1,5 л', $data['top_products'][0]['product_name']);
        $this->assertSame(95000.0, $data['top_products'][0]['revenue']);
    }

    /**
     * Частые слова — сырьё для гипотезы модели: по ним она формулирует
     * разбиение и проверяет его следующим вызовом.
     */
    public function test_frequent_tokens_give_the_model_material_for_a_hypothesis(): void
    {
        $this->fakeClickHouse($this->lemonades());

        $tokens = array_column($this->tool()->execute(['query' => 'лимонад'])['data']['frequent_tokens'], 'token');

        $this->assertContains('лимонад', $tokens);
        $this->assertContains('освежай', $tokens);
    }

    /**
     * Гипотеза модели проверяется теми же числами, а не принимается на веру.
     */
    public function test_a_custom_hypothesis_is_measured_the_same_way(): void
    {
        $this->fakeClickHouse($this->lemonades());

        $result = $this->tool()->execute([
            'query' => 'лимонад',
            'custom_attribute' => 'вкус по гипотезе',
            'custom_groups' => [
                'вишня' => ['вишн'],
                'мята' => ['мятн'],
            ],
        ]);

        $custom = array_column($result['data']['attributes'], null, 'attribute')['custom'];

        $this->assertSame('вкус по гипотезе', $custom['label']);
        $this->assertSame(2, $custom['values_count']);
        // Четыре товара из восьми — покрытие ровно половина выручки группы.
        $this->assertSame(4, $custom['recognized_skus']);
    }

    /**
     * Признак, которого нет в наименованиях, не должен получать ни доли,
     * ни объяснения: он получает прямое «сказать нечего».
     */
    public function test_a_property_absent_from_the_names_is_reported_as_absent(): void
    {
        $this->fakeClickHouse($this->lemonades());

        $weight = array_column(
            $this->tool()->execute(['query' => 'лимонад'])['data']['attributes'],
            null,
            'attribute',
        )['weight'];

        $this->assertNull($weight['explains_percent']);
        $this->assertSame(0, $weight['values_count']);
        $this->assertStringContainsString('не найден', $weight['explains_comment']);
    }

    /**
     * Слишком маленькая выборка — это отсутствие вывода, а не слабый вывод.
     */
    public function test_a_tiny_selection_refuses_to_conclude(): void
    {
        $this->fakeClickHouse([
            ['sku' => 'D-1', 'item_name' => 'Лимонад Освежай 0,5 л', 'item_category' => 'Напитки', 'total_revenue' => 100.0, 'total_quantity' => 1.0, 'orders_count' => 1],
            ['sku' => 'D-2', 'item_name' => 'Лимонад Освежай 1,5 л', 'item_category' => 'Напитки', 'total_revenue' => 900.0, 'total_quantity' => 3.0, 'orders_count' => 2],
        ]);

        $data = $this->tool()->execute(['query' => 'лимонад'])['data'];

        $this->assertSame([], $data['ranking']);
        $this->assertStringContainsString('не удалось измерить', $data['conclusion']);
    }

    /**
     * @param  list<array{0: string, 1: float}>  $catalog
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $catalog): array
    {
        $rows = [];

        foreach ($catalog as $index => [$name, $revenue]) {
            $rows[] = [
                'sku' => sprintf('T-%03d', $index + 1),
                'item_name' => $name,
                'item_category' => 'Напитки',
                'total_revenue' => $revenue,
                'total_quantity' => $revenue / 100,
                'orders_count' => 10,
            ];
        }

        return $rows;
    }

    /**
     * Два признака, различающие товары одинаково, различить нельзя.
     *
     * Все вишнёвые лимонады разлиты по 0,5 л, все грушевые — по 1,5 л.
     * Разброс продаж объясняется объёмом и вкусом в точности одинаково,
     * потому что это одно и то же разбиение. Инструмент обязан сказать
     * именно это, а не выдать первый по списку признак за ответ на вопрос
     * «на что смотрят: на вкус или на объём».
     */
    public function test_properties_that_split_the_selection_alike_are_not_ranked(): void
    {
        $this->fakeClickHouse($this->rows([
            ['Лимонад вишнёвый Освежай 0,5 л', 10000.0],
            ['Лимонад вишнёвый Родник 0,5 л', 11000.0],
            ['Лимонад вишнёвый Ясный День 0,5 л', 12000.0],
            ['Лимонад вишнёвый Прохлада 0,5 л', 13000.0],
            ['Лимонад грушевый Освежай 1,5 л', 90000.0],
            ['Лимонад грушевый Родник 1,5 л', 95000.0],
            ['Лимонад грушевый Ясный День 1,5 л', 100000.0],
            ['Лимонад грушевый Прохлада 1,5 л', 105000.0],
        ]));

        $data = $this->tool()->execute(['query' => 'лимонад'])['data'];

        $measured = array_column($data['measured_attributes'], 'attribute');

        // Вкус и объём измерены оба — и оба объясняют разброс одинаково,
        // потому что делят срез на одни и те же две группы.
        $this->assertContains('volume', $measured);
        $this->assertContains('flavour', $measured);
        $this->assertFalse($data['ranking_conclusive']);
        $this->assertSame(0.0, $data['ranking_gap_points']);

        // Упорядоченного списка при незначимом разрыве не существует:
        // первый элемент «рейтинга» модель читает как ответ на вопрос,
        // что бы ни было написано рядом.
        $this->assertSame([], $data['ranking']);

        $this->assertStringContainsString('Ранжировать их нельзя', $data['conclusion']);

        // Измеренное «различить нельзя» — это результат, а не пустая витрина.
        // Без этой оговорки модель сворачивала такой вывод в «данных нет».
        $this->assertStringContainsString('НЕ отсутствие данных', $data['conclusion']);
    }

    /**
     * Признак, распознанный у малой части выручки, в рейтинг не идёт.
     *
     * Упаковка названа у десяти товаров из двадцати, и на них приходится
     * около процента выручки среза: величина для такого признака посчитана
     * по другой подвыборке и рядом с остальными ничего не значит.
     */
    public function test_a_property_covering_a_sliver_of_the_selection_is_kept_out_of_the_ranking(): void
    {
        $catalog = [];

        foreach (['Родник', 'Ключ', 'Исток', 'Криница', 'Прохлада'] as $brand) {
            $catalog[] = ['Сок '.$brand.' ж/б 0,2 л', 100.0];
            $catalog[] = ['Сок '.$brand.' стекло 0,2 л', 100.0];
        }

        foreach (['Заря', 'Восход', 'Полдень', 'Закат', 'Полночь'] as $brand) {
            $catalog[] = ['Сок '.$brand.' 1 л', 10000.0];
            $catalog[] = ['Сок '.$brand.' 2 л', 10000.0];
        }

        $this->fakeClickHouse($this->rows($catalog));

        $data = $this->tool()->execute(['query' => 'сок'])['data'];
        $pack = array_column($data['attributes'], null, 'attribute')['pack'];

        $this->assertSame(10, $pack['recognized_skus']);
        $this->assertLessThan(60.0, $pack['coverage_percent']);
        $this->assertNull($pack['explains_percent']);
        $this->assertStringContainsString('в рейтинг она не идёт', $pack['explains_comment']);
        $this->assertStringContainsString('60%', $pack['explains_comment']);

        $this->assertNotContains('pack', array_column($data['ranking'], 'attribute'));
    }

    /**
     * Признак, распознанный у крупнейших позиций, тоже в рейтинг не идёт.
     *
     * Упаковка названа у трети товаров, но это самые продаваемые товары,
     * и по деньгам покрытие выглядит достаточным. Величина при этом
     * посчитана по другому множеству позиций, чем у остальных признаков,
     * и рядом с ними не значит ничего — доля выручки этого не исправляет.
     */
    public function test_a_property_confined_to_the_top_sellers_is_kept_out_of_the_ranking(): void
    {
        $catalog = [];

        for ($i = 1; $i <= 5; $i++) {
            $catalog[] = ['Сок Родник ж/б '.$i.' л', 10000.0];
            $catalog[] = ['Сок Ключ стекло '.$i.' л', 10000.0];
        }

        for ($i = 1; $i <= 20; $i++) {
            $catalog[] = ['Сок Заря '.$i.',5 л', 2500.0];
        }

        $this->fakeClickHouse($this->rows($catalog));

        $pack = array_column(
            $this->tool()->execute(['query' => 'сок'])['data']['attributes'],
            null,
            'attribute',
        )['pack'];

        $this->assertSame(10, $pack['recognized_skus']);
        $this->assertGreaterThan(60.0, $pack['coverage_percent']);
        $this->assertLessThan(60.0, $pack['sku_coverage_percent']);
        $this->assertNull($pack['explains_percent']);
        $this->assertStringContainsString('по обеим долям', $pack['explains_comment']);
    }

    /**
     * Один измеренный признак — не рейтинг.
     *
     * У воды нет ни вкуса в наименовании, ни упаковки: измеряется только
     * объём. Сказать «объём объясняет столько-то» можно, «объём важнее
     * вкуса» — нельзя, потому что вкус не измерен вовсе.
     */
    public function test_a_single_measured_property_is_not_called_the_most_important(): void
    {
        $catalog = [];

        foreach (['Родник', 'Ключ', 'Исток', 'Криница'] as $index => $brand) {
            $catalog[] = ['Вода '.$brand.' 0,5 л', 10000.0 + $index * 1000];
            $catalog[] = ['Вода '.$brand.' 1,5 л', 90000.0 + $index * 5000];
        }

        $this->fakeClickHouse($this->rows($catalog));

        $data = $this->tool()->execute(['query' => 'вода'])['data'];

        $this->assertSame([], $data['ranking']);
        $this->assertCount(1, $data['measured_attributes']);
        $this->assertSame('volume', $data['measured_attributes'][0]['attribute']);
        $this->assertFalse($data['ranking_conclusive']);
        $this->assertNull($data['ranking_gap_points']);
        $this->assertStringContainsString('сравнивать не с чем', $data['conclusion']);
        $this->assertStringContainsString('важнее прочих, нельзя', $data['conclusion']);
    }

    /**
     * Пустой срез — достоверный ответ «продаж не было», а не повод
     * рассуждать об ассортименте.
     */
    public function test_an_empty_selection_says_there_were_no_sales(): void
    {
        $this->fakeClickHouse([]);

        $result = $this->tool()->execute(['query' => 'ничего-такого-нет']);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['found']);
        $this->assertStringContainsString('нет ни одной продажи', $result['data']['conclusion']);
    }

    /**
     * Каждый ответ несёт оговорку о природе данных: это структура продаж,
     * а не наблюдение за покупателем.
     */
    public function test_every_answer_carries_the_behavioural_caveat(): void
    {
        $this->fakeClickHouse($this->lemonades());

        $caveats = implode(' ', $this->tool()->execute(['query' => 'лимонад'])['data']['caveats']);

        $this->assertStringContainsString('не исследование поведения покупателей', $caveats);
        $this->assertStringContainsString('не означает причины', $caveats);
    }

    public function test_it_fails_loudly_when_the_data_mart_is_down(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $result = $this->tool()->execute(['query' => 'лимонад']);

        $this->assertFalse($result['success']);
        $this->assertSame('data_source_unavailable', $result['code']);
    }
}
