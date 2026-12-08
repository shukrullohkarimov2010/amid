<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Вопрос-продолжение доходит до инструмента ЧЕРЕЗ АГЕНТА, а не только
 * разбирается планировщиком.
 *
 * Разбор и маршрут — разные вещи, и в этом проекте это уже проверено
 * дорого: инструменты работали, а маршрута к ним не было, и приёмка
 * по коду этого не видела. Планировщик может сколько угодно правильно
 * строить план продолжения — если AgentService не передаёт ему прошлый
 * вопрос, в чате по-прежнему будет «Я не понял, что именно посчитать».
 *
 * Поэтому здесь проверяется именно проводка: прошлый вопрос берётся
 * из истории диалога и доходит до аргументов вызванного инструмента.
 */
final class AgentResolvesFollowUpQuestionsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, mixed>> аргументы, с которыми звали инструмент */
    public array $calls = [];

    public function recordCall(array $arguments): void
    {
        $this->calls[] = $arguments;
    }

    private function agent(): AgentService
    {
        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                // Модель здесь ни при чём: план строит код, а изложение
                // ответа для этой проверки безразлично.
                return new LLMResponse(content: 'Выручка по складам приведена выше.', toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield '';
            }
        };

        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
        );

        $agent->registerTool($this->pivotTool());

        return $agent;
    }

    private function pivotTool(): BaseTool
    {
        return new class($this) extends BaseTool
        {
            public function __construct(private readonly AgentResolvesFollowUpQuestionsTest $test) {}

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'run_pivot_query',
                    description: 'Сводная таблица — подставной инструмент для проверки маршрута',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                $this->test->recordCall($arguments);

                return [
                    'success' => true,
                    'data' => [
                        'rows' => [
                            ['warehouse' => 'Гипермаркет Казань', 'revenue' => 1000.0],
                            ['warehouse' => 'Гипермаркет Уфа', 'revenue' => 900.0],
                        ],
                    ],
                ];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        };
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function historyAfter(string $question): array
    {
        return [
            'history' => [
                ['role' => 'user', 'content' => $question],
                ['role' => 'assistant', 'content' => 'Ответ на предыдущий вопрос.'],
            ],
        ];
    }

    public function test_a_follow_up_reaches_the_tool_with_the_previous_measure_and_period(): void
    {
        $agent = $this->agent();

        $agent->processQuery(
            query: 'а по складам',
            user: $this->admin(),
            options: $this->historyAfter('какая выручка по категориям за прошлый месяц'),
        );

        $this->assertNotEmpty(
            $this->calls,
            'инструмент не был вызван вовсе — прошлый вопрос до планировщика не дошёл',
        );

        $arguments = $this->calls[0];

        $this->assertSame(['warehouse'], $arguments['dimensions'] ?? null, 'разрез не сменился на запрошенный');
        $this->assertSame('last_month', $arguments['period'] ?? null, 'период прошлого вопроса потерян');

        // Точный состав показателей — дело планировщика (его задаёт и точка
        // зрения вопроса, и правила разбора), и он проверяется в
        // QueryPlannerContinuationTest. Здесь проверяется проводка: показатель
        // прошлого вопроса обязан доехать до инструмента.
        $this->assertContains('revenue', $arguments['measures'] ?? [], 'показатель прошлого вопроса потерян');
    }

    /**
     * То же самое потоковым путём.
     *
     * Живой чат ходит именно им (/chat/stream), и ветка эта — отдельная
     * копия того же порядка действий в AgentService. Правка, внесённая
     * в один путь и не внесённая в другой, даёт чат, поведение которого
     * зависит от способа вызова: в тестах верно, у человека — нет.
     */
    public function test_the_streaming_path_resolves_the_follow_up_too(): void
    {
        $agent = $this->agent();

        // Генератор обязан быть вычитан целиком: до первой итерации
        // тело метода не выполняется вовсе.
        iterator_to_array($agent->streamQuery(
            query: 'а по складам',
            user: $this->admin(),
            options: $this->historyAfter('какая выручка по категориям за прошлый месяц'),
        ));

        $this->assertNotEmpty(
            $this->calls,
            'в потоковом пути инструмент не вызван — прошлый вопрос до планировщика не дошёл',
        );

        $this->assertSame(['warehouse'], $this->calls[0]['dimensions'] ?? null);
        $this->assertSame('last_month', $this->calls[0]['period'] ?? null);
    }

    /**
     * Обратная проверка: без истории та же реплика инструмент не зовёт.
     *
     * Без неё тест выше прошёл бы и в том случае, если бы «а по складам»
     * разбиралось само по себе — то есть не проверял бы ничего из того,
     * ради чего написан.
     */
    public function test_the_same_phrase_without_history_calls_no_tool(): void
    {
        $agent = $this->agent();

        $agent->processQuery(
            query: 'а по складам',
            user: $this->admin(),
            options: [],
        );

        $this->assertSame(
            [],
            $this->calls,
            'без прошлого вопроса эту реплику разобрать не из чего — вызов инструмента означал бы угаданный разрез',
        );
    }
}
