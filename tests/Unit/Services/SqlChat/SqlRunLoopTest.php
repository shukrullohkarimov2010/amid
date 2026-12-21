<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\DiagnosesEmptyResults;
use App\Services\SqlChat\SqlExecutionException;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRun;
use App\Services\SqlChat\SqlRunLoop;
use Generator;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Цикл «спланировать — проверить — выполнить — исправить»: не больше двух исправлений, пустое — с диагностикой.
 */
final class SqlRunLoopTest extends TestCase
{
    private const NOVEMBER = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'];

    private function reply(string $sql, ?array $period = self::NOVEMBER): string
    {
        return (string) json_encode([
            'interpretation' => 'Выручка сети за ноябрь.',
            'sql' => $sql,
            'period' => $period,
        ], JSON_UNESCAPED_UNICODE);
    }

    private function good(): string
    {
        return $this->reply("SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'");
    }

    private function request(?array $override = null): SqlPlanRequest
    {
        return new SqlPlanRequest('выручка за ноябрь', '2026-12-19', 'sales', periodOverride: $override);
    }

    private function loop(ScriptedLlm $llm, FakeSqlExecutor $executor, ?FakeSqlValidator $validator = null, ?DiagnosesEmptyResults $diagnostics = null, ?FakeSqlCatalog $catalog = null): SqlRunLoop
    {
        return new SqlRunLoop(new SqlPlanner($llm), $validator ?? new FakeSqlValidator, $executor, $catalog ?? new FakeSqlCatalog, $diagnostics);
    }

    /**
     * @param  Generator<int, array<string, string>, mixed, SqlRun>  $generator
     * @return array{0: SqlRun, 1: list<string>}
     */
    private function finish(Generator $generator): array
    {
        $stages = [];

        foreach ($generator as $stage) {
            $stages[] = $stage['id'].':'.$stage['status'];
        }

        return [$generator->getReturn(), $stages];
    }

    private function one(string $value = '1234567.89'): SqlResult
    {
        return FakeSqlExecutor::result(['revenue'], ['Float64'], [['revenue' => $value]]);
    }

    public function test_a_missing_total_and_an_extra_rank_are_corrected_before_execution(): void
    {
        $request = new SqlPlanRequest('Сколько было магазинов с продажами и кто в топ-3 по выручке?', '2026-12-19', 'sales');
        $sql = 'SELECT store, sum(revenue) AS turnover, count() OVER () AS matches_total FROM sales GROUP BY store ORDER BY turnover DESC LIMIT 3';
        $llm = new ScriptedLlm([
            $this->reply(str_replace(', count() OVER () AS matches_total', '', $sql), null),
            $this->reply(str_replace('LIMIT 3', 'LIMIT 4', $sql), null),
            $this->reply($sql, null),
        ]);
        $executor = new FakeSqlExecutor([FakeSqlExecutor::result(['store', 'turnover', 'matches_total'], ['String', 'Float64', 'UInt64'], [
            ['store' => 'Центр', 'turnover' => 80, 'matches_total' => 1],
        ])]);
        [$run] = $this->finish($this->loop($llm, $executor)->run($request, AccessScope::unrestricted()));
        $this->assertNull($run->failure);
        $this->assertCount(2, $run->problems);
        $this->assertSame(1, $executor->runs);
        $this->assertSame($sql, $run->plan->sql);
    }

