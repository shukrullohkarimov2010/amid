<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Authorization\AccessScope;
use App\Services\Charts\InsightResultWidgets;
use App\Services\Data\ClickHouseService;
use App\Services\Insights\InsightEngine;
use App\Services\Insights\InsightRequest;
use App\Services\Insights\QueryPool;
use Illuminate\Support\Carbon;
use Tests\Support\FakeInsightMart;
use Tests\Support\FakeInsightWarehouse;
use Tests\Support\InsightFacts;
use Tests\TestCase;

/**
 * Виджеты результата движка причин строятся только из результата движка: каждое число виджета есть в результате
 * (или является явно названной суммой для сверки моста), класс находки назван словами, неполная рекомендация не
 * показывается, мост вкладов сходится с изменением итога и называет расхождение «не объяснено».
 */
final class WidgetsInsightResultTest extends TestCase
{
    private const CURRENT_START = '2026-12-07';

    private const CURRENT_END = '2026-12-13';

    private const MART_START = '2026-11-09';

    /** Поля виджета, которые являются производными суммами для сверки, а не копией числа результата. */
    private const DERIVED = ['sum_of_steps', 'diff', 'unexplained', 'drivers_more', 'groups_total', 'rows', 'priority', 'within_days', 'groups'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-14 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function explain(InsightFacts $facts): array
    {
        $warehouse = new FakeInsightWarehouse($facts);
        $this->app->instance(ClickHouseService::class, $warehouse);
        $this->app->forgetInstance(DataFreshnessProbe::class);

        $engine = $this->app->make(InsightEngine::class);
        $request = new InsightRequest('revenue', ['start' => self::CURRENT_START, 'end' => self::CURRENT_END, 'label' => 'последние 7 дней', 'days' => 7]);

        return AccessScope::run(
            AccessScope::unrestricted(),
            fn (): array => $engine->explainRequest($request, static fn (QueryPool $pool): FakeInsightMart => new FakeInsightMart($pool, $facts)),
        );
    }

    private function facts(): InsightFacts
    {
        return InsightFacts::generate(11, self::MART_START, self::CURRENT_END, 12, 6, 4, 0.05, 0.10, 0.03);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<float>
     */
    private function numbersOf(array $payload): array
    {
        $numbers = [];
        array_walk_recursive($payload, static function (mixed $value) use (&$numbers): void {
            if (is_int($value) || is_float($value)) {
                $numbers[] = (float) $value;
            }
        });

        return $numbers;
    }

    /**
     * Каждое число виджета (кроме названных производных) есть среди чисел результата с точностью до округления до сотых.
     *
     * @param  array<string, mixed>  $widget
     * @param  list<float>  $source
     * @return list<string> пути чисел, которых в результате нет
     */
    private function foreign(array $widget, array $source, string $path = ''): array
    {
        $missing = [];

        foreach ($widget as $key => $value) {
            $here = $path === '' ? (string) $key : $path.'.'.$key;

            if (is_array($value)) {
                $missing = [...$missing, ...$this->foreign($value, $source, $here)];

                continue;
            }

            if ((! is_int($value) && ! is_float($value)) || in_array((string) $key, [...self::DERIVED, 'tolerance'], true) || str_contains($here, 'unexplained.')) {
                continue;
            }

            $found = false;

            foreach ($source as $candidate) {
                if (abs($candidate - (float) $value) <= 0.0051) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                $missing[] = $here.'='.$value;
            }
        }

        return $missing;
    }

    /**
     * @param  list<array<string, mixed>>  $widgets
     * @return list<array<string, mixed>>
     */
    private function ofType(array $widgets, string $type): array
    {
        return array_values(array_filter($widgets, static fn (array $widget): bool => $widget['type'] === $type));
    }

    public function test_every_number_of_every_widget_comes_from_the_engine_result(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        $widgets = (new InsightResultWidgets)->build($result);
        $source = $this->numbersOf($result);

        $this->assertNotEmpty($this->ofType($widgets, 'kpi-delta'));
        $this->assertNotEmpty($this->ofType($widgets, 'bridge-waterfall'));
        $this->assertNotEmpty($this->ofType($widgets, 'finding-card'));

        foreach ($widgets as $index => $widget) {
            $this->assertSame([], $this->foreign($widget, $source), 'Виджет '.$index.' ('.$widget['type'].') несёт число, которого нет в результате движка.');
        }
    }

    public function test_the_headline_card_copies_the_totals_and_names_the_basis(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        $card = $this->ofType((new InsightResultWidgets)->build($result), 'kpi-delta')[0];

        $this->assertEqualsWithDelta($result['totals']['current'], $card['value'], 0.005);
        $this->assertEqualsWithDelta($result['totals']['delta'], $card['delta'], 0.005);
        $this->assertEqualsWithDelta($result['totals']['delta_percent'], $card['delta_percent'], 0.005);
        $this->assertEqualsWithDelta($result['totals']['basis'], $card['basis_value'], 0.005);
        $this->assertStringContainsString($result['basis']['label'], (string) $card['caption']);
        $this->assertSame('money', $card['unit']);
    }

    public function test_the_bridges_add_up_to_the_change_of_the_total_and_the_rest_is_one_step(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        $bridges = $this->ofType((new InsightResultWidgets)->build($result), 'bridge-waterfall');
        $kinds = array_column($bridges, 'kind');

        $this->assertContains('factors', $kinds);
        $this->assertContains('store', $kinds);
        $this->assertContains('category', $kinds);

        foreach ($bridges as $bridge) {
            $sum = array_sum(array_column($bridge['steps'], 'value')) + ($bridge['rest']['value'] ?? 0.0) + ($bridge['unexplained']['value'] ?? 0.0);
            $this->assertEqualsWithDelta($result['totals']['delta'], $sum, 0.05, 'Сумма ступеней моста «'.$bridge['kind'].'» равна изменению итога.');
            $this->assertEqualsWithDelta($result['totals']['basis'], $bridge['start']['value'], 0.005);
            $this->assertEqualsWithDelta($result['totals']['current'], $bridge['end']['value'], 0.005);
            $this->assertEqualsWithDelta($result['totals']['basis'] + $result['totals']['delta'], $bridge['end']['value'], 0.05, 'База плюс изменение — итог периода.');
        }

        $store = $bridges[array_search('store', $kinds, true)];
        $this->assertLessThanOrEqual(10, count($store['steps']));
        $this->assertEqualsWithDelta($result['contributions']['store']['rest']['delta'], $store['rest']['value'], 0.005, '«Остальные» — агрегат остатка, а не отбрасывание.');
        $this->assertSame($result['contributions']['store']['rest']['groups'], $store['rest']['groups']);
    }

    public function test_a_gap_between_the_parts_and_the_total_is_shown_as_not_explained(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        usort($result['decomposition'], static fn (array $a, array $b): int => abs($b['effect']) <=> abs($a['effect']));
        $dropped = array_shift($result['decomposition']);

        $factors = $this->ofType((new InsightResultWidgets)->build($result), 'bridge-waterfall')[0];

        $this->assertSame('factors', $factors['kind']);
        $this->assertNotNull($factors['unexplained']);
        $this->assertSame('Не объяснено', $factors['unexplained']['label']);
        $this->assertEqualsWithDelta($dropped['effect'], $factors['unexplained']['value'], 0.01);
        $this->assertFalse($factors['check']['ok']);
        $this->assertEqualsWithDelta($result['totals']['delta'], array_sum(array_column($factors['steps'], 'value')) + $factors['unexplained']['value'], 0.05);
    }

    public function test_findings_say_their_class_in_words_and_carry_the_engine_numbers(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        $cards = $this->ofType((new InsightResultWidgets)->build($result), 'finding-card');

        $this->assertCount(count($result['findings']), $cards);

        $words = ['fact' => 'Факт', 'hypothesis' => 'Гипотеза', 'unverifiable' => 'Проверить вне данных'];

        foreach ($cards as $index => $card) {
            $finding = $result['findings'][$index];
            $this->assertSame($words[$finding['class']], $card['class_label']);
            $this->assertSame($finding['statement'], $card['statement']);
            $this->assertSame($finding['id'], $card['id']);

            if (isset($finding['magnitude']['delta'])) {
                $delta = array_values(array_filter($card['numbers'], static fn (array $n): bool => $n['key'] === 'delta'))[0];
                $this->assertEqualsWithDelta($finding['magnitude']['delta'], $delta['value'], 0.005);
            }
        }
    }

    public function test_a_hypothesis_card_names_why_the_conclusion_is_not_confirmed(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        $result['reconciliation']['ok'] = false;
        $result['reconciliation']['sum_of_parts'] = 100.0;
        $result['reconciliation']['total'] = 90.0;
        $result['findings'][0]['class'] = 'hypothesis';

        $cards = $this->ofType((new InsightResultWidgets)->build($result), 'finding-card');

        $this->assertSame('Гипотеза', $cards[0]['class_label']);
        $this->assertNotEmpty($cards[0]['caveats']);
        $this->assertStringContainsString('Сверка по разрезам не сошлась', $cards[0]['caveats'][0]);
    }

    public function test_a_recommendation_shows_all_seven_fields_and_an_incomplete_one_is_not_shown(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        $this->assertNotEmpty($result['recommendations'], 'В тестовых данных у падения магазина есть рекомендация.');

        $cards = $this->ofType((new InsightResultWidgets)->build($result), 'recommendation-card');
        $this->assertCount(count($result['recommendations']), $cards);

        $recommendation = $result['recommendations'][0];
        $card = $cards[0];
        $this->assertSame($recommendation['action'], $card['action']);
        $this->assertSame($recommendation['finding_id'], $card['finding_id']);
        $this->assertSame($recommendation['confidence'], $card['confidence']);
        $this->assertSame($recommendation['priority'], $card['priority']);
        $this->assertSame($recommendation['how_to_verify']['within_days'], $card['how_to_verify']['within_days']);
        $this->assertCount(count($recommendation['evidence']), $card['evidence']);

        if ($recommendation['effect'] !== null) {
            $this->assertEqualsWithDelta($recommendation['effect']['low'], $card['effect']['low'], 0.005);
            $this->assertEqualsWithDelta($recommendation['effect']['high'], $card['effect']['high'], 0.005);
        }

        unset($result['recommendations'][0]['how_to_verify']);
        $this->assertSame([], $this->ofType((new InsightResultWidgets)->build($result), 'recommendation-card'));
    }

    public function test_a_measure_that_does_not_add_up_by_a_dimension_gets_no_bridge_by_it(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));
        $result['metric']['additive']['store'] = false;

        $kinds = array_column($this->ofType((new InsightResultWidgets)->build($result), 'bridge-waterfall'), 'kind');

        $this->assertNotContains('store', $kinds);
        $this->assertContains('category', $kinds);
    }

    public function test_a_result_without_a_total_becomes_an_honest_empty_card(): void
    {
        $widgets = (new InsightResultWidgets)->build([
            'schema' => 'insight.result/1',
            'status' => 'no_data',
            'totals' => ['current' => null],
            'summary' => 'Продаж по этому отбору за период нет.',
        ]);

        $this->assertCount(1, $widgets);
        $this->assertSame('empty', $widgets[0]['type']);
        $this->assertSame('Продаж по этому отбору за период нет.', $widgets[0]['caption']);
        $this->assertSame([], (new InsightResultWidgets)->build(['schema' => 'other/1']));
    }
}
