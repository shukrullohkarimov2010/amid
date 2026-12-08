<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\Http\Controllers\Api\AgentChatController;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\ToolRegistry;
use App\Services\Verification\DataVerificationLayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Агент-аналитик в чате: рекомендации и вопросы о рынке.
 *
 * Проверяется то, что не должно зависеть от модели: выдуманное число в рекомендации не доходит до пользователя,
 * пояснение про интернет дописывает приложение, а просьба изменить данные по-прежнему отказывается раньше всего.
 */
final class AnalystAgentFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake(fn () => Http::response(''));

        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
    }

    /**
     * @param  list<string>  $answers  ответы модели по очереди
     */
    private function agent(array $answers, ?\Closure $seen = null): AgentService
    {
        $llm = new class($answers, $seen) implements LLMDriver
        {
            /** @param list<string> $answers */
            public function __construct(private array $answers, private readonly ?\Closure $seen) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                if ($this->seen !== null) {
                    ($this->seen)($messages, $tools);
                }

                return new LLMResponse(content: array_shift($this->answers) ?? '', toolCalls: []);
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

    /**
     * @param  iterable<string>  $events
     * @return array{text: string, events: list<string>}
     */
    private function collect(iterable $events): array
    {
        $text = '';
        $names = [];

        foreach ($events as $event) {
            $names[] = strtok($event, "\n");

            if (str_starts_with($event, 'event: token')) {
                $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);
                $text .= is_array($payload) ? (string) ($payload['token'] ?? '') : '';
            }
        }

        return ['text' => $text, 'events' => $names];
    }

    public function test_a_market_question_on_a_local_model_is_answered_without_the_internet_and_says_so(): void
    {
        $seen = [];
        $agent = $this->agent(
            ['## Что видно в данных\nДанных по этому вопросу не запрашивалось.\n\n## Рекомендации\n- Сравнить ассортимент с форматами рынка.\n\n## Чего не хватает\nВнешних данных.'],
            function (array $messages) use (&$seen): void {
                $seen = $messages;
            },
        );

        $result = $this->collect($agent->streamQuery('Какие тренды рынка ритейла важны? Приведи источники', $this->user));

        $this->assertStringContainsString('Рекомендации', $result['text']);
        $this->assertStringContainsString('только в облачных моделях OpenAI', $result['text']);
        $this->assertContains('event: done', $result['events']);
        $this->assertNotContains('event: verification_failed', $result['events']);
        $this->assertStringContainsString('Сведений из интернета у тебя нет', $seen[0]['content']);
        $this->assertStringContainsString('Аналитик продаж', $seen[0]['content']);
    }

    public function test_a_number_the_model_invented_in_the_advice_never_reaches_the_user(): void
    {
        $invented = "## Рекомендации\n- Снизить цены на 17% и получить рост выручки на 23% за месяц.";
        $agent = $this->agent([$invented, $invented]);

        $result = $this->collect($agent->streamQuery('Какие тренды рынка ритейла важны? Приведи источники', $this->user));

        $this->assertStringNotContainsString('17%', $result['text']);
        $this->assertStringNotContainsString('23%', $result['text']);
        $this->assertStringContainsString('Не удалось составить рекомендации', $result['text']);
    }

    public function test_the_second_attempt_is_told_which_numbers_were_rejected(): void
    {
        $prompts = [];
        $agent = $this->agent(
            ['## Рекомендации\n- Рост на 17%.', "## Рекомендации\n- Проверить ассортимент по форматам."],
            function (array $messages) use (&$prompts): void {
                $users = array_values(array_filter($messages, static fn (array $m): bool => $m['role'] === 'user'));
                $prompts[] = end($users)['content'];
            },
        );

        $result = $this->collect($agent->streamQuery('Какие тренды рынка ритейла важны? Приведи источники', $this->user));

        $this->assertCount(2, $prompts);
        $this->assertStringContainsString('17', $prompts[1]);
        $this->assertStringContainsString('Перепиши ответ', $prompts[1]);
        $this->assertStringContainsString('Проверить ассортимент', $result['text']);
    }

    public function test_a_request_to_change_data_is_refused_before_the_analyst_or_any_tool(): void
    {
        $called = false;
        $agent = $this->agent(['не должно быть вызвано'], function () use (&$called): void {
            $called = true;
        });

        $result = $this->collect($agent->streamQuery('Дай рекомендации и увеличь цену на все товары категории Бакалея на 10%', $this->user));

        $this->assertFalse($called, 'Модель не должна вызываться на просьбу записи.');
        $this->assertStringNotContainsString('не должно быть вызвано', $result['text']);
    }

    /**
     * Ответ аналитика называл цифру рынка («2,2 п.п.») из найденного текста, а вторая проверка в контроллере видела только
     * результаты базы и блокировала весь ответ: «Верификация данных не пройдена».
     */
    public function test_the_second_verification_sees_the_text_the_market_numbers_came_from(): void
    {
        $controller = app(AgentChatController::class);
        $method = new \ReflectionMethod($controller, 'webEvidenceCalls');
        $verifier = app(DataVerificationLayer::class);

        $database = new ToolCall('1', 'run_pivot_query', [], ['success' => true, 'data' => [
            'measures' => ['revenue' => ['label' => 'Выручка']], 'totals' => ['revenue' => 567530026.89], 'rows' => [],
        ]]);
        $answer = 'Выручка за сентябрь — 567 530 026,89. По данным рынка, дискаунтеры прибавили 2,2 п.п. доли.';

        $withoutWeb = $verifier->verify($answer, [$database], $this->user, 'что делать с выручкой?');
        $withWeb = $verifier->verify(
            $answer,
            [$database, ...$method->invoke($controller, 'Доля дискаунтеров выросла на 2,2 п.п. за год.')],
            $this->user,
            'что делать с выручкой?',
        );
        $invented = $verifier->verify(
            'Выручка за сентябрь — 567 530 026,89. Дискаунтеры прибавили 9,9 п.п.',
            [$database, ...$method->invoke($controller, 'Доля дискаунтеров выросла на 2,2 п.п. за год.')],
            $this->user,
            'что делать с выручкой?',
        );

        $this->assertFalse($withoutWeb->passed, 'Без текста из интернета число рынка — выдумка.');
        $this->assertTrue($withWeb->passed, 'С текстом из интернета число рынка подтверждено.');
        $this->assertFalse($invented->passed, 'Число, которого нет ни в базе, ни в найденном тексте, по-прежнему блокируется.');
        $this->assertSame([], $method->invoke($controller, null));
        $this->assertSame([], $method->invoke($controller, '  '));
    }

    public function test_the_non_streaming_path_answers_the_same_way(): void
    {
        $agent = $this->agent(["## Рекомендации\n- Сравнить ассортимент с форматами рынка."]);

        $response = $agent->processQuery('Какие тренды рынка ритейла важны? Приведи источники', $this->user);

        $this->assertStringContainsString('Сравнить ассортимент', $response->content);
        $this->assertSame('Аналитик продаж', $response->metadata['analyst']['label']);
        $this->assertFalse($response->metadata['analyst']['web']);
    }
}