    public function test_a_single_ranking_of_weights_and_pieces_is_corrected_before_execution(): void
    {
        $mixed = "SELECT product_name, unit, round(sum(quantity), 3) AS sold FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY product_name, unit ORDER BY sold ASC LIMIT 20";
        $llm = new ScriptedLlm([$this->reply($mixed), $this->good()]);
        $executor = new FakeSqlExecutor([$this->one()]);
        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(), AccessScope::unrestricted()));
        $this->assertSame('units', $run->problems[0]['kind']);
        $this->assertSame(1, $executor->runs);
        $this->assertCount(2, $llm->calls);
    }

    public function test_a_good_query_runs_once_without_fixes(): void
    {
        $llm = new ScriptedLlm([$this->good()]);
        $executor = new FakeSqlExecutor([$this->one()]);

        [$run, $stages] = $this->finish($this->loop($llm, $executor)->run($this->request(), AccessScope::unrestricted()));

        $this->assertNull($run->failure);
        $this->assertSame(1, $executor->runs);
        $this->assertCount(1, $llm->calls);
        $this->assertSame([], $run->problems);
        $this->assertContains('fetch:done', $stages);
    }

    public function test_a_rejected_query_goes_back_to_the_model_with_the_error_and_runs_after_the_fix(): void
    {
        $llm = new ScriptedLlm([
            $this->reply("SELECT 1 FROM secret_table WHERE date >= '2026-11-01' AND date < '2026-12-01'"),
            $this->good(),
        ]);
        $executor = new FakeSqlExecutor([$this->one()]);

        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(), null));

        $this->assertNull($run->failure);
        $this->assertCount(2, $llm->calls);
        $this->assertStringContainsString('Запрос не принят: Запрос использует недопустимое: secret_table.', $llm->calls[1][3]['content']);
        $this->assertSame('validation', $run->problems[0]['kind']);
    }

    public function test_a_warehouse_error_is_returned_to_the_model_once_and_not_more_than_twice_in_total(): void
    {
        $llm = new ScriptedLlm([$this->good(), $this->good(), $this->good(), $this->good()]);
        $executor = new FakeSqlExecutor([
            new SqlExecutionException('Unknown column revenu'),
            new SqlExecutionException('Unknown column revenu'),
            new SqlExecutionException('Unknown column revenu'),
            $this->one(),
        ]);

        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(), null));

        $this->assertNotNull($run->failure);
        $this->assertSame(3, $executor->runs, 'один запрос и два исправления');
        $this->assertCount(3, $llm->calls);
        $this->assertStringContainsString('Unknown column revenu', $run->failure);
    }

    public function test_a_garbled_answer_is_a_format_problem_and_the_model_gets_a_second_chance(): void
    {
        $llm = new ScriptedLlm(['это не JSON', $this->good()]);
        $executor = new FakeSqlExecutor([$this->one()]);

        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(), null));

        $this->assertNull($run->failure);
        $this->assertSame('format', $run->problems[0]['kind']);
    }

    public function test_a_clarification_or_refusal_ends_the_loop_without_running_anything(): void
    {
        $llm = new ScriptedLlm([json_encode(['interpretation' => 'Неясно.', 'clarification' => ['question' => 'Какой магазин?', 'options' => ['А', 'Б']]], JSON_UNESCAPED_UNICODE)]);
        $executor = new FakeSqlExecutor;

        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(), null));

        $this->assertSame('Какой магазин?', $run->plan->clarification['question']);
        $this->assertSame(0, $executor->runs);
        $this->assertFalse($run->hasResult());
    }

    public function test_a_period_the_model_names_but_does_not_write_is_fixed_and_then_accepted(): void
    {
        $llm = new ScriptedLlm([
            $this->reply("SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-10-01' AND date < '2026-11-01'"),
            $this->good(),
        ]);

        [$run] = $this->finish($this->loop($llm, new FakeSqlExecutor([$this->one()]))->run($this->request(), null));

        $this->assertNull($run->failure);
        $this->assertSame('period', $run->problems[0]['kind']);
    }

    public function test_a_soft_period_mismatch_on_the_last_attempt_uses_the_dates_of_the_query(): void
    {
        $bad = $this->reply("SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-10-01' AND date < '2026-11-01'");
        $llm = new ScriptedLlm([$bad, $bad, $bad]);

        [$run] = $this->finish($this->loop($llm, new FakeSqlExecutor([$this->one()]))->run($this->request(), null));

        $this->assertNull($run->failure);
        $this->assertSame('2026-10-01', $run->plan->period['start']);
        $this->assertSame('2026-10-31', $run->plan->period['end']);
    }

    public function test_the_period_chosen_on_the_panel_is_never_softened(): void
    {
        $bad = $this->good();
        $llm = new ScriptedLlm([$bad, $bad, $bad]);
        $executor = new FakeSqlExecutor([$this->one()]);

        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(['start' => '2026-11-27', 'end' => '2026-12-03']), null));

        $this->assertNotNull($run->failure);
        $this->assertSame(0, $executor->runs);
    }

    public function test_a_window_entirely_after_the_last_loaded_day_is_not_queried(): void
    {
        $llm = new ScriptedLlm([$this->reply("SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-12-19' AND date < '2026-12-20'", ['start' => '2026-12-19', 'end' => '2026-12-19', 'named' => 'сегодня'])]);
        $executor = new FakeSqlExecutor;

        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(), null));

        $this->assertSame(['start' => '2026-12-19', 'end' => '2026-12-19', 'last' => '2026-12-18'], $run->absent);
        $this->assertSame(0, $executor->runs);
    }

    public function test_an_empty_or_zero_result_is_diagnosed_and_a_good_one_is_not(): void
    {
        $diagnostics = new class implements DiagnosesEmptyResults
        {
            public int $calls = 0;

            public function diagnose(ValidatedSql $sql, SqlResult $result, ?AccessScope $scope): array
            {
                $this->calls++;

                return ['В магазине в ноябре продаж нет; продажи есть с 01.12.'];
            }
        };

        $empty = FakeSqlExecutor::result(['revenue'], ['Float64'], []);
        $zero = FakeSqlExecutor::result(['revenue'], ['Float64'], [['revenue' => '0']]);
        $executor = new FakeSqlExecutor([$empty, $zero, $this->one()]);

        foreach ([true, true, false] as $expected) {
            [$run] = $this->finish($this->loop(new ScriptedLlm([$this->good()]), $executor, diagnostics: $diagnostics)->run($this->request(), null));
            $this->assertSame($expected, $run->diagnostics !== []);
        }

        $this->assertSame(2, $diagnostics->calls);
    }

    public function test_an_unavailable_warehouse_is_not_a_query_error(): void
    {
        $executor = new FakeSqlExecutor([new DataSourceUnavailableException('down')]);

        $this->expectException(DataSourceUnavailableException::class);

        $this->finish($this->loop(new ScriptedLlm([$this->good()]), $executor)->run($this->request(), null));
    }

    public function test_zero_detection(): void
    {
        $this->assertTrue(SqlRunLoop::isZero(FakeSqlExecutor::result(['a', 'b'], ['String', 'Float64'], [['a' => 'x', 'b' => '0.00']])));
        $this->assertFalse(SqlRunLoop::isZero(FakeSqlExecutor::result(['a'], ['Float64'], [['a' => '0'], ['a' => '5']])));
        $this->assertFalse(SqlRunLoop::isZero(FakeSqlExecutor::result(['a'], ['String'], [['a' => 'x']])));
    }

    public function test_a_label_or_a_projection_cannot_replace_a_filter_even_during_repair(): void
    {
        $sql = "SELECT store, 'channel' AS label, sum(revenue) AS total FROM sales GROUP BY store";
        $reply = json_encode(['interpretation' => 'С отбором', 'sql' => $sql, 'filters' => [
            ['column' => 'channel', 'value' => 'channel'], ['column' => 'store', 'value' => 'Амид'],
        ]], JSON_THROW_ON_ERROR);
        $llm = new ScriptedLlm([$reply, $this->reply($sql, null), $this->reply($sql, null)]);
        $executor = new FakeSqlExecutor;
        [$run] = $this->finish($this->loop($llm, $executor)->run($this->request(), null));
        $this->assertSame(0, $executor->runs);
        $this->assertSame([['column' => 'channel', 'exists' => false], ['column' => 'store', 'exists' => true]], $run->missingDimensions);
    }

    public function test_a_truncated_table_is_counted_before_the_limit(): void
    {
        $validator = new FakeSqlValidator;
        $executor = new FakeSqlExecutor([
            new SqlResult(['store'], ['String'], [['store' => 'Магазин']], 0.1, true),
            FakeSqlExecutor::result(['total_rows'], ['UInt64'], [['total_rows' => '529']]),
        ]);
        $llm = new ScriptedLlm([$this->reply('SELECT store FROM sales GROUP BY store ORDER BY store', null)]);
        [$run] = $this->finish($this->loop($llm, $executor, $validator)->run($this->request(), null));
        $this->assertSame(529, $run->totalRows);
        $this->assertSame('SELECT count() AS total_rows FROM (SELECT store FROM sales GROUP BY store)', $validator->seen[1]);
    }
}
