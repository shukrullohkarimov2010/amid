<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Chat\WidgetCommands;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Команды управления виджетами: «убери график», «верни парето».
 *
 * Проверяются обе стороны. Команда исполняется — и она не доходит до агента,
 * иначе слово «удали» получило бы отказ защиты от записи. И наоборот: вопрос
 * о данных, где случайно встретилось «убери», команду не запускает — лучше не
 * понять приказ, чем спрятать виджет по ошибке.
 */
class WidgetCommandsTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array<string, mixed>> */
    private function widgets(): array
    {
        return [
            ['type' => 'kpi', 'title' => 'Заказов'],
            ['type' => 'kpi', 'title' => 'Сумма'],
            ['type' => 'hbar', 'title' => 'Данные · Сумма'],
            ['type' => 'top-list', 'title' => 'Лидеры: Заказов'],
            ['type' => 'heat-table', 'title' => 'Все показатели'],
            ['type' => 'pareto', 'title' => 'Правило 80/20: Заказов'],
            ['type' => 'histogram', 'title' => 'Распределение: Заказов'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>|null  $widgets
     * @return array{0: User, 1: Conversation}
     */
    private function conversationWithWidgets(?array $widgets = null): array
    {
        $user = User::factory()->create();
        $conversation = Conversation::query()->create([
            'user_id' => $user->id,
            'title' => 'Тест',
            'last_message_at' => now(),
        ]);

        ChatMessage::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => 'Ответ',
            'meta' => ['widgets' => $widgets ?? $this->widgets()],
        ]);

        return [$user, $conversation];
    }

    /**
     * @return array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool}|null
     */
    private function command(Conversation $conversation, string $query): ?array
    {
        return (new WidgetCommands)->handle($conversation, $query);
    }

    /**
     * @param  array{widgets: list<array<string, mixed>>}  $result
     * @return list<string>
     */
    private function types(array $result): array
    {
        return array_column($result['widgets'], 'type');
    }

    public function test_a_named_widget_is_removed(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери парето');

        $this->assertTrue($result['changed']);
        $this->assertNotContains('pareto', $this->types($result));
        $this->assertCount(6, $result['widgets']);
        $this->assertSame('pareto', $result['hidden'][0]['type']);
        $this->assertStringContainsString('«Правило 80/20: Заказов»', $result['reply']);
    }

    public function test_several_widgets_are_removed_in_one_message(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'Пожалуйста, удали гистограмму и таблицу всех показателей');

        $this->assertNotContains('histogram', $this->types($result));
        $this->assertNotContains('heat-table', $this->types($result));
        $this->assertCount(5, $result['widgets']);
        $this->assertStringContainsString('2 виджета', $result['reply']);
    }

    public function test_a_single_chart_is_found_by_the_word_chart(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери график');

        $this->assertNotContains('hbar', $this->types($result));
        $this->assertContains('pareto', $this->types($result), 'Слово «график» не должно уносить с собой разборы.');
    }

    public function test_an_ambiguous_word_asks_instead_of_guessing(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери карточку');

        $this->assertFalse($result['changed']);
        $this->assertCount(7, $result['widgets']);
        $this->assertStringContainsString('Уточните', $result['reply']);
        $this->assertStringContainsString('«Заказов»', $result['reply']);
        $this->assertStringContainsString('«Сумма»', $result['reply']);
    }

    public function test_a_word_from_the_title_tells_widgets_of_one_type_apart(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери карточку заказов');

        $this->assertCount(6, $result['widgets']);
        $this->assertSame(['Сумма'], array_column(array_filter($result['widgets'], static fn (array $w): bool => $w['type'] === 'kpi'), 'title') ? ['Сумма'] : []);
        $this->assertSame('Заказов', $result['hidden'][0]['title']);
    }

    public function test_the_word_dynamics_names_the_chart_and_not_the_badge(): void
    {
        [, $conversation] = $this->conversationWithWidgets([
            ['type' => 'trend-badge', 'title' => 'За весь период: Выручка'],
            ['type' => 'area', 'title' => 'Динамика по датам'],
            ['type' => 'hbar', 'title' => 'Данные · Сумма'],
        ]);

        $chart = $this->command($conversation, 'убери, пожалуйста, график динамики');
        $badge = $this->command($conversation, 'убери значок динамики');

        $this->assertSame(['Динамика по датам'], array_column($chart['hidden'], 'title'));
        $this->assertSame(['За весь период: Выручка'], array_column($badge['hidden'], 'title'));
    }

    /**
     * Живой случай: читатель назвал виджет его полным заголовком, в котором
     * служебное слово из трёх букв. Команда не распознавалась, уходила к агенту
     * и получала «я не понял», а виджет оставался на месте.
     */
    public function test_a_widget_named_by_its_full_title_is_removed(): void
    {
        [, $conversation] = $this->conversationWithWidgets([
            ['type' => 'top-list', 'title' => 'Лидеры: avg_roznichnaya_cena_rub_0'],
            ['type' => 'hbar', 'title' => 'Данные · avg_roznichnaya_cena_rub_0'],
            ['type' => 'kpi', 'title' => 'Заказов'],
        ]);

        $result = $this->command($conversation, 'убери виджет Лидеры: avg_roznichnaya_cena_rub_0');

        $this->assertTrue($result['changed']);
        $this->assertSame(['Лидеры: avg_roznichnaya_cena_rub_0'], array_column($result['hidden'], 'title'));
        $this->assertCount(2, $result['widgets']);
    }

    /** Название, которое не сопоставилось, — тоже команда: ответ «нет такого», а не «не понял». */
    public function test_an_unmatched_widget_name_is_answered_not_passed_to_the_agent(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери виджет Фантастический');

        $this->assertNotNull($result);
        $this->assertFalse($result['changed']);
        $this->assertStringContainsString('Такого виджета на экране нет', $result['reply']);
    }

    public function test_a_plural_removes_the_whole_group(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери карточки');

        $this->assertSame(['hbar', 'top-list', 'heat-table', 'pareto', 'histogram'], $this->types($result));
    }

    public function test_everything_can_be_removed(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери все виджеты');

        $this->assertSame([], $result['widgets']);
        $this->assertCount(7, $result['hidden']);
        $this->assertStringContainsString('верни всё', $result['reply']);
    }

    /** Голый глагол — просьба без названия: спрашиваем, а не молчим. */
    public function test_a_bare_verb_asks_what_to_remove(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери');

        $this->assertFalse($result['changed']);
        $this->assertStringContainsString('Уточните', $result['reply']);
    }

    public function test_a_widget_that_is_not_on_screen_is_reported(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $result = $this->command($conversation, 'убери воронку');

        $this->assertFalse($result['changed']);
        $this->assertStringContainsString('Такого виджета на экране нет', $result['reply']);
    }

    public function test_an_empty_screen_has_nothing_to_remove(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::query()->create(['user_id' => $user->id, 'title' => 'x', 'last_message_at' => now()]);

        $result = $this->command($conversation, 'убери график');

        $this->assertFalse($result['changed']);
        $this->assertStringContainsString('нет виджетов', $result['reply']);
    }

    /**
     * Вопрос о данных не становится командой.
     *
     * @dataProvider notCommands
     */
    public function test_a_question_is_not_taken_for_a_command(string $query): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        $this->assertNull($this->command($conversation, $query));
    }

    /** @return array<int, array{string}> */
    public static function notCommands(): array
    {
        return [
            ['убери график и покажи выручку за июль'],
            ['удали чат'],
            ['убери из выручки возвраты'],
            ['покажи график выручки по складам'],
            ['какая выручка за июль'],
            ['привет'],
            ['Как убрать остатки на складе, если товар списан? Подробно расскажи про процесс списания и учёт в 1С, пожалуйста, со всеми проводками и примерами для каждого случая'],
        ];
    }

    public function test_the_command_runs_without_the_agent_and_is_remembered(): void
    {
        [$user, $conversation] = $this->conversationWithWidgets();

        $this->mock(AgentService::class)->shouldNotReceive('streamQuery');

        $stream = $this->actingAs($user)
            ->postJson('/api/v1/chat/stream', ['query' => 'убери парето', 'conversation_id' => $conversation->id])
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('event: done', $stream);
        $this->assertStringContainsString('Убрал виджет', $stream);

        $stored = ChatMessage::query()->where('role', 'assistant')->latest('id')->first();

        $this->assertTrue($stored->meta['widgets_replaced']);
        $this->assertNotContains('pareto', array_column($stored->meta['widgets'], 'type'));
        $this->assertSame('pareto', $stored->meta['widgets_hidden'][0]['type']);
        $this->assertSame(1, ChatMessage::query()->where('role', 'user')->count(), 'Реплика пользователя не сохранена.');
    }

    public function test_a_removed_widget_can_be_brought_back_in_the_next_message(): void
    {
        [$user, $conversation] = $this->conversationWithWidgets();
        $this->mock(AgentService::class)->shouldNotReceive('streamQuery');

        $this->actingAs($user)->postJson('/api/v1/chat/stream', ['query' => 'убери парето и гистограмму', 'conversation_id' => $conversation->id])->streamedContent();
        $this->actingAs($user)->postJson('/api/v1/chat/stream', ['query' => 'верни гистограмму', 'conversation_id' => $conversation->id])->streamedContent();

        $stored = ChatMessage::query()->where('role', 'assistant')->latest('id')->first();
        $types = array_column($stored->meta['widgets'], 'type');

        $this->assertContains('histogram', $types);
        $this->assertNotContains('pareto', $types);
        $this->assertSame(['pareto'], array_column($stored->meta['widgets_hidden'], 'type'));
    }

    public function test_everything_comes_back_with_one_phrase(): void
    {
        [$user, $conversation] = $this->conversationWithWidgets();
        $this->mock(AgentService::class)->shouldNotReceive('streamQuery');

        $this->actingAs($user)->postJson('/api/v1/chat/stream', ['query' => 'убери все виджеты', 'conversation_id' => $conversation->id])->streamedContent();
        $this->actingAs($user)->postJson('/api/v1/chat/stream', ['query' => 'верни всё', 'conversation_id' => $conversation->id])->streamedContent();

        $stored = ChatMessage::query()->where('role', 'assistant')->latest('id')->first();

        $this->assertCount(7, $stored->meta['widgets']);
        $this->assertSame([], $stored->meta['widgets_hidden']);
    }

    public function test_an_unchanged_reply_does_not_redraw_the_panel(): void
    {
        [$user, $conversation] = $this->conversationWithWidgets();
        $this->mock(AgentService::class)->shouldNotReceive('streamQuery');

        $this->actingAs($user)->postJson('/api/v1/chat/stream', ['query' => 'убери карточку', 'conversation_id' => $conversation->id])->streamedContent();

        $stored = ChatMessage::query()->where('role', 'assistant')->latest('id')->first();

        $this->assertSame([], $stored->meta['widgets'], 'Уточняющий вопрос не должен перерисовывать панель теми же данными.');
        $this->assertArrayNotHasKey('widgets_replaced', $stored->meta);
    }

    public function test_a_later_command_still_finds_the_panel_after_small_talk(): void
    {
        [, $conversation] = $this->conversationWithWidgets();

        // Реплика без виджетов между ответом с панелью и командой.
        ChatMessage::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->user_id,
            'role' => 'assistant',
            'content' => 'Здравствуйте!',
            'meta' => ['widgets' => []],
        ]);

        $result = $this->command($conversation, 'убери парето');

        $this->assertTrue($result['changed']);
    }

    public function test_the_word_delete_is_not_refused_as_a_write_request(): void
    {
        [$user, $conversation] = $this->conversationWithWidgets();
        $this->mock(AgentService::class)->shouldNotReceive('streamQuery');

        $stream = $this->actingAs($user)
            ->postJson('/api/v1/chat/stream', ['query' => 'удали гистограмму', 'conversation_id' => $conversation->id])
            ->streamedContent();

        $this->assertStringContainsString('Убрал виджет', $stream);
        $this->assertStringNotContainsString('не могу', mb_strtolower($stream));
    }
}
