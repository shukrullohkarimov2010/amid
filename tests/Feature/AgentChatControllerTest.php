<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\LlmConnectionException;
use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentChatControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_stream_returns_llm_unavailable_error_on_connection_failure(): void
    {
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andThrow(new LlmConnectionException('Connection refused'));

        $response = $this->actingAs($user)
            ->postJson('/api/v1/chat/stream', [
                'query' => 'Привет',
            ]);

        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');

        $content = $response->streamedContent();
        $this->assertStringContainsString('event: error', $content);
        $this->assertStringContainsString('llm_unavailable', $content);
        $this->assertStringContainsString('Языковая модель временно недоступна', $content);
    }

    public function test_stream_returns_datasource_unavailable_error_on_clickhouse_failure(): void
    {
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andThrow(new DataSourceUnavailableException('ClickHouse down'));

        $response = $this->actingAs($user)
            ->postJson('/api/v1/chat/stream', [
                'query' => 'Покажи выручку',
            ]);

        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');

        $content = $response->streamedContent();
        $this->assertStringContainsString('event: error', $content);
        $this->assertStringContainsString('datasource_unavailable', $content);
        $this->assertStringContainsString(DataSourceUnavailableException::userMessage(), $content);
    }

    public function test_stream_returns_internal_error_on_unexpected_exception(): void
    {
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andThrow(new \RuntimeException('Unexpected error'));

        $response = $this->actingAs($user)
            ->postJson('/api/v1/chat/stream', [
                'query' => 'Привет',
            ]);

        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');

        $content = $response->streamedContent();
        $this->assertStringContainsString('event: error', $content);
        $this->assertStringContainsString('internal_error', $content);
        $this->assertStringContainsString('Произошла ошибка', $content);
    }

    public function test_ask_returns_llm_unavailable_error_on_connection_failure(): void
    {
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->andThrow(new LlmConnectionException('Connection refused'));

        $response = $this->actingAs($user)
            ->postJson('/api/v1/chat/ask', [
                'query' => 'Привет',
            ]);

        // Недоступность модели — 503 с кодом, а не общий 500: клиент API
        // должен отличать «повторите позже» от «запрос сломал обработчик».
        $response->assertStatus(503)
            ->assertJson([
                'code' => 'llm_unavailable',
                'error' => 'Языковая модель временно недоступна. Повторите попытку позже.',
            ]);
    }

    public function test_ask_returns_datasource_unavailable_error_on_clickhouse_failure(): void
    {
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->andThrow(new DataSourceUnavailableException('ClickHouse down'));

        $response = $this->actingAs($user)
            ->postJson('/api/v1/chat/ask', [
                'query' => 'Покажи выручку',
            ]);

        $response->assertStatus(503)
            ->assertJson([
                'code' => 'datasource_unavailable',
                'error' => DataSourceUnavailableException::userMessage(),
            ]);
    }
}
