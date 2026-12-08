<?php

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Живая матрица ролей нашла: когда план закрыт для роли, модели оставались
 * инструменты роли, и она отвечала пересказом своего списка («в вашем списке
 * отсутствует get_sales»). Отказ по правам обязан прийти от приложения.
 */
function agentWithClosedPivot(object $probe): AgentService
{
    $llm = new class($probe) implements LLMDriver
    {
        public function __construct(private readonly object $probe) {}

        public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
        {
            $this->probe->modelCalls++;

            return new LLMResponse(content: 'В вашем списке инструментов отсутствует get_sales.', toolCalls: []);
        }

        public function embed(string $text): array
        {
            return [];
        }

        public function stream(array $messages, array $tools = []): iterable
        {
            $this->probe->modelCalls++;

            yield 'В вашем списке инструментов отсутствует get_sales.';
        }
    };

    $agent = new AgentService($llm, app(AccessControlService::class), app(RAGService::class));

    $agent->registerTool(new class extends BaseTool
    {
        public function definition(): ToolCallDefinition
        {
            return new ToolCallDefinition(
                name: 'run_pivot_query',
                description: 'Сводная таблица — закрыта для роли в этом тесте',
                inputSchema: ['type' => 'object', 'properties' => []],
            );
        }

        public function execute(array $arguments, ?User $user = null): array
        {
            return ['success' => true, 'data' => ['rows' => []]];
        }

        public function authorized(?User $user): bool
        {
            return false;
        }
    });

    return $agent;
}

test('a question closed for the role is refused by the application, not by the model', function () {
    $probe = new stdClass;
    $probe->modelCalls = 0;

    $user = User::factory()->create();
    $user->assignRole('category-manager');

    $response = agentWithClosedPivot($probe)->processQuery('какая выручка по категориям за прошлый месяц', $user);

    expect($response->content)->toContain('недоступны для вашей роли')
        ->and($response->content)->not->toContain('get_sales')
        ->and($probe->modelCalls)->toBe(0);
});

test('the streaming path refuses the same way', function () {
    $probe = new stdClass;
    $probe->modelCalls = 0;

    $user = User::factory()->create();
    $user->assignRole('category-manager');

    $stream = '';

    foreach (agentWithClosedPivot($probe)->streamQuery('какая выручка по категориям за прошлый месяц', $user) as $chunk) {
        $stream .= $chunk;
    }

    expect($stream)->toContain('недоступны для вашей роли')
        ->and($stream)->not->toContain('get_sales')
        ->and($probe->modelCalls)->toBe(0);
});

/**
 * Менеджер категорий без закреплённых категорий: инструмент отказывает кодом no_categories, и пользователь
 * получает понятную причину — не «источник недоступен» и не ложный ноль.
 */
function agentWithPivotRefusingForNoCategories(object $probe): AgentService
{
    $agent = agentWithClosedPivot($probe);

    $agent->registerTool(new class extends BaseTool
    {
        public function definition(): ToolCallDefinition
        {
            return new ToolCallDefinition(
                name: 'run_pivot_query',
                description: 'Сводная таблица — отказывает: категории не закреплены',
                inputSchema: ['type' => 'object', 'properties' => []],
            );
        }

        public function execute(array $arguments, ?User $user = null): array
        {
            return ['success' => false, 'error' => 'За пользователем не закреплено ни одной категории.', 'code' => 'no_categories'];
        }

        public function authorized(?User $user): bool
        {
            return true;
        }
    });

    return $agent;
}

test('a manager without pinned categories is told why, not that the source is down', function () {
    $probe = new stdClass;
    $probe->modelCalls = 0;

    $user = User::factory()->create();
    $user->assignRole('category-manager');

    $response = agentWithPivotRefusingForNoCategories($probe)->processQuery('какая выручка по категориям за прошлый месяц', $user);

    expect($response->content)->toContain('не закреплено ни одной категории')
        ->and($response->content)->toContain('Это не значит, что продаж нет')
        ->and($response->content)->not->toContain('временно недоступен')
        ->and($probe->modelCalls)->toBe(0);
});

test('the streaming path gives the same reason', function () {
    $probe = new stdClass;
    $probe->modelCalls = 0;

    $user = User::factory()->create();
    $user->assignRole('category-manager');

    $stream = '';

    foreach (agentWithPivotRefusingForNoCategories($probe)->streamQuery('какая выручка по категориям за прошлый месяц', $user) as $chunk) {
        $stream .= $chunk;
    }

    expect($stream)->toContain('не закреплено ни одной категории')
        ->and($stream)->not->toContain('временно недоступен')
        ->and($probe->modelCalls)->toBe(0);
});
