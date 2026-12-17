<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatJob;
use App\Models\User;
use App\Services\Agent\AgentService;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Нагрузочный прогон 03.10.2026: сервер отвечает на вопросы по одному, и один пользователь,
 * отправивший десять вопросов подряд, занял его на 143 секунды — проверочный запрос
 * другого пользователя ждал столько же. Предела частоты по умолчанию нет, поэтому
 * защищает сам обработчик: пока предыдущий ответ не закончен, следующий вопрос
 * того же пользователя получает отказ, а не место в очереди.
 */
final class ChatAllowsOneActiveAnswerPerUserTest extends TestCase
{
    use RefreshDatabase;

    private function fakeAgent(): void
    {
        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturnUsing(function (): Generator {
                yield "event: token\ndata: ".json_encode(['token' => 'Остаток: 12 шт.'], JSON_UNESCAPED_UNICODE)."\n\n";
                yield "event: done\ndata: ".json_encode(['execution_time_ms' => 12, 'source' => 'llm'], JSON_UNESCAPED_UNICODE)."\n\n";
            });
    }

    public function test_the_same_user_id_in_two_databases_can_answer_concurrently(): void
    {
        $original = [$_ENV, $_SERVER];
        try {
            $_SERVER['DB_URL'] = $_ENV['DB_URL'] = '';
            $_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = 'first_chat_test';
            $first = require config_path('cache.php');
            $_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = 'second_chat_test';
            $second = require config_path('cache.php');
        } finally {
            [$_ENV, $_SERVER] = $original;
        }
        $this->assertNotSame($first['prefix'], $second['prefix']);
        $key = 'chat-stream:user:test-'.uniqid();
        $firstStore = Cache::build($first['stores']['file']);
        $secondStore = Cache::build($second['stores']['file']);
        $firstLock = $firstStore->lock($key, 30);
        $secondLock = $secondStore->lock($key, 30);
        try {
            $this->assertTrue($firstLock->get());
            $this->assertFalse($firstStore->lock($key, 30)->get());
            $this->assertTrue($secondLock->get());
        } finally {
            $firstLock->release();
            $secondLock->release();
        }
    }

    public function test_a_second_question_is_refused_while_the_first_is_still_answering(): void
    {
        $user = User::factory()->create();
        $this->fakeAgent();

        $held = Cache::lock('chat-stream:user:'.$user->id, 60);
        $this->assertTrue($held->get());

        $response = $this->actingAs($user)->postJson('/chat/stream', ['query' => 'Остатки?']);

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
        // JSON с полем error: страница чата читает из тела именно его.
        $response->assertJson(['code' => 'chat_busy']);
        $this->assertStringContainsString('Предыдущий вопрос ещё обрабатывается', (string) $response->json('error'));
        $this->assertDatabaseCount('chat_jobs', 0);
        $this->assertDatabaseCount('conversations', 0);

        $held->release();
    }

    public function test_another_user_is_not_blocked_by_someone_elses_answer(): void
    {
        $busy = User::factory()->create();
        $other = User::factory()->create();
        $this->fakeAgent();

        $held = Cache::lock('chat-stream:user:'.$busy->id, 60);
        $this->assertTrue($held->get());

        $this->actingAs($other)->postJson('/chat/stream', ['query' => 'Остатки?'])->assertOk();

        $held->release();
    }

    public function test_the_lock_is_released_when_the_answer_is_finished(): void
    {
        $user = User::factory()->create();
        $this->fakeAgent();

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'Остатки?'])->streamedContent();

        $again = Cache::lock('chat-stream:user:'.$user->id, 60);
        $this->assertTrue($again->get(), 'Замок остался после окончания ответа: следующий вопрос будет отвергнут.');
        $again->release();

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'А по складам?'])->streamedContent();
        $this->assertSame(2, ChatJob::query()->where('status', 'completed')->count());
    }

    public function test_the_lock_is_released_when_the_agent_fails(): void
    {
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturnUsing(function (): Generator {
                throw new \RuntimeException('сбой агента');
                yield '';
            });

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'Остатки?'])->streamedContent();

        $again = Cache::lock('chat-stream:user:'.$user->id, 60);
        $this->assertTrue($again->get(), 'После сбоя замок остался: пользователь заперт до конца срока.');
        $again->release();
        $this->assertSame('failed', ChatJob::query()->sole()->status);
    }
}
