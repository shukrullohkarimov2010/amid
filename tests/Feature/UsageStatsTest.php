<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\QueryLog;
use App\Models\User;
use App\Services\Analytics\UsageStats;
use App\Services\Chat\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Страницы «Рабочее место» и «Аналитика» видят историю обычного чата, а не только API-журнал.
 *
 * Обычный чат сохраняет ответы в `chat_messages`, журнал `query_logs` пишет только API-вызов. Страницы читали один журнал,
 * и при 95 сообщениях в чате показывали нули.
 */
class UsageStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-17 14:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function chat(User $user, Conversation $conversation, string $question, string $at, array $meta): void
    {
        Carbon::setTestNow(Carbon::parse($at));
        $service = app(ConversationService::class);
        $service->append($conversation, $user, 'user', $question);
        Carbon::setTestNow(Carbon::parse($at)->addSeconds(5));
        $service->append($conversation, $user, 'assistant', 'Ответ', $meta);
        Carbon::setTestNow('2026-12-17 14:00:00');
    }

    public function test_answers_saved_by_the_chat_are_counted_with_their_source_and_time(): void
    {
        $user = User::factory()->create(['name' => 'Фарид']);
        $conversation = Conversation::factory()->create(['user_id' => $user->id]);

        $this->chat($user, $conversation, 'Продажи за ноябрь', '2026-12-17 09:00:00', ['source' => 'llm', 'execution_time_ms' => 9000, 'status' => 'ok']);
        $this->chat($user, $conversation, 'А за октябрь?', '2026-12-16 10:00:00', ['source' => 'cache', 'execution_time_ms' => 1200]);
        $this->chat($user, $conversation, 'Старый вопрос', '2026-11-01 10:00:00', ['source' => 'llm', 'execution_time_ms' => 500]);

        $answers = (new UsageStats)->answersSince(Carbon::parse('2026-12-11'));

        $this->assertCount(2, $answers);
        $this->assertEqualsCanonicalizing(['llm', 'cache'], $answers->pluck('source')->all());
        $this->assertEqualsCanonicalizing([9000, 1200], $answers->pluck('ms')->all());
    }

    public function test_the_chat_journal_and_the_api_journal_are_added_not_mixed(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->create(['user_id' => $user->id]);
        $this->chat($user, $conversation, 'Вопрос из чата', '2026-12-17 09:00:00', ['source' => 'llm', 'execution_time_ms' => 3000]);

        $log = new QueryLog(['user_id' => $user->id, 'query' => 'Вопрос из API', 'response' => 'ответ', 'source' => 'cache', 'execution_time_ms' => 800]);
        $log->created_at = Carbon::parse('2026-12-17 10:00:00');
        $log->save();

        $stats = new UsageStats;

        $this->assertCount(2, $stats->answersSince(Carbon::parse('2026-12-11')));
        $this->assertSame(['Вопрос из API', 'Вопрос из чата'], $stats->recent(5)->pluck('query')->all());
    }

    public function test_a_chat_answer_is_shown_with_the_question_that_came_before_it_and_its_author(): void
    {
        $author = User::factory()->create(['name' => 'Алина Сафина']);
        $conversation = Conversation::factory()->create(['user_id' => $author->id]);
        $this->chat($author, $conversation, 'Первый вопрос', '2026-12-17 08:00:00', ['source' => 'llm', 'execution_time_ms' => 2000]);
        $this->chat($author, $conversation, 'Второй вопрос', '2026-12-17 09:00:00', ['source' => 'clarification', 'execution_time_ms' => 100]);

        $recent = (new UsageStats)->recent(5);

        $this->assertSame(['Второй вопрос', 'Первый вопрос'], $recent->pluck('query')->all());
        $this->assertSame('Алина Сафина', $recent->first()->user?->name);
        $this->assertSame('clarification', $recent->first()->source);
        $this->assertSame(100, $recent->first()->execution_time_ms);
    }

    public function test_an_answer_without_metadata_is_counted_with_a_missing_time_not_a_made_up_one(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->create(['user_id' => $user->id]);
        $this->chat($user, $conversation, 'Вопрос', '2026-12-17 09:00:00', []);

        $answer = (new UsageStats)->answersSince(Carbon::parse('2026-12-11'))->first();

        $this->assertNull($answer->ms);
        $this->assertSame('llm', $answer->source);
    }
}
