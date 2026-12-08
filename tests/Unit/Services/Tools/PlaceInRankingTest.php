<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «На каком месте поставщик» отвечался общим итогом закупок по всем поставщикам: место за границей показанных строк
 * по ним не определить. Инструмент считает место отдельным запросом по всему разрезу, а модель его не вычисляет.
 */
final class PlaceInRankingTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    private bool $rankQueryFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->queries = [];
        $this->rankQueryFails = false;

        Http::fake(function (Request $request) {
            $body = $request->body();
            $this->queries[] = $body;

            if ($this->rankQueryFails && str_contains($body, 'AS better')) {
                return Http::response('boom', 500);
            }

            $rows = match (true) {
                str_contains($body, 'SELECT DISTINCT supplier AS value') => [['value' => 'Азизи'], ['value' => 'Туркуаз Колгейт-Палмалив']],
                str_contains($body, 'AS better') => [['total' => 765, 'better' => 56]],
                str_contains($body, 'min(date) AS first_date') => [['first_date' => '2026-09-05', 'last_date' => '2026-12-05', 'rows' => 1000]],
                str_contains($body, 'max(updated_at) AS updated_at') => [['updated_at' => '2026-12-05 03:00:00']],
                default => [['d_supplier' => 'Туркуаз Колгейт-Палмалив', 'm_purchase_amount' => 1307929.21]],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function ask(array $extra = []): array
    {
        return app(PivotQueryTool::class)->execute(array_merge([
            'table' => 'purchases', 'measures' => ['purchase_amount'], 'period_start' => '2026-09-05', 'period_end' => '2026-12-05',
            'dimensions' => ['supplier'], 'order_by' => 'purchase_amount', 'order_direction' => 'desc', 'limit' => 1,
            'filters' => [['column' => 'supplier', 'operator' => 'eq', 'value' => 'Туркуаз Колгейт-Палмалив']],
        ], $extra))['data'];
    }

    private function rankSql(): string
    {
        foreach ($this->queries as $sql) {
            if (str_contains($sql, 'AS better')) {
                return $sql;
            }
        }

        return '';
    }

    public function test_the_place_is_one_more_than_the_values_that_are_strictly_better(): void
    {
        $data = $this->ask(['rank_among' => true]);

        $this->assertSame(57, $data['rows'][0]['rank']);
        $this->assertSame(765, $data['ranking_total']);
        $this->assertStringContainsString('место 57 из 765', $data['conclusion']);
        $this->assertStringContainsString('ranking_total = 765', $data['answer_guidance']);
    }

    public function test_the_rank_query_covers_the_whole_split_and_not_the_named_supplier_alone(): void
    {
        $this->ask(['rank_among' => true]);

        $sql = $this->rankSql();

        // Отбор названного снят: место считается среди всех поставщиков за тот же период, а название стоит лишь в сравнении итога.
        $this->assertSame(1, substr_count($sql, "'Туркуаз Колгейт-Палмалив'"));
        $this->assertStringContainsString("WHERE d_supplier = 'Туркуаз Колгейт-Палмалив'", $sql);
        $this->assertStringContainsString("'2026-09-05'", $sql);
        $this->assertStringContainsString('m_purchase_amount >', $sql);
        $this->assertStringNotContainsString('LIMIT 1)', $sql);
    }

    public function test_the_ascending_order_counts_the_values_that_are_lower(): void
    {
        $this->ask(['rank_among' => true, 'order_direction' => 'asc']);

        $this->assertStringContainsString('m_purchase_amount <', $this->rankSql());
    }

    public function test_without_the_flag_there_is_no_rank_and_no_extra_query(): void
    {
        $data = $this->ask();

        $this->assertArrayNotHasKey('rank', $data['rows'][0]);
        $this->assertArrayNotHasKey('ranking_total', $data);
        $this->assertSame('', $this->rankSql());
    }

    public function test_a_failed_rank_query_leaves_the_answer_without_a_place_and_does_not_invent_one(): void
    {
        $this->rankQueryFails = true;

        $data = $this->ask(['rank_among' => true]);

        $this->assertArrayNotHasKey('rank', $data['rows'][0]);
        $this->assertArrayNotHasKey('ranking_total', $data);
    }
}
