<?php

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * «Ответвить в новом чате»: новый диалог с копией переписки до выбранного ответа включительно.
 */

/**
 * Диалог с чередующимися репликами user/assistant; возвращает сообщения по порядку.
 *
 * @return array<int, ChatMessage>
 */
function branchSeedThread(Conversation $conversation, int $pairs = 3): array
{
    $messages = [];

    foreach (range(1, $pairs) as $index) {
        $messages[] = ChatMessage::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->user_id,
            'role' => 'user',
            'content' => "Вопрос {$index}",
            'ip_address' => '10.0.0.1',
            'user_agent' => 'SourceAgent/1.0',
        ]);
        $messages[] = ChatMessage::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->user_id,
            'role' => 'assistant',
            'content' => "Ответ {$index}",
            'meta' => ['chart' => ['type' => 'bar', 'index' => $index], 'widgets' => []],
        ]);
    }

    return $messages;
}

test('a branch copies messages up to the chosen reply and not the later ones', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $messages = branchSeedThread($conversation);

    $response = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[3]->id]);

    $response->assertCreated()->assertJsonPath('copied', 4);

    $branchId = $response->json('conversation.id');
    $copies = ChatMessage::query()->where('conversation_id', $branchId)->orderBy('id')->get();

    expect($copies->pluck('content')->all())->toBe(['Вопрос 1', 'Ответ 1', 'Вопрос 2', 'Ответ 2']);
});

test('copies keep order, role, content and meta, and do not carry ip or user agent', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $messages = branchSeedThread($conversation, 2);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[3]->id])
        ->assertCreated()
        ->json('conversation.id');

    $copies = ChatMessage::query()->where('conversation_id', $branchId)->orderBy('id')->get();

    expect($copies)->toHaveCount(4);

    foreach ($copies as $position => $copy) {
        $original = $messages[$position];

        expect($copy->role)->toBe($original->role)
            ->and($copy->content)->toBe($original->content)
            // К копии добавляется только служебная метка ветки; всё прежнее meta сохраняется как было.
            ->and(Arr::except($copy->meta ?? [], ['branch_copy', 'branch_source']))->toBe($original->meta ?? [])
            ->and($copy->meta['branch_copy'] ?? null)->toBeTrue()
            ->and($copy->user_id)->toBe($user->id)
            ->and($copy->ip_address)->toBeNull()
            ->and($copy->user_agent)->toBeNull()
            ->and($copy->created_at?->toIso8601String())->toBe($original->created_at?->toIso8601String());
    }
});

test('the response has the agreed shape', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create(['title' => 'Продажи']);
    $messages = branchSeedThread($conversation, 1);

    $response = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[1]->id]);

    $response->assertCreated()
        ->assertJsonStructure(['conversation' => ['id', 'title', 'updated_at'], 'copied'])
        ->assertJsonPath('conversation.title', 'Ветка · Продажи')
        ->assertJsonPath('copied', 2);

    expect($response->headers->get('Content-Length'))->not->toBeNull();
});

test('the title gets the branch prefix once', function () {
    $user = User::factory()->create();
    $plain = Conversation::factory()->for($user)->create(['title' => 'Выручка за месяц']);
    $prefixed = Conversation::factory()->for($user)->create(['title' => 'Ветка · Выручка за месяц']);
    $plainMessages = branchSeedThread($plain, 1);
    $prefixedMessages = branchSeedThread($prefixed, 1);

    $this->actingAs($user)
        ->postJson("/chat/conversations/{$plain->id}/branch", ['message_id' => $plainMessages[1]->id])
        ->assertJsonPath('conversation.title', 'Ветка · Выручка за месяц');

    $this->actingAs($user)
        ->postJson("/chat/conversations/{$prefixed->id}/branch", ['message_id' => $prefixedMessages[1]->id])
        ->assertJsonPath('conversation.title', 'Ветка · Выручка за месяц');
});

test('a very long title is cut to 255 characters', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create(['title' => str_repeat('Д', 255)]);
    $messages = branchSeedThread($conversation, 1);

    $title = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[1]->id])
        ->assertCreated()
        ->json('conversation.title');

    expect(mb_strlen($title))->toBeLessThanOrEqual(255)
        ->and($title)->toStartWith('Ветка · ')
        ->and($title)->toEndWith('...');
});

test('the source conversation stays untouched', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create([
        'title' => 'Исходный',
        'last_message_at' => now()->subDay(),
    ]);
    $messages = branchSeedThread($conversation);
    $before = $conversation->fresh();

    $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[1]->id])
        ->assertCreated();

    $after = $conversation->fresh();

    expect($after->title)->toBe('Исходный')
        ->and($after->last_message_at?->toIso8601String())->toBe($before->last_message_at?->toIso8601String())
        ->and($after->messages()->count())->toBe(6)
        ->and($after->messages()->pluck('id')->all())->toBe(array_map(fn (ChatMessage $m): int => $m->id, $messages));
});

