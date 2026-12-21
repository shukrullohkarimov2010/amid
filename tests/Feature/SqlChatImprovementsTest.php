<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\Services\Agent\AgentService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Движок SQL целиком (поток событий) на разных формулировках: панель периода у сравнений, разрез, которого нет, JOIN между
 * представлениями, точные квантили и честный ответ вместо общего итога.
 */
final class SqlChatImprovementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['chat.engine' => 'sql']);
        Http::fake();
        app()->instance(SemanticCatalog::class, new FakeSqlCatalog);
    }

    /**
     * @param  list<string>  $replies
     * @param  list<SqlResult>  $results
     * @return array{done: array<string, mixed>, events: string, executor: FakeSqlExecutor, llm: ScriptedLlm}
     */
    private function ask(string $question, array $replies, array $results): array
    {
        $llm = new ScriptedLlm($replies);
        $executor = new FakeSqlExecutor($results);
        app()->instance(LLMDriver::class, $llm);
        app()->instance(SqlExecutor::class, $executor);

        $events = implode('', iterator_to_array(app(AgentService::class)->streamQuery($question), false));
        preg_match('/event: done\ndata: (.*)\n/', $events, $match);

        return ['done' => json_decode($match[1] ?? '{}', true), 'events' => $events, 'executor' => $executor, 'llm' => $llm];
    }

    private function plan(string $sql, array $extra = []): string
    {
        return (string) json_encode($extra + [
            'interpretation' => 'Считаем.',
            'sql' => $sql,
            'period' => ['start' => '2026-10-01', 'end' => '2026-11-30', 'named' => null],
            'result_columns' => [['name' => 'october', 'title' => 'Октябрь', 'source' => 'sales.revenue', 'kind' => 'money'], ['name' => 'november', 'title' => 'Ноябрь', 'source' => 'sales.revenue', 'kind' => 'money'], ['name' => 'change_percent', 'title' => 'Изменение, %', 'source' => null, 'kind' => 'percent']],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function test_a_comparison_of_two_windows_has_no_period_panel_but_a_single_window_keeps_it(): void
    {
        $sql = "SELECT sumIf(revenue, date < '2026-11-01') AS october, sumIf(revenue, date >= '2026-11-01') AS november, round(100 * (sumIf(revenue, date >= '2026-11-01') - sumIf(revenue, date < '2026-11-01')) / nullIf(sumIf(revenue, date < '2026-11-01'), 0), 2) AS change_percent FROM sales WHERE date >= '2026-10-01' AND date < '2026-12-01'";
        $result = FakeSqlExecutor::result(['october', 'november', 'change_percent'], ['Float64', 'Float64', 'Float64'], [['october' => '100', 'november' => '105', 'change_percent' => '5']]);

        $compared = $this->ask('Сравни выручку октября и ноября', [$this->plan($sql, ['comparison' => ['base' => 'октябрь 2026', 'current' => 'ноябрь 2026']]), 'Выручка выросла на 5,00 % к октябрю.'], [$result]);
        $single = $this->ask('Выручка за ноябрь', [$this->plan("SELECT sum(revenue) AS november FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'", ['period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null], 'result_columns' => [['name' => 'november', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money']]]), 'Выручка — 105 сомони.'], [FakeSqlExecutor::result(['november'], ['Float64'], [['november' => '105']])]);

        $this->assertNotEmpty($compared['done']['widgets']);
        $this->assertArrayNotHasKey('period', $compared['done']['widgets'][0], 'смена периода у сравнения не пересчитала бы базу');
        $this->assertStringContainsString('База сравнения — октябрь 2026', $compared['events']);
        $this->assertArrayHasKey('period', $single['done']['widgets'][0]);
    }

    public function test_a_condition_with_no_such_dimension_gets_an_honest_answer_and_never_the_grand_total(): void
    {
        $sql = "SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'";
        $reply = $this->plan($sql, ['filters' => [['column' => 'смена', 'op' => '=', 'value' => 'ночная']], 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null]]);

        $answer = $this->ask('Выручка ночной смены за ноябрь', [$reply, $reply, $reply], []);

        $this->assertSame(0, $answer['executor']->runs);
        $this->assertSame('no_data', $answer['done']['status']);
        $this->assertStringContainsString('Такого разреза в данных нет: «смена»', $answer['events']);
        $this->assertStringContainsString('Общий итог без этого условия не показываю', $answer['events']);
        $this->assertSame(['empty'], array_values(array_unique(array_column($answer['done']['widgets'], 'type'))), 'ни карточки, ни таблицы с общим итогом');
    }

    public function test_a_join_between_two_views_runs_through_the_real_validator_and_is_shown(): void
    {
        $sql = "SELECT a.store_number AS store_number, a.revenue_total AS revenue_total, b.stock_quantity AS stock_quantity FROM (SELECT store_number, sum(revenue) AS revenue_total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store_number) AS a INNER JOIN (SELECT store_number, max(quantity) AS stock_quantity FROM stock GROUP BY store_number) AS b ON a.store_number = b.store_number";
        $result = FakeSqlExecutor::result(['store_number', 'revenue_total', 'stock_quantity'], ['UInt16', 'Float64', 'Float64'], [['store_number' => '1', 'revenue_total' => '100', 'stock_quantity' => '7']]);
        $reply = (string) json_encode(['interpretation' => 'Выручка и остаток по магазинам.', 'sql' => $sql, 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null], 'result_columns' => [['name' => 'store_number', 'title' => 'Магазин', 'source' => null, 'kind' => 'label'], ['name' => 'revenue_total', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money'], ['name' => 'stock_quantity', 'title' => 'Остаток', 'source' => null, 'kind' => 'number']]], JSON_UNESCAPED_UNICODE);

        $answer = $this->ask('Выручка и остаток по магазинам', [$reply, 'Магазин 1: выручка 100 сомони, остаток 7.'], [$result]);

        $this->assertSame('ok', $answer['done']['status']);
        $this->assertSame(1, $answer['executor']->runs);
        $this->assertStringContainsString('INNER JOIN (SELECT store_number, max(quantity) AS stock_quantity FROM stock GROUP BY store_number) AS b ON a.store_number = b.store_number', $answer['events']);
    }

    public function test_a_join_of_two_facts_without_collapsing_is_returned_to_the_model_and_nothing_is_run(): void
    {
        $bad = "SELECT s.store_number AS store_number, sum(s.revenue) AS revenue_total FROM sales AS s INNER JOIN stock AS t ON s.store_number = t.store_number WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' GROUP BY store_number";
        $reply = (string) json_encode(['interpretation' => 'x', 'sql' => $bad, 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null]], JSON_UNESCAPED_UNICODE);

        $answer = $this->ask('Выручка и остаток по магазинам', [$reply, $reply, $reply], []);

        $this->assertSame(0, $answer['executor']->runs);
        $this->assertStringContainsString('многие-ко-многим', (string) ($answer['llm']->calls[1][3]['content'] ?? ''));
    }

    public function test_a_join_that_would_multiply_rows_is_returned_to_the_model_and_nothing_is_run(): void
    {
        $bad = "SELECT s.store AS store FROM sales AS s CROSS JOIN stock AS t WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01'";
        $reply = (string) json_encode(['interpretation' => 'x', 'sql' => $bad, 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null]], JSON_UNESCAPED_UNICODE);

        $answer = $this->ask('Все пары магазинов и остатков', [$reply, $reply, $reply], []);

        $this->assertSame(0, $answer['executor']->runs);
        $this->assertStringContainsString('INNER JOIN и LEFT JOIN', (string) ($answer['llm']->calls[1][3]['content'] ?? ''));
    }

    public function test_a_refusal_that_survives_the_check_shows_what_the_data_has_and_ready_questions_and_is_journaled(): void
    {
        $path = sys_get_temp_dir().'/sqlchat-gaps-'.bin2hex(random_bytes(4)).'.jsonl';
        config(['sqlchat.gaps' => ['enabled' => true, 'path' => $path, 'max_bytes' => 1048576, 'keep' => 2]]);
        $refusal = (string) json_encode(['interpretation' => 'Выручка по часам.', 'sql' => null, 'refusal' => ['kind' => 'no_data', 'reason' => 'В продажах есть только дата, часа продажи нет.']], JSON_UNESCAPED_UNICODE);

        $answer = $this->ask('Покажи выручку по часам суток', [$refusal, $refusal], []);

        $this->assertSame('data_gap', $answer['done']['status']);
        $this->assertCount(2, $answer['llm']->calls, 'отказ проверен одним повторным вызовом');
        $this->assertSame(0, $answer['executor']->runs);
        $this->assertStringContainsString('В продажах есть только дата, часа продажи нет.', $answer['events']);
        $this->assertStringContainsString('В данных есть:', $answer['events']);
        $this->assertStringContainsString('Покажи выручку по магазинам за', $answer['events']);
        $line = json_decode((string) file($path)[0], true);
        $this->assertSame('refusal_after_check', $line['class']);
        $this->assertTrue($line['checked']['reviewed']);
        $this->assertSame('Покажи выручку по часам суток', $line['question']);
        unlink($path);
    }
}
