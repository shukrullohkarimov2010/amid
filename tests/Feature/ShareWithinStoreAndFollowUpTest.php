<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Разговоры 08.12: «яблоки в соотношении с товарооборотом» получали «общих продаж магазинов нет»,
 * «за последние 2 недели» не запоминалось, а «это по всем магазинам?» получало другой период.
 */
final class ShareWithinStoreAndFollowUpTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-09-30');

        Http::fake(fn () => Http::response(json_encode(['first_date' => '2026-06-01', 'last_date' => '2026-09-28', 'rows' => 1000])));

        $assortment = new FakeAssortment(
            names: ['Яблоко кг Крепсон', 'Яблоко кг Симиренко', 'Яблоко кг Акция'],
            categories: ['Яблоко', 'Бакалея'],
            categoryOfStem: ['яблок' => 'Яблоко'],
            warehouses: ['Гипермаркет Москва Северный', 'Супермаркет Омск Заречный'],
        );

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function shareQuestions(): array
    {
        return [
            'в соотношении с товарооборотом' => ['какой магазин продает яблоки больше всего, в соотношении с товарооборота'],
            'в пропорции каждого магазина' => ['нужно посмотреть в пропорции каждого магазина в отдельности, то есть доля продаж яблок в доле продаж этого же магазина и сравнить результаты'],
            'доля в продажах каждого магазина' => ['доля яблок в продажах каждого магазина за август'],
        ];
    }

    #[DataProvider('shareQuestions')]
    public function test_the_share_is_planned_inside_each_store(string $question): void
    {
        $plans = $this->planner->planAll($question);

        $this->assertCount(1, $plans);
        $this->assertSame(['warehouse'], $plans[0]->arguments['dimensions']);
        $this->assertTrue($plans[0]->arguments['share_of_whole']);
        $this->assertTrue($plans[0]->arguments['order_by_share']);
        $this->assertSame(['revenue'], $plans[0]->arguments['measures']);
        $this->assertNotSame([], $plans[0]->arguments['filters']);
    }

    public function test_a_window_of_two_weeks_is_kept_by_the_next_question(): void
    {
        $previous = 'какие товары лучше продаются за последние 2 недели';
        $anchor = $this->planner->planAll($previous)[0];

        $plan = $this->planner->planAll('топ 5 магазинов по количеству продаж', null, $previous)[0];

        $this->assertSame($anchor->arguments['period_start'], $plan->arguments['period_start']);
        $this->assertSame($anchor->arguments['period_end'], $plan->arguments['period_end']);
        $this->assertSame(13, (int) Carbon::parse($plan->arguments['period_start'])->diffInDays($plan->arguments['period_end']));
        $this->assertArrayNotHasKey('period', $plan->arguments);
    }

    public function test_asking_whether_it_is_every_store_repeats_the_measure_and_period_of_the_last_answer(): void
    {
        $previous = 'как менялось количество продаж по неделям';
        $anchor = $this->planner->planAll($previous)[0];

        $plan = $this->planner->planAll('это количество во всех магазинах', null, $previous)[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['quantity'], $plan->arguments['measures']);
        $this->assertSame(['warehouse'], $plan->arguments['dimensions']);
        $this->assertSame($anchor->arguments['period'], $plan->arguments['period']);
        $this->assertStringContainsString('был по всей сети', (string) $plan->focus);
    }

    public function test_the_tool_divides_by_the_sales_of_the_same_store_and_sorts_by_the_share(): void
    {
        $this->fakeStoreSales();

        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Яблоко']],
            'share_of_whole' => true, 'order_by_share' => true,
        ])['data'];

        // Больше всего яблок в рублях у «Большого», а доля в своих продажах выше у «Малого».
        $this->assertSame(['Малый', 'Большой'], array_column($data['rows'], 'warehouse'));
        $this->assertSame([5.0, 2.0], array_column($data['rows'], 'share_of_whole_percent'));
        $this->assertSame([1000.0, 10000.0], array_column($data['whole_by_row'], 'whole'));
        $this->assertSame(2.27, $data['network_share_percent']);
        $this->assertStringContainsString('во всех продажах каждой строки разреза', $data['conclusion']);
        $this->assertStringContainsString('не пиши, что общих продаж нет', $data['answer_guidance']);
    }

    private function fakeStoreSales(): void
    {
        Http::swap(new Factory);
        Http::fake(function (Request $request) {
            $sql = $request->body();

            $rows = match (true) {
                str_contains($sql, 'min(date) AS first_date') => [['first_date' => '2026-06-01', 'last_date' => '2026-09-28', 'rows' => 1000]],
                str_contains($sql, 'max(updated_at)') => [['updated_at' => '2026-09-28 03:00:00']],
                str_contains($sql, 'DISTINCT') => [['value' => 'Яблоко']],
                str_contains($sql, 'd_warehouse') && str_contains($sql, "'Яблоко'") => [['d_warehouse' => 'Большой', 'm_revenue' => 200.0], ['d_warehouse' => 'Малый', 'm_revenue' => 50.0]],
                str_contains($sql, 'd_warehouse') => [['d_warehouse' => 'Большой', 'm_revenue' => 10000.0], ['d_warehouse' => 'Малый', 'm_revenue' => 1000.0]],
                str_contains($sql, "'Яблоко'") => [['m_revenue' => 250.0]],
                default => [['m_revenue' => 11000.0]],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }
}
