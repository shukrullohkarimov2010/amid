<?php

use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Enums\AnswerStatus;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Agent\DialogueFrame;
use App\Services\Analytics\Provenance;
use App\Services\Authorization\AccessControlService;
use App\Services\Chat\ConversationService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Состояние диалога (волна 2, пункт A): кадр пишется в ответ, читается со следующей репликой, флаг выключает всё.
 */
final class RecordedPivotCalls
{
    /** @var list<array<string, mixed>> */
    public static array $arguments = [];
}

function agentThatRecordsPivotCalls(): AgentService
{
    RecordedPivotCalls::$arguments = [];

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
            RecordedPivotCalls::$arguments[] = $arguments;

            return ['success' => true, 'data' => ['rows' => [['category' => 'Бакалея', 'revenue' => 100.0]], 'row_count' => 1]];
        }

        public function authorized(?User $user): bool
        {
            return true;
        }
    });

    return $agent;
}

function dialogueUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('category-manager');

    return $user;
}

/**
 * @param  array<string, mixed>  $options
 * @return array{done: array<string, mixed>, statuses: list<string>, text: string}
 */
function dialogueStream(AgentService $agent, string $question, array $options = []): array
{
    $done = [];
    $statuses = [];
    $text = '';

    foreach ($agent->streamQuery($question, dialogueUser(), $options) as $event) {
        if (preg_match('/^event: (\w+)\r?\ndata: (.*?)\r?\n\r?\n$/s', $event, $parts) !== 1) {
            continue;
        }

        $payload = json_decode($parts[2], true) ?? [];

        match ($parts[1]) {
            'done' => $done = $payload,
            'status' => $statuses[] = $payload['status'] ?? '',
            'token' => $text .= $payload['token'] ?? '',
            default => null,
        };
    }

    return ['done' => $done, 'statuses' => $statuses, 'text' => $text];
}

function frameOfQuestion(string $question, string $scopeHash): array
{
    $plan = new QueryPlan(
        tool: 'run_pivot_query',
        arguments: ['measures' => ['revenue', 'margin'], 'dimensions' => ['category'], 'period' => 'last_month', 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 20],
        stage: 'Считаю',
        rationale: 'тест',
        periodIsDeliberate: true,
    );

    return DialogueFrame::fromPlan($plan, $question, 'ru', 'ok', $scopeHash)->toArray();
}

test('with the flag on a successful data answer carries its frame', function () {
    config(['chat.dialogue_state' => true]);

    $stream = dialogueStream(agentThatRecordsPivotCalls(), 'какая выручка по категориям за прошлый месяц');

    expect($stream['done']['status'])->toBe(AnswerStatus::Ok->value)
        ->and($stream['done']['frame']['version'])->toBe(1)
        ->and($stream['done']['frame']['parsed']['tool'])->toBe('run_pivot_query')
        ->and($stream['done']['frame']['parsed']['dimensions'])->toContain('category')
        ->and($stream['done']['frame']['parsed']['scopeHash'])->toBe(Provenance::scopeHash());

    $response = agentThatRecordsPivotCalls()->processQuery('какая выручка по категориям за прошлый месяц', dialogueUser());
    expect($response->metadata['frame']['parsed']['tool'])->toBe('run_pivot_query');
});

test('with the flag off no frame is written and none is read', function () {
    config(['chat.dialogue_state' => false]);

    $agent = agentThatRecordsPivotCalls();
    $stream = dialogueStream($agent, 'какая выручка по категориям за прошлый месяц');

    expect($stream['done'])->not->toHaveKey('frame');

    RecordedPivotCalls::$arguments = [];
    dialogueStream($agent, 'а по магазинам?', ['frame' => frameOfQuestion('выручка по категориям за прошлый месяц', Provenance::scopeHash())]);

    // Без флага кадр из options игнорируется: «а по магазинам?» не наследует ни период, ни показатели.
    expect(RecordedPivotCalls::$arguments[0]['period'] ?? null)->not->toBe('last_month');
});

test('a short reply inherits the rest from the frame of the previous answer', function () {
    config(['chat.dialogue_state' => true]);

    $agent = agentThatRecordsPivotCalls();
    $stream = dialogueStream($agent, 'а маржа?', ['frame' => frameOfQuestion('выручка по категориям за прошлый месяц', Provenance::scopeHash())]);

    $arguments = RecordedPivotCalls::$arguments[0];

    expect($arguments['measures'])->toBe(['margin'])
        ->and($arguments['dimensions'])->toBe(['category'])
        ->and($arguments['period'])->toBe('last_month')
        ->and($stream['done']['frame']['parsed']['metrics'])->toBe(['margin'], 'следующий кадр — уже обновлённый запрос');
});

test('a frame built for another scope is not inherited', function () {
    config(['chat.dialogue_state' => true]);

    dialogueStream(agentThatRecordsPivotCalls(), 'а по магазинам?', ['frame' => frameOfQuestion('выручка по категориям за прошлый месяц', 'scope-of-another-role')]);

    expect(RecordedPivotCalls::$arguments[0]['period'] ?? null)->not->toBe('last_month')
        ->and(RecordedPivotCalls::$arguments[0]['dimensions'] ?? [])->not->toContain('category');
});

test('a reply that does not say what to change gets one question and no query runs', function () {
    config(['chat.dialogue_state' => true]);

    $stream = dialogueStream(agentThatRecordsPivotCalls(), 'а теперь по-другому', ['frame' => frameOfQuestion('выручка по категориям за прошлый месяц', Provenance::scopeHash())]);

    expect($stream['done']['status'])->toBe(AnswerStatus::NeedsClarification->value)
        ->and($stream['text'])->toContain('период, показатель, разрез')
        ->and(RecordedPivotCalls::$arguments)->toBe([])
        ->and($stream['done'])->not->toHaveKey('frame');
});

