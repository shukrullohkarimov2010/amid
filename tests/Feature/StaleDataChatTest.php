<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Enums\AnswerStatus;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Agent\DialogueFrame;
use App\Services\Analytics\Provenance;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Чат при отстающей витрине: период, которого в данных нет, не подменяется молча, а цепочка уточнений доходит до инструмента.
 *
 * Проверяется сквозной путь (разбор → кадр диалога → план → ответ), а не отдельные классы: нужно, чтобы запрошенное
 * «вчера» при данных по 10 декабря не привело к вызову инструмента вовсе, а «они вместе» передали инструменту участников
 * прошлого рейтинга, и чтобы черновик модели не показывался до проверки там, где ответ строится по данным.
 */
class StaleDataChatTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private static array $pivotCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['chat.dialogue_state' => true]);
        Cache::flush();
        self::$pivotCalls = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function martLoadedThrough(string $last): void
    {
        $days = [];

        for ($offset = 41; $offset >= 0; $offset--) {
            $days[] = ['day' => (new DateTimeImmutable($last))->modify('-'.$offset.' days')->format('Y-m-d'), 'lines' => 1000, 'stores' => 20];
        }

        Http::fake(function (Request $request) use ($days, $last) {
            $sql = $request->body();

            return match (true) {
                str_contains($sql, 'AS first_date') => Http::response(json_encode(['first_date' => '2026-09-07', 'last_date' => $last, 'rows' => 420000])),
                str_contains($sql, 'AS day, count() AS lines') => Http::response(implode("\n", array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $days))),
                default => Http::response(''),
            };
        });
    }

    private function agent(): AgentService
    {
        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse(content: 'Готово.', toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield 'Готово.';
            }
        };

        $agent = new AgentService($llm, app(AccessControlService::class), app(RAGService::class));

        $agent->registerTool(new class extends BaseTool
        {
            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(name: 'run_pivot_query', description: 'Сводная таблица — ответ задаёт тест', inputSchema: ['type' => 'object', 'properties' => []]);
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                StaleDataChatTest::recordPivot($arguments);

                return ['success' => true, 'data' => ['rows' => [['category' => 'Бакалея', 'revenue' => 100.0]], 'row_count' => 1]];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        });

        return $agent;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function recordPivot(array $arguments): void
    {
        self::$pivotCalls[] = $arguments;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{done: array<string, mixed>, text: string, events: list<string>}
     */
    private function stream(string $question, array $options = []): array
    {
        $user = User::factory()->create();
        $user->assignRole('category-manager');
        $done = [];
        $text = '';
        $events = [];

        foreach ($this->agent()->streamQuery($question, $user, $options) as $event) {
            if (preg_match('/^event: (\w+)\r?\ndata: (.*?)\r?\n\r?\n$/s', $event, $parts) !== 1) {
                continue;
            }

            $payload = json_decode($parts[2], true) ?? [];
            $events[] = $parts[1] === 'stage' ? 'stage:'.($payload['id'] ?? '').':'.($payload['status'] ?? '') : $parts[1];

            match ($parts[1]) {
                'done' => $done = $payload,
                'token' => $text .= $payload['token'] ?? '',
                default => null,
            };
        }

        return ['done' => $done, 'text' => $text, 'events' => $events];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function questionsAboutDaysTheMartDoesNotHave(): array
    {
        return [
            'вчера' => ['Какая выручка была вчера?', '«вчера»'],
            'за сегодня' => ['Выручка за сегодня', '«сегодня»'],
            'на этой неделе' => ['Сколько продали на этой неделе?', '«текущая неделя»'],
            'за последние 3 дня' => ['Какая выручка за последние 3 дня?', '«последние 3 дня»'],
        ];
    }

    #[DataProvider('questionsAboutDaysTheMartDoesNotHave')]
    public function test_a_period_beyond_the_loaded_data_is_offered_and_no_tool_runs(string $question, string $named): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $stream = $this->stream($question);

        $this->assertSame([], self::$pivotCalls, 'число за другой день не считается');
        $this->assertSame(AnswerStatus::NoData->value, $stream['done']['status']);
        $this->assertStringContainsString($named, $stream['text']);
        $this->assertStringContainsString('данных нет', $stream['text']);
        $this->assertStringContainsString('10 декабря 2026', $stream['text']);
        $this->assertStringContainsString('Показать', $stream['text']);
        $this->assertNotEmpty($stream['done']['clarification']['options'] ?? [], 'предложение — кнопкой с готовым вопросом');
        $this->assertStringContainsString('10 декабря 2026', $stream['done']['clarification']['options'][0]);
    }

    public function test_a_window_inside_the_data_is_calculated_as_before(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $stream = $this->stream('Какая выручка за ноябрь?');

        $this->assertCount(1, self::$pivotCalls);
        $this->assertSame(AnswerStatus::Ok->value, $stream['done']['status']);
    }

    public function test_the_share_of_the_rows_of_the_previous_ranking_reaches_the_tool(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $plan = new QueryPlan('run_pivot_query', [
            'measures' => ['revenue'], 'dimensions' => ['category'], 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 5,
            'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
        ], 'Считаю', 'тест', periodIsDeliberate: true);
        $frame = DialogueFrame::fromPlan($plan, 'Топ-5 категорий по выручке за ноябрь', 'ru', 'ok', Provenance::scopeHash())->toArray();

        foreach (['а какую долю от всей выручки сети они вместе дают?', 'какой процент от общей выручки они составляют вместе?'] as $reply) {
            self::$pivotCalls = [];
            $this->stream($reply, ['frame' => $frame]);

            $this->assertCount(1, self::$pivotCalls, $reply);
            $this->assertTrue(self::$pivotCalls[0]['share_of_whole'], $reply);
            $this->assertSame(['dimension' => 'category', 'measure' => 'revenue', 'limit' => 5, 'order_direction' => 'desc', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30'], self::$pivotCalls[0]['within_top'], $reply);
        }
    }

    public function test_the_draft_of_the_model_is_not_shown_before_the_check_when_the_answer_rests_on_data(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $plan = new QueryPlan('run_pivot_query', [
            'measures' => ['revenue'], 'dimensions' => ['category'], 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 5,
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], 'Считаю', 'тест', periodIsDeliberate: true);
        $frame = DialogueFrame::fromPlan($plan, 'Топ-5 категорий по выручке за октябрь', 'ru', 'ok', Provenance::scopeHash())->toArray();

        // «А за ноябрь?» слов-признаков данных не содержит, но ответ на неё — те же проверяемые числа.
        $stream = $this->stream('а за ноябрь?', ['frame' => $frame]);

        $this->assertCount(1, self::$pivotCalls);
        $firstToken = array_search('token', $stream['events'], true);
        $verified = array_search('stage:verify:done', $stream['events'], true);

        $this->assertNotFalse($firstToken);
        $this->assertNotFalse($verified, implode(' | ', $stream['events']));
        $this->assertGreaterThan($verified, $firstToken, 'текст уходит на экран только после проверки: '.implode(' | ', $stream['events']));
    }
}
