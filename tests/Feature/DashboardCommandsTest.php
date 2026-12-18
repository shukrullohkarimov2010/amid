<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Enums\FinishReason;
use App\Models\ChatMessage;
use App\Models\Dashboard;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Chat\DashboardCommands;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * «Собери дашборд…» в чате: просьба создать дашборд исполняется кодом до агента.
 *
 * Берётся идея Datavue — дашборд из слов в чате, — но состав проверяется по данным и правам автора, а вопрос
 * («как собрать дашборд?») и обычный вопрос о данных командой не считаются.
 */
final class DashboardCommandsTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot(static fn (): array => ScriptedPivotTool::byCategory());
        $this->app->instance(LLMDriver::class, new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse(content: json_encode(['title' => 'Продажи по категориям', 'widgets' => [
                    ['title' => 'Выручка', 'measure' => 'sales:revenue', 'chart_type' => 'kpi'],
                    ['title' => 'Выручка по категориям', 'measure' => 'sales:revenue', 'dimension' => 'category', 'chart_type' => 'doughnut'],
                ]], JSON_UNESCAPED_UNICODE), finishReason: FinishReason::Stop);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                return [];
            }
        });
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function requests(): array
    {
        return [
            'собери' => ['собери дашборд по продажам за месяц'],
            'создай' => ['Создай мне дашборд: продажи по категориям'],
            'с вежливостью' => ['пожалуйста, сделай новый дашборд по остаткам'],
            'построй' => ['построй интерактивный дашборд для продаж магазина 5'],
        ];
    }

    #[DataProvider('requests')]
    public function test_a_request_to_build_a_dashboard_creates_it_and_answers_with_a_link(string $query): void
    {
        $user = $this->userWithRole('admin');

        $command = $this->app->make(DashboardCommands::class)->handle($user, $query);

        $this->assertNotNull($command, $query);
        $dashboard = Dashboard::query()->firstOrFail();
        $this->assertSame($user->getKey(), $dashboard->user_id);
        $this->assertStringContainsString('Собрала дашборд', $command['reply']);
        $this->assertStringContainsString('](/dashboards/'.$dashboard->getKey().')', $command['reply']);
        $this->assertStringContainsString('2 виджета', $command['reply']);
        $this->assertSame('dashboard', $command['source']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notRequests(): array
    {
        return [
            'вопрос как' => ['как собрать дашборд?'],
            'вопрос о данных' => ['выручка по категориям за месяц'],
            'обсуждение' => ['что такое дашборд'],
            'не создание' => ['покажи дашборд продаж'],
            'удаление' => ['удали дашборд'],
        ];
    }

    #[DataProvider('notRequests')]
    public function test_questions_and_other_messages_go_on_to_the_agent(string $query): void
    {
        $this->assertNull($this->app->make(DashboardCommands::class)->handle($this->userWithRole('admin'), $query), $query);
        $this->assertSame(0, Dashboard::query()->count());
    }

    public function test_a_request_without_a_subject_asks_what_to_show_and_creates_nothing(): void
    {
        $command = $this->app->make(DashboardCommands::class)->handle($this->userWithRole('admin'), 'собери дашборд');

        $this->assertStringContainsString('Опишите, что показать', $command['reply']);
        $this->assertSame(0, Dashboard::query()->count());
    }

    public function test_an_impossible_request_is_answered_with_the_reason_not_with_an_empty_dashboard(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([]));

        $command = $this->app->make(DashboardCommands::class)->handle($this->userWithRole('admin'), 'собери дашборд по продажам за вчера');

        $this->assertStringContainsString('Не получилось собрать дашборд', $command['reply']);
        $this->assertSame(0, Dashboard::query()->count());
    }

    public function test_a_role_without_analytics_is_told_why(): void
    {
        $command = $this->app->make(DashboardCommands::class)->handle(User::factory()->create(), 'собери дашборд по продажам');

        $this->assertStringContainsString('роль не открывает аналитику', $command['reply']);
    }

    public function test_through_the_chat_endpoint_the_agent_is_not_called_and_the_answer_is_saved_with_the_link(): void
    {
        $user = $this->userWithRole('admin');
        $this->mock(AgentService::class)->shouldNotReceive('streamQuery');

        $content = $this->actingAs($user)->postJson('/api/v1/chat/stream', ['query' => 'собери дашборд по продажам по категориям'])
            ->assertOk()->streamedContent();

        $dashboard = Dashboard::query()->firstOrFail();
        $this->assertStringContainsString('event: token', $content);
        $this->assertStringContainsString('/dashboards/'.$dashboard->getKey(), str_replace('\\/', '/', $content));
        $this->assertStringContainsString('event: done', $content);
        $this->assertSame(1, ChatMessage::query()->where('role', 'assistant')->where('content', 'like', '%/dashboards/'.$dashboard->getKey().'%')->count());
    }
}
