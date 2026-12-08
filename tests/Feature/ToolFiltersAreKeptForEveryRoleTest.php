<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericComparator;
use App\Services\Verification\NumericProvenanceChecker;
use App\Services\Verification\ResponseValidator;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Фильтры «категория» и «склад» доходят до инструмента у любой роли.
 *
 * Перед запуском инструмента они молча удалялись у ролей без прав view_all_warehouses и view_all_categories
 * (второго права в системе нет вовсе), и «ABC по категории Молочка» у маркетолога считалось по всему ассортименту.
 * Фильтр только сужает выборку; удалённый, он расширял её.
 */
class ToolFiltersAreKeptForEveryRoleTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed>|null */
    private ?array $received = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
    }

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

        $test = $this;

        $agent->registerTool(new class($test) extends BaseTool
        {
            protected string $permission = 'module.analytics';

            public function __construct(private readonly ToolFiltersAreKeptForEveryRoleTest $test) {}

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'analyze_average_check',
                    description: 'Средний чек',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                $this->test->capture($arguments);

                return ['success' => true, 'data' => ['rows' => []]];
            }
        });

        return $agent;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function capture(array $arguments): void
    {
        $this->received = $arguments;
    }

    /**
     * @return array<string, mixed>
     */
    private function callTool(User $user): array
    {
        $method = new ReflectionMethod(AgentService::class, 'executeToolWithGuard');
        $method->setAccessible(true);

        return $method->invoke(
            $this->agent(),
            new ToolCall('c1', 'analyze_average_check', ['category' => 'Молочка', 'warehouse' => 'Центральный']),
            $user,
            [],
            'средний чек по категории Молочка на складе Центральный',
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function analyticsRoles(): array
    {
        return [
            'marketer' => [WorkspaceRole::Marketer->value],
            'financial analyst' => [WorkspaceRole::FinancialAnalyst->value],
            'admin' => [WorkspaceRole::Admin->value],
        ];
    }

    #[DataProvider('analyticsRoles')]
    public function test_the_category_and_warehouse_filters_reach_the_tool(string $role): void
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        $result = $this->callTool($user);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('Молочка', $this->received['category'] ?? null);
        $this->assertSame('Центральный', $this->received['warehouse'] ?? null);
    }

    public function test_a_role_without_the_module_is_still_refused_before_the_tool_runs(): void
    {
        $user = User::factory()->create();
        $user->assignRole(WorkspaceRole::Client->value);

        $result = $this->callTool($user);

        $this->assertFalse($result['success']);
        $this->assertNull($this->received);
    }
}
