<?php

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Enums\AnswerStatus;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Agent\AnswerStatusResolver;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use App\Services\Tools\PivotQueryTool;
use App\Support\Currency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Контракт C1: каждый ответ несёт машинный статус, и сбой системы никогда не выглядит как «данных нет».
 */
function agentWhosePivotReturns(array $result): AgentService
{
    $llm = new class implements LLMDriver
    {
        public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
        {
            return new LLMResponse(content: 'Данных нет.', toolCalls: []);
        }

        public function embed(string $text): array
        {
            return [];
        }

        public function stream(array $messages, array $tools = []): iterable
        {
            yield 'Данных нет.';
        }
    };

    $agent = new AgentService($llm, app(AccessControlService::class), app(RAGService::class));

    $agent->registerTool(new class($result) extends BaseTool
    {
        public function __construct(private readonly array $result) {}

        public function definition(): ToolCallDefinition
        {
            return new ToolCallDefinition(
                name: 'run_pivot_query',
                description: 'Сводная таблица — ответ задаёт тест',
                inputSchema: ['type' => 'object', 'properties' => []],
            );
        }

        public function execute(array $arguments, ?User $user = null): array
        {
            return $this->result;
        }

        public function authorized(?User $user): bool
        {
            return true;
        }
    });

    return $agent;
}

function managerForStatusTests(): User
{
    $user = User::factory()->create();
    $user->assignRole('category-manager');

    return $user;
}

/**
 * @return array{statuses: list<string>, done: array<string, mixed>, text: string}
 */
function streamedStatusOf(AgentService $agent, string $question): array
{
    $statuses = [];
    $done = [];
    $text = '';

    foreach ($agent->streamQuery($question, managerForStatusTests()) as $event) {
        if (preg_match('/^event: (\w+)\r?\ndata: (.*?)\r?\n\r?\n$/s', $event, $parts) !== 1) {
            continue;
        }

        $payload = json_decode($parts[2], true) ?? [];

        match ($parts[1]) {
            'status' => $statuses[] = $payload['status'],
            'done' => $done = $payload,
            'token' => $text .= $payload['token'] ?? '',
            'replace' => $text = $payload['replace'] ?? '',
            default => null,
        };
    }

    return ['statuses' => $statuses, 'done' => $done, 'text' => $text];
}

dataset('system failures', [
    'source unavailable' => [['success' => false, 'code' => 'data_source_unavailable', 'error' => 'нет связи'], AnswerStatus::SourceUnavailable],
    'timeout' => [['success' => false, 'code' => 'data_source_timeout', 'error' => 'долго'], AnswerStatus::SourceUnavailable],
    'unexpected failure' => [['success' => false, 'code' => 'tool_failed', 'error' => 'сбой'], AnswerStatus::TechnicalError],
]);

$question = 'какая выручка по категориям за прошлый месяц';

test('a system failure is reported with its own status and never as «no data» (non-stream)', function (array $result, AnswerStatus $expected) use ($question) {
    $response = agentWhosePivotReturns($result)->processQuery($question, managerForStatusTests());

    expect($response->metadata['status'])->toBe($expected->value)
        ->and($response->metadata['status'])->not->toBe(AnswerStatus::NoData->value)
        ->and($response->content)->not->toContain('нет данных');
})->with('system failures');

test('a system failure is announced by the status event before done (stream)', function (array $result, AnswerStatus $expected) use ($question) {
    $stream = streamedStatusOf(agentWhosePivotReturns($result), $question);

    expect($stream['statuses'])->toBe([$expected->value])
        ->and($stream['done']['status'])->toBe($expected->value)
        ->and($stream['text'])->not->toContain('нет данных');
})->with('system failures');

test('a refusal by role carries the forbidden status', function () use ($question) {
    $result = ['success' => false, 'code' => 'forbidden', 'error' => 'Нет доступа'];

    $response = agentWhosePivotReturns($result)->processQuery($question, managerForStatusTests());
    $stream = streamedStatusOf(agentWhosePivotReturns($result), $question);

    expect($response->metadata['status'])->toBe(AnswerStatus::Forbidden->value)
        ->and($stream['statuses'])->toBe([AnswerStatus::Forbidden->value]);
});

