<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Enums\AnswerStatus;
use App\Services\Agent\AnswerStatusResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Analytics\SemanticLayer;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DATA-011: когда в инструмент попадает показатель или разрез, которого в данных нет («чистая прибыль», «скидки»,
 * «продавец»), он отвечает «в данных нет» с причиной `not_defined`, а не «уточните запрос» и не ближайшим показателем.
 * Опечатка в названии остаётся обычной ошибкой запроса: подсказка допустимых имён нужна, чтобы исправить её.
 */
final class AbsentMeasureAtToolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function absentRequests(): array
    {
        $base = ['table' => 'sales', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30'];

        return [
            'чистая прибыль как показатель' => [$base + ['measures' => ['net_profit']], 'net_profit'],
            'расходы как показатель' => [$base + ['measures' => ['operating_expenses']], 'operating_expenses'],
            'скидки как показатель' => [$base + ['measures' => ['revenue', 'discounts']], 'discounts'],
            'план-факт как показатель' => [$base + ['measures' => ['plan_fact']], 'plan_fact'],
            'продавец как разрез' => [$base + ['measures' => ['revenue'], 'dimensions' => ['seller']], 'seller'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('absentRequests')]
    public function test_an_absent_measure_is_a_data_gap_not_a_clarification(array $arguments, string $id): void
    {
        $result = $this->tool()->execute($arguments, null);

        $this->assertFalse($result['success']);
        $this->assertSame('not_defined', $result['code']);
        $this->assertSame('not_defined', $result['reason']);
        $this->assertSame($id, $result['absent']['id']);
        $this->assertStringContainsString('в данных нет', $result['error']);
        $this->assertStringContainsString($result['absent']['answer_policy'], $result['error']);
        $this->assertSame(AnswerStatus::DataGap, AnswerStatusResolver::forResult($result));
    }

    public function test_a_typo_in_a_measure_is_still_an_ordinary_query_error(): void
    {
        $result = $this->tool()->execute(['table' => 'sales', 'measures' => ['revnue'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30'], null);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertArrayNotHasKey('reason', $result);
        $this->assertStringContainsString('Доступны:', $result['error']);
    }

    /**
     * Класс: любой показатель, названный слоем отсутствующим, и в самом деле неизвестен схеме,
     * иначе инструмент ответил бы «нет» там, где расчёт возможен.
     */
    public function test_every_absent_id_is_unknown_to_the_schema(): void
    {
        $schema = new AnalyticsSchema;

        foreach ((new SemanticLayer($schema))->absentMeasures() as $id => $definition) {
            foreach ($schema->tables() as $table) {
                $this->assertFalse($schema->hasMeasure($table, $id), $id);
                $this->assertFalse($schema->hasColumn($table, $id), $id);
            }
        }
    }

    private function tool(): PivotQueryTool
    {
        $schema = new AnalyticsSchema;
        $warehouse = new class extends ClickHouseService
        {
            public function __construct() {}

            public function readQuery(string $query): array
            {
                return str_contains($query, 'min(date)')
                    ? [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]]
                    : [];
            }
        };

        return new PivotQueryTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));
    }
}
