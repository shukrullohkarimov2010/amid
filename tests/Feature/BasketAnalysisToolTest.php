<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Authorization\CategoryScope;
use App\Services\Tools\BasketAnalysisTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Анализ чеков — единственный след поведения покупателя в учётных данных.
 *
 * Проверяется не только счёт, но и границы утверждений: инструмент обязан
 * отказаться работать, если номера документов не заполнены, и обязан
 * оговаривать, что взаимоисключение в чеке не доказывает замещение.
 */
class BasketAnalysisToolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function jsonEachRow(array $rows): string
    {
        return implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        ));
    }

    /**
     * @param  array<string, mixed>  $counts  ответ на запрос счёта корзин
     * @param  array<int, array<string, mixed>>  $partners  ответ на запрос соседей
     */
    private function fakeWarehouse(array $counts, array $partners = []): void
    {
        Http::fake(function (Request $request) use ($counts, $partners) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date)')) {
                return Http::response($this->jsonEachRow([[
                    'first_date' => '2025-01-01',
                    'last_date' => now()->format('Y-m-d'),
                    'rows' => 100000,
                ]]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response($this->jsonEachRow([['updated_at' => now()->format('Y-m-d H:i:s')]]));
            }

            if (str_contains($sql, 'AS total_baskets')) {
                return Http::response($this->jsonEachRow([$counts]));
            }

            if (str_contains($sql, 'AS both_count')) {
                return Http::response($this->jsonEachRow([$counts]));
            }

            if (str_contains($sql, 'AS partner')) {
                return Http::response($this->jsonEachRow($partners));
            }

            return Http::response('');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function healthyCounts(): array
    {
        return [
            'total_baskets' => 10000,
            'target_baskets' => 1000,
            'empty_rows' => 0,
            'total_rows' => 50000,
        ];
    }

    /**
     * Lift важнее числа совместных чеков: хлеб лежит в каждом втором чеке
     * и возглавил бы список, ничего при этом не объясняя.
     */
    public function test_it_ranks_partners_by_lift_not_by_raw_frequency(): void
    {
        $this->fakeWarehouse($this->healthyCounts(), [
            // Хлеб: в 400 чеках с лимонадом, но он и так в 5000 чеках из 10000.
            // Ожидание при независимости — 500, то есть lift 0.8.
            ['partner' => 'Хлеб', 'partner_sku' => 'BR-1', 'partner_category' => 'Хлеб',
                'partner_baskets' => 5000, 'together' => 400],
            // Чипсы: 300 совместных при ожидании 100 — lift 3.
            ['partner' => 'Чипсы', 'partner_sku' => 'CH-1', 'partner_category' => 'Снеки',
                'partner_baskets' => 1000, 'together' => 300],
        ]);

        $result = app(BasketAnalysisTool::class)->execute(['query' => 'лимонад', 'mode' => 'together']);

        $this->assertTrue($result['success']);

        $pairs = $result['data']['pairs'];

        $this->assertSame('Чипсы', $pairs[0]['partner']);
        $this->assertSame(3.0, $pairs[0]['lift']);
        $this->assertSame(30.0, $pairs[0]['confidence_percent']);
        $this->assertSame(3.0, $pairs[0]['support_percent']);

        // Хлеб встречается чаще в абсолюте, но связь у него отрицательная.
        $this->assertSame('Хлеб', $pairs[1]['partner']);
        $this->assertSame(0.8, $pairs[1]['lift']);
    }

    public function test_frequency_ranks_distinct_baskets_before_limiting_candidates(): void
    {
        $this->fakeWarehouse($this->healthyCounts(), [
            ['partner' => 'Пакет', 'partner_sku' => 'PK', 'partner_category' => 'Упаковка', 'partner_baskets' => 90, 'together' => 60],
            ['partner' => 'Рис', 'partner_sku' => 'RC', 'partner_category' => 'Крупы', 'partner_baskets' => 1, 'together' => 1],
        ]);
        $result = app(BasketAnalysisTool::class)->execute(['sku' => 'FR', 'order_by' => 'baskets_together']);
        $this->assertSame(['PK', 'RC'], array_column($result['data']['pairs'], 'sku'));
        Http::assertSent(static fn (Request $request): bool => str_contains($request->body(), 'uniqExactIf(document_id')
            && str_contains($request->body(), 'any(sku) AS partner_sku')
            && str_contains($request->body(), 'ORDER BY together DESC, partner ASC LIMIT'));
    }

    /**
     * Режим exclusive оставляет только пары, встречающиеся реже случайного.
     */
    public function test_exclusive_mode_keeps_only_mutually_avoided_pairs(): void
    {
        $this->fakeWarehouse($this->healthyCounts(), [
            // Конкурент: ожидание 200, фактически 20 — берут либо одно, либо другое.
            ['partner' => 'Лимонад конкурента', 'partner_sku' => 'LM-9', 'partner_category' => 'Напитки',
                'partner_baskets' => 2000, 'together' => 20],
            // Спутник: встречается чаще случайного, в exclusive попасть не должен.
            ['partner' => 'Чипсы', 'partner_sku' => 'CH-1', 'partner_category' => 'Снеки',
                'partner_baskets' => 1000, 'together' => 300],
        ]);

        $result = app(BasketAnalysisTool::class)->execute(['query' => 'лимонад', 'mode' => 'exclusive']);

        $pairs = $result['data']['pairs'];

        $this->assertCount(1, $pairs);
        $this->assertSame('Лимонад конкурента', $pairs[0]['partner']);
        $this->assertSame(0.1, $pairs[0]['lift']);

        // Граница утверждения обязана быть названа явно.
        $this->assertStringContainsString('НЕ доказательство замещения', $result['data']['method_note']);
    }

    /**
     * Ключевая защита: без номеров документов все строки сливаются в одну
     * корзину, и любая пара выглядит купленной вместе. Такой результат
     * хуже отсутствия ответа.
     */
    public function test_it_refuses_when_document_ids_are_not_populated(): void
    {
        $this->fakeWarehouse([
            'total_baskets' => 1,
            'target_baskets' => 1,
            'empty_rows' => 49000,
            'total_rows' => 50000,
        ]);

        $result = app(BasketAnalysisTool::class)->execute(['query' => 'лимонад']);

        $this->assertFalse($result['success']);
        $this->assertSame('baskets_unavailable', $result['code']);
        $this->assertStringContainsString('document_id', $result['error']);
    }

    /**
     * Отсутствие чеков с товаром — достоверный ответ, а не сбой.
     */
    public function test_no_baskets_with_the_target_is_a_valid_answer(): void
    {
        $this->fakeWarehouse([
            'total_baskets' => 10000,
            'target_baskets' => 0,
            'empty_rows' => 0,
            'total_rows' => 50000,
        ]);

        $result = app(BasketAnalysisTool::class)->execute(['query' => 'лимонад']);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['found']);
        $this->assertStringContainsString('resolve_entity', $result['data']['conclusion']);
        $this->assertStringContainsString('По переданному фрагменту', $result['data']['conclusion']);
    }

    /**
     * Редкие совпадения отсеиваются: две случайные встречи не закономерность,
     * но в отчёте выглядят как таковая.
     */
    public function test_rare_pairs_are_filtered_out(): void
    {
        $this->fakeWarehouse($this->healthyCounts(), [
            ['partner' => 'Случайный товар', 'partner_sku' => 'RND-1', 'partner_category' => 'Прочее',
                'partner_baskets' => 5, 'together' => 2],
        ]);

        $result = app(BasketAnalysisTool::class)->execute(['query' => 'лимонад']);

        $this->assertSame([], $result['data']['pairs']);
        $this->assertStringContainsString('устойчивых пар не найдено', $result['data']['conclusion']);
    }

    /**
     * Без указания целевого товара «целевым» стал бы весь ассортимент,
     * и любая пара оказалась бы связанной сама с собой.
     */
    public function test_it_requires_a_target(): void
    {
        $this->fakeWarehouse($this->healthyCounts());

        $result = app(BasketAnalysisTool::class)->execute([]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
    }

    public function test_it_fails_loudly_when_the_warehouse_is_down(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $result = app(BasketAnalysisTool::class)->execute(['query' => 'лимонад']);

        $this->assertFalse($result['success']);
        $this->assertSame('data_source_unavailable', $result['code']);
    }

    /**
     * Разбор чеков по категории не работал вовсе.
     *
     * Категория соседа выбиралась как any(category) AS category, а условие
     * отбора звучало NOT (category = '...'). ClickHouse разрешал category
     * в WHERE в этот псевдоним и отвечал ILLEGAL_AGGREGATION, то есть на
     * вопрос «с чем берут напитки» приходило «витрина недоступна» при
     * полностью работающей витрине.
     *
     * Проверяется форма запроса, а не результат: подставная витрина отвечает
     * на любой SQL и ошибку разбора имён не воспроизводит — поймать её может
     * только настоящий ClickHouse либо этот тест.
     */
    public function test_a_category_target_does_not_shadow_the_filtered_column(): void
    {
        $this->fakeWarehouse($this->healthyCounts());

        $sent = [];

        Http::fake(function (Request $request) use (&$sent) {
            $sql = $request->body();
            $sent[] = $sql;

            if (str_contains($sql, 'min(date)')) {
                return Http::response($this->jsonEachRow([[
                    'first_date' => '2025-01-01',
                    'last_date' => now()->format('Y-m-d'),
                    'rows' => 100000,
                ]]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response($this->jsonEachRow([['updated_at' => now()->format('Y-m-d H:i:s')]]));
            }

            if (str_contains($sql, 'AS total_baskets')) {
                return Http::response($this->jsonEachRow([$this->healthyCounts()]));
            }

            return Http::response('');
        });

        app(BasketAnalysisTool::class)->execute([
            'category' => 'Напитки безалкогольные',
            'mode' => 'together',
        ]);

        $partnerQuery = '';

        foreach ($sent as $sql) {
            if (str_contains($sql, 'AS partner')) {
                $partnerQuery = $sql;
            }
        }

        $this->assertNotSame('', $partnerQuery, 'Запрос соседей по чеку не был отправлен.');
        $this->assertStringContainsString("category = 'Напитки безалкогольные'", $partnerQuery);
        $this->assertStringNotContainsString('AS category', $partnerQuery);
    }

    public function test_category_predicates_are_evaluated_per_receipt_and_preserve_zero(): void
    {
        $this->fakeWarehouse(['both_count' => 0, 'only_count' => 7, 'b_count' => 3, 'missing_id' => 0]);
        foreach (['intersection' => 0, 'difference' => 7] as $mode => $count) {
            $result = app(BasketAnalysisTool::class)->execute(['mode' => $mode, 'category' => 'Tea', 'other_category' => 'Milk']);
            $this->assertSame($count, $result['data']['receipt_count']);
            $this->assertTrue($result['data']['found']);
        }
        Http::assertSent(static fn (Request $request): bool => str_contains($request->body(), 'GROUP BY document_id') && str_contains($request->body(), 'has_a AND NOT has_b'));
    }

    public function test_hidden_categories_cannot_be_inferred_by_subtraction(): void
    {
        $this->fakeWarehouse($this->healthyCounts());
        $result = CategoryScope::run(['Tea'], fn () => app(BasketAnalysisTool::class)->execute(['mode' => 'difference', 'category' => 'Tea', 'other_category' => 'Milk']));
        $this->assertSame('access_denied', $result['code']);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->body(), 'AS both_count'));
    }
}
