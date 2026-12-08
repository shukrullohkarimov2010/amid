<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\LlmConnectionException;
use App\Models\User;
use App\Services\Agent\AgentResponse;
use App\Services\Agent\AgentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * API-вход /api/v1/chat/ask отвечает так же, как чат в браузере — через агента.
 *
 * Раньше у него был «быстрый путь»: любой вопрос со словом «сколько», «склад»
 * или «остатки» уходил не агенту, а прямо в поиск по номенклатуре 1С, причём
 * поисковой строкой служил весь текст вопроса. «Сколько выручка за июль»
 * получала «У меня нет данных по этому запросу» при полной витрине, а вопрос
 * об остатках — «источник недоступен», пока 1С не отвечала, хотя витрина
 * отвечала. Ни планировщик, ни разбор периода, ни проверки агента до такого
 * ответа не доходили.
 */
class ApiAskUsesTheAgentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function countingQuestions(): array
    {
        return [
            'сколько' => ['сколько выручка за июль 2026'],
            'склад' => ['какая выручка по складу Север'],
            'остатки' => ['покажи остатки молока'],
            'артикул' => ['артикул MILK-00011 сколько продали'],
        ];
    }

    #[DataProvider('countingQuestions')]
    public function test_a_stock_or_counting_word_does_not_bypass_the_agent(string $question): void
    {
        $user = $this->admin();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->once()
            ->andReturn(new AgentResponse(
                content: 'Ответ агента без чисел.',
                source: 'llm',
                userId: $user->id,
                query: $question,
                executionTimeMs: 1,
                metadata: [],
            ));

        $this->actingAs($user)
            ->postJson('/api/v1/chat/ask', ['query' => $question])
            ->assertOk()
            ->assertJsonPath('content', 'Ответ агента без чисел.');
    }

    public function test_the_test_hook_in_the_query_text_does_nothing(): void
    {
        $user = $this->admin();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->once()
            ->andReturn(new AgentResponse(
                content: 'Ответ агента без чисел.',
                source: 'llm',
                userId: $user->id,
                query: 'x',
                executionTimeMs: 1,
                metadata: [],
            ));

        // Тестовый крючок simulate=… в тексте вопроса не должен ничего менять
        // в боевом обработчике.
        $this->actingAs($user)
            ->postJson('/api/v1/chat/ask', ['query' => 'сколько молока simulate=error'])
            ->assertOk()
            ->assertJsonPath('content', 'Ответ агента без чисел.');
    }

    public function test_an_unavailable_source_is_a_503_with_the_standard_message(): void
    {
        $user = $this->admin();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->andThrow(new DataSourceUnavailableException('ClickHouse down'));

        $this->actingAs($user)
            ->postJson('/api/v1/chat/ask', ['query' => 'Покажи выручку'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'datasource_unavailable')
            ->assertJsonPath('error', DataSourceUnavailableException::userMessage());
    }

    public function test_an_unavailable_model_is_a_503(): void
    {
        $user = $this->admin();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->andThrow(new LlmConnectionException('Connection refused'));

        $this->actingAs($user)
            ->postJson('/api/v1/chat/ask', ['query' => 'Привет'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'llm_unavailable');
    }
}
