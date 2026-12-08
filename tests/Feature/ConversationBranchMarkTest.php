<?php

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Метка ветки: скопированные сообщения помечаются в meta, а show/index отдают признак ветки.
 */

/**
 * Диалог из пар вопрос/ответ; ответ несёт meta с графиком, чтобы проверить, что оно не затирается.
 *
 * @return array<int, ChatMessage>
 */
function markSeedThread(Conversation $conversation, int $pairs = 2): array
{
    $messages = [];

    foreach (range(1, $pairs) as $index) {
        $messages[] = ChatMessage::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->user_id,
            'role' => 'user',
            'content' => "Вопрос {$index}",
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

test('every copied message is marked with the branch source and keeps its own meta', function () {
    $user = User::factory()->create();
    $source = Conversation::factory()->for($user)->create(['title' => 'Продажи']);
    $messages = markSeedThread($source);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$source->id}/branch", ['message_id' => $messages[3]->id])
        ->assertCreated()
        ->assertJsonPath('copied', 4)
        ->assertJsonPath('branch.from_id', $source->id)
        ->assertJsonPath('branch.from_title', 'Продажи')
        ->assertJsonPath('branch.copied', 4)
        ->json('conversation.id');

    $copies = ChatMessage::query()->where('conversation_id', $branchId)->orderBy('id')->get();

    expect($copies)->toHaveCount(4);

    foreach ($copies as $position => $copy) {
        expect($copy->meta['branch_copy'])->toBeTrue()
            ->and($copy->meta['branch_source'])->toBe([
                'id' => $source->id,
                'title' => 'Продажи',
                'message_id' => $messages[$position]->id,
            ]);
    }

    // Прежнее meta (график, виджеты) осталось на месте.
    expect($copies[1]->meta['chart'])->toBe(['type' => 'bar', 'index' => 1])
        ->and($copies[1]->meta['widgets'])->toBe([])
        ->and($copies[3]->meta['chart'])->toBe(['type' => 'bar', 'index' => 2]);

    // Исходные сообщения не помечены.
    expect($messages[0]->fresh()->meta)->toBeNull()
        ->and($messages[1]->fresh()->meta)->not->toHaveKey('branch_copy');
});

test('a branch of a branch points at the immediate parent', function () {
    $user = User::factory()->create();
    $root = Conversation::factory()->for($user)->create(['title' => 'Корень']);
    $rootMessages = markSeedThread($root);

    $first = $this->actingAs($user)
        ->postJson("/chat/conversations/{$root->id}/branch", ['message_id' => $rootMessages[3]->id])
        ->assertCreated()
        ->json('conversation');

    $firstMessages = ChatMessage::query()->where('conversation_id', $first['id'])->orderBy('id')->get();

    $second = $this->actingAs($user)
        ->postJson("/chat/conversations/{$first['id']}/branch", ['message_id' => $firstMessages[1]->id])
        ->assertCreated()
        ->json('conversation');

    $copies = ChatMessage::query()->where('conversation_id', $second['id'])->orderBy('id')->get();

    expect($copies)->toHaveCount(2);

    foreach ($copies as $position => $copy) {
        expect($copy->meta['branch_source'])->toBe([
            'id' => $first['id'],
            'title' => $first['title'],
            'message_id' => $firstMessages[$position]->id,
        ]);
    }

    // Содержимое графика пережило два ветвления.
    expect($copies[1]->meta['chart'])->toBe(['type' => 'bar', 'index' => 1]);
});

test('show returns branch info for a branch and null for an ordinary chat', function () {
    $user = User::factory()->create();
    $source = Conversation::factory()->for($user)->create(['title' => 'Продажи']);
    $messages = markSeedThread($source);
    $ordinary = Conversation::factory()->for($user)->create();
    markSeedThread($ordinary, 1);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$source->id}/branch", ['message_id' => $messages[1]->id])
        ->json('conversation.id');

    $this->actingAs($user)->getJson("/chat/conversations/{$branchId}")
        ->assertOk()
        ->assertJsonPath('conversation.branch.from_id', $source->id)
        ->assertJsonPath('conversation.branch.from_title', 'Продажи')
        ->assertJsonPath('conversation.branch.copied', 2)
        ->assertJsonPath('messages.0.meta.branch_copy', true)
        ->assertJsonPath('messages.1.meta.chart.type', 'bar');

    $this->actingAs($user)->getJson("/chat/conversations/{$ordinary->id}")
        ->assertOk()
        ->assertJsonPath('conversation.branch', null);
});

