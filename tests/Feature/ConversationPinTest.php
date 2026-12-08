<?php

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * «Закрепить чат»: закрепление хранится на сервере в conversations.pinned_at.
 */
beforeEach(function () {
    Conversation::forgetPinningSupport();
});

afterEach(function () {
    Conversation::forgetPinningSupport();
});

test('a conversation can be pinned and unpinned', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertOk()
        ->assertJsonPath('conversation.id', $conversation->id)
        ->assertJsonPath('conversation.title', $conversation->title)
        ->assertJsonStructure(['conversation' => ['id', 'title', 'pinned_at']]);

    expect($conversation->fresh()->pinned_at)->not->toBeNull();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => false])
        ->assertOk()
        ->assertJsonPath('conversation.pinned_at', null);

    expect($conversation->fresh()->pinned_at)->toBeNull();
});

test('the pin response carries an ISO8601 pinned_at and a content length', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    $response = $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertOk();

    expect($response->json('conversation.pinned_at'))->toBe($conversation->fresh()->pinned_at->toIso8601String())
        ->and($response->headers->get('Content-Length'))->toBe((string) strlen($response->getContent()));
});

test('the pinned flag accepts 1 and 0', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    $this->actingAs($user)->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => 1])->assertOk();
    expect($conversation->fresh()->pinned_at)->not->toBeNull();

    $this->actingAs($user)->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => 0])->assertOk();
    expect($conversation->fresh()->pinned_at)->toBeNull();
});

test('the index returns pinned_at as null or an ISO8601 string', function () {
    $user = User::factory()->create();
    $plain = Conversation::factory()->for($user)->create(['last_message_at' => now()->subHour()]);
    $pinned = Conversation::factory()->for($user)->pinned()->create(['last_message_at' => now()->subDay()]);

    $rows = collect($this->actingAs($user)->getJson('/chat/conversations')->assertOk()->json('conversations'))
        ->keyBy('id');

    expect($rows[$plain->id])->toHaveKeys(['id', 'title', 'updated_at', 'pinned_at'])
        ->and($rows[$plain->id]['pinned_at'])->toBeNull()
        ->and($rows[$pinned->id]['pinned_at'])->toBe($pinned->fresh()->pinned_at->toIso8601String());
});

test('the index order is unchanged by pinning', function () {
    $user = User::factory()->create();
    $newer = Conversation::factory()->for($user)->create(['last_message_at' => now()]);
    $older = Conversation::factory()->for($user)->pinned()->create(['last_message_at' => now()->subDay()]);

    $ids = collect($this->actingAs($user)->getJson('/chat/conversations')->json('conversations'))->pluck('id')->all();

    expect($ids)->toBe([$newer->id, $older->id]);
});

test('pinning an already pinned conversation refreshes its pinned_at', function () {
    $user = User::factory()->create();
    $first = Conversation::factory()->for($user)->create(['pinned_at' => now()->subHours(2)]);
    $second = Conversation::factory()->for($user)->create(['pinned_at' => now()->subHour()]);

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $first->id), ['pinned' => true])
        ->assertOk();

    expect($first->fresh()->pinned_at->greaterThan($second->fresh()->pinned_at))->toBeTrue();
});

test('at most 20 conversations can be pinned', function () {
    $user = User::factory()->create();
    Conversation::factory()->for($user)->pinned()->count(20)->create();
    $extra = Conversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $extra->id), ['pinned' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('pinned')
        ->assertJsonPath('errors.pinned.0', 'Можно закрепить не больше 20 чатов.');

    expect($extra->fresh()->pinned_at)->toBeNull();
});

test('unpinning and re-pinning work when the limit is full', function () {
    $user = User::factory()->create();
    $pinned = Conversation::factory()->for($user)->pinned()->count(20)->create();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $pinned->first()->id), ['pinned' => true])
        ->assertOk();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $pinned->first()->id), ['pinned' => false])
        ->assertOk();

    expect($pinned->first()->fresh()->pinned_at)->toBeNull();

    $extra = Conversation::factory()->for($user)->create();
    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $extra->id), ['pinned' => true])
        ->assertOk();
});

test('the pin limit is counted per user', function () {
    $user = User::factory()->create();
    Conversation::factory()->for(User::factory()->create())->pinned()->count(20)->create();
    $conversation = Conversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertOk();
});

