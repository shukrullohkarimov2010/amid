<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Analytics\MartOrigin;
use App\Services\Analytics\MartSync;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Плашка вверху чата: пока витрина заполняется, страница опрашивает состояние и показывает минуты.
 *
 * Текст тот же, что и в начале ответа (MartOrigin::warning): плашка и ответ не должны расходиться.
 * Администратору — с названиями баз и этапом, остальным ролям — только суть.
 */
final class SourceStatusEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $health = $this->createMock(ClickHouseHealthCheck::class);
        $health->method('isAvailable')->willReturn(true);
        $this->app->instance(ClickHouseHealthCheck::class, $health);

        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willReturn([]);
        $this->app->instance(ClickHouseService::class, $warehouse);
    }

    private function mart(string $recorded, string $connected): void
    {
        config(['services.one_c.base_url' => $connected]);

        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willReturn([[
            'finished_at' => '2026-10-03 14:15:09',
            'source_base_url' => $recorded,
            'sales_rows' => 100,
        ]]);

        $this->app->instance(MartOrigin::class, new MartOrigin($warehouse));
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_a_filled_mart_has_no_banner(): void
    {
        $this->mart('http://server/1c/hs', 'http://server/1c/hs');

        $this->actingAs($this->user('admin'))
            ->getJson(route('chat.source-status'))
            ->assertOk()
            ->assertExactJson(['state' => 'ready']);
    }

    public function test_the_admin_sees_the_base_and_the_stage_while_it_is_loading(): void
    {
        $this->mart('http://old-server/1c/hs', 'http://new-server/1c/hs');

        $sync = app(MartSync::class);
        $sync->begin('test');
        $sync->progress('продажи: 7 из 30 дней', 7, 30);
        $this->travel(70)->seconds();
        $sync->progress('продажи: 14 из 30 дней', 14, 30);

        $this->actingAs($this->user('admin'))
            ->getJson(route('chat.source-status'))
            ->assertOk()
            ->assertJsonPath('state', 'loading')
            ->assertJsonPath('minutes', 3)
            ->assertJsonPath('title', 'Витрина заполняется данными базы «1С · new-server».')
            ->assertJsonFragment(['detail' => 'Этап: продажи: 14 из 30 дней. Осталось примерно 3 мин. Пока числа могут быть неполными или относиться к прежней базе «1С · old-server».']);
    }

    public function test_other_roles_see_only_the_point_and_the_minutes(): void
    {
        $this->mart('http://old-server/1c/hs', 'http://new-server/1c/hs');

        $sync = app(MartSync::class);
        $sync->begin('test');
        $sync->progress('продажи: 7 из 30 дней', 7, 30);
        $this->travel(70)->seconds();
        $sync->progress('продажи: 14 из 30 дней', 14, 30);

        foreach (['marketer', 'client', 'category-manager', 'financial-analyst'] as $role) {
            $response = $this->actingAs($this->user($role))->getJson(route('chat.source-status'))->assertOk();

            $response->assertJsonPath('title', 'Данные сейчас обновляются.');
            $response->assertJsonPath('minutes', 3);

            $body = (string) $response->getContent();
            $this->assertStringNotContainsString('server', $body, "{$role} увидел внутреннее название базы");
            $this->assertStringNotContainsString('продажи', $body, "{$role} увидел этап загрузки");
        }
    }

    public function test_a_guest_cannot_read_the_status(): void
    {
        $this->getJson(route('chat.source-status'))->assertUnauthorized();
    }

    public function test_the_chat_shows_a_clear_warning_when_clickhouse_is_unavailable(): void
    {
        $health = $this->createMock(ClickHouseHealthCheck::class);
        $health->method('isAvailable')->willReturn(false);
        $this->app->instance(ClickHouseHealthCheck::class, $health);

        $this->actingAs($this->user('client'))
            ->getJson(route('chat.source-status'))
            ->assertOk()
            ->assertExactJson([
                'state' => 'unavailable',
                'title' => 'Аналитическая витрина недоступна.',
                'detail' => 'ClickHouse не отвечает. Вопросы по продажам и остаткам сейчас могут быть недоступны.',
            ]);
    }

    public function test_the_chat_warns_when_sales_data_is_more_than_one_day_old(): void
    {
        $lastDate = now()->subDays(10)->toDateString();
        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willReturnOnConsecutiveCalls(
            [['first_date' => $lastDate, 'last_date' => $lastDate, 'rows' => 100]],
            [['updated_at' => now()->toDateTimeString()]],
            [['balance_date' => $lastDate]],
        );
        $this->app->instance(ClickHouseService::class, $warehouse);

        $this->mart('http://server/1c/hs', 'http://server/1c/hs');

        $this->actingAs($this->user('client'))
            ->getJson(route('chat.source-status'))
            ->assertOk()
            ->assertExactJson([
                'state' => 'stale',
                'title' => 'Данные витрины устарели.',
                'detail' => "Продажи загружены по {$lastDate}; отставание — 10 дн.",
                // Дата последней продажи теперь приходит с любым ответом, где она известна.
                'data_until' => $lastDate,
            ]);
    }

    public function test_a_failing_origin_check_hides_the_banner_instead_of_breaking_the_chat(): void
    {
        $admin = $this->user('admin');

        // Хранилище состояния недоступно — проверка происхождения падает с исключением.
        config(['cache.default' => 'no-such-store']);

        $this->actingAs($admin)
            ->getJson(route('chat.source-status'))
            ->assertOk()
            ->assertExactJson(['state' => 'ready']);
    }
}
