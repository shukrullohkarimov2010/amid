<?php

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;

/**
 * «Очистить диалог»: сообщения удаляются, сам диалог и его название остаются.
 */
function addMessages(Conversation $conversation, int $count = 2): void
{
    foreach (range(1, $count) as $index) {
        ChatMessage::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->user_id,
            'role' => $index % 2 === 1 ? 'user' : 'assistant',
            'content' => "Сообщение {$index}",
        ]);
    }
}

test('the owner clears a conversation and the conversation stays with its title', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create(['title' => 'Продажи за неделю']);
    addMessages($conversation, 4);

    $this->actingAs($user)
        ->deleteJson("/chat/conversations/{$conversation->id}/messages")
        ->assertOk()
        ->assertJson(['cleared' => 4]);

    $this->assertDatabaseMissing('chat_messages', ['conversation_id' => $conversation->id]);
    $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'title' => 'Продажи за неделю']);

    $this->actingAs($user)
        ->getJson("/chat/conversations/{$conversation->id}")
        ->assertOk()
        ->assertJsonPath('conversation.title', 'Продажи за неделю')
        ->assertJsonCount(0, 'messages');
});

test('clearing an empty conversation is not an error', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->deleteJson("/chat/conversations/{$conversation->id}/messages")
        ->assertOk()
        ->assertJson(['cleared' => 0]);

    $this->assertDatabaseHas('conversations', ['id' => $conversation->id]);
});

test('a foreign conversation cannot be cleared and its messages survive', function () {
    $foreign = Conversation::factory()->create();
    addMessages($foreign, 3);

    $this->actingAs(User::factory()->create())
        ->deleteJson("/chat/conversations/{$foreign->id}/messages")
        ->assertNotFound();

    expect(ChatMessage::query()->where('conversation_id', $foreign->id)->count())->toBe(3);
    $this->assertDatabaseHas('conversations', ['id' => $foreign->id]);
});

test('a guest is sent to the login page', function () {
    $conversation = Conversation::factory()->create();
    addMessages($conversation);

    $this->delete("/chat/conversations/{$conversation->id}/messages")
        ->assertRedirect('/login');

    $this->deleteJson("/chat/conversations/{$conversation->id}/messages")
        ->assertUnauthorized();

    expect(ChatMessage::query()->where('conversation_id', $conversation->id)->count())->toBe(2);
});

test('an unknown conversation id answers 404', function () {
    $this->actingAs(User::factory()->create())
        ->deleteJson('/chat/conversations/999999/messages')
        ->assertNotFound();
});

test('other conversations of the same user are not touched', function () {
    $user = User::factory()->create();
    $target = Conversation::factory()->for($user)->create();
    $other = Conversation::factory()->for($user)->create(['title' => 'Соседний']);
    addMessages($target, 2);
    addMessages($other, 3);

    $this->actingAs($user)
        ->deleteJson("/chat/conversations/{$target->id}/messages")
        ->assertOk();

    expect(ChatMessage::query()->where('conversation_id', $target->id)->count())->toBe(0)
        ->and(ChatMessage::query()->where('conversation_id', $other->id)->count())->toBe(3);
    $this->assertDatabaseHas('conversations', ['id' => $other->id, 'title' => 'Соседний']);
});
