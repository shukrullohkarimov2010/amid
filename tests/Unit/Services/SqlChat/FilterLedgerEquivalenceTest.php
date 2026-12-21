<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRun;
use App\Services\SqlChat\SqlRunLoop;
use Generator;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Реестр условий сверяет заявленный отбор с тем, что реально стоит в SQL. Признак-флаг каталога («внутренний поставщик»)
 * можно выразить и самим флагом, и названием поставщика из вопроса: оба способа исключают одни и те же строки.
 */
final class FilterLedgerEquivalenceTest extends TestCase
{
    private const PERIOD = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'];

    /**
     * @param  list<array{column: string, op: string, value: mixed}>  $filters
     */
    private function planAndRun(string $sql, array $filters): SqlRun
    {
        $reply = (string) json_encode([
            'interpretation' => 'Закупки внешних поставщиков за ноябрь.',
            'sql' => $sql,
            'period' => self::PERIOD,
            'filters' => $filters,
        ], JSON_UNESCAPED_UNICODE);
        $loop = new SqlRunLoop(
            new SqlPlanner(new ScriptedLlm([$reply, $reply, $reply])),
            app(SqlValidator::class),
            new FakeSqlExecutor([FakeSqlExecutor::result(['supplier', 'total'], ['String', 'Float64'], [['supplier' => 'Тест', 'total' => '10']])]),
            app(SemanticCatalog::class),
        );
        $generator = $loop->run(new SqlPlanRequest('Закупки по внешним поставщикам, исключая Амид РЦ, за ноябрь', '2026-12-19', 'purchases'), null);

        foreach ($generator as $stage) {
            unset($stage);
        }

        return $generator->getReturn();
    }

    /** @return Generator<string, array{0: string}> */
    public static function equivalentWays(): Generator
    {
        $where = "date >= '2026-11-01' AND date < '2026-12-01'";

        yield 'the flag itself' => ["SELECT supplier, sum(amount) AS total FROM purchases WHERE {$where} AND is_internal_supplier = 0 GROUP BY supplier"];
        yield 'the name from the question' => ["SELECT supplier, sum(amount) AS total FROM purchases WHERE {$where} AND supplier != 'Амид РЦ' GROUP BY supplier"];
        yield 'the name in NOT IN' => ["SELECT supplier, sum(amount) AS total FROM purchases WHERE {$where} AND supplier NOT IN ('Амид РЦ') GROUP BY supplier"];
        yield 'the name in lower case' => ["SELECT supplier, sum(amount) AS total FROM purchases WHERE {$where} AND lowerUTF8(supplier) != 'амид рц' GROUP BY supplier"];
        yield 'the name inside a CTE' => ["WITH buy AS (SELECT supplier, sum(amount) AS total FROM purchases WHERE {$where} AND supplier <> 'Амид РЦ' GROUP BY supplier) SELECT supplier, total FROM buy"];
    }

    /**
     * @dataProvider equivalentWays
     */
    public function test_the_flag_filter_is_applied_when_the_internal_supplier_is_excluded_by_name(string $sql): void
    {
        $run = $this->planAndRun($sql, [['column' => 'is_internal_supplier', 'op' => '=', 'value' => 0]]);

        $this->assertSame([], $run->missingDimensions);
        $this->assertNotNull($run->result);
    }

    public function test_a_filter_with_no_trace_in_the_sql_is_still_reported(): void
    {
        $sql = "SELECT supplier, sum(amount) AS total FROM purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY supplier";

        $run = $this->planAndRun($sql, [['column' => 'is_internal_supplier', 'op' => '=', 'value' => 0]]);

        $this->assertSame([['column' => 'is_internal_supplier', 'exists' => true]], $run->missingDimensions);
    }

    public function test_excluding_some_other_supplier_does_not_count_as_excluding_the_internal_one(): void
    {
        $sql = "SELECT supplier, sum(amount) AS total FROM purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND supplier != 'Таджеро' GROUP BY supplier";

        $run = $this->planAndRun($sql, [['column' => 'is_internal_supplier', 'op' => '=', 'value' => 0]]);

        $this->assertSame([['column' => 'is_internal_supplier', 'exists' => true]], $run->missingDimensions);
    }
}
