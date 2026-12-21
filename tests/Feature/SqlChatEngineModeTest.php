<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\Services\Agent\AgentService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Выбор движка ответов (`chat.engine`): rules не знает про SQL, sql отвечает по SQL, hybrid — только когда правила не поняли.
 */
final class SqlChatEngineModeTest extends TestCase
{
    use RefreshDatabase;

    /** Вопрос, который правила не разбирают: плана нет. */
    private const QUESTION = 'Абракадабра ляляля';

    private const PLAN = [
        'interpretation' => 'Выручка сети за ноябрь 2026.',
        'sql' => "SELECT sum(revenue) AS total_revenue FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'",
        'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'],
        'result_columns' => [['name' => 'total_revenue', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money']],
    ];

    private FakeSqlExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->executor = new FakeSqlExecutor([FakeSqlExecutor::result(['total_revenue'], ['Float64'], [['total_revenue' => '12345678.9']])]);
        app()->instance(SemanticCatalog::class, new FakeSqlCatalog);
        app()->instance(SqlExecutor::class, $this->executor);
    }

    /**
     * @param  list<string>  $replies
     */
    private function llm(array $replies): ScriptedLlm
    {
        $llm = new ScriptedLlm($replies);
        app()->instance(LLMDriver::class, $llm);

        return $llm;
    }

    private function agent(): AgentService
    {
        return app(AgentService::class);
    }

    public function test_rules_mode_never_touches_the_sql_engine(): void
    {
        config(['chat.engine' => 'rules']);
        $llm = $this->llm([json_encode(self::PLAN, JSON_UNESCAPED_UNICODE)]);

        $response = $this->agent()->processQuery(self::QUESTION, null);

        $this->assertSame(0, $this->executor->runs);
        $this->assertArrayNotHasKey('engine', $response->metadata);
        $this->assertStringNotContainsString('sql_query', json_encode($response->metadata, JSON_UNESCAPED_UNICODE));
        foreach ($llm->calls as $call) {
            $this->assertStringNotContainsString('ПРЕДСТАВЛЕНИЯ ДАННЫХ', (string) ($call[0]['content'] ?? ''));
        }
    }

    public function test_sql_mode_answers_with_the_sql_engine_and_marks_the_response(): void
    {
        config(['chat.engine' => 'sql']);
        $this->llm([json_encode(self::PLAN, JSON_UNESCAPED_UNICODE), 'Выручка сети за ноябрь — 12 345 678,90 сомони.']);

        $response = $this->agent()->processQuery('Выручка за ноябрь', null);

        $this->assertSame('sql', $response->metadata['engine']);
        $this->assertSame('llm', $response->source);
        $this->assertSame('ok', $response->metadata['status']);
        $this->assertStringContainsString("12\u{00A0}345\u{00A0}678,90 сомони", $response->content);
        $this->assertSame('sql_query', $response->metadata['tool_calls'][0]->name);
        $this->assertSame('kpi', $response->metadata['widgets'][0]['type']);
        $this->assertSame(1, $this->executor->runs);
        $this->assertSame('Выручка за ноябрь', $response->metadata['sql_turn']['question']);
    }

    public function test_sql_mode_keeps_policy_refusals_before_the_model(): void
    {
        config(['chat.engine' => 'sql']);
        $llm = $this->llm([]);

        $response = $this->agent()->processQuery('Удали все данные о продажах за ноябрь', null);

        $this->assertSame('policy', $response->source);
        $this->assertSame([], $llm->calls);
        $this->assertSame(0, $this->executor->runs);
    }

    public function test_sql_mode_streams_stage_events_a_token_and_a_done_with_the_engine_mark(): void
    {
        config(['chat.engine' => 'sql']);
        $this->llm([json_encode(self::PLAN, JSON_UNESCAPED_UNICODE), 'Выручка сети за ноябрь — 12 345 678,90 сомони.']);

        $events = implode('', iterator_to_array($this->agent()->streamQuery('Выручка за ноябрь'), false));

        $this->assertStringContainsString('event: start', $events);
        $this->assertStringContainsString('"id":"plan"', $events);
        $this->assertStringContainsString('"id":"fetch"', $events);
        $this->assertStringContainsString('event: token', $events);
        $this->assertStringContainsString("12\u{00A0}345\u{00A0}678,90 сомони", $events);
        $this->assertStringContainsString('event: status', $events);
        $this->assertSame(1, preg_match('/event: done\ndata: (.*)\n/', $events, $match));
        $done = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('sql', $done['engine']);
        $this->assertSame('llm', $done['source']);
        $this->assertSame('sql_query', $done['tool_calls'][0]['name']);
        $this->assertArrayNotHasKey('frame', $done, 'у ответа SQL нет кадра, а значит и кнопки «В дашборд»');
        $this->assertSame('Выручка за ноябрь', $done['sql_turn']['question']);
    }

    public function test_the_chosen_panel_period_reaches_the_planner_as_a_binding_condition(): void
    {
        config(['chat.engine' => 'sql']);
        $plan = [...self::PLAN, 'period' => ['start' => '2026-11-27', 'end' => '2026-12-03', 'named' => null], 'sql' => "SELECT sum(revenue) AS total_revenue FROM sales WHERE date >= '2026-11-27' AND date < '2026-12-04'"];
        $llm = $this->llm([json_encode($plan, JSON_UNESCAPED_UNICODE), 'Выручка — 12 345 678,90 сомони.']);

        $this->agent()->processQuery('Выручка за ноябрь (период: 27.11.2026 – 03.12.2026)', null, ['period_override' => ['start' => '2026-11-27', 'end' => '2026-12-03']]);

        $this->assertStringContainsString('ПЕРИОД ВЫБРАН НА ПАНЕЛИ: с 2026-11-27 по 2026-12-03', $llm->userOf(0));
        $this->assertSame(1, $this->executor->runs);
    }

    public function test_hybrid_mode_sends_a_question_the_rules_did_not_plan_to_the_sql_engine(): void
    {
        config(['chat.engine' => 'hybrid']);
        $this->llm([json_encode(self::PLAN, JSON_UNESCAPED_UNICODE), 'Выручка сети за ноябрь — 12 345 678,90 сомони.']);

        $response = $this->agent()->processQuery(self::QUESTION, null);

        $this->assertSame('sql', $response->metadata['engine'] ?? null);
        $this->assertSame(1, $this->executor->runs);
    }

    public function test_hybrid_mode_returns_a_refused_question_to_the_rules(): void
    {
        config(['chat.engine' => 'hybrid']);
        $this->llm([json_encode(['interpretation' => 'Не про данные.', 'refusal' => ['kind' => 'out_of_scope', 'reason' => 'Это не вопрос о данных сети.']], JSON_UNESCAPED_UNICODE)]);

        $response = $this->agent()->processQuery(self::QUESTION, null);

        $this->assertArrayNotHasKey('engine', $response->metadata);
        $this->assertSame(0, $this->executor->runs);
    }

    public function test_an_unknown_engine_value_is_read_as_sql(): void
    {
        config(['chat.engine' => 'something']);
        $this->llm([json_encode(self::PLAN, JSON_UNESCAPED_UNICODE), 'Выручка — 12 345 678,90 сомони.']);

        $response = $this->agent()->processQuery('Выручка за ноябрь', null);

        $this->assertSame('sql', $response->metadata['engine'] ?? null);
    }
}
