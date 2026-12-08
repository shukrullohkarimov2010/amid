<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatJob;
use App\Models\User;
use App\Services\Agent\AgentService;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Предел частоты вопросов к чату (CHAT_STREAM_THROTTLE=«запросов,минут» на пользователя).
 *
 * Нагрузочный прогон 03.10.2026: модель одна, сервер отвечает по одному, и один человек
 * с десятью вопросами подряд занимал его на 143 секунды. Лишний вопрос отклоняется сразу,
 * не доходя до модели. Маршруты читают настройку при загрузке, поэтому тест задаёт её
 * до запуска приложения.
 */
final class ChatRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        $_ENV['CHAT_STREAM_THROTTLE'] = $_SERVER['CHAT_STREAM_THROTTLE'] = '2,1';

        parent::setUp();

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturnUsing(function (): Generator {
                yield "event: token\ndata: ".json_encode(['token' => 'Остаток: 12 шт.'], JSON_UNESCAPED_UNICODE)."\n\n";
                yield "event: done\ndata: ".json_encode(['execution_time_ms' => 12, 'source' => 'llm'], JSON_UNESCAPED_UNICODE)."\n\n";
            });
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $_ENV['CHAT_STREAM_THROTTLE'] = $_SERVER['CHAT_STREAM_THROTTLE'] = '';
    }

    public function test_a_question_over_the_limit_is_refused_without_reaching_the_model(): void
    {
        $user = User::factory()->create();

        foreach (['Остатки?', 'А по складам?'] as $question) {
            $this->actingAs($user)->postJson('/chat/stream', ['query' => $question])->streamedContent();
        }

        $response = $this->actingAs($user)->postJson('/chat/stream', ['query' => 'А по категориям?']);

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
        $response->assertJson(['code' => 'chat_rate_limited']);
        $this->assertStringContainsString('Слишком много вопросов подряд', (string) $response->json('error'));
        $this->assertGreaterThan(0, (int) $response->json('retry_after'));

        // Отказанный вопрос не создаёт ни задания, ни записи переписки.
        $this->assertSame(2, ChatJob::query()->count());
    }

    public function test_the_limit_is_per_user(): void
    {
        $flooder = User::factory()->create();
        $other = User::factory()->create();

        foreach (range(1, 2) as $i) {
            $this->actingAs($flooder)->postJson('/chat/stream', ['query' => "Вопрос {$i}"])->streamedContent();
        }

        $this->actingAs($flooder)->postJson('/chat/stream', ['query' => 'Третий'])->assertStatus(429);
        $this->actingAs($other)->postJson('/chat/stream', ['query' => 'Остатки?'])->assertOk();
    }

    public function test_the_api_route_shares_the_same_limit_and_message(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 2) as $i) {
            $this->actingAs($user, 'sanctum')->postJson('/api/v1/chat/stream', ['query' => "Вопрос {$i}"])->streamedContent();
        }

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/chat/stream', ['query' => 'Ещё один'])
            ->assertStatus(429)
            ->assertJson(['code' => 'chat_rate_limited']);
    }
}
