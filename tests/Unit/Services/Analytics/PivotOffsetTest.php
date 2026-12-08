<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\DTO\Analytics\PivotSpec;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use Tests\TestCase;

/**
 * Сдвиг выборки: страницы таблицы берутся тем же запросом, что и первая, со смещением.
 */
class PivotOffsetTest extends TestCase
{
    /** @param  array<string, mixed>  $extra */
    private function sql(array $extra = []): string
    {
        $spec = PivotSpec::fromArray([
            'measures' => ['revenue'],
            'dimensions' => ['product_name'],
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'limit' => 10,
            ...$extra,
        ], app(AnalyticsSchema::class), app(PeriodResolver::class));

        return app(QueryCompiler::class)->compile($spec);
    }

    public function test_without_an_offset_the_query_is_the_same_as_before(): void
    {
        $this->assertStringEndsWith(' LIMIT 10', $this->sql());
        $this->assertStringNotContainsString('OFFSET', $this->sql());
        $this->assertStringNotContainsString('OFFSET', $this->sql(['offset' => 0]));
    }

    public function test_an_offset_follows_the_limit(): void
    {
        $this->assertStringEndsWith(' LIMIT 10 OFFSET 20', $this->sql(['offset' => 20]));
    }

    public function test_ties_are_ordered_by_the_dimension_so_pages_do_not_overlap(): void
    {
        $this->assertMatchesRegularExpression('/ORDER BY .*, .*product_name.* ASC/s', $this->sql(['offset' => 10, 'order_by' => 'revenue']));
    }

    public function test_a_bad_offset_is_refused(): void
    {
        foreach ([-1, 1_000_001, 'десять', 1.5] as $bad) {
            try {
                $this->sql(['offset' => $bad]);
                $this->fail('Смещение '.json_encode($bad).' должно быть отклонено.');
            } catch (InvalidAnalyticsQueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
