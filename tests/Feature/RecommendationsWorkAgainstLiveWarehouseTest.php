<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Recommendation;
use App\Models\User;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\RecommendationReviewTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Замер эффекта работает по ЖИВОЙ витрине.
 *
 * Запрос недобора по названным парам — новый SQL, и подставная витрина его
 * не проверяет: Http::fake отвечает на любой текст, включая тот, который
 * ClickHouse отверг бы с ошибкой. Ровно так однажды и вышло — три
 * инструмента не работали вовсе при 563 зелёных тестах.
 *
 * Пара берётся из самой витрины, а не задаётся в тесте: захардкоженное
 * название товара разошлось бы с данными при первой же выгрузке, и тест
 * начал бы падать по причине, к коду отношения не имеющей.
 *
 * Тест пропускается, когда витрина не поднята.
 */
class RecommendationsWorkAgainstLiveWarehouseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
            $this->markTestSkipped('Витрина не поднята — мерить эффект не по чему.');
        }
    }

    public function test_the_effect_of_a_real_recommendation_is_measured(): void
    {
        $clickHouse = app(ClickHouseService::class);

        $lastDate = substr((string) ($clickHouse->readQuery(
            'SELECT max(date) AS last_date FROM analytics.sales'
        )[0]['last_date'] ?? ''), 0, 10);

        $this->assertNotSame('', $lastDate, 'В витрине нет продаж.');

        // Граница знания — за два месяца до конца данных: этого хватает,
        // чтобы оба окна замера лежали внутри загруженного периода.
        $anchor = date('Y-m-d', strtotime($lastDate.' -60 days'));

        $pair = $clickHouse->readQuery(sprintf(
            'SELECT product_name, warehouse, sum(revenue) AS revenue FROM analytics.sales '
            ."WHERE date > '%s' GROUP BY product_name, warehouse ORDER BY revenue DESC LIMIT 1",
            $anchor,
        ))[0] ?? null;

        $this->assertIsArray($pair, 'В витрине не нашлось ни одной пары товар — магазин.');

        $user = User::factory()->create();
        $user->assignRole('admin');

        Recommendation::create([
            'user_id' => $user->id,
            'product_name' => $pair['product_name'],
            'warehouse' => $pair['warehouse'],
            'cause' => 'нет на полке',
            'action' => 'довезти',
            'shortfall' => 100000.0,
            'fact' => 15000.0,
            'expected' => 115000.0,
            'period_start' => date('Y-m-d', strtotime($anchor.' -90 days')),
            'period_end' => $anchor,
        ]);

        $result = app(RecommendationReviewTool::class)->execute([], $user);

        $this->assertTrue(
            $result['success'] ?? false,
            'Замер эффекта не прошёл по живой витрине: '.($result['error'] ?? 'без сообщения'),
        );

        $row = $result['data']['rows'][0] ?? null;

        $this->assertIsArray($row);
        $this->assertTrue($row['measured'], 'Рекомендация двухмесячной давности сочтена незрелой.');

        // Оба окна должны дать число: пара выбрана по продажам после
        // границы, а до неё этот товар в сети тоже продавался.
        $this->assertIsNumeric($row['after']['shortfall']);
        $this->assertNotSame('', (string) $row['verdict']);
    }
}