test('the last successful frame is read from the thread, a branch included', function () {
    $user = User::factory()->create();
    $service = app(ConversationService::class);
    $conversation = Conversation::factory()->create(['user_id' => $user->id]);

    expect($service->lastFrame($conversation))->toBeNull();

    $older = frameOfQuestion('выручка по категориям за ноябрь', 'x');
    $newer = frameOfQuestion('выручка по категориям за прошлый месяц', 'x');

    $service->append($conversation, $user, 'user', 'выручка по категориям за ноябрь');
    $service->append($conversation, $user, 'assistant', 'Ответ 1', ['frame' => $older]);
    $service->append($conversation, $user, 'user', 'а по магазинам?');
    $service->append($conversation, $user, 'assistant', 'Нужно уточнение', ['status' => 'needs_clarification']);

    expect($service->lastFrame($conversation)['question'])->toBe('выручка по категориям за ноябрь', 'ответ без кадра кадр не затирает');

    $service->append($conversation, $user, 'assistant', 'Ответ 2', ['frame' => $newer]);

    expect($service->lastFrame($conversation)['question'])->toBe('выручка по категориям за прошлый месяц');

    // Ветка: копии сообщений несут meta вместе с кадром, и кадр ветки — кадр её последнего ответа.
    $branch = Conversation::factory()->create(['user_id' => $user->id]);
    ChatMessage::query()->create(['conversation_id' => $branch->getKey(), 'user_id' => $user->id, 'role' => 'assistant', 'content' => 'Ответ 1', 'meta' => ['frame' => $older, 'branch_copy' => true]]);

    expect($service->lastFrame($branch)['question'])->toBe('выручка по категориям за ноябрь')
        ->and($service->lastFrame($conversation)['question'])->toBe('выручка по категориям за прошлый месяц', 'ветка не меняет кадр исходного диалога');
});

test('a chain through done.frame keeps shifting the period from the previous window, as the controller does', function () {
    config(['chat.dialogue_state' => true]);

    $agent = agentThatRecordsPivotCalls();
    $frame = null;
    $windows = [];

    foreach ([
        'выручка за 01.12.2026 – 07.12.2026',
        'а за предыдущие 7?',
        'и за неделю назад?',
        'а год назад?',
    ] as $question) {
        RecordedPivotCalls::$arguments = [];
        $stream = dialogueStream($agent, $question, $frame === null ? [] : ['frame' => $frame]);
        $frame = $stream['done']['frame'] ?? null;
        $arguments = RecordedPivotCalls::$arguments[0] ?? [];
        $windows[] = [($arguments['period_start'] ?? null), ($arguments['period_end'] ?? null), (array) ($arguments['filters'] ?? [])];

        expect($frame)->not->toBeNull($question);
    }

    expect($windows)->toBe([
        ['2026-12-01', '2026-12-07', []],
        ['2026-11-24', '2026-11-30', []],
        ['2026-11-17', '2026-11-23', []],
        ['2025-11-17', '2025-11-23', []],
    ]);
});

test('an unknown word after a preposition in a reply is asked about, no query runs, no false zero', function () {
    config(['chat.dialogue_state' => true]);

    $agent = agentThatRecordsPivotCalls();
    $first = dialogueStream($agent, 'выручка по категориям за ноябрь');
    RecordedPivotCalls::$arguments = [];

    $second = dialogueStream($agent, 'а по зюзюкам?', ['frame' => $first['done']['frame']]);

    expect(RecordedPivotCalls::$arguments)->toBe([])
        ->and($second['done']['status'])->toBe(AnswerStatus::NeedsClarification->value)
        ->and($second['text'])->toContain('зюзюкам');
});

test('a completed change of topic cannot resurrect a previous frame', function (): void {
    $user = User::factory()->create();
    $service = app(ConversationService::class);
    $thread = Conversation::factory()->create(['user_id' => $user->id]);
    $service->append($thread, $user, 'assistant', 'Продажи', ['frame' => frameOfQuestion('выручка за ноябрь', 'scope')]);
    $service->append($thread, $user, 'assistant', 'Справка', ['status' => 'ok']);
    expect($service->lastFrame($thread))->toBeNull();
    $other = User::factory()->create();
    expect($service->resolve($other, $thread->id, 'Новое')->id)->not->toBe($thread->id);
});

test('two named windows survive regrouping before comparison and a later reranking', function (): void {
    config(['chat.dialogue_state' => true]);
    $agent = agentThatRecordsPivotCalls();
    $frame = null;
    foreach (['маржа за ноябрь 2026', 'а за октябрь 2026?', 'теперь по категориям', 'сравни их', 'три худших', 'построй график'] as $index => $text) {
        RecordedPivotCalls::$arguments = [];
        $stream = dialogueStream($agent, $text, $frame === null ? [] : ['frame' => $frame]);
        $frame = $stream['done']['frame'] ?? null;
        expect($frame)->not->toBeNull($text);
        if ($index >= 3) {
            expect(array_column(RecordedPivotCalls::$arguments, 'period_start'))->toBe(['2026-10-01', '2026-11-01']);
            foreach (RecordedPivotCalls::$arguments as $args) {
                expect($args['measures'])->toBe(['margin'])->and($args['dimensions'])->toBe(['category']);
                if ($index >= 4) {
                    expect($args['order_direction'])->toBe('asc')->and($args['limit'])->toBe(3);
                }
            }
        }
    }
});
