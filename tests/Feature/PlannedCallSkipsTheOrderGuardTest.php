<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\DescribesTheAgent;
use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericComparator;
use App\Services\Verification\NumericProvenanceChecker;
use App\Services\Verification\ResponseValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Вызов, запланированный кодом, не блокируется защитой от выбора модели.
 *
 * Правило «на вопросе о данных справочный инструмент не идёт вперёд
 * инструментов данных» придумано для модели, которая по своей воле начинала
 * с проверки собственных возможностей. Планировщик же ставит такой вызов
 * первым намеренно — на вопрос «насколько свежие данные» отвечает именно он, —
 * и правило отклоняло его: слово «данные» делало вопрос «вопросом о данных».
 * Пользователь получал «я не понял», хотя вопрос был понят и план составлен.
 */
class PlannedCallSkipsTheOrderGuardTest extends TestCase
{
    use RefreshDatabase;

    private function agent(): AgentService
    {
        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse(content: '', toolCalls: []);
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
            responseValidator: new ResponseValidator(
                new AnswerExtractor,
                new NumericComparator,
                new NumericProvenanceChecker(new AnswerExtractor),
            ),
        );

        $agent->registerTool(new class extends BaseTool implements DescribesTheAgent
        {
            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'data_availability',
                    description: 'Состояние источников',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return ['success' => true, 'data' => ['fresh' => true]];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        });

        return $agent;
    }

    /**
     * @return array<string, mixed>
     */
    private function guarded(AgentService $agent, bool $planned): array
    {
        $method = new ReflectionMethod($agent, 'executeToolWithGuard');
        $method->setAccessible(true);

        return $method->invoke(
            $agent,
            new ToolCall('c1', 'data_availability', []),
            null,
            [],
            'насколько свежие данные',
            '',
            $planned,
        );
    }

    public function test_the_model_still_cannot_start_with_the_self_description_tool(): void
    {
        $result = $this->guarded($this->agent(), planned: false);

        $this->assertFalse($result['success']);
    }

    public function test_the_planner_can(): void
    {
        $result = $this->guarded($this->agent(), planned: true);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['fresh']);
    }
}
