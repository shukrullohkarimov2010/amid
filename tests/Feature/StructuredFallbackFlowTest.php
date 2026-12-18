<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\KnowsTheStores;
use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Analytics\SourceHealth;
use App\Services\Analytics\UsageStats;
use App\Services\Authorization\AccessControlService;
use App\Services\Chat\ConversationService;
use App\Services\Evaluation\NoLlmDriver;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use App\Support\QuerySources;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Запасной путь «структурный запрос» от вопроса до ответа.
 *
 * Правила вопрос не поняли, и вместо ответа осталось бы «не понял»: модель один раз предлагает структуру запроса, код
 * проверяет её, исполняет готовым инструментом, прогоняет сторожа и помечает ответ.
 */
final class StructuredFallbackFlowTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;
    use RefreshDatabase;

    public const ANSWER = 'Выручка по категориям посчитана.';

    private const QUESTION = 'покажи выручку по категориям для молока';

    /** @var list<array<string, mixed>> аргументы каждого исполненного вызова инструмента */
    public array $executed = [];

    /** Сколько раз модель просили предложить структуру запроса */
    public int $structureRequests = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('')]);
        config(['chat.planner_enabled' => false, 'chat.ai_fallback.enabled' => true]);
        app(SourceHealth::class)->begin();

        $this->app->instance(KnowsTheAssortment::class, new FakeAssortment);
        $this->app->instance(KnowsTheStores::class, new FakeStores);
    }

    private function proposal(array $overrides = []): string
    {
        return (string) json_encode($overrides + [
            'understood' => true,
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'period' => null,
            'filters' => [['column' => 'product_name', 'value' => 'молока', 'exclude' => false]],
            'order_by' => null,
            'order_direction' => null,
            'limit' => null,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>|null  $result  результат инструмента; по умолчанию честный
     */
    private function agent(LLMDriver|string $model, ?Closure $result = null): AgentService
    {
        $test = $this;

        $llm = $model instanceof LLMDriver ? $model : new class($test, $model) implements LLMDriver
        {
            public function __construct(private readonly StructuredFallbackFlowTest $test, private readonly string $proposal) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                if (str_contains((string) ($messages[0]['content'] ?? ''), 'СТРУКТУРУ запроса')) {
                    $this->test->structureRequests++;

                    return new LLMResponse(content: $this->proposal);
                }

                // Модель с инструментами ничего не выбирает: правила не поняли вопрос, а свободный выбор модели не помог.
                return new LLMResponse(content: $tools === [] ? StructuredFallbackFlowTest::ANSWER : 'Не уверен, что делать.');
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield 'Не уверен, что делать.';
            }
        };

        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
            planner: $this->plannerOn(),
        );

        $agent->registerTool(new class($test, $result) extends BaseTool
        {
            public function __construct(private readonly StructuredFallbackFlowTest $test, private readonly ?Closure $result) {}

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(name: 'run_pivot_query', description: 'Тестовый инструмент', inputSchema: ['type' => 'object', 'properties' => []]);
            }

            public function authorized(?User $user): bool
            {
                return true;
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                $this->test->executed[] = $arguments;

                if ($this->result !== null) {
                    return ($this->result)($arguments);
                }

                $dimensions = $arguments['dimensions'] ?? [];

                return ['success' => true, 'data' => [
                    'table' => $arguments['table'] ?? 'sales',
                    'measures' => array_fill_keys($arguments['measures'], ['label' => 'Показатель']),
                    'dimensions' => $dimensions,
                    'rows' => [['category' => 'Молочные продукты', 'revenue' => 1000.0]],
                    'row_count' => 1,
                    'conclusion' => 'Выручка получена.',
                ]];
            }
        });

        return $agent;
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_a_question_the_rules_did_not_understand_is_answered_by_the_checked_structure(): void
    {
        $response = $this->agent($this->proposal())->processQuery(self::QUESTION, $this->user());

        $this->assertSame(1, $this->structureRequests, 'один вызов модели на вопрос');
        $this->assertCount(1, $this->executed);
        $this->assertSame('sales', $this->executed[0]['table']);
        $this->assertSame(['revenue'], $this->executed[0]['measures']);
        $this->assertSame(['category'], $this->executed[0]['dimensions']);
        $this->assertSame('product_name', $this->executed[0]['filters'][0]['column']);
        $this->assertSame('structured_fallback', $response->source);
        $this->assertStringStartsWith('Вопрос не удалось разобрать по правилам', $response->content);
        $this->assertStringContainsString('разобрала языковая модель', $response->content);
        $this->assertStringContainsString('показатель: «Выручка»', $response->content);
        $this->assertStringContainsString(self::ANSWER, $response->content);
        $this->assertSame('ok', $response->metadata['status']);
        $this->assertContains('разрез: «Категория»', $response->metadata['structured_fallback']['summary']);
        $this->assertGreaterThan(0, $response->metadata['total_tool_calls']);
    }

    public function test_the_source_is_kept_by_the_statistics_and_has_its_own_label(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->create(['user_id' => $user->id]);
        $service = app(ConversationService::class);
        $service->append($conversation, $user, 'user', 'Вопрос про выручку');
        $service->append($conversation, $user, 'assistant', 'Ответ', ['source' => 'structured_fallback', 'execution_time_ms' => 100]);

        $recent = (new UsageStats)->recent(5)->first();

        $this->assertSame('structured_fallback', $recent->source);
        $this->assertSame('Разбор моделью, проверено кодом', QuerySources::label($recent->source));
        $this->assertNotSame('', QuerySources::color($recent->source));
        $this->assertSame('', QuerySources::badge($recent->source), 'метка зелёная: ответ по данным');
    }

    public function test_a_proposal_that_fails_a_check_leaves_the_old_clarification(): void
    {
        $response = $this->agent($this->proposal(['measures' => ['net_profit']]))->processQuery(self::QUESTION, $this->user());

        $this->assertSame(1, $this->structureRequests);
        $this->assertSame([], $this->executed, 'выдуманный показатель не доходит до инструмента');
        $this->assertSame('clarification', $response->source);
        $this->assertStringNotContainsString('разобрала языковая модель', $response->content);
    }

    public function test_a_proposal_that_the_guard_rejects_leaves_the_old_clarification(): void
    {
        // Вопрос просит разбивку по категориям, а модель её не предложила: сторож видит расхождение, ответа по такому расчёту нет.
        $response = $this->agent($this->proposal(['dimensions' => []]))->processQuery(self::QUESTION, $this->user());

        $this->assertCount(1, $this->executed);
        $this->assertSame('clarification', $response->source);
        $this->assertStringNotContainsString('разобрала языковая модель', $response->content);
        $this->assertArrayNotHasKey('structured_fallback', $response->metadata);
    }

    public function test_an_empty_result_of_the_proposed_query_is_not_an_answer(): void
    {
        $empty = static fn (array $arguments): array => ['success' => true, 'data' => ['table' => 'sales', 'measures' => ['revenue' => []], 'dimensions' => ['category'], 'rows' => [], 'row_count' => 0]];

        $response = $this->agent($this->proposal(), $empty)->processQuery(self::QUESTION, $this->user());

        $this->assertCount(1, $this->executed);
        $this->assertSame('clarification', $response->source);
    }

    public function test_a_source_failure_on_the_proposed_query_is_not_dressed_up_as_an_answer(): void
    {
        $down = static fn (array $arguments): array => ['success' => false, 'error' => 'Витрина недоступна.', 'code' => 'data_source_unavailable'];

        $response = $this->agent($this->proposal(), $down)->processQuery(self::QUESTION, $this->user());

        $this->assertNotSame('structured_fallback', $response->source);
        $this->assertStringNotContainsString('разобрала языковая модель', $response->content);
    }

    public function test_the_path_can_be_switched_off(): void
    {
        config(['chat.ai_fallback.enabled' => false]);

        $response = $this->agent($this->proposal())->processQuery(self::QUESTION, $this->user());

        $this->assertSame(0, $this->structureRequests);
        $this->assertSame([], $this->executed);
        $this->assertSame('clarification', $response->source);
    }

    public function test_without_a_real_model_the_path_does_not_exist_and_the_answer_does_not_change(): void
    {
        $answers = [];

        foreach ([true, false] as $enabled) {
            config(['chat.ai_fallback.enabled' => $enabled]);

            $driver = new NoLlmDriver;
            $response = $this->agent($driver)->processQuery(self::QUESTION, $this->user());

            $answers[] = [$response->content, $response->source, $driver->refusedCalls(), $this->executed];
        }

        $this->assertSame($answers[0], $answers[1], 'драйвер «без модели»: ни одной реплики оценочного прогона путь не меняет');
        $this->assertSame([], $this->executed);
    }

    public function test_the_streaming_path_without_a_real_model_is_the_same_with_the_path_on_or_off(): void
    {
        // На потоковом пути «без модели» вопрос доходит до места, где запасной путь мог бы спросить модель: он не спрашивает.
        $runs = [];

        foreach ([true, false] as $enabled) {
            config(['chat.ai_fallback.enabled' => $enabled]);

            $driver = new NoLlmDriver;
            $events = array_map(
                static fn (string $event): string => (string) preg_replace('/"execution_time_ms":\d+/', '"execution_time_ms":0', $event),
                iterator_to_array($this->agent($driver)->streamQuery(self::QUESTION, $this->user()), false),
            );

            $runs[] = [$events, $driver->refusedCalls(), $this->executed];
        }

        $this->assertSame($runs[0], $runs[1]);
        $this->assertGreaterThan(0, $runs[0][1], 'вопрос дошёл до обращений к модели: проверка не пустая');
        $this->assertSame([], $this->executed);
    }

    public function test_the_streaming_path_gives_the_same_answer_and_marks_it(): void
    {
        $agent = $this->agent($this->proposal());

        $events = iterator_to_array($agent->streamQuery(self::QUESTION, $this->user()), false);
        $text = '';
        $done = [];
        $stages = [];

        foreach ($events as $event) {
            $payload = json_decode(substr($event, (int) strpos($event, 'data: ') + 6), true);

            if (str_starts_with($event, 'event: token') && is_array($payload)) {
                $text .= (string) ($payload['token'] ?? '');
            }

            if (str_starts_with($event, 'event: replace') && is_array($payload)) {
                $text = (string) ($payload['replace'] ?? '');
            }

            if (str_starts_with($event, 'event: stage') && is_array($payload) && ($payload['id'] ?? '') === 'structure') {
                $stages[] = $payload['status'];
            }

            if (str_starts_with($event, 'event: done') && is_array($payload)) {
                $done = $payload;
            }
        }

        $this->assertSame(1, $this->structureRequests);
        $this->assertCount(1, $this->executed);
        $this->assertSame(['running', 'done'], $stages);
        $this->assertStringStartsWith('Вопрос не удалось разобрать по правилам', $text);
        $this->assertStringContainsString(self::ANSWER, $text);
        $this->assertSame('structured_fallback', $done['source']);
        $this->assertSame('ok', $done['status']);
        $this->assertContains('показатель: «Выручка»', $done['structured_fallback']['summary']);
    }

    public function test_the_streaming_path_keeps_the_old_clarification_when_the_proposal_is_rejected(): void
    {
        $agent = $this->agent($this->proposal(['table' => 'secret_table']));

        $done = [];

        foreach ($agent->streamQuery(self::QUESTION, $this->user()) as $event) {
            if (str_starts_with($event, 'event: done')) {
                $done = json_decode(substr($event, (int) strpos($event, 'data: ') + 6), true);
            }
        }

        $this->assertSame(1, $this->structureRequests);
        $this->assertSame([], $this->executed);
        $this->assertSame('clarification', $done['source']);
    }
}
