<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\KnowsTheStores;
use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Analytics\SourceHealth;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Цикл «проверить и починить»: расхождение вопроса с посчитанным сначала чинится один раз, и только потом — уточнение.
 *
 * Модель выбирает вызов без названного в вопросе разреза; сторож это видит; приложение один раз перестраивает вызов
 * по названному в вопросе, исполняет тем же инструментом и снова проверяет. Сошлось — ответ с пометкой; не сошлось —
 * прежнее уточнение; отказ источника на перестроенном вызове — ответ о сбое, а не «не понял».
 */
final class MeaningRepairLoopTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;
    use RefreshDatabase;

    private const QUESTION = 'выручка по магазинам';

    public const ANSWER = 'Выручка по магазинам посчитана.';

    private const CLARIFICATION = 'Не получилось применить все условия запроса. Уточните, пожалуйста, разбивку по магазинам.';

    /** @var list<array<string, mixed>> аргументы каждого исполненного вызова инструмента */
    public array $executed = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('')]);
        config(['chat.planner_enabled' => false]);
        app(SourceHealth::class)->begin();

        $this->app->instance(KnowsTheAssortment::class, new FakeAssortment);
        $this->app->instance(KnowsTheStores::class, new FakeStores);
    }

    /**
     * @param  array<string, mixed>  $firstArguments  аргументы вызова, который «выбирает модель»
     * @param  Closure(array<string, mixed>, int): array<string, mixed>  $result  результат инструмента по аргументам и номеру вызова
     */
    private function agent(array $firstArguments, Closure $result): AgentService
    {
        $llm = new class($firstArguments) implements LLMDriver
        {
            private bool $asked = false;

            /** @param array<string, mixed> $firstArguments */
            public function __construct(private readonly array $firstArguments) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                if ($tools !== [] && ! $this->asked) {
                    $this->asked = true;

                    return new LLMResponse(content: '', toolCalls: [new ToolCall('call_1', 'run_pivot_query', $this->firstArguments)]);
                }

                return new LLMResponse(content: MeaningRepairLoopTest::ANSWER);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                if ($tools !== [] && ! $this->asked) {
                    $this->asked = true;

                    yield json_encode(['tool_calls' => [[
                        'id' => 'call_1',
                        'function' => ['name' => 'run_pivot_query', 'arguments' => json_encode($this->firstArguments)],
                    ]]]);

                    return;
                }

                yield MeaningRepairLoopTest::ANSWER;
            }
        };

        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
            planner: $this->plannerOn(),
        );

        $test = $this;

        $agent->registerTool(new class($test, $result) extends BaseTool
        {
            public function __construct(private readonly MeaningRepairLoopTest $test, private readonly Closure $result) {}

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'run_pivot_query',
                    description: 'Тестовый аналитический инструмент',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function authorized(?User $user): bool
            {
                return true;
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                $this->test->executed[] = $arguments;

                return ($this->result)($arguments, count($this->test->executed));
            }
        });

        return $agent;
    }

    /**
     * Результат, в котором разрез есть только тогда, когда его запросили.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function honest(array $arguments): array
    {
        $dimensions = $arguments['dimensions'] ?? [];

        return ['success' => true, 'data' => [
            'table' => 'sales',
            'measures' => ['revenue' => ['label' => 'Выручка']],
            'dimensions' => $dimensions,
            'rows' => $dimensions === [] ? [['revenue' => 1000.0]] : [['warehouse' => 'Север', 'revenue' => 1000.0]],
            'row_count' => 1,
            'conclusion' => 'Выручка получена.',
        ]];
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_a_missing_breakdown_is_repaired_once_and_the_answer_says_so(): void
    {
        $agent = $this->agent(['measures' => ['revenue']], fn (array $arguments): array => self::honest($arguments));

        $response = $agent->processQuery(self::QUESTION, $this->user());

        $this->assertCount(2, $this->executed, 'исходный вызов и одна перестройка');
        $this->assertSame(['warehouse'], $this->executed[1]['dimensions']);
        $this->assertSame(['revenue'], $this->executed[1]['measures']);
        $this->assertStringStartsWith('Первый расчёт не совпал с вопросом', $response->content);
        $this->assertStringContainsString('добавлена разбивка по магазинам', $response->content);
        $this->assertStringContainsString(self::ANSWER, $response->content);
        $this->assertStringNotContainsString('Не получилось применить', $response->content);
        $this->assertSame(['добавлена разбивка по магазинам'], $response->metadata['meaning_repair']['changes']);
        $this->assertSame(['warehouse'], $response->metadata['tool_calls'][0]->arguments['dimensions']);
        $this->assertCount(1, $response->metadata['tool_calls'], 'расчёт с неверным разрезом из ответа убран');
        $this->assertGreaterThan(0, $response->metadata['total_tool_calls']);
    }

    public function test_a_repair_that_still_does_not_match_gives_the_old_clarification_after_exactly_one_attempt(): void
    {
        $dimensionless = static fn (array $arguments): array => ['success' => true, 'data' => [
            'table' => 'sales', 'measures' => ['revenue' => []], 'dimensions' => [], 'rows' => [['revenue' => 1.0]], 'row_count' => 1,
        ]];

        $response = $this->agent(['measures' => ['revenue']], $dimensionless)->processQuery(self::QUESTION, $this->user());

        $this->assertCount(2, $this->executed, 'не более одной попытки на вопрос');
        $this->assertStringContainsString(self::CLARIFICATION, $response->content);
        $this->assertStringNotContainsString('уточнён автоматически', $response->content);
        $this->assertArrayNotHasKey('meaning_repair', $response->metadata);
    }

    public function test_the_repair_can_be_switched_off(): void
    {
        config(['chat.meaning_repair.enabled' => false]);

        $response = $this->agent(['measures' => ['revenue']], fn (array $arguments): array => self::honest($arguments))->processQuery(self::QUESTION, $this->user());

        $this->assertCount(1, $this->executed);
        $this->assertStringContainsString(self::CLARIFICATION, $response->content);
    }

    public function test_a_source_outage_on_the_repaired_call_is_reported_as_an_outage_not_as_a_misunderstanding(): void
    {
        $agent = $this->agent(['measures' => ['revenue']], fn (array $arguments, int $call): array => $call === 1
            ? self::honest($arguments)
            : ['success' => false, 'error' => 'Витрина недоступна.', 'code' => 'data_source_unavailable']);

        $response = $agent->processQuery(self::QUESTION, $this->user());

        $this->assertCount(2, $this->executed);
        $this->assertStringContainsString('Источник данных сейчас недоступен', $response->content);
        $this->assertStringNotContainsString('Не получилось применить', $response->content);
        $this->assertSame('clarification', $response->source);
        $this->assertSame('source_unavailable', $response->metadata['status']);
    }

    public function test_a_source_failure_noted_earlier_in_the_question_gives_a_failure_answer_not_a_clarification(): void
    {
        // Поиск названия или справочник отказал при разборе вопроса, и расхождение могло возникнуть из-за этого.
        $failing = function (array $arguments): array {
            app(SourceHealth::class)->note(DataSourceUnavailableException::clickHouse());

            return self::honest($arguments);
        };

        $response = $this->agent(['measures' => ['revenue']], $failing)->processQuery(self::QUESTION, $this->user());

        $this->assertCount(1, $this->executed, 'поверх сбоя источника вызов не перестраивается');
        $this->assertStringContainsString('Проверить не удалось', $response->content);
        $this->assertStringNotContainsString('Не получилось применить', $response->content);
        $this->assertSame('error', $response->source);
        $this->assertTrue($response->metadata['source_failure']);

        [$text] = $this->stream($this->agent(['measures' => ['revenue']], $failing), self::QUESTION);

        $this->assertStringContainsString('Проверить не удалось', $text);
        $this->assertStringNotContainsString('Не получилось применить', $text);
    }

    public function test_a_special_calculation_is_not_rebuilt(): void
    {
        $agent = $this->agent(['measures' => ['revenue'], 'share_of_whole' => true], fn (array $arguments): array => self::honest($arguments));

        $response = $agent->processQuery(self::QUESTION, $this->user());

        $this->assertCount(1, $this->executed);
        $this->assertStringContainsString(self::CLARIFICATION, $response->content);
    }

    public function test_a_repair_that_returns_no_rows_is_not_accepted(): void
    {
        $agent = $this->agent(['measures' => ['revenue']], fn (array $arguments, int $call): array => $call === 1
            ? self::honest($arguments)
            : ['success' => true, 'data' => ['table' => 'sales', 'measures' => ['revenue' => []], 'dimensions' => ['warehouse'], 'rows' => [], 'row_count' => 0]]);

        $response = $agent->processQuery(self::QUESTION, $this->user());

        $this->assertCount(2, $this->executed);
        $this->assertStringContainsString(self::CLARIFICATION, $response->content);
    }

    public function test_an_answer_that_matches_the_question_is_not_touched(): void
    {
        $agent = $this->agent(['measures' => ['revenue'], 'dimensions' => ['warehouse']], fn (array $arguments): array => self::honest($arguments));

        $response = $agent->processQuery(self::QUESTION, $this->user());

        $this->assertCount(1, $this->executed);
        $this->assertStringNotContainsString('уточнён автоматически', $response->content);
        $this->assertArrayNotHasKey('meaning_repair', $response->metadata);
    }

    public function test_the_same_repair_works_on_the_streaming_path(): void
    {
        $agent = $this->agent(['measures' => ['revenue']], fn (array $arguments): array => self::honest($arguments));

        [$text, $done] = $this->stream($agent, self::QUESTION);

        $this->assertCount(2, $this->executed);
        $this->assertSame(['warehouse'], $this->executed[1]['dimensions']);
        $this->assertStringStartsWith('Первый расчёт не совпал с вопросом', $text);
        $this->assertStringContainsString('добавлена разбивка по магазинам', $text);
        $this->assertStringContainsString(self::ANSWER, $text);
        $this->assertSame(['добавлена разбивка по магазинам'], $done['meaning_repair']['changes']);
        $this->assertSame('llm', $done['source']);
    }

    public function test_the_streaming_path_keeps_the_old_clarification_when_the_repair_does_not_help(): void
    {
        $agent = $this->agent(['measures' => ['revenue']], static fn (array $arguments): array => ['success' => true, 'data' => [
            'table' => 'sales', 'measures' => ['revenue' => []], 'dimensions' => [], 'rows' => [['revenue' => 1.0]], 'row_count' => 1,
        ]]);

        [$text, $done] = $this->stream($agent, self::QUESTION);

        $this->assertCount(2, $this->executed);
        $this->assertStringContainsString(self::CLARIFICATION, $text);
        $this->assertStringNotContainsString('уточнён автоматически', $text);
        $this->assertArrayNotHasKey('meaning_repair', $done);
    }

    public function test_the_streaming_path_reports_an_outage_on_the_repaired_call(): void
    {
        $agent = $this->agent(['measures' => ['revenue']], fn (array $arguments, int $call): array => $call === 1
            ? self::honest($arguments)
            : ['success' => false, 'error' => 'Витрина недоступна.', 'code' => 'data_source_unavailable']);

        [$text, $done] = $this->stream($agent, self::QUESTION);

        $this->assertStringContainsString('Источник данных сейчас недоступен', $text);
        $this->assertStringNotContainsString('Не получилось применить', $text);
        $this->assertSame('source_unavailable', $done['status']);
    }

    /**
     * @return array{0: string, 1: array<string, mixed>} текст, который видит пользователь, и итоговое событие
     */
    private function stream(AgentService $agent, string $question): array
    {
        $text = '';
        $done = [];

        foreach ($agent->streamQuery($question, $this->user()) as $event) {
            $payload = json_decode(substr($event, (int) strpos($event, 'data: ') + 6), true);

            if (str_starts_with($event, 'event: token') && is_array($payload)) {
                $text .= (string) ($payload['token'] ?? '');
            }

            if (str_starts_with($event, 'event: replace') && is_array($payload)) {
                $text = (string) ($payload['replace'] ?? '');
            }

            if (str_starts_with($event, 'event: done') && is_array($payload)) {
                $done = $payload;
            }
        }

        return [$text, $done];
    }
}
