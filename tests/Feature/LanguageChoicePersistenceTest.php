<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Chat\ConversationService;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Явный выбор языка («отвечай по-английски») держится в разговоре: агент пишет его в событие done, контроллер — в
 * сообщение ассистента (`meta.language_choice`), и следующий вопрос получает его в `options.language`.
 */
class LanguageChoicePersistenceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $done  что агент вернёт в событии done на каждый вопрос, по порядку
     * @param  list<mixed>  $received  `options.language`, с которым агента спросили, по порядку
     */
    private function fakeAgent(array $done, array &$received): void
    {
        $step = 0;

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturnUsing(function (string $query, ?User $user, array $options) use ($done, &$step, &$received): Generator {
                $received[] = $options['language'] ?? null;

                yield "event: token\ndata: ".json_encode(['token' => 'Готово'], JSON_UNESCAPED_UNICODE)."\n\n";
                yield "event: done\ndata: ".json_encode(['execution_time_ms' => 5, 'source' => 'llm'] + ($done[$step++] ?? []), JSON_UNESCAPED_UNICODE)."\n\n";
            });
    }

    public function test_the_choice_is_stored_with_the_answer_and_given_to_the_next_question(): void
    {
        $received = [];
        $this->fakeAgent([['language' => 'en', 'language_choice' => 'en'], ['language' => 'en', 'language_choice' => 'en'], []], $received);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'answer in English'])->assertOk()->streamedContent();
        $conversation = Conversation::query()->sole();

        $this->postJson('/chat/stream', ['query' => 'выручка за вчера', 'conversation_id' => $conversation->id])->assertOk()->streamedContent();
        $this->postJson('/chat/stream', ['query' => 'а за позавчера?', 'conversation_id' => $conversation->id])->assertOk()->streamedContent();

        $this->assertSame([null, 'en', 'en'], $received);
        $this->assertSame('en', ChatMessage::query()->where('role', 'assistant')->orderBy('id')->first()->meta['language_choice']);
    }

    public function test_going_back_to_the_language_of_the_question_clears_the_choice(): void
    {
        $received = [];
        $this->fakeAgent([['language_choice' => 'tg'], ['language_choice' => 'auto'], []], $received);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'ответь на таджикском'])->assertOk()->streamedContent();
        $conversation = Conversation::query()->sole();
        $this->postJson('/chat/stream', ['query' => 'отвечай на языке вопроса', 'conversation_id' => $conversation->id])->assertOk()->streamedContent();
        $this->postJson('/chat/stream', ['query' => 'выручка за вчера', 'conversation_id' => $conversation->id])->assertOk()->streamedContent();

        $this->assertSame([null, 'tg', null], $received);
        $this->assertNull(app(ConversationService::class)->lastLanguageChoice($conversation));
    }

    public function test_the_choice_belongs_to_its_conversation(): void
    {
        $received = [];
        $this->fakeAgent([['language_choice' => 'en'], []], $received);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'answer in English'])->assertOk()->streamedContent();
        $this->postJson('/chat/stream', ['query' => 'выручка за вчера'])->assertOk()->streamedContent();

        $this->assertSame([null, null], $received);
    }

    public function test_a_choice_sent_by_the_client_is_used_only_when_it_is_a_language(): void
    {
        $received = [];
        $this->fakeAgent([[], [], []], $received);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'выручка за вчера', 'options' => ['language' => 'tg']])->assertOk()->streamedContent();
        $this->postJson('/chat/stream', ['query' => 'выручка за вчера', 'options' => ['language' => 'de']])->assertOk()->streamedContent();
        $this->postJson('/chat/stream', ['query' => 'выручка за вчера', 'options' => ['language' => ['en']]])->assertOk()->streamedContent();

        $this->assertSame(['tg', null, null], $received);
    }

    public function test_a_branch_reads_the_choice_of_its_source_thread(): void
    {
        $user = User::factory()->create();
        $source = Conversation::factory()->create(['user_id' => $user->id]);
        $branch = Conversation::factory()->create(['user_id' => $user->id]);

        foreach ([$source, $branch] as $conversation) {
            ChatMessage::query()->create(['conversation_id' => $conversation->getKey(), 'user_id' => $user->id, 'role' => 'assistant', 'content' => 'Ответ', 'meta' => ['language_choice' => 'en']]);
        }

        $service = app(ConversationService::class);

        $this->assertSame('en', $service->lastLanguageChoice($source));
        $this->assertSame('en', $service->lastLanguageChoice($branch));
    }
}
