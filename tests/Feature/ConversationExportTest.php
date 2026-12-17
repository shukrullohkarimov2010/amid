<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationExport;
use App\Models\User;
use App\Models\UserCategory;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Передача диалога другому пользователю.
 *
 * Передаётся снимок: переписка вместе с графиками и виджетами, которые уже
 * лежат в meta каждого ответа. Пересчитывать их при открытии нельзя —
 * витрина обновляется, и получатель увидел бы под теми же словами другие
 * числа, чем обсуждал отправитель.
 */
final class ConversationExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
    }

    /**
     * Пользователь, которому доступна аналитика по всем категориям: диалог с цифрами ему передать можно.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function reader(array $attributes = []): User
    {
        return $this->withRole('marketer', [], $attributes);
    }

    /**
     * @param  list<string>  $categories  закреплённые за пользователем категории
     * @param  array<string, mixed>  $attributes
     */
    private function withRole(string $role, array $categories = [], array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
        }

        return $user;
    }

    /**
     * @return array{0: User, 1: Conversation}
     */
    private function conversationWithAnAnswer(?User $sender = null, string $tool = 'run_pivot_query'): array
    {
        $sender ??= $this->reader();
        $thread = Conversation::factory()->for($sender)->create(['title' => 'Выручка за август']);

        ChatMessage::query()->create([
            'conversation_id' => $thread->getKey(),
            'user_id' => $sender->getKey(),
            'role' => 'user',
            'content' => 'какая выручка за прошлый месяц',
        ]);

        ChatMessage::query()->create([
            'conversation_id' => $thread->getKey(),
            'user_id' => $sender->getKey(),
            'role' => 'assistant',
            'content' => 'Выручка за прошлый месяц составила 45 381 100,85 ₽.',
            'meta' => [
                'chart' => ['type' => 'bar', 'title' => 'Выручка по категориям'],
                'widgets' => [['kind' => 'metric', 'label' => 'Выручка', 'value' => '45 381 100,85 ₽']],
                'tool_calls' => [['name' => $tool]],
            ],
        ]);

        return [$sender, $thread];
    }

    public function test_a_conversation_is_handed_over_with_its_charts(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->assertSame($recipient->getKey(), $export->recipient_id);
        $this->assertSame('Выручка за август', $export->title);
        $this->assertCount(2, $export->messages());

        // График и виджеты — то, ради чего снимок и делается: без них
        // получатель прочитает слова и не увидит показателей.
        $answer = $export->messages()[1];
        $this->assertSame('bar', $answer['meta']['chart']['type']);
        $this->assertSame('45 381 100,85 ₽', $answer['meta']['widgets'][0]['value']);
    }

    public function test_the_snapshot_does_not_change_when_the_original_thread_does(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        // Отправитель продолжает диалог и переименовывает его. Переданное
        // остаётся тем, что он передал: получатель обсуждает конкретный
        // разговор, а не ленту, которая меняется у него под руками.
        ChatMessage::query()->create([
            'conversation_id' => $thread->getKey(),
            'user_id' => $sender->getKey(),
            'role' => 'user',
            'content' => 'а по складам?',
        ]);
        $thread->update(['title' => 'Совсем другое название']);

        $export = ConversationExport::query()->firstOrFail();

        $this->assertCount(2, $export->messages());
        $this->assertSame('Выручка за август', $export->title);
    }

    public function test_the_recipient_reads_the_handed_over_thread(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader(['name' => 'Пётр']);

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->actingAs($recipient)
            ->get(route('shared.show', $export))
            ->assertOk()
            ->assertSee('Выручка за август')
            // Кто передал — видно всегда: содержимое собрано с правами
            // отправителя, и читатель обязан знать чьими.
            ->assertSee($sender->name)
            ->assertSee('shared-payload', false);

        // График доезжает до страницы описанием, а не картинкой: рисует его
        // тот же код, что и в чате. Сверяется разобранный payload, а не текст
        // страницы, — @json экранирует кириллицу в В…, и проверка
        // по строке ответа зеленела бы или падала от кодировки, а не от дела.
        $html = $this->actingAs($recipient)->get(route('shared.show', $export))->getContent();

        $this->assertSame(
            1,
            preg_match('~<script type="application/json" id="shared-payload">(.*?)</script>~s', $html, $matches),
        );

        $payload = json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true);

        $this->assertIsArray($payload);
        $this->assertSame('Выручка по категориям', $payload[1]['meta']['chart']['title']);
        $this->assertSame('45 381 100,85 ₽', $payload[1]['meta']['widgets'][0]['value']);
    }

    /**
     * Панель показателей рисуется тем же кодом, что и в чате.
     *
     * Проверяется не текст страницы, а то, что своей отрисовки у неё нет:
     * вторая копия правил разметки разошлась бы с первой при первой же
     * правке — в этом проекте так уже расходились обычный и потоковый
     * пути ответа.
     */
    public function test_the_handed_over_thread_reuses_the_chat_renderer(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->actingAs($recipient)
            ->get(route('shared.show', $export))
            ->assertOk()
            ->assertSee('window.renderChatMarkdown', false)
            ->assertSee('window.createWidgetPanel', false)
            // Отрисовка обязана ждать загрузки модулей.
            //
            // Скрипты сборки подключены в <head> как type="module", то есть
            // отложены: обычный скрипт в теле страницы выполняется раньше
            // них. Без ожидания страница открывалась совсем пустой — ни
            // переписки, ни показателей, ни даже надписи «графиков не было»:
            // вызов несуществующей window.renderChatMarkdown обрывал скрипт
            // на первом же сообщении. Данные при этом лежали в снимке целыми,
            // и проверка ответа сервера этого увидеть не могла.
            ->assertSee('DOMContentLoaded', false)
            // Сообщения обязаны получать класс проявления.
            //
            // В стилях чата .chat-message стоит с opacity: 0 и проявляется
            // классом message-enter-active — в чате его добавляет анимация
            // появления. Здесь появляться нечему, и без класса страница
            // открывалась пустой при сообщениях, лежащих в DOM целыми:
            // ответ сервера при этом безупречен, и проверить это можно
            // только так — наличием класса в коде страницы.
            ->assertSee('message-enter-active', false);
    }

    public function test_a_stranger_cannot_read_a_handed_over_thread(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();
        $stranger = User::factory()->create();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->actingAs($stranger)
            ->get(route('shared.show', $export))
            ->assertForbidden();
    }

    public function test_a_foreign_conversation_cannot_be_handed_over(): void
    {
        [, $thread] = $this->conversationWithAnAnswer();
        $stranger = User::factory()->create();
        $recipient = $this->reader();

        // Чужой диалог неотличим от несуществующего: перебор
        // идентификаторов не сообщает даже о том, что он есть.
        $this->actingAs($stranger)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertNotFound();

        $this->assertSame(0, ConversationExport::query()->count());
    }

    public function test_an_empty_conversation_is_refused(): void
    {
        $sender = User::factory()->create();
        $thread = Conversation::factory()->for($sender)->create();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertStatus(422);
    }

    public function test_a_conversation_cannot_be_handed_to_oneself(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $sender->getKey()])
            ->assertStatus(422);
    }

    public function test_revoking_closes_the_door_but_keeps_the_record(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->actingAs($sender)
            ->deleteJson(route('shared.revoke', $export))
            ->assertOk();

        // Доступ закрыт...
        $this->actingAs($recipient)
            ->get(route('shared.show', $export))
            ->assertForbidden();

        // ...а запись осталась: журнал обязан помнить, что передача была.
        $this->assertDatabaseCount('conversation_exports', 1);
        $this->assertNotNull($export->fresh()->revoked_at);
    }

    /**
     * Отправлено и прочитано — разные состояния.
     *
     * Пока их не различали, отправитель не мог отличить «дошло» от «лежит
     * непрочитанным»: он либо напоминал лишний раз, либо ждал молча.
     */
    public function test_the_export_is_unread_until_the_recipient_opens_it(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $response = $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        // Только что переданное прочитанным быть не может, и ответ
        // на передачу говорит это прямо.
        $this->assertFalse($response->json('export.read'));

        $export = ConversationExport::query()->firstOrFail();
        $this->assertNull($export->read_at);

        $this->actingAs($sender)
            ->get(route('shared.index'))
            ->assertOk()
            ->assertSee('Ещё не открыт получателем');

        $this->actingAs($recipient)->get(route('shared.show', $export))->assertOk();

        $this->assertNotNull($export->fresh()->read_at);

        $this->actingAs($sender)
            ->get(route('shared.index'))
            ->assertOk()
            ->assertSee('Открыт получателем');
    }

    /**
     * Отправитель, заглянувший в свою же передачу, прочтением не считается.
     *
     * Иначе статус отвечал бы на вопрос «открывал ли я», а спрашивают
     * о другом — дошло ли до адресата.
     */
    public function test_the_sender_opening_it_does_not_mark_it_read(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->actingAs($sender)->get(route('shared.show', $export))->assertOk();

        $this->assertNull($export->fresh()->read_at);
    }

    /** Первый просмотр не переписывается вторым: вопрос «дошло ли» решается один раз. */
    public function test_the_first_view_is_the_one_remembered(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->actingAs($recipient)->get(route('shared.show', $export))->assertOk();
        $first = $export->fresh()->read_at;

        $this->travel(2)->hours();

        $this->actingAs($recipient)->get(route('shared.show', $export))->assertOk();

        $this->assertTrue($first->equalTo($export->fresh()->read_at));
    }

    public function test_only_the_sender_can_revoke(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader();

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $export = ConversationExport::query()->firstOrFail();

        $this->actingAs($recipient)
            ->deleteJson(route('shared.revoke', $export))
            ->assertForbidden();
    }

    public function test_the_list_shows_received_and_sent_separately(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $recipient = $this->reader(['name' => 'Получатель Петров']);

        $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()])
            ->assertCreated();

        $this->actingAs($recipient)
            ->get(route('shared.index'))
            ->assertOk()
            ->assertSee('Выручка за август')
            ->assertSee($sender->name);

        $this->actingAs($sender)
            ->get(route('shared.index'))
            ->assertOk()
            ->assertSee('Получатель Петров');
    }

    private function shareTo(User $sender, Conversation $thread, User $recipient): TestResponse
    {
        return $this->actingAs($sender)
            ->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()]);
    }

    public function test_figures_are_not_handed_to_someone_without_the_right_to_see_them(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();
        $client = $this->withRole('client');
        Log::spy();

        $response = $this->shareTo($sender, $thread, $client)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recipient_id']);

        $this->assertStringContainsString('Диалог не передан', (string) $response->json('errors.recipient_id.0'));
        $this->assertStringContainsString('Аналитика продаж', (string) $response->json('errors.recipient_id.0'));
        $this->assertSame(0, ConversationExport::query()->count());

        // Отказ оставляет след, но без содержимого переписки.
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($sender, $client): bool {
            $written = $message.json_encode($context, JSON_UNESCAPED_UNICODE);

            return str_contains($message, 'Передача диалога отклонена')
                && $context['sender_id'] === $sender->getKey()
                && $context['recipient_id'] === $client->getKey()
                && $context['reason'] === 'missing_permission'
                && ! str_contains($written, '45 381')
                && ! str_contains($written, 'какая выручка');
        })->once();
    }

    public function test_a_warehouse_answer_needs_the_warehouse_right(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer($this->withRole('admin'), 'get_inventory');

        // У маркетолога есть аналитика продаж, но не остатки и склады.
        $this->shareTo($sender, $thread, $this->reader())->assertStatus(422)->assertJsonValidationErrors(['recipient_id']);
        $this->assertSame(0, ConversationExport::query()->count());
    }

    public function test_figures_over_all_categories_are_not_handed_to_a_category_manager(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer();

        $response = $this->shareTo($sender, $thread, $this->withRole('category-manager', ['Игрушки']))->assertStatus(422);

        $this->assertStringContainsString('отдельные категории', (string) $response->json('errors.recipient_id.0'));
        $this->assertSame(0, ConversationExport::query()->count());
    }

    public function test_a_manager_hands_figures_only_to_someone_who_sees_all_of_the_senders_categories(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer($this->withRole('category-manager', ['Игрушки', 'Книга']));

        $this->shareTo($sender, $thread, $this->withRole('category-manager', ['Игрушки']))->assertStatus(422);
        $this->shareTo($sender, $thread, $this->withRole('category-manager'))->assertStatus(422);
        $this->assertSame(0, ConversationExport::query()->count());

        // Равные права, более широкие и неограниченные — можно.
        $this->shareTo($sender, $thread, $this->withRole('category-manager', ['Игрушки', 'Книга']))->assertCreated();
        $this->shareTo($sender, $thread, $this->withRole('category-manager', ['Игрушки', 'Книга', 'Молочка']))->assertCreated();
        $this->shareTo($sender, $thread, $this->reader())->assertCreated();
        $this->shareTo($sender, $thread, $this->withRole('admin'))->assertCreated();
        $this->assertSame(4, ConversationExport::query()->count());
    }

    public function test_an_administrator_receives_any_conversation(): void
    {
        [$sender, $thread] = $this->conversationWithAnAnswer($this->withRole('admin'), 'get_inventory');

        $this->shareTo($sender, $thread, $this->withRole('admin'))->assertCreated();
    }

    public function test_a_conversation_of_text_alone_may_be_handed_to_anyone(): void
    {
        $sender = $this->reader();
        $thread = Conversation::factory()->for($sender)->create();

        foreach (['user' => 'как оформить возврат', 'assistant' => 'Возврат оформляется на кассе по чеку.'] as $role => $content) {
            ChatMessage::query()->create([
                'conversation_id' => $thread->getKey(),
                'user_id' => $sender->getKey(),
                'role' => $role,
                'content' => $content,
                'meta' => $role === 'assistant' ? ['tool_calls' => [], 'chart' => null, 'widgets' => []] : null,
            ]);
        }

        $this->shareTo($sender, $thread, $this->withRole('client'))->assertCreated();
        $this->shareTo($sender, $thread, $this->withRole('category-manager'))->assertCreated();
    }

    public function test_the_recipient_list_never_offers_oneself(): void
    {
        $user = User::factory()->create(['name' => 'Иван Иванов']);
        User::factory()->create(['name' => 'Пётр Петров']);

        $response = $this->actingAs($user)->getJson('/chat/recipients?q='.urlencode('Пе'));

        $response->assertOk();
        $names = array_column($response->json('recipients'), 'name');

        $this->assertContains('Пётр Петров', $names);
        $this->assertNotContains('Иван Иванов', $names);
    }

    public function test_the_recipient_search_cannot_be_run_in_bulk(): void
    {
        $user = User::factory()->create();
        User::factory()->create(['name' => 'Пётр Петров']);

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->actingAs($user)
                ->getJson('/chat/recipients?q='.urlencode('Пе'))
                ->assertOk();
        }

        $this->actingAs($user)
            ->getJson('/chat/recipients?q='.urlencode('Пе'))
            ->assertStatus(429);
    }

    public function test_the_recipient_list_cannot_be_walked_without_a_search_term(): void
    {
        $user = User::factory()->create();
        User::factory()->count(3)->create();

        foreach (['', ' ', 'а'] as $term) {
            $this->actingAs($user)
                ->getJson('/chat/recipients?q='.urlencode($term))
                ->assertOk()
                ->assertExactJson(['recipients' => [], 'needs_query' => true]);
        }
    }
}
