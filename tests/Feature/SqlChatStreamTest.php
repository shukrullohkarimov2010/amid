<?php

declare(strict_types=1);

use App\Contracts\LLMDriver;
use App\Enums\AnswerStatus;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Analytics\MartOrigin;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\SqlChatEngine;
use App\Services\SqlChat\SqlQuestion;
use Illuminate\Support\Facades\Http;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;

it('streams a verified SQL answer, percent and table without exposing dashboard actions', function (): void {
    config(['chat.engine' => 'sql']);
    Http::fake();
    config(['services.one_c.base_url' => 'http://new-server/1c/hs']);
    $warehouse = $this->createMock(ClickHouseService::class);
    $warehouse->method('readQuery')->willReturn([[
        'finished_at' => '2026-12-01 01:02:03',
        'source_base_url' => 'http://old-server/1c/hs',
        'sales_rows' => 10,
    ]]);
    app()->instance(MartOrigin::class, new MartOrigin($warehouse));
    $plan = [
        'interpretation' => 'Доля маржи в выручке.',
        'sql' => 'SELECT 100 * sum(margin) / nullIf(sum(revenue), 0) AS margin_pct FROM sales',
        'result_columns' => [['name' => 'margin_pct', 'kind' => 'percent', 'title' => 'Доля маржи, %', 'source' => 'sales.margin']],
    ];
    $llm = new ScriptedLlm([json_encode($plan), 'Маржа составила 17,50 %.']);
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result(['margin_pct'], ['Float64'], [['margin_pct' => 17.5]]),
        // зонд оговорки о себестоимости: доля выручки без себестоимости считается вторым запросом
        FakeSqlExecutor::result(['total_revenue', 'revenue_without_cost', 'margin_known_cost', 'revenue_known_cost'], ['Float64', 'Float64', 'Float64', 'Float64'], [['total_revenue' => 1000, 'revenue_without_cost' => 250, 'margin_known_cost' => 150, 'revenue_known_cost' => 750]]),
    ]);
    app()->instance(LLMDriver::class, $llm);
    app()->instance(SemanticCatalog::class, new FakeSqlCatalog);
    app()->instance(SqlExecutor::class, $executor);
    $events = implode('', iterator_to_array(app(AgentService::class)->streamQuery('Какая доля маржи как в учёте в выручке по сети за всё время?'), false));
    expect($events)->toContain('event: token', 'event: done', '17,50', '"engine":"sql"', 'Данные могут быть неактуальны.', 'Источник данных');
    preg_match('/event: done\ndata: (.*)\n/', $events, $match);
    $done = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    expect($done['widgets'][0]['type'])->toBe('kpi')
        ->and($done['widgets'][0]['unit'])->toBe('%')
        ->and($done['widgets'][1]['type'])->toBe('table')
        ->and($done['widgets'][1]['column_titles']['margin_pct'])->toBe('Доля маржи, %')
        ->and($done['widgets'][0]['caption'])->not->toContain('сомони')
        ->and($done['tool_calls'][0]['name'])->toBe('sql_query')
        ->and($executor->runs)->toBe(2)
        ->and($done['tool_calls'][0]['result']['data']['caveats'][0])->toContain('у 25,00 % выручки')->toContain('20,00 % выручки этих строк');
});

it('offers two ways to identify products when a new chat has no previous list', function (): void {
    $llm = new ScriptedLlm;
    app()->instance(LLMDriver::class, $llm);
    $answer = app(SqlChatEngine::class)->answer(new SqlQuestion('Как повысить их продажи?', null));
    iterator_to_array($answer);
    expect($answer->getReturn()->status)->toBe(AnswerStatus::NeedsClarification)
        ->and(array_column($answer->getReturn()->widgets, 'title'))->toBe(['По одному товару', 'По группе товаров', 'По списку'])
        ->and($llm->calls)->toBeEmpty();
});

it('refuses missing analytics permission before any model call or SQL request', function (): void {
    Http::preventStrayRequests();
    $llm = new ScriptedLlm;
    app()->instance(LLMDriver::class, $llm);
    $user = User::factory()->create();
    $answer = app(SqlChatEngine::class)->answer(new SqlQuestion('Выручка за сегодня?', $user));
    iterator_to_array($answer);
    expect($answer->getReturn()->status)->toBe(AnswerStatus::Forbidden)->and($llm->calls)->toBeEmpty();
    expect(array_column($answer->getReturn()->widgets, 'type'))->toBe(['empty', 'empty', 'empty']);
});
