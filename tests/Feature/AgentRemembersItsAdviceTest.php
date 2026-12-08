<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Models\Recommendation;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Агент отвечает за то, что уже посоветовал.
 *
 * Проверяется весь путь, а не отдельные части: совет, выданный в ответе,
 * попадает в журнал сам — без участия модели, — а при следующем таком же
 * вопросе к ответу приложением дописывается замер по прошлым советам.
 *
 * Обе половины держатся на приложении намеренно. Разбирать собственный
 * текст модели обратно в пары товар — магазин было бы гаданием, а доверять
 * ей пересказ парных чисел «было — стало» нельзя: достаточно переставить
 * их местами, чтобы сокращение недобора превратилось в рост.
 */
class AgentRemembersItsAdviceTest extends TestCase
{
    use RefreshDatabase;

    private const LAST_DATA_DATE = '2026-09-10';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * Витрина отвечает на замер: до совета недобор был, после — сократился.
     */
    private function warehouse(): void
    {
        Http::fake(function (Request $request) {
            $sql = $request->body();

            $answer = match (true) {
                str_contains($sql, 'min(date) AS first_date') => [
                    ['first_date' => '2023-08-14', 'last_date' => self::LAST_DATA_DATE, 'rows' => 500000],
                ],
                str_contains($sql, 'max(updated_at)') => [['updated_at' => '2026-09-10 03:15:00']],
                str_contains($sql, "date >= '2026-08-14'") => $this->pair(12000.0, 88000.0),
                str_contains($sql, "date >= '2026-07-17'") => $this->pair(97000.0, 15000.0),
                default => [],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $answer,
            )));
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pair(float $shortfall, float $fact): array
    {
        return [[
            'product_name' => 'Виски «Купаж» 0,5 л',
            'warehouse' => 'Гипермаркет Север',
            'fact_total' => $fact,
            'expected_total' => $fact + $shortfall,
            'shortfall' => $shortfall,
            'quantity_total' => 90.0,
            'months_with_sales' => 2,
        ]];
    }

    /**
     * Агент с подставной моделью и подставным разбором недобора.
     *
     * @param  list<list<string>>  $turns
     */
    private function agent(array $turns): AgentService
    {
        $llm = new class($turns) implements LLMDriver
        {
            private int $turn = 0;

            /** @param list<list<string>> $turns */
            public function __construct(private readonly array $turns) {}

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
                $chunks = $this->turns[$this->turn] ?? [''];
                $this->turn++;

                yield from $chunks;
            }
        };

        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
        );

        $agent->registerTool($this->underperformanceTool());

        return $agent;
    }

    private function underperformanceTool(): BaseTool
    {
        return new class extends BaseTool
        {
            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'analyze_underperformance',
                    description: 'Тестовый разбор недобора',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return [
                    'success' => true,
                    'data' => [
                        'found' => true,
                        'rows' => [[
                            'product_name' => 'Виски «Купаж» 0,5 л',
                            'sku' => 'ALCO-00001',
                            'category' => 'Алкогольная продукция',
                            'warehouse' => 'Гипермаркет Север',
                            'fact' => 15000.0,
                            'expected' => 115000.0,
                            'shortfall' => 100000.0,
                            'cause' => 'нет на полке',
                            'action' => 'довезти',
                        ]],
                        'period' => [
                            'start' => '2026-05-16',
                            'end' => '2026-08-13',
                            'label' => 'последние 90 дней',
                            'days' => 90,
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

    /**
     * @param  iterable<string>  $events
     */
    private function answerFrom(iterable $events): string
    {
        $answer = '';

        foreach ($events as $event) {
            if (! str_starts_with($event, 'event: token')) {
                continue;
            }

            $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);

            if (is_array($payload) && is_string($payload['token'] ?? null)) {
                $answer .= $payload['token'];
            }
        }

        return $answer;
    }

    /**
     * @return list<list<string>>
     */
    private function turns(): array
    {
        return [
            [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'analyze_underperformance', 'arguments' => '{}']]]])],
            ['Недобор по позиции «Виски «Купаж» 0,5 л» в «Гипермаркет Север» — ', '100 000 ', '₽. Причина: нет на полке.'],
        ];
    }

    /**
     * Совет записывается сам, без участия модели.
     */
    public function test_the_advice_in_an_answer_lands_in_the_journal(): void
    {
        $this->warehouse();
        $user = User::factory()->create();

        iterator_to_array($this->agent($this->turns())->streamQuery('где магазины недобирают по товарам?', $user));

        $saved = Recommendation::query()->firstOrFail();

        $this->assertSame('Виски «Купаж» 0,5 л', $saved->product_name);
        $this->assertSame('довезти', $saved->action);
        $this->assertSame('2026-08-13', $saved->period_end->format('Y-m-d'));
    }

    /**
     * При следующем таком же вопросе ответ несёт замер прошлого совета.
     */
    public function test_the_next_answer_reports_what_became_of_the_old_advice(): void
    {
        $this->warehouse();
        $user = User::factory()->create();

        // Совет месячной давности: витрина с тех пор доехала до 10 сентября.
        Recommendation::create([
            'user_id' => $user->id,
            'product_name' => 'Виски «Купаж» 0,5 л',
            'warehouse' => 'Гипермаркет Север',
            'cause' => 'нет на полке',
            'action' => 'довезти',
            'shortfall' => 97000.0,
            'fact' => 15000.0,
            'expected' => 112000.0,
            'period_start' => '2026-05-16',
            'period_end' => '2026-08-13',
        ]);

        $answer = $this->answerFrom(
            $this->agent($this->turns())->streamQuery('где магазины недобирают по товарам?', $user)
        );

        $this->assertStringContainsString('Что стало с прошлыми рекомендациями', $answer);
        $this->assertStringContainsString('недобор сократился', $answer);
        $this->assertStringContainsString('не доказанная причина', $answer);
    }

    /**
     * Вопрос не о недоборе — блока нет.
     *
     * Перечень советов месячной давности в конце ответа про выручку был бы
     * не отчётом, а навязчивостью.
     */
    public function test_an_unrelated_question_gets_no_ledger(): void
    {
        $this->warehouse();
        $user = User::factory()->create();

        Recommendation::create([
            'user_id' => $user->id,
            'product_name' => 'Виски «Купаж» 0,5 л',
            'warehouse' => 'Гипермаркет Север',
            'cause' => 'нет на полке',
            'action' => 'довезти',
            'shortfall' => 97000.0,
            'fact' => 15000.0,
            'expected' => 112000.0,
            'period_start' => '2026-05-16',
            'period_end' => '2026-08-13',
        ]);

        $answer = $this->answerFrom(
            $this->agent([['Здравствуйте! Чем помочь?']])->streamQuery('привет', $user)
        );

        $this->assertStringNotContainsString('Что стало с прошлыми рекомендациями', $answer);
    }
}
