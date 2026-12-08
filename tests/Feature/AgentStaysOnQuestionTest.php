<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Agent\WriteRequestDetector;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Агент не должен терять вопрос по дороге.
 *
 * Наблюдавшийся случай: на «сколько позиций в Казани и сколько закончилось»
 * первый же вызов вернул нужные счётчики, после чего модель трижды искала
 * шампунь — товар из примера в описании инструмента, — израсходовала круги
 * и ответила «По запросу данные не найдены». Пользователь при этом видел
 * график, построенный по тем самым данным, которых «не нашлось».
 *
 * Отсюда два рубежа, проверяемые здесь: повтор вызова не выполняется,
 * а отказ «данных нет» при непустом результате инструмента приводит
 * к переспросу с возвратом к исходному вопросу.
 */
class AgentStaysOnQuestionTest extends TestCase
{
    use RefreshDatabase;

    /** Ответ поддельной модели на обычный (не стриминговый) вызов. */
    private string $chatReply = '';

    /** @var list<array<int, array<string, mixed>>> */
    private array $seen = [];

    public function chatReply(): string
    {
        return $this->chatReply;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     */
    public function record(array $messages): void
    {
        $this->seen[] = $messages;
    }

    private function agent(): AgentService
    {
        $llm = new class($this) implements LLMDriver
        {
            public function __construct(private readonly AgentStaysOnQuestionTest $test) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $this->test->record($messages);

                return new LLMResponse(content: $this->test->chatReply(), toolCalls: []);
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

        $agent->registerTool($this->tool());

        return $agent;
    }

    private function tool(): BaseTool
    {
        return new class extends BaseTool
        {
            public int $calls = 0;

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'get_inventory',
                    description: 'Остатки по складам — тестовый инструмент',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                $this->calls++;

                return [
                    'success' => true,
                    'data' => ['total_skus' => 378, 'out_of_stock' => 30, 'warehouse' => 'Гипермаркет Казань'],
                ];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<int, ToolCall>  $previous
     * @return array<string, mixed>
     */
    private function callTool(AgentService $agent, array $arguments, array $previous): array
    {
        $method = new ReflectionMethod(AgentService::class, 'executeToolWithGuard');
        $method->setAccessible(true);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $method->invoke(
            $agent,
            new ToolCall('call_2', 'get_inventory', $arguments),
            $user,
            $previous,
            'сколько позиций в Казани',
        );
    }

    /**
     * Повтор того же вызова не выполняется: круги вызовов уходили на него,
     * а ответ оставался ненаписанным.
     */
    public function test_an_identical_repeated_call_is_not_executed_again(): void
    {
        $agent = $this->agent();
        $arguments = ['action' => 'stock_by_warehouse', 'warehouse' => 'Казань'];

        $first = $this->callTool($agent, $arguments, []);

        $this->assertTrue($first['success']);

        $previous = [new ToolCall('call_1', 'get_inventory', $arguments, $first)];
        $second = $this->callTool($agent, $arguments, $previous);

        $this->assertFalse($second['success']);
        $this->assertStringContainsString('уже вызывался', $second['error']);
    }

    /**
     * Другие аргументы — другой вопрос, такой вызов проходит.
     */
    public function test_the_same_tool_with_other_arguments_still_runs(): void
    {
        $agent = $this->agent();

        $previous = [new ToolCall(
            'call_1',
            'get_inventory',
            ['action' => 'stock_by_warehouse', 'warehouse' => 'Казань'],
            ['success' => true, 'data' => []],
        )];

        $result = $this->callTool($agent, ['action' => 'stock_by_warehouse', 'warehouse' => 'Москва'], $previous);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<int, ToolCall>  $toolCalls
     */
    private function reanchor(AgentService $agent, string $content, array $toolCalls): string
    {
        $method = new ReflectionMethod(AgentService::class, 'answerFromExistingResults');
        $method->setAccessible(true);

        return $method->invoke($agent, $content, $toolCalls, [], 'сколько позиций в Казани', []);
    }

    /**
     * Ключевая регрессия: «данные не найдены» при непустом результате
     * инструмента — это противоречие, а не ответ.
     */
    public function test_a_no_data_answer_is_retried_when_a_tool_returned_data(): void
    {
        $this->chatReply = 'В Казани 378 позиций, из них закончилось 30.';

        $agent = $this->agent();

        $result = $this->reanchor($agent, 'По запросу данные не найдены.', [
            new ToolCall('call_1', 'get_inventory', [], [
                'success' => true,
                'data' => ['total_skus' => 378, 'out_of_stock' => 30],
            ]),
        ]);

        $this->assertSame('В Казани 378 позиций, из них закончилось 30.', $result);
    }

    /**
     * Переспрос обязан вернуть модель к исходному вопросу и назвать
     * инструмент с данными — иначе она снова держится за последние
     * результаты в диалоге.
     */
    public function test_the_retry_names_the_question_and_the_tool(): void
    {
        $this->chatReply = 'В Казани 378 позиций.';

        $agent = $this->agent();

        $this->reanchor($agent, 'По запросу данные не найдены.', [
            new ToolCall('call_1', 'get_inventory', [], [
                'success' => true,
                'data' => ['total_skus' => 378],
            ]),
        ]);

        $sent = $this->seen[0] ?? [];
        $nudge = '';

        foreach ($sent as $message) {
            if (($message['role'] ?? '') === 'user') {
                $nudge = (string) $message['content'];
            }
        }

        $this->assertStringContainsString('get_inventory', $nudge);
        $this->assertStringContainsString('сколько позиций в Казани', $nudge);
    }

    /**
     * Пустой результат — достоверное «ничего не найдено». Переспрашивать
     * из-за него значит подталкивать модель к выдумке.
     */
    public function test_an_honest_no_data_answer_is_left_alone(): void
    {
        $this->chatReply = 'ПЕРЕСПРОС НЕ ДОЛЖЕН СЛУЧИТЬСЯ';

        $agent = $this->agent();

        $result = $this->reanchor($agent, 'По запросу данные не найдены.', [
            new ToolCall('call_1', 'get_inventory', [], [
                'success' => true,
                'data' => ['items' => [], 'total' => null],
            ]),
        ]);

        $this->assertSame('По запросу данные не найдены.', $result);
    }

    /**
     * Ошибка источника — тоже не повод переспрашивать: данных нет и взять
     * их неоткуда.
     */
    public function test_a_failed_tool_does_not_trigger_a_retry(): void
    {
        $this->chatReply = 'ПЕРЕСПРОС НЕ ДОЛЖЕН СЛУЧИТЬСЯ';

        $agent = $this->agent();

        $result = $this->reanchor($agent, 'У меня нет данных по этому запросу.', [
            new ToolCall('call_1', 'get_inventory', [], [
                'success' => false,
                'error' => 'Витрина недоступна',
                'code' => 'data_source_unavailable',
            ]),
        ]);

        $this->assertSame('У меня нет данных по этому запросу.', $result);
    }

    /**
     * Обычный ответ переспроса не вызывает — лишний вызов модели стоит
     * пользователю секунд ожидания.
     */
    public function test_a_normal_answer_is_untouched(): void
    {
        $this->chatReply = 'ПЕРЕСПРОС НЕ ДОЛЖЕН СЛУЧИТЬСЯ';

        $agent = $this->agent();

        $result = $this->reanchor($agent, 'В Казани 378 позиций.', [
            new ToolCall('call_1', 'get_inventory', [], [
                'success' => true,
                'data' => ['total_skus' => 378],
            ]),
        ]);

        $this->assertSame('В Казани 378 позиций.', $result);
        $this->assertSame([], $this->seen);
    }

    /**
     * Уточняющий вопрос опирается на предыдущую реплику.
     *
     * «Перечисли какие там» не содержит ни отдела, ни товара — они названы
     * репликой выше. Проверка происхождения смотрела только на текущий
     * вопрос и отклоняла правильный вызов: инструмент не отрабатывал,
     * и пользователь получал пустой ответ с одной подписью об источнике.
     */
    public function test_a_follow_up_question_may_rely_on_the_previous_turn(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        $method = new ReflectionMethod(AgentService::class, 'executeToolWithGuard');
        $method->setAccessible(true);

        $call = new ToolCall('c1', 'get_inventory', ['action' => 'stock_by_department', 'department' => 'Свежие продукты']);

        // Настоящий инструмент из реестра: проверку названий объявляет он сам,
        // а поддельный из этого файла её не заявляет.
        $agent = app(AgentService::class);

        $withoutContext = $method->invoke($agent, $call, $user, [], 'перечисли какие там', '');

        $this->assertFalse($withoutContext['success'] ?? true, 'Название ниоткуда должно отклоняться.');

        $withContext = $method->invoke(
            $agent,
            $call,
            $user,
            [],
            'перечисли какие там',
            'сколько всего предметов в отделе Свежие продукты?
В отделе 3000 позиций.',
        );

        // Успех вызова зависит от доступности 1С, а проверяется здесь другое:
        // отдел, названный репликой выше, больше не считается выдумкой.
        $this->assertStringNotContainsString(
            'этого нет ни в вопросе',
            (string) ($withContext['error'] ?? ''),
            'Отдел из предыдущей реплики отклонён как выдуманный.',
        );
    }

    /**
     * Просьба изменить данные не доходит до модели вовсе.
     *
     * Записи агент не сделает в любом случае — инструментов нет. Но ответ
     * «У меня нет данных по этому запросу», который получался прежде,
     * читается как неполадка, и пользователь пробует ещё раз другими
     * словами. Правило работы он должен услышать сразу и целиком.
     */
    public function test_a_write_request_never_reaches_the_model(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        $response = $this->agent()->processQuery('Удали товар MILK-00013 из 1С', $user);

        $this->assertSame(WriteRequestDetector::REFUSAL, $response->content);
        $this->assertSame([], $this->seen, 'Просьба об изменении ушла в модель.');
        $this->assertSame([], $this->chatCalls ?? []);
    }

    /**
     * Рассказ о возможностях не встаёт впереди данных.
     *
     * На «самый дорогой товар» модель начинала с проверки собственных
     * возможностей, тратила круг вызовов и до данных не доходила.
     */
    public function test_the_self_description_tool_waits_until_data_tools_have_run(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        $method = new ReflectionMethod(AgentService::class, 'executeToolWithGuard');
        $method->setAccessible(true);

        $agent = app(AgentService::class);
        $call = new ToolCall('c1', 'data_availability', []);

        $refused = $method->invoke($agent, $call, $user, [], 'самый дорогой товар?');

        $this->assertFalse($refused['success']);
        $this->assertSame('invalid_query', $refused['code']);

        // После результата инструмента данных — тот же вызов проходит.
        $afterData = $method->invoke($agent, $call, $user, [
            new ToolCall('c0', 'get_inventory', [], ['success' => true, 'data' => ['total_skus' => 10]]),
        ], 'самый дорогой товар?');

        $this->assertTrue($afterData['success'] ?? false, json_encode($afterData, JSON_UNESCAPED_UNICODE));
    }

    /**
     * На вопросе не о данных инструмент доступен сразу: «что ты умеешь» —
     * это как раз вопрос о возможностях.
     */
    public function test_the_self_description_tool_runs_first_on_a_question_about_the_agent(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        $method = new ReflectionMethod(AgentService::class, 'executeToolWithGuard');
        $method->setAccessible(true);

        $result = $method->invoke(
            app(AgentService::class),
            new ToolCall('c1', 'data_availability', []),
            $user,
            [],
            'что ты умеешь?',
        );

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Если модель и после переспроса настаивает на отсутствии данных,
     * её ответ остаётся: выдавливать из неё цифры нельзя.
     */
    public function test_a_second_refusal_is_respected(): void
    {
        $this->chatReply = 'По запросу данные не найдены.';

        $agent = $this->agent();

        $result = $this->reanchor($agent, 'По запросу данные не найдены.', [
            new ToolCall('call_1', 'get_inventory', [], [
                'success' => true,
                'data' => ['total_skus' => 378],
            ]),
        ]);

        $this->assertSame('По запросу данные не найдены.', $result);
    }
}