test('a policy refusal is out of scope and a data gap is a data gap', function () {
    $agent = agentWhosePivotReturns(['success' => true, 'data' => ['rows' => []], 'row_count' => 0]);

    $policy = $agent->processQuery('удали все продажи за прошлый месяц', managerForStatusTests());
    $gap = $agent->processQuery('кто из сотрудников продал больше', managerForStatusTests());

    expect($policy->metadata['status'])->toBe(AnswerStatus::OutOfScope->value)
        ->and($gap->metadata['status'])->toBe(AnswerStatus::DataGap->value);
});

test('the resolver maps tool codes, C3 reasons and declared provenance', function () {
    expect(AnswerStatusResolver::forResult(['success' => false, 'code' => 'data_source_unavailable']))->toBe(AnswerStatus::SourceUnavailable)
        ->and(AnswerStatusResolver::forResult(['success' => false, 'code' => 'tool_failed']))->toBe(AnswerStatus::TechnicalError)
        ->and(AnswerStatusResolver::forResult(['success' => false, 'code' => 'no_categories']))->toBe(AnswerStatus::Forbidden)
        ->and(AnswerStatusResolver::forResult(['success' => false, 'code' => 'tool_failed', 'reason' => 'timeout']))->toBe(AnswerStatus::SourceUnavailable)
        ->and(AnswerStatusResolver::forResult(['success' => false, 'code' => 'tool_failed', 'reason' => 'schema_missing']))->toBe(AnswerStatus::DataGap)
        ->and(AnswerStatusResolver::forResult(['success' => true, 'provenance' => ['status' => 'ok_zero']]))->toBe(AnswerStatus::OkZero)
        ->and(AnswerStatusResolver::forResult(['success' => true, 'provenance' => ['empty_reason' => 'no_rows_in_period']]))->toBe(AnswerStatus::NoData)
        ->and(AnswerStatusResolver::forResult(['success' => true, 'rows' => [1]]))->toBeNull();
});

test('empty results are no data, results with rows are ok, and a failure never becomes no data', function () {
    $empty = new ToolCall('1', 'run_pivot_query', [], ['success' => true, 'row_count' => 0]);
    $rows = new ToolCall('2', 'run_pivot_query', [], ['success' => true, 'row_count' => 3]);
    $outage = new ToolCall('3', 'run_pivot_query', [], ['success' => false, 'code' => 'data_source_unavailable']);
    $crash = new ToolCall('4', 'run_pivot_query', [], ['success' => false, 'code' => 'tool_failed']);

    expect(AnswerStatusResolver::forToolCalls([$empty]))->toBe(AnswerStatus::NoData)
        ->and(AnswerStatusResolver::forToolCalls([$empty, $rows]))->toBe(AnswerStatus::Ok)
        ->and(AnswerStatusResolver::forToolCalls([$rows, $outage]))->toBe(AnswerStatus::Ok)
        ->and(AnswerStatusResolver::forToolCalls([$outage]))->toBe(AnswerStatus::SourceUnavailable)
        ->and(AnswerStatusResolver::forFailedPlans([], [$crash, $outage]))->toBe(AnswerStatus::SourceUnavailable)
        ->and(AnswerStatusResolver::forFailedPlans([], [$crash]))->toBe(AnswerStatus::TechnicalError)
        ->and(AnswerStatusResolver::forFailedPlans([], []))->toBe(AnswerStatus::NeedsClarification)
        ->and(AnswerStatus::SourceUnavailable->isSystemFailure())->toBeTrue()
        ->and(AnswerStatus::NoData->isSystemFailure())->toBeFalse();
});

test('a measure or a dimension that is absent from the data is a data gap, in every wording, and the model is not asked', function (string $question) {
    $agent = agentWhosePivotReturns(['success' => true, 'data' => ['rows' => []], 'row_count' => 0]);
    $response = $agent->processQuery($question, managerForStatusTests());

    expect($response->metadata['status'])->toBe(AnswerStatus::DataGap->value)
        ->and($response->source)->toBe('clarification');
})->with([
    'чистая прибыль',
    'какая у нас чистая прибыль за ноябрь',
    'выручка по продавцам за ноябрь',
    'топ 5 покупателей',
    'расходы по статьям',
    'сравни города по выручке',
]);

