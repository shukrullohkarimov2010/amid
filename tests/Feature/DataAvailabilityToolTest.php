<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Tools\DataAvailabilityTool;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Инструмент, отвечающий на вопрос «что ты умеешь и что у тебя есть».
 *
 * Главное его свойство — работать тогда, когда не работает всё остальное:
 * именно в момент сбоя источника пользователю нужно объяснение, а прочие
 * инструменты в этот момент отвечают отказом или исчезают из списка.
 */
class DataAvailabilityToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Состояние витрины кешируется на несколько секунд, и без сброса
        // результат предыдущего теста определял бы исход следующего.
        Cache::flush();
    }

    private function tool(): DataAvailabilityTool
    {
        $tool = app(ToolRegistry::class)->get('data_availability');

        $this->assertInstanceOf(DataAvailabilityTool::class, $tool);

        return $tool;
    }

    public function test_it_answers_even_when_every_source_is_down(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $user = User::factory()->create();
        $user->assignRole('admin');

        $result = $this->tool()->execute([], $user);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['sources']['data_mart']['available']);
        $this->assertStringContainsString(
            'Витрина недоступна',
            $result['data']['sources']['data_mart']['comment'],
        );
    }

    /**
     * Перечень возможностей обязан совпадать с фактическими правами:
     * обещание инструмента, который пользователю не отдадут, — это
     * тот же выдуманный ответ, только про самого агента.
     */
    public function test_the_tool_list_follows_the_users_permissions(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $client = User::factory()->create();
        $client->assignRole('client');

        $names = array_column($this->tool()->execute([], $client)['data']['available_tools'], 'name');

        $this->assertContains('data_availability', $names);
        $this->assertContains('calculate', $names);
        $this->assertNotContains('run_pivot_query', $names, 'Клиенту обещан инструмент аналитики.');
        $this->assertNotContains('department_records', $names, 'Клиенту обещаны документы подразделения.');
    }

    public function test_it_reports_the_read_only_boundary(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $user = User::factory()->create();
        $user->assignRole('admin');

        $result = $this->tool()->execute(['include_tools' => false], $user);

        $this->assertTrue($result['data']['capabilities']['read_only']);
        $this->assertArrayNotHasKey('available_tools', $result['data']);
    }

    /**
     * Живая витрина: даты и число строк отдаёт зонд, проверка связи (SELECT 1) — строка с единицей.
     */
    private function fakeLiveMart(): void
    {
        Http::fake(function (Request $request) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date)')) {
                return Http::response(json_encode(['first_date' => '2026-06-01', 'last_date' => '2026-12-03', 'rows' => 123456]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response(json_encode(['updated_at' => '2026-12-04 03:00:00']));
            }

            return Http::response(json_encode(['test' => 1]));
        });
    }

    /**
     * @return list<string>
     */
    private function leakedKeys(mixed $node, string $path = ''): array
    {
        $secret = ['sales_rows', 'sales_first_date', 'stock_updated_at', 'stock_balance_date', 'lag_days', 'connected_base', 'mart_loaded_from', 'mart_loaded_at', 'mart_matches_connection'];
        $found = [];

        foreach ((array) $node as $key => $value) {
            if (in_array($key, $secret, true)) {
                $found[] = $path.'.'.$key;
            }

            if (is_array($value)) {
                $found = array_merge($found, $this->leakedKeys($value, $path.'.'.$key));
            }
        }

        return $found;
    }

    /**
     * DATA-003 / QA-002: право `chat.query` есть у самозарегистрированного клиента, а объём данных и база 1С —
     * сведения для аналитика. Клиент получает только «данные загружены по <дата>».
     */
    public function test_a_user_without_analytics_gets_only_the_load_date(): void
    {
        $this->fakeLiveMart();

        $client = User::factory()->create();
        $client->assignRole('client');

        $result = $this->tool()->execute([], $client);

        $this->assertTrue($result['success']);
        $this->assertSame('limited', $result['data']['detail_level']);
        $this->assertSame([], $this->leakedKeys($result['data']), 'Клиенту отданы сведения об устройстве данных.');
        $this->assertArrayNotHasKey('one_c', $result['data']['sources']);
        $this->assertTrue($result['data']['sources']['data_mart']['available']);
        $this->assertSame('2026-12-03', $result['data']['sources']['data_mart']['loaded_through']);
        $this->assertSame('Данные загружены по 03.12.2026.', $result['data']['sources']['data_mart']['comment']);
        $this->assertStringNotContainsString('123456', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('ClickHouse', json_encode($result['data']['sources'], JSON_UNESCAPED_UNICODE));
    }

    public function test_an_analyst_still_gets_the_full_picture(): void
    {
        $this->fakeLiveMart();

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $result = $this->tool()->execute([], $admin);

        $this->assertArrayNotHasKey('detail_level', $result['data']);
        $this->assertSame(123456, $result['data']['sources']['data_mart']['sales_rows']);
        $this->assertSame('2026-06-01', $result['data']['sources']['data_mart']['sales_first_date']);
        $this->assertArrayHasKey('connected_base', $result['data']['sources']['one_c']);
    }

    public function test_a_limited_user_is_still_told_when_the_mart_is_down(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $client = User::factory()->create();
        $client->assignRole('client');

        $result = $this->tool()->execute([], $client);

        $this->assertFalse($result['data']['sources']['data_mart']['available']);
        $this->assertNull($result['data']['sources']['data_mart']['loaded_through']);
        $this->assertStringContainsString('Витрина недоступна', $result['data']['sources']['data_mart']['comment']);
    }

    public function test_it_is_closed_to_unauthenticated_callers(): void
    {
        $this->assertFalse($this->tool()->authorized(null));
    }
}