test('the branch belongs to the same user and goes first in the history', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create(['last_message_at' => now()->subDay()]);
    Conversation::factory()->for($user)->create(['title' => 'Другой', 'last_message_at' => now()->subHour()]);
    $messages = branchSeedThread($conversation, 1);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[1]->id])
        ->assertCreated()
        ->json('conversation.id');

    expect(Conversation::query()->findOrFail($branchId)->user_id)->toBe($user->id);

    $list = $this->actingAs($user)->getJson('/chat/conversations')->assertOk()->json('conversations');

    expect($list[0]['id'])->toBe($branchId);
});

test('a foreign conversation gives 404 and nothing is created', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $conversation = Conversation::factory()->for($owner)->create();
    $messages = branchSeedThread($conversation, 1);

    $this->actingAs($intruder)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[1]->id])
        ->assertNotFound();

    $this->actingAs($intruder)
        ->postJson('/chat/conversations/999999/branch', ['message_id' => $messages[1]->id])
        ->assertNotFound();

    expect(Conversation::query()->count())->toBe(1)
        ->and(ChatMessage::query()->count())->toBe(2);
});

test('a message from another conversation is rejected', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $other = Conversation::factory()->for($user)->create();
    branchSeedThread($conversation, 1);
    $otherMessages = branchSeedThread($other, 1);

    $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $otherMessages[1]->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('message_id');

    expect(Conversation::query()->count())->toBe(2);
});

test('a user message cannot be a branch point', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $messages = branchSeedThread($conversation, 1);

    $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[0]->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('message_id');

    expect(Conversation::query()->count())->toBe(1);
});

test('a missing, non-integer or unknown message_id is rejected', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    branchSeedThread($conversation, 1);

    foreach ([[], ['message_id' => 'abc'], ['message_id' => null], ['message_id' => 999999], ['message_id' => [1]]] as $payload) {
        $this->actingAs($user)
            ->postJson("/chat/conversations/{$conversation->id}/branch", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message_id');
    }

    expect(Conversation::query()->count())->toBe(1);
});

test('a guest cannot branch', function () {
    $conversation = Conversation::factory()->create();
    $messages = branchSeedThread($conversation, 1);

    $this->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[1]->id])
        ->assertUnauthorized();

    expect(Conversation::query()->count())->toBe(1);
});

test('copies are new rows, so changing a copy does not touch the original', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $messages = branchSeedThread($conversation, 1);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[1]->id])
        ->json('conversation.id');

    $copy = ChatMessage::query()->where('conversation_id', $branchId)->where('role', 'assistant')->firstOrFail();

    expect($copy->id)->not->toBe($messages[1]->id);

    $copy->update(['meta' => ['chart' => null]]);

    expect($messages[1]->fresh()->meta)->toBe(['chart' => ['type' => 'bar', 'index' => 1], 'widgets' => []]);
});

test('a branch can be branched again', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create(['title' => 'Корень']);
    $messages = branchSeedThread($conversation, 3);

    $first = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => $messages[3]->id])
        ->assertCreated()
        ->json('conversation.id');

    $firstMessages = ChatMessage::query()->where('conversation_id', $first)->orderBy('id')->get();

    $second = $this->actingAs($user)
        ->postJson("/chat/conversations/{$first}/branch", ['message_id' => $firstMessages[1]->id])
        ->assertCreated()
        ->assertJsonPath('conversation.title', 'Ветка · Корень')
        ->assertJsonPath('copied', 2)
        ->json('conversation.id');

    expect($second)->not->toBe($first)
        ->and(ChatMessage::query()->where('conversation_id', $second)->pluck('content')->all())->toBe(['Вопрос 1', 'Ответ 1'])
        ->and(ChatMessage::query()->where('conversation_id', $first)->count())->toBe(4);
});

test('a long thread is copied in chunks in the same order', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $messages = branchSeedThread($conversation, 260);

    $response = $this->actingAs($user)
        ->postJson("/chat/conversations/{$conversation->id}/branch", ['message_id' => end($messages)->id])
        ->assertCreated()
        ->assertJsonPath('copied', 520);

    $copies = ChatMessage::query()->where('conversation_id', $response->json('conversation.id'))->orderBy('id')->pluck('content')->all();

    expect($copies)->toBe(array_map(fn (ChatMessage $m): string => $m->content, $messages));
});
