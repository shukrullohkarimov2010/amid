<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Agent\UnappliedConditionGuard;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * «А сколько из них неактивных?» не получает общее число вместо ответа.
 *
 * Модель вызвала sku_count без отбора по is_active и заявила «данных нет»; приложение подставляло вывод
 * инструмента — «1 505 шт.» — как будто это и есть число неактивных. Подстановка допустима, только когда
 * условие вопроса отражено в вызове.
 */
class UnappliedConditionAnswerTest extends TestCase
{
    use RefreshDatabase;

    public const CONCLUSION = 'Итог по показателю «Количество артикулов»: 1 505,00 шт.';

    public const REFUSAL = 'По запросу данные не найдены.';

    private function agent(bool $callsTheTool = false): AgentService
    {
        $llm = new class($callsTheTool) implements LLMDriver
        {
            public function __construct(private bool $callsTheTool) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                if ($this->callsTheTool && $tools !== []) {
                    $this->callsTheTool = false;

                    return new LLMResponse(content: '', toolCalls: [
                        new ToolCall('c1', 'run_pivot_query', ['table' => 'products', 'measures' => ['sku_count']]),
                    ]);
                }

                return new LLMResponse(content: UnappliedConditionAnswerTest::REFUSAL, toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                if ($this->callsTheTool && $tools !== []) {
                    $this->callsTheTool = false;

                    yield json_encode(['tool_calls' => [[
                        'id' => 'c1',
                        'function' => ['name' => 'run_pivot_query', 'arguments' => json_encode(['table' => 'products', 'measures' => ['sku_count']])],
                    ]]]);

                    return;
                }

                yield UnappliedConditionAnswerTest::REFUSAL;
            }
        };

        $agent = new AgentService(llm: $llm, accessControl: app(AccessControlService::class), rag: app(RAGService::class));

        $agent->registerTool(new class extends BaseTool
        {
            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'run_pivot_query',
                    description: 'Тестовый аналитический инструмент',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return [
                    'success' => true,
                    'data' => ['rows' => [['sku_count' => 1505]], 'conclusion' => UnappliedConditionAnswerTest::CONCLUSION],
                ];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        });

        return $agent;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function skuCount(array $arguments = []): ToolCall
    {
        return new ToolCall('c1', 'run_pivot_query', ['table' => 'products', 'measures' => ['sku_count'], ...$arguments], [
            'success' => true,
            'data' => ['rows' => [['sku_count' => 1505]], 'conclusion' => self::CONCLUSION],
        ]);
    }

    private function answer(string $query, ToolCall ...$calls): string
    {
        $method = new ReflectionMethod(AgentService::class, 'answerFromExistingResults');
        $method->setAccessible(true);

        return $method->invoke($this->agent(), self::REFUSAL, array_values($calls), [], $query, []);
    }

    public function test_the_total_is_not_given_as_the_answer_about_inactive_items(): void
    {
        $text = $this->answer('А сколько из них неактивных?', $this->skuCount());

        $this->assertStringContainsString('неактивные', $text);
        $this->assertStringNotContainsString('1 505', $text);
        $this->assertStringNotContainsString('1505', $text);
        $this->assertTrue((new UnappliedConditionGuard)->isRefusal($text));
    }

    public function test_the_refusal_is_not_taken_for_a_missing_data_answer(): void
    {
        // Иначе дальнейшая проверка приняла бы честный отказ за «данных нет» и переспросила модель.
        $method = new ReflectionMethod(AgentService::class, 'looksLikeNoData');
        $method->setAccessible(true);

        $text = (new UnappliedConditionGuard)->refusal(['неактивные']);

        $this->assertFalse($method->invoke($this->agent(), $text));
    }

    public function test_a_threshold_that_was_never_applied_is_named_in_the_refusal(): void
    {
        $text = $this->answer('Сколько товаров дороже 1000?', $this->skuCount());

        $this->assertStringContainsString('«дороже 1000»', $text);
        $this->assertStringNotContainsString('1 505', $text);
    }

    public function test_the_conclusion_is_still_used_when_the_condition_was_applied(): void
    {
        $call = $this->skuCount(['filters' => [['column' => 'is_active', 'operator' => 'eq', 'value' => 0]]]);

        $this->assertSame(self::CONCLUSION, $this->answer('А сколько из них неактивных?', $call));
    }

    public function test_the_conclusion_is_still_used_for_a_question_without_a_condition(): void
    {
        $this->assertSame(self::CONCLUSION, $this->answer('Сколько товаров в номенклатуре?', $this->skuCount()));
    }

    public function test_the_model_answer_is_left_alone_when_it_did_not_refuse(): void
    {
        $method = new ReflectionMethod(AgentService::class, 'answerFromExistingResults');
        $method->setAccessible(true);

        $result = $method->invoke($this->agent(), 'Неактивных товаров нет.', [$this->skuCount()], [], 'А сколько из них неактивных?', []);

        $this->assertSame('Неактивных товаров нет.', $result);
    }

    public function test_a_period_in_the_question_does_not_count_as_a_condition(): void
    {
        $this->assertSame(self::CONCLUSION, $this->answer('Сколько товаров продано за июль?', $this->skuCount()));
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_the_chat_answer_is_the_honest_refusal_without_the_total(): void
    {
        $response = $this->agent(callsTheTool: true)->processQuery('А сколько из них неактивных?', $this->user());

        $this->assertTrue((new UnappliedConditionGuard)->isRefusal($response->content), $response->content);
        $this->assertStringContainsString('неактивные', $response->content);
        $this->assertStringNotContainsString('1 505', $response->content);
        $this->assertStringNotContainsString('нет данных', mb_strtolower($response->content));
    }

    public function test_the_streamed_answer_is_the_honest_refusal_without_the_total(): void
    {
        $events = iterator_to_array($this->agent(callsTheTool: true)->streamQuery('А сколько из них неактивных?', $this->user()), false);

        $shown = '';

        foreach ($events as $event) {
            if (str_starts_with($event, 'event: token') || str_starts_with($event, 'event: replace')) {
                $payload = json_decode(substr($event, (int) strpos($event, 'data: ') + 6), true);
                $shown .= (string) ($payload['token'] ?? $payload['replace'] ?? '');
            }
        }

        $stream = implode('', $events);

        $this->assertTrue((new UnappliedConditionGuard)->isRefusal($shown), $shown);
        $this->assertStringContainsString('неактивные', $shown);
        $this->assertStringContainsString('event: done', $stream);
        $this->assertStringNotContainsString('verification_failed', $stream);
        $this->assertStringNotContainsString('1 505', $stream);
        $this->assertStringNotContainsString('1505', $stream);
    }
}
