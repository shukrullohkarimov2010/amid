<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * В историю диалога попадает тот текст, который увидел пользователь.
 *
 * Ответ на вопрос не о данных уходит на экран по токенам, а потом агент может
 * заменить его целиком событием replace — проверенным, отформатированным,
 * со сноской об источнике. Контроллер копил только токены и сохранял то, что
 * было ДО замены: при обновлении страницы в переписке стоял другой текст —
 * без разрядов в числах и без сноски, а в худшем случае тот, который проверка
 * как раз заменила.
 */
class StreamStoresWhatWasShownTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $events
     */
    private function agentThatStreams(array $events): void
    {
        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturnUsing(static function () use ($events): \Generator {
                foreach ($events as $event) {
                    yield $event;
                }
            });
    }

    public function test_a_replaced_answer_is_stored_in_its_final_form(): void
    {
        $user = User::factory()->create();

        $this->agentThatStreams([
            "event: start\ndata: {\"query\":\"q\"}\n\n",
            "event: token\ndata: {\"token\":\"Ответ до проверки\"}\n\n",
            "event: replace\ndata: {\"replace\":\"Ответ после проверки\"}\n\n",
            "event: done\ndata: {\"tool_calls\":[],\"widgets\":[],\"chart\":null,\"suggestions\":[]}\n\n",
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/chat/stream', ['query' => 'вопрос'])
            ->assertOk()
            ->streamedContent();

        $this->assertSame(
            'Ответ после проверки',
            ChatMessage::query()->where('role', 'assistant')->latest('id')->value('content'),
        );
    }

    public function test_an_answer_without_replacement_is_stored_as_streamed(): void
    {
        $user = User::factory()->create();

        $this->agentThatStreams([
            "event: token\ndata: {\"token\":\"Часть 1. \"}\n\n",
            "event: token\ndata: {\"token\":\"Часть 2.\"}\n\n",
            "event: done\ndata: {\"tool_calls\":[],\"widgets\":[],\"chart\":null,\"suggestions\":[]}\n\n",
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/chat/stream', ['query' => 'вопрос'])
            ->streamedContent();

        $this->assertSame(
            'Часть 1. Часть 2.',
            ChatMessage::query()->where('role', 'assistant')->latest('id')->value('content'),
        );
    }
}