test('messages added after the branch are not counted as copies', function () {
    $user = User::factory()->create();
    $source = Conversation::factory()->for($user)->create();
    $messages = markSeedThread($source);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$source->id}/branch", ['message_id' => $messages[1]->id])
        ->json('conversation.id');

    ChatMessage::query()->create([
        'conversation_id' => $branchId,
        'user_id' => $user->id,
        'role' => 'user',
        'content' => 'Новый вопрос',
    ]);

    $this->actingAs($user)->getJson("/chat/conversations/{$branchId}")
        ->assertJsonPath('conversation.branch.copied', 2)
        ->assertJsonCount(3, 'messages');
});

test('when the source is deleted the branch keeps its title but loses the link', function () {
    $user = User::factory()->create();
    $source = Conversation::factory()->for($user)->create(['title' => 'Удалённый']);
    $messages = markSeedThread($source);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$source->id}/branch", ['message_id' => $messages[1]->id])
        ->json('conversation.id');

    $this->actingAs($user)->deleteJson("/chat/conversations/{$source->id}")->assertOk();

    $this->actingAs($user)->getJson("/chat/conversations/{$branchId}")
        ->assertOk()
        ->assertJsonPath('conversation.branch.from_id', null)
        ->assertJsonPath('conversation.branch.from_title', 'Удалённый')
        ->assertJsonPath('conversation.branch.copied', 2);
});

test('a source id that is not the viewer own conversation is never revealed', function () {
    $user = User::factory()->create();
    $stranger = User::factory()->create();
    $foreign = Conversation::factory()->for($stranger)->create(['title' => 'Чужой']);
    $branch = Conversation::factory()->for($user)->create();

    ChatMessage::query()->create([
        'conversation_id' => $branch->id,
        'user_id' => $user->id,
        'role' => 'user',
        'content' => 'Вопрос',
        'meta' => ['branch_copy' => true, 'branch_source' => ['id' => $foreign->id, 'title' => 'Чужой', 'message_id' => 1]],
    ]);

    $this->actingAs($user)->getJson("/chat/conversations/{$branch->id}")
        ->assertOk()
        ->assertJsonPath('conversation.branch.from_id', null);
});

test('index flags only branches', function () {
    $user = User::factory()->create();
    $source = Conversation::factory()->for($user)->create(['title' => 'Обычный']);
    $messages = markSeedThread($source);
    $empty = Conversation::factory()->for($user)->create(['title' => 'Пустой']);

    $branchId = $this->actingAs($user)
        ->postJson("/chat/conversations/{$source->id}/branch", ['message_id' => $messages[1]->id])
        ->json('conversation.id');

    $list = collect($this->actingAs($user)->getJson('/chat/conversations')->assertOk()->json('conversations'))
        ->keyBy('id');

    expect($list[$branchId]['is_branch'])->toBeTrue()
        ->and($list[$source->id]['is_branch'])->toBeFalse()
        ->and($list[$empty->id]['is_branch'])->toBeFalse()
        ->and(array_keys($list[$source->id]))->toBe(['id', 'title', 'updated_at', 'pinned_at', 'is_branch']);
});

test('index does not issue more queries when there are more conversations', function () {
    $user = User::factory()->create();

    $countQueries = function () use ($user): int {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });

        $this->actingAs($user)->getJson('/chat/conversations')->assertOk();

        return $count;
    };

    $first = Conversation::factory()->for($user)->create();
    markSeedThread($first, 1);
    $few = $countQueries();

    foreach (range(1, 8) as $ignored) {
        $thread = Conversation::factory()->for($user)->create();
        $messages = markSeedThread($thread, 1);
        $this->actingAs($user)->postJson("/chat/conversations/{$thread->id}/branch", ['message_id' => $messages[1]->id]);
    }

    expect($countQueries())->toBe($few);
});