test('empty nested payloads cannot hide an outage or turn a measured zero into a gap', function (): void {
    $empty = new ToolCall('a', 'run_pivot_query', [], ['success' => true, 'data' => ['row_count' => 0]]);
    $down = new ToolCall('b', 'run_pivot_query', [], ['success' => false, 'code' => 'data_source_timeout']);
    $zero = new ToolCall('c', 'run_pivot_query', [], ['success' => true, 'data' => ['row_count' => 1, 'status' => 'ok_zero']]);
    expect(AnswerStatusResolver::forToolCalls([$empty]))->toBe(AnswerStatus::NoData)
        ->and(AnswerStatusResolver::forToolCalls([$empty, $down]))->toBe(AnswerStatus::SourceUnavailable)
        ->and(AnswerStatusResolver::forToolCalls([$zero]))->toBe(AnswerStatus::OkZero)
        ->and(AnswerStatusResolver::forResult(['success' => false, 'code' => 'access_denied']))->toBe(AnswerStatus::Forbidden);
});

test('an aggregate over no facts has no numeric total and one bounded diagnostic read', function (int $available, int $period, string $reason): void {
    Cache::flush();
    $reads = 0;
    Http::fake(function (Request $request) use (&$reads, $available, $period) {
        $sql = $request->body();
        if (str_contains($sql, 'AS available_rows')) {
            $reads++;

            return Http::response(json_encode(['available_rows' => $available, 'period_rows' => $period]));
        }
        if (str_contains($sql, 'AS source_row_count')) {
            return Http::response('{"m_revenue":0,"source_row_count":0}');
        }

        return Http::response(json_encode(['first_date' => '2020-01-01', 'last_date' => now()->toDateString(), 'rows' => 30]));
    });
    $result = app(PivotQueryTool::class)->execute(['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_7_days']);
    expect($result['data']['diagnosis'])->toBe($reason)
        ->and($result['data']['totals'])->toBe([])
        ->and($reads)->toBe(1);
})->with([[0, 0, 'empty_source'], [10, 0, 'no_rows_in_period']]);

test('partial facts retain numbers and a distinct machine status', function (): void {
    $agent = agentWhosePivotReturns([]);
    $facts = new ToolCall('ok', 'run_pivot_query', [], ['success' => true, 'data' => ['row_count' => 1]]);
    $failure = new ToolCall('err', 'run_pivot_query', [], ['success' => false, 'code' => 'data_source_timeout']);
    $status = (new ReflectionMethod($agent, 'finalStatus'))->invoke($agent, 'Итог 20', 'Итог 20', false, [$facts], [$failure]);
    expect($status)->toBe(AnswerStatus::Partial)->and($status->carriesNoNumbers())->toBeFalse();
});

test('rejected values from a nonempty result are not a missing period', function (): void {
    $agent = agentWhosePivotReturns([]);
    $facts = new ToolCall('ok', 'run_pivot_query', [], ['success' => true, 'data' => ['row_count' => 2]]);
    $status = (new ReflectionMethod($agent, 'finalStatus'))->invoke($agent, 'У меня нет данных по этому запросу.', 'Результат 35', false, [$facts], []);
    expect($status)->toBe(AnswerStatus::TechnicalError);
});

test('unconfigured currency does not imply currency conversion', function (): void {
    config(['one-c.currency' => '']);
    Currency::forget();
    $agent = agentWhosePivotReturns([]);
    $method = new ReflectionMethod($agent, 'withRequestedCurrency');
    expect($method->invoke($agent, 'Итог', 'оборот в рублях'))->toContain('Валюта источника не указана')
        ->and($method->invoke($agent, 'Итог', 'выручка категории «Сомони»'))->toBe('Итог');
    Currency::forget();
});

test('an unrelated but sourced total is withheld in streaming and regular answers', function (): void {
    $result = ['success' => true, 'data' => ['table' => 'sales', 'measures' => ['margin' => ['label' => 'Маржа']],
        'dimensions' => ['category'], 'rows' => [['category' => 'Мука', 'margin' => 934]], 'row_count' => 1,
        'conclusion' => 'Маржа 934.']];
    $question = 'выручка по категориям за прошлый месяц';
    $reply = agentWhosePivotReturns($result)->processQuery($question, managerForStatusTests());
    expect($reply->content)->toContain('Уточните')->not->toContain('934')
        ->and($reply->metadata['status'])->toBe(AnswerStatus::NeedsClarification->value);
    $stream = streamedStatusOf(agentWhosePivotReturns($result), $question);
    expect($stream['text'])->toContain('Уточните')->not->toContain('934')
        ->and($stream['done']['widgets'] ?? [])->toBe([]);
});
