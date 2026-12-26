<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_requires_authentication(): void
    {
        $this->get('/chat/conversations')->assertRedirect('/login');
    }

    public function test_the_chat_page_renders_for_an_authenticated_user(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/chat')
            ->assertOk()
            ->assertSee('id="history-list"', false)
            ->assertSee('const STREAM_CONNECT_TIMEOUT_MS = 150000;', false);
    }

    public function test_index_lists_only_own_conversations_newest_first(): void
    {
        $user = User::factory()->create();
        $stale = Conversation::factory()->for($user)->create([
            'title' => 'Старый чат',
            'last_message_at' => now()->subDays(3),
        ]);
        $fresh = Conversation::factory()->for($user)->create([
            'title' => 'Свежий чат',
            'last_message_at' => now(),
        ]);
        Conversation::factory()->create(['title' => 'Чужой чат']);

        $response = $this->actingAs($user)->get('/chat/conversations');

        $response->assertOk();
        $conversations = $response->json('conversations');

        $this->assertCount(2, $conversations);
        $this->assertSame($fresh->id, $conversations[0]['id']);
        $this->assertSame($stale->id, $conversations[1]['id']);
        $this->assertSame('Свежий чат', $conversations[0]['title']);
    }

    public function test_show_returns_the_full_thread_in_order(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->for($user)->create();

        foreach ([['user', 'Первый вопрос'], ['assistant', 'Первый ответ'], ['user', 'Второй вопрос']] as [$role, $content]) {
            ChatMessage::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'role' => $role,
                'content' => $content,
            ]);
        }

        $response = $this->actingAs($user)->get("/chat/conversations/{$conversation->id}");

        $response->assertOk();
        $this->assertSame($conversation->id, $response->json('conversation.id'));
        $this->assertSame(
            ['Первый вопрос', 'Первый ответ', 'Второй вопрос'],
            array_column($response->json('messages'), 'content')
        );
    }

    public function test_show_returns_404_for_a_conversation_owned_by_somebody_else(): void
    {
        $foreign = Conversation::factory()->create();

        $this->actingAs(User::factory()->create())
            ->get("/chat/conversations/{$foreign->id}")
            ->assertNotFound();
    }

    public function test_a_conversation_can_be_renamed(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->for($user)->create(['title' => 'Новый чат']);

        $this->actingAs($user)
            ->patchJson("/chat/conversations/{$conversation->id}", ['title' => '  Отчёт по остаткам  '])
            ->assertOk()
            ->assertJsonPath('conversation.title', 'Отчёт по остаткам');

        $this->assertSame('Отчёт по остаткам', $conversation->fresh()->title);
    }

    public function test_a_foreign_conversation_cannot_be_renamed(): void
    {
        $foreign = Conversation::factory()->create(['title' => 'Чужой']);

        $this->actingAs(User::factory()->create())
            ->patchJson("/chat/conversations/{$foreign->id}", ['title' => 'Взломано'])
            ->assertNotFound();

        $this->assertSame('Чужой', $foreign->fresh()->title);
    }

    public function test_deleting_a_conversation_removes_its_messages(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->for($user)->create();
        ChatMessage::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'role' => 'user',
            'content' => 'Привет',
        ]);

        $this->actingAs($user)
            ->deleteJson("/chat/conversations/{$conversation->id}")
            ->assertOk();

        $this->assertDatabaseMissing('conversations', ['id' => $conversation->id]);
        $this->assertDatabaseMissing('chat_messages', ['conversation_id' => $conversation->id]);
    }

    public function test_a_foreign_conversation_cannot_be_deleted(): void
    {
        $foreign = Conversation::factory()->create();

        $this->actingAs(User::factory()->create())
            ->deleteJson("/chat/conversations/{$foreign->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('conversations', ['id' => $foreign->id]);
    }

    public function test_clearing_history_only_removes_the_callers_conversations(): void
    {
        $user = User::factory()->create();
        Conversation::factory()->count(2)->for($user)->create();
        $foreign = Conversation::factory()->create();

        $this->actingAs($user)
            ->deleteJson('/chat/conversations')
            ->assertOk()
            ->assertJsonPath('deleted', 2);

        $this->assertDatabaseCount('conversations', 1);
        $this->assertDatabaseHas('conversations', ['id' => $foreign->id]);
    }
}
