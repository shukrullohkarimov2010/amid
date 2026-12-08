<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Чат отвечает из одного активного источника: либо подключённая база (через витрину), либо
 * загруженный файл. Список инструментов для модели фильтруется по источнику, но этого мало:
 * модель может назвать инструмент, которого ей не предлагали, и вызов исполнялся бы, подмешав
 * числа другого источника под подписью первого. Поэтому правило действует и при исполнении.
 */
final class ToolsFollowTheActiveSourceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // Инструменты витрины предлагаются модели, только пока ClickHouse отвечает. Здесь проверяется выбор
        // источника, а не состояние сервера, поэтому ответ проверки живости задан заранее — тест не
        // зависит от того, запущен ли ClickHouse на машине, где его гоняют.
        Cache::put('clickhouse:health', true, 60);

        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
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

        $agent = new AgentService(llm: $llm, accessControl: app(AccessControlService::class), rag: app(RAGService::class));

        foreach (app(ToolRegistry::class)->all() as $tool) {
            $agent->registerTool($tool);
        }

        return $agent;
    }

    /** @return array<string, mixed> */
    private function execute(AgentService $agent, string $tool, array $arguments): array
    {
        $method = new ReflectionMethod(AgentService::class, 'executeToolWithGuard');

        return $method->invoke($agent, new ToolCall('c1', $tool, $arguments), $this->user, [], 'вопрос', '');
    }

    /** @return list<string> */
    private function offeredTo(AgentService $agent): array
    {
        $method = new ReflectionMethod(AgentService::class, 'getAuthorizedToolDefinitions');

        return array_map(static fn ($definition): string => $definition->name, $method->invoke($agent, $this->user));
    }

    public function test_a_warehouse_tool_is_refused_while_a_file_is_active(): void
    {
        UploadedDataset::factory()->create(['user_id' => $this->user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);

        $result = $this->execute($this->agent(), 'run_pivot_query', ['measures' => ['revenue']]);

        $this->assertFalse($result['success'] ?? true);
        $this->assertSame('wrong_source', $result['code'] ?? null);
        $this->assertStringContainsString('файл', (string) $result['error']);
    }

    public function test_a_file_tool_is_refused_while_the_connected_base_is_active(): void
    {
        $result = $this->execute($this->agent(), 'query_uploaded_file', ['dataset_id' => 1]);

        $this->assertFalse($result['success'] ?? true);
        $this->assertSame('wrong_source', $result['code'] ?? null);
        $this->assertStringContainsString('инструмент подключённой базы', (string) $result['error']);
    }

    public function test_the_list_offered_to_the_model_follows_the_same_rule(): void
    {
        $agent = $this->agent();

        $onBase = $this->offeredTo($agent);
        $this->assertContains('run_pivot_query', $onBase);
        $this->assertNotContains('query_uploaded_file', $onBase);

        UploadedDataset::factory()->create(['user_id' => $this->user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);

        $onFile = $this->offeredTo($agent);
        $this->assertContains('query_uploaded_file', $onFile);
        $this->assertNotContains('run_pivot_query', $onFile);
    }

    public function test_an_unclear_question_about_a_file_names_the_file_columns_not_the_shop_abilities(): void
    {
        UploadedDataset::factory()->create([
            'user_id' => $this->user->id,
            'is_active' => true,
            'original_name' => 'prices.xlsx',
            'expires_at' => now()->addDay(),
            'columns' => [['name' => 'artikul', 'label' => 'Артикул'], ['name' => 'status', 'label' => 'Статус']],
        ]);

        $cannotInterpret = (new \ReflectionClassConstant(AgentService::class, 'CANNOT_INTERPRET'))->getValue();
        $method = new ReflectionMethod(AgentService::class, 'withClarification');

        [$text, $clarification] = $method->invoke($this->agent(), $cannotInterpret, 'сколько строк', null, $this->user);

        $this->assertStringContainsString('prices.xlsx', $text);
        $this->assertStringContainsString('Артикул, Статус', $text);
        $this->assertStringNotContainsString('выручку, маржу', $text, 'Перечень возможностей магазина под файлом — неправда.');
        $this->assertSame([], $clarification['options'], 'Кнопки по витрине под файлом не нужны.');
    }

    public function test_calls_that_were_all_for_the_wrong_source_are_not_a_source_outage(): void
    {
        $method = new ReflectionMethod(AgentService::class, 'allCallsWereForTheWrongSource');
        $agent = $this->agent();

        $wrong = new ToolCall('c1', 'get_sales', [], ['success' => false, 'code' => 'wrong_source']);
        $outage = new ToolCall('c2', 'get_sales', [], ['success' => false, 'code' => 'data_source_unavailable']);

        $this->assertTrue($method->invoke($agent, [$wrong]));
        $this->assertFalse($method->invoke($agent, [$wrong, $outage]), 'Настоящий сбой источника нельзя выдать за «не тот источник».');
        $this->assertFalse($method->invoke($agent, []));
    }

    public function test_calls_rejected_as_invalid_are_not_a_source_outage_either(): void
    {
        $method = new ReflectionMethod(AgentService::class, 'allCallsWereForTheWrongSource');
        $agent = $this->agent();

        $invalid = new ToolCall('c1', 'query_uploaded_file', [], ['success' => false, 'code' => 'invalid_query']);
        $wrong = new ToolCall('c2', 'search_nomenclature', [], ['success' => false, 'code' => 'wrong_source']);
        $outage = new ToolCall('c3', 'query_uploaded_file', [], ['success' => false, 'code' => 'source_unavailable']);
        $answered = new ToolCall('c4', 'query_uploaded_file', [], ['success' => true, 'data' => ['rows' => []]]);

        $this->assertTrue($method->invoke($agent, [$invalid, $wrong]));
        $this->assertFalse($method->invoke($agent, [$invalid, $outage]), 'Настоящий сбой нельзя выдать за ошибку вопроса.');
        $this->assertFalse($method->invoke($agent, [$invalid, $answered]), 'Если хоть один вызов дал данные, ответ строится по ним.');
    }

    public function test_a_source_agnostic_tool_works_with_either_source(): void
    {
        $result = $this->execute($this->agent(), 'calculate', ['expression' => '15% от 2350000']);

        $this->assertNotSame('wrong_source', $result['code'] ?? null);

        UploadedDataset::factory()->create(['user_id' => $this->user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);

        $this->assertNotSame('wrong_source', $this->execute($this->agent(), 'calculate', ['expression' => '15% от 2350000'])['code'] ?? null);
    }

    /**
     * Прогон 120 вопросов: если планировщик вопрос не узнал, облачная модель зовёт справочные инструменты с угаданными
     * аргументами, получает пустоту и пишет «данные не найдены»; локальная вызовов не делает и уточняет. Утверждение
     * об отсутствии данных на угаданных вызовах ненадёжно, поэтому вместо него задаётся уточняющий вопрос.
     */
    public function test_no_data_from_calls_the_model_chose_itself_becomes_a_question(): void
    {
        $method = new ReflectionMethod(AgentService::class, 'noDataFromGuessedCalls');
        $agent = $this->agent();
        $guessed = [new ToolCall('c1', 'resolve_entity', [], ['success' => true, 'data' => ['matches' => []]])];
        $plan = new QueryPlan(tool: 'run_pivot_query', arguments: [], stage: '', rationale: '');

        $this->assertTrue($method->invoke($agent, [], false, $guessed, 'По запросу данные не найдены.'));

        // Планировщик вопрос узнал — пустой результат по его плану честный ноль, а не непонимание.
        $this->assertFalse($method->invoke($agent, [$plan], false, $guessed, 'По запросу данные не найдены.'));
        // Ответ с содержанием уточнять не заставляет.
        $this->assertFalse($method->invoke($agent, [], false, $guessed, 'Выручка за сентябрь — 567 530 026,89.'));
        // Вопросы по загруженному файлу: инструменты выбирает модель, планировщика там нет.
        $this->assertFalse($method->invoke($agent, [], true, $guessed, 'По запросу данные не найдены.'));
        // Вызовов не было вовсе — этот случай и так заканчивается уточнением.
        $this->assertFalse($method->invoke($agent, [], false, [], 'По запросу данные не найдены.'));
    }
}
