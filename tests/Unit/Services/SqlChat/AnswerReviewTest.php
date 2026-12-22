<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Exceptions\LlmConnectionException;
use App\Services\SqlChat\AnswerReview;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRun;
use App\Services\SqlChat\SqlRunLoop;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Проверка «ответил ли запрос на вопрос»: замечание возвращается планировщику один раз, и хуже прежнего не становится.
 */
final class AnswerReviewTest extends TestCase
{
    private const COMPLAINT = '{"ok": false, "problem": "Спрошено и про те, что закончатся, а они не видны."}';

    protected function setUp(): void
    {
        parent::setUp();
        config(['chat.sql.review' => true]);
    }

    private function plan(string $measure): string
    {
        return (string) json_encode([
            'interpretation' => 'Выручка сети за ноябрь.',
            'sql' => "SELECT {$measure} FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'",
            'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'],
        ], JSON_UNESCAPED_UNICODE);
    }

    private function row(string $value): SqlResult
    {
        return FakeSqlExecutor::result(['revenue'], ['Float64'], [['revenue' => $value]]);
    }

    private function outcome(ScriptedLlm $llm, FakeSqlExecutor $executor): SqlRun
    {
        $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, $executor, new FakeSqlCatalog, answerReview: new AnswerReview($llm));
        $generator = $loop->run(new SqlPlanRequest('выручка за ноябрь', '2026-12-19', 'sales'), null);
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }

    public function test_a_complaint_is_returned_to_the_planner_and_the_new_result_is_shown(): void
    {
        $llm = new ScriptedLlm([$this->plan('sum(revenue) AS revenue'), self::COMPLAINT, $this->plan('round(sum(revenue), 2) AS revenue')]);

        $run = $this->outcome($llm, new FakeSqlExecutor([$this->row('1'), $this->row('2')]));

        $this->assertSame('2', $run->result?->rows[0]['revenue']);
        $this->assertCount(3, $llm->calls);
        $this->assertStringContainsString('не видны', $llm->calls[2][3]['content']);
    }

    public function test_the_reviewer_is_told_what_a_house_word_stands_for(): void
    {
        $llm = new ScriptedLlm([$this->plan('sum(revenue) AS revenue'), '{"ok": true}']);
        $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, new FakeSqlExecutor([$this->row('1')]), new FakeSqlCatalog, answerReview: new AnswerReview($llm));
        iterator_to_array($loop->run(new SqlPlanRequest('выручка по фров за ноябрь', '2026-12-19', 'sales'), null), false);

        $case = $llm->calls[1][1]['content'];
        $this->assertStringContainsString('это фрукты', $case);
        $this->assertStringContainsString('«свежие фрукты»: Яблоко, Банан', $case);
    }

    public function test_an_approved_result_costs_one_review_and_no_retry(): void
    {
        $llm = new ScriptedLlm([$this->plan('sum(revenue) AS revenue'), '{"ok": true}']);

        $run = $this->outcome($llm, new FakeSqlExecutor([$this->row('1')]));

        $this->assertSame('1', $run->result?->rows[0]['revenue']);
        $this->assertCount(2, $llm->calls);
    }

    public function test_a_failed_retry_keeps_the_first_result(): void
    {
        $llm = new ScriptedLlm([$this->plan('sum(revenue) AS revenue'), self::COMPLAINT, 'не JSON', 'не JSON']);

        $run = $this->outcome($llm, new FakeSqlExecutor([$this->row('1')]));

        $this->assertNull($run->failure);
        $this->assertSame('1', $run->result?->rows[0]['revenue']);
    }

    public function test_a_lost_connection_during_the_retry_keeps_the_first_result(): void
    {
        $llm = new ScriptedLlm([$this->plan('sum(revenue) AS revenue'), self::COMPLAINT, LlmConnectionException::connectionFailed()]);

        $run = $this->outcome($llm, new FakeSqlExecutor([$this->row('1')]));

        $this->assertSame('1', $run->result?->rows[0]['revenue']);
    }

    public function test_an_unreadable_review_does_not_block_the_answer(): void
    {
        $llm = new ScriptedLlm([$this->plan('sum(revenue) AS revenue'), 'всё хорошо']);

        $run = $this->outcome($llm, new FakeSqlExecutor([$this->row('1')]));

        $this->assertSame('1', $run->result?->rows[0]['revenue']);
        $this->assertCount(2, $llm->calls);
    }
}