test('a foreign conversation answers 404 and stays untouched', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $conversation = Conversation::factory()->for($owner)->create();

    $this->actingAs($stranger)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertNotFound();

    expect($conversation->fresh()->pinned_at)->toBeNull();

    $pinned = Conversation::factory()->for($owner)->pinned()->create();
    $this->actingAs($stranger)
        ->patchJson(route('chat.conversations.pin', $pinned->id), ['pinned' => false])
        ->assertNotFound();

    expect($pinned->fresh()->pinned_at)->not->toBeNull();
});

test('an unknown conversation answers 404', function () {
    $this->actingAs(User::factory()->create())
        ->patchJson(route('chat.conversations.pin', 999999), ['pinned' => true])
        ->assertNotFound();
});

test('an empty or invalid body answers 422', function (array $body) {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('pinned');

    expect($conversation->fresh()->pinned_at)->toBeNull();
})->with([
    'empty body' => [[]],
    'null' => [['pinned' => null]],
    'string' => [['pinned' => 'maybe']],
    'array' => [['pinned' => [true]]],
]);

test('guests cannot pin', function () {
    $conversation = Conversation::factory()->create();

    $this->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertUnauthorized();

    expect($conversation->fresh()->pinned_at)->toBeNull();
});

test('a branch is not pinned even when the source is', function () {
    $user = User::factory()->create();
    $source = Conversation::factory()->for($user)->pinned()->create();
    $reply = ChatMessage::query()->create([
        'conversation_id' => $source->id,
        'user_id' => $user->id,
        'role' => 'assistant',
        'content' => 'Ответ',
    ]);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$source->id}/branch", ['message_id' => $reply->id])
        ->assertCreated()
        ->json('conversation.id');

    expect(Conversation::query()->findOrFail($branchId)->pinned_at)->toBeNull()
        ->and($source->fresh()->pinned_at)->not->toBeNull();
});

test('renaming, clearing and deleting a pinned conversation keep working', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->pinned()->create();

    $this->actingAs($user)->patchJson("/chat/conversations/{$conversation->id}", ['title' => 'Новое'])->assertOk();
    $this->actingAs($user)->deleteJson("/chat/conversations/{$conversation->id}/messages")->assertOk();

    expect($conversation->fresh()->pinned_at)->not->toBeNull();

    $this->actingAs($user)->deleteJson("/chat/conversations/{$conversation->id}")->assertOk();
    expect(Conversation::query()->find($conversation->id))->toBeNull();
});

test('clearing all history deletes pinned conversations too (current behaviour)', function () {
    $user = User::factory()->create();
    Conversation::factory()->for($user)->pinned()->create();
    Conversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->deleteJson('/chat/conversations')
        ->assertOk()
        ->assertJsonPath('deleted', 2);

    expect(Conversation::query()->ownedBy($user)->count())->toBe(0);
});

test('without the pinned_at column the index works and pinning answers 409', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    // SQLite не снимает колонку под индексом: сначала индекс, потом колонка.
    Schema::table('conversations', function ($table): void {
        $table->dropIndex(['user_id', 'pinned_at']);
    });
    Schema::table('conversations', function ($table): void {
        $table->dropColumn('pinned_at');
    });
    Conversation::forgetPinningSupport();

    expect(Schema::hasColumn('conversations', 'pinned_at'))->toBeFalse();

    $rows = $this->actingAs($user)->getJson('/chat/conversations')->assertOk()->json('conversations');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toHaveKey('pinned_at')
        ->and($rows[0]['pinned_at'])->toBeNull();

    $this->actingAs($user)->getJson("/chat/conversations/{$conversation->id}")->assertOk();
    $this->actingAs($user)->patchJson("/chat/conversations/{$conversation->id}", ['title' => 'Новое'])->assertOk();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertStatus(409)
        ->assertJsonPath('code', 'pinning_unavailable')
        ->assertJsonPath('message', 'Закрепление недоступно: примените миграции базы данных.');

    // Чужой диалог и без колонки остаётся 404.
    $this->actingAs(User::factory()->create())
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertNotFound();
});

test('pinning and unpinning leave updated_at untouched', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    $past = now()->subDays(3)->startOfSecond();
    $conversation->timestamps = false;
    $conversation->forceFill(['updated_at' => $past])->save();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => true])
        ->assertOk();

    expect($conversation->fresh()->updated_at->equalTo($past))->toBeTrue();

    $this->actingAs($user)
        ->patchJson(route('chat.conversations.pin', $conversation->id), ['pinned' => false])
        ->assertOk();

    expect($conversation->fresh()->updated_at->equalTo($past))->toBeTrue();
});
