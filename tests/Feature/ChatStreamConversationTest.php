<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\AgentService;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatStreamConversationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Fake the agent, capturing the options it was handed so the test can
     * assert on the conversation context that was replayed to the model.
     *
     * @param  array<string, mixed>  $captured
     */
    private function fakeAgent(string $answer, array &$captured = []): void
    {
        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturnUsing(function (string $query, ?User $user, array $options) use ($answer, &$captured): Generator {
                $captured = $options;

                yield "event: token\ndata: ".json_encode(['token' => $answer], JSON_UNESCAPED_UNICODE)."\n\n";
                yield "event: done\ndata: ".json_encode(['execution_time_ms' => 12, 'source' => 'llm'], JSON_UNESCAPED_UNICODE)."\n\n";
            });
    }

    public function test_streaming_creates_a_conversation_titled_after_the_first_question(): void
    {
        $user = User::factory()->create();
        $this->fakeAgent('Остаток: 12 шт.');

        $response = $this->actingAs($user)
            ->postJson('/chat/stream', ['query' => 'Какие остатки по складу?']);

        $response->assertOk();
        $content = $response->streamedContent();

        $conversation = Conversation::query()->sole();
        $this->assertSame('Какие остатки по складу?', $conversation->title);
        $this->assertSame($user->id, $conversation->user_id);

        // The client needs the id before generation finishes so it can bind.
        $this->assertStringContainsString('event: conversation', $content);
        $this->assertStringContainsString('"conversation_id":'.$conversation->id, $content);
    }

    public function test_the_next_turn_uses_the_ranking_from_the_saved_reply(): void
    {
        $ranking = ['scope' => 'scope-hash', 'arguments' => ['dimensions' => ['category'], 'order_by' => 'margin']];
        $received = [];
        $this->mock(AgentService::class)->shouldReceive('streamQuery')->twice()
            ->andReturnUsing(function (string $query, ?User $user, array $options) use ($ranking, &$received): Generator {
                $received[] = $options['previous_ranking'] ?? null;
                yield "event: token\ndata: ".json_encode(['token' => 'Готово'])."\n\n";
                yield "event: done\ndata: ".json_encode(['source' => 'llm', 'ranking' => $ranking])."\n\n";
            });
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'Рейтинг категорий'])->assertOk()->streamedContent();
        $thread = Conversation::query()->sole();
        $this->postJson('/chat/stream', [
            'query' => 'А у лидера?', 'conversation_id' => $thread->id,
            'options' => ['previous_ranking' => ['scope' => 'from-client']],
        ])->assertOk()->streamedContent();
        $this->assertSame([null, $ranking], $received);
    }

    /**
     * Варианты уточняющего вопроса приходят в событии done и должны пережить перезагрузку страницы:
     * историю страница читает из сохранённого сообщения, а не из потока.
     */
    public function test_clarification_options_are_stored_with_the_message_and_returned_with_the_thread(): void
    {
        $user = User::factory()->create();
        $options = ['Выручка за прошлый месяц', 'Топ 10 товаров по выручке за прошлый месяц'];

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturnUsing(function () use ($options): Generator {
                yield "event: token\ndata: ".json_encode(['token' => 'Не совсем понял вопрос. Что показать?'], JSON_UNESCAPED_UNICODE)."\n\n";
                yield "event: done\ndata: ".json_encode([
                    'source' => 'clarification',
                    'suggestions' => [],
                    'clarification' => ['question' => 'Не совсем понял вопрос. Что показать?', 'options' => $options],
                ], JSON_UNESCAPED_UNICODE)."\n\n";
            });

        $this->actingAs($user)->postJson('/chat/stream', ['query' => 'помоги с отчётом'])->streamedContent();

        $conversation = Conversation::query()->sole();

        $this->actingAs($user)
            ->getJson("/chat/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('messages.1.role', 'assistant')
            ->assertJsonPath('messages.1.meta.clarification.options', $options);
    }

    public function test_streaming_persists_both_sides_of_the_exchange(): void
    {
        $user = User::factory()->create();
        $this->fakeAgent('Остаток: 12 шт.');

        $this->actingAs($user)
            ->postJson('/chat/stream', ['query' => 'Остатки?'])
            ->streamedContent();

        $conversation = Conversation::query()->sole();
        $messages = $conversation->messages()->get();

        $this->assertCount(2, $messages);
        $this->assertSame('user', $messages[0]->role);
        $this->assertSame('Остатки?', $messages[0]->content);
        $this->assertSame('assistant', $messages[1]->role);
        $this->assertSame('Остаток: 12 шт.', $messages[1]->content);
        $this->assertNotNull($conversation->fresh()->last_message_at);
    }

    public function test_a_follow_up_reuses_the_thread_and_replays_prior_turns(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->for($user)->create();
        foreach ([['user', 'Остатки?'], ['assistant', 'Остаток: 12 шт.']] as [$role, $content]) {
            ChatMessage::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'role' => $role,
                'content' => $content,
            ]);
        }

        $captured = [];
        $this->fakeAgent('По второму складу: 5 шт.', $captured);

        $this->actingAs($user)
            ->postJson('/chat/stream', [
                'query' => 'А по второму складу?',
                'conversation_id' => $conversation->id,
            ])
            ->streamedContent();

        // No new thread, and the model saw what was already said.
        $this->assertDatabaseCount('conversations', 1);
        $this->assertSame([
            ['role' => 'user', 'content' => 'Остатки?'],
            ['role' => 'assistant', 'content' => 'Остаток: 12 шт.'],
        ], $captured['history']);

        $this->assertCount(4, $conversation->messages()->get());
    }

    public function test_the_incoming_question_is_not_replayed_to_itself(): void
    {
        $user = User::factory()->create();
        $captured = [];
        $this->fakeAgent('Здравствуйте!', $captured);

        $this->actingAs($user)
            ->postJson('/chat/stream', ['query' => 'Привет'])
            ->streamedContent();

        $this->assertSame([], $captured['history']);
    }

    public function test_a_foreign_conversation_id_starts_a_new_thread_instead_of_writing_into_it(): void
    {
        $user = User::factory()->create();
        $foreign = Conversation::factory()->create();
        $this->fakeAgent('Ответ');

        $this->actingAs($user)
            ->postJson('/chat/stream', [
                'query' => 'Остатки?',
                'conversation_id' => $foreign->id,
            ])
            ->streamedContent();

        $this->assertCount(0, $foreign->messages()->get());
        $this->assertDatabaseCount('conversations', 2);
        $this->assertSame($user->id, Conversation::query()->whereKeyNot($foreign->id)->sole()->user_id);
    }

    public function test_a_rejected_answer_is_not_stored_as_context(): void
    {
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andThrow(new \RuntimeException('LLM exploded'));

        $this->actingAs($user)
            ->postJson('/chat/stream', ['query' => 'Остатки?'])
            ->streamedContent();

        // The question is kept so the thread shows what was asked, but no
        // assistant turn exists to poison a later follow-up.
        $messages = Conversation::query()->sole()->messages()->get();
        $this->assertCount(1, $messages);
        $this->assertSame('user', $messages[0]->role);
    }

    /**
     * «В дашборд» живёт на запросе ответа. Раньше кадр целиком не уходил клиенту, и кнопка появлялась только после
     * перезагрузки страницы: историю она читает из сохранённого сообщения. Теперь поток отдаёт вопрос и сводный запрос,
     * а сохраняется по-прежнему целый кадр — по нему идут уточнения.
     */
    public function test_the_stream_gives_the_page_the_pivot_query_for_the_dashboard_button_and_stores_the_whole_frame(): void
    {
        $user = User::factory()->create();
        $frame = [
            'version' => 1,
            'question' => 'выручка за ноябрь',
            'parsed' => ['tool' => 'run_pivot_query', 'scopeHash' => 'внутреннее'],
            'plan' => ['tool' => 'run_pivot_query', 'arguments' => ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_month'], 'stage' => 'Считаю', 'rationale' => 'служебное', 'period_is_deliberate' => false],
            'result_digest' => ['служебное' => 1],
        ];

        $this->mock(AgentService::class)->shouldReceive('streamQuery')->andReturnUsing(function () use ($frame): Generator {
            yield "event: token\ndata: ".json_encode(['token' => 'Готово'])."\n\n";
            yield "event: done\ndata: ".json_encode(['source' => 'llm', 'frame' => $frame], JSON_UNESCAPED_UNICODE)."\n\n";
        });

        $content = $this->actingAs($user)->postJson('/chat/stream', ['query' => 'выручка за ноябрь'])->streamedContent();

        preg_match('/event: done\r?\ndata: (.+?)\r?\n/', $content, $matches);
        $done = json_decode($matches[1], true);

        $this->assertSame(
            ['question' => 'выручка за ноябрь', 'plan' => ['tool' => 'run_pivot_query', 'arguments' => $frame['plan']['arguments']]],
            $done['frame'],
            'Странице — вопрос и запрос, без служебного.',
        );
        $this->assertArrayNotHasKey('parsed', $done['frame']);
        $this->assertArrayNotHasKey('result_digest', $done['frame']);

        $stored = ChatMessage::query()->where('role', 'assistant')->sole();
        $this->assertSame($frame, $stored->meta['frame'], 'В сообщение пишется целый кадр: по нему идут уточнения.');
    }

    public function test_an_answer_that_is_not_a_pivot_query_sends_no_frame_to_the_page(): void
    {
        $user = User::factory()->create();
        $frame = ['version' => 1, 'question' => 'чек 5', 'parsed' => ['tool' => 'show_receipt'], 'plan' => ['tool' => 'show_receipt', 'arguments' => ['order' => 'closest']]];

        $this->mock(AgentService::class)->shouldReceive('streamQuery')->andReturnUsing(function () use ($frame): Generator {
            yield "event: token\ndata: ".json_encode(['token' => 'Готово'])."\n\n";
            yield "event: done\ndata: ".json_encode(['source' => 'llm', 'frame' => $frame], JSON_UNESCAPED_UNICODE)."\n\n";
        });

        $content = $this->actingAs($user)->postJson('/chat/stream', ['query' => 'чек 5'])->streamedContent();

        preg_match('/event: done\r?\ndata: (.+?)\r?\n/', $content, $matches);
        $this->assertArrayNotHasKey('frame', json_decode($matches[1], true), 'Дашборд такой запрос не повторит — кнопки нет, кадр не нужен.');
        $this->assertSame($frame, ChatMessage::query()->where('role', 'assistant')->sole()->meta['frame']);
    }
}
