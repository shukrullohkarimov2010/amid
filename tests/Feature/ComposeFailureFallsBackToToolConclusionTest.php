<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Enums\FinishReason;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Сборка ответа оборвалась — пользователь получает вывод инструментов, а не «нет инструмента».
 *
 * Живой чат: на «посмотри продажи номенклатуры … и сравни по магазинам» три вызова отработали
 * и построили виджеты, но рассуждающая облачная модель истратила все 400 токенов сборки на мысли
 * (stop=length, текста нет). Запасной путь отдал слово основному диалогу, где инструментов уже
 * не предлагают, и модель повторила строку из системной подсказки: «У меня нет инструмента для
 * ответа на этот вопрос» — рядом с готовыми виджетами.
 */
class ComposeFailureFallsBackToToolConclusionTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTION = 'дай рекомендации что закупать а что вывести из ассортимента';

    private const REFUSAL = 'У меня нет инструмента для ответа на этот вопрос.';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
    }

    /**
     * Модель: первый круг — вызов инструмента, дальше в диалоге — отказ из подсказки;
     * сборка ответа (chat) обрывается по лимиту без текста. Лимит токенов сборки запоминается.
     */
    private function agentWhoseComposeIsCutOff(?int &$composeLimit): AgentService
    {
        $llm = new class($composeLimit) implements LLMDriver
        {
            private int $turn = 0;

            public function __construct(private ?int &$composeLimit) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $this->composeLimit = $options['max_tokens'] ?? null;

                return new LLMResponse(content: '', toolCalls: [], finishReason: FinishReason::Length);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                if ($this->turn++ === 0) {
                    yield json_encode(['tool_calls' => [[
                        'id' => 'call_1',
                        'function' => [
                            'name' => 'abc_xyz_analysis',
                            'arguments' => json_encode(['dimension' => 'product_name', 'include_xyz' => false]),
                        ],
                    ]]], JSON_THROW_ON_ERROR);

                    return;
                }

                yield 'У меня нет инструмента для ответа на этот вопрос.';
            }
        };

        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
        );

        foreach (app(ToolRegistry::class)->all() as $tool) {
            $agent->registerTool($tool);
        }

        return $agent;
    }

    private function fakeWarehouse(): void
    {
        $rows = static fn (array $list): string => implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $list,
        ));

        Http::fake(function (Request $request) use ($rows) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date)')) {
                return Http::response($rows([[
                    'first_date' => '2025-01-01', 'last_date' => now()->format('Y-m-d'), 'rows' => 100000,
                ]]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response($rows([['updated_at' => now()->format('Y-m-d H:i:s')]]));
            }

            if (str_contains($sql, 'HAVING value > 0')) {
                return Http::response($rows([
                    ['item' => 'Лимонад Яблоко 2 л ПЭТ', 'value' => 355000.0],
                    ['item' => 'Лимонад Дюшес 1,5 л ПЭТ', 'value' => 310000.0],
                    ['item' => 'Лимонад Вишня 0,33 л ж/б', 'value' => 41000.0],
                ]));
            }

            return Http::response('');
        });
    }

    /**
     * @param  iterable<string>  $events
     */
    private function userSees(iterable $events): string
    {
        $text = '';

        foreach ($events as $event) {
            if (! str_starts_with($event, 'event: token')) {
                continue;
            }

            $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);

            if (is_array($payload) && is_string($payload['token'] ?? null)) {
                $text .= $payload['token'];
            }
        }

        return $text;
    }

    public function test_a_cut_off_compose_gives_the_tool_conclusion_not_the_prompt_refusal(): void
    {
        $this->fakeWarehouse();
        $limit = null;

        $agent = $this->agentWhoseComposeIsCutOff($limit);

        $seen = $this->userSees($agent->streamQuery(self::QUESTION, $this->user));

        $this->assertStringNotContainsString('нет инструмента', $seen);
        $this->assertStringContainsString('Лимонад Яблоко', $seen);
    }

    /**
     * Лимит сборки вмещает рассуждения модели: 400 токенов уходили на мысли целиком.
     */
    public function test_the_compose_limit_leaves_room_for_reasoning_tokens(): void
    {
        $this->fakeWarehouse();
        $limit = null;

        $agent = $this->agentWhoseComposeIsCutOff($limit);
        iterator_to_array($agent->streamQuery(self::QUESTION, $this->user));

        $this->assertNotNull($limit, 'Сборка ответа не вызывалась — тест не проверяет то, что должен.');
        $this->assertGreaterThanOrEqual(1500, $limit);

        $this->assertGreaterThanOrEqual(1500, (new ReflectionClassConstant(AgentService::class, 'COMPOSE_MAX_TOKENS'))->getValue());
    }
}
