<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Tools\DataAvailabilityTool;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_it_is_closed_to_unauthenticated_callers(): void
    {
        $this->assertFalse($this->tool()->authorized(null));
    }
}
