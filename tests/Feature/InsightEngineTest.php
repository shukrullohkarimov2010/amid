<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\Insights\Data\InsightDataSource;
use App\Services\Insights\Data\InsightQuery;
use App\Services\Insights\InsightCache;
use App\Services\Insights\InsightEngine;
use App\Services\Insights\InsightRequest;
use App\Services\Insights\QueryPool;
use Illuminate\Support\Carbon;
use Tests\Support\FakeInsightMart;
use Tests\Support\FakeInsightWarehouse;
use Tests\Support\InsightFacts;
use Tests\TestCase;

/**
 * Движок причин на выдуманной витрине с внедрённой причиной: нашёл ли он то, что внесли, назвал ли верно, не придумал
 * ли причин там, где был один шум, не показал ли магазин, на который у пользователя нет прав, и честно ли сказал о
 * том, что не успел проверить.
 *
 * Периоды: анализируется 7–13 декабря, база — предыдущие семь дней (30 ноября – 6 декабря); витрина загружена по 13 декабря.
 */
final class InsightEngineTest extends TestCase
{
    private const CURRENT_START = '2026-12-07';

    private const CURRENT_END = '2026-12-13';

    private const MART_START = '2026-11-09';

    /** Виды находок, которые называют причину изменения; новые магазины и «причина вне данных» причинами не считаются. */
    private const CAUSAL = ['group_change', 'systemic_change', 'total_change', 'concentrated_in_day', 'price_volume_mix'];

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
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function week(): array
    {
        return ['start' => self::CURRENT_START, 'end' => self::CURRENT_END, 'label' => 'последние 7 дней', 'days' => 7];
    }

    private function facts(int $seed = 11, float $storeNoise = 0.05, float $cellNoise = 0.10, float $dayNoise = 0.03): InsightFacts
    {
        return InsightFacts::generate($seed, self::MART_START, self::CURRENT_END, 12, 6, 4, $storeNoise, $cellNoise, $dayNoise);
    }

    /**
     * @param  (callable(): float)|null  $clock
     * @return array<string, mixed>
     */
    private function explain(InsightFacts $facts, ?AccessScope $scope = null, ?InsightRequest $request = null, ?callable $clock = null): array
    {
        $warehouse = new FakeInsightWarehouse($facts);
        $this->app->instance(ClickHouseService::class, $warehouse);
        $this->app->forgetInstance(DataFreshnessProbe::class);

        $engine = $this->app->make(InsightEngine::class);
        $request ??= new InsightRequest('revenue', $this->week());

        return AccessScope::run(
            $scope ?? AccessScope::unrestricted(),
            fn (): array => $engine->explainRequest(
                $request,
                static fn (QueryPool $pool): FakeInsightMart => new FakeInsightMart($pool, $facts),
                $clock === null ? null : \Closure::fromCallable($clock),
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    private function findingsOf(array $result, string $kind): array
    {
        return array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['kind'] === $kind));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    private function causes(array $result): array
    {
        return array_values(array_filter($result['findings'], static fn (array $finding): bool => in_array($finding['kind'], self::CAUSAL, true) && in_array($finding['class'], ['fact', 'hypothesis'], true)));
    }

    /**
     * Изменение показателя по строкам витрины — независимый от движка расчёт для сверки.
     *
     * @param  callable(array<string, mixed>): bool  $matches
     */
    private function deltaOf(InsightFacts $facts, callable $matches, string $field = 'revenue'): float
    {
        $delta = 0.0;

        foreach ($facts->rows() as $row) {
            if (! $matches($row)) {
                continue;
            }

            if ($row['date'] >= self::CURRENT_START && $row['date'] <= self::CURRENT_END) {
                $delta += $row[$field];
            } elseif ($row['date'] >= '2026-11-30' && $row['date'] <= '2026-12-06') {
                $delta -= $row[$field];
            }
        }

        return $delta;
    }

    public function test_a_store_that_dropped_is_found_and_named_with_the_right_number(): void
    {
        $facts = $this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END);

        $result = $this->explain($facts);

        $this->assertSame(InsightEngine::SCHEMA, $result['schema']);
        $this->assertSame('ok', $result['status']);
        $this->assertNull($result['empty_reason']);

        $stores = array_values(array_filter($this->findingsOf($result, 'group_change'), static fn (array $finding): bool => $finding['subject']['role'] === 'store'));
        $this->assertCount(1, $stores, 'Назван ровно один магазин, и это тот, что упал.');
        $this->assertSame('Точка 05', $stores[0]['subject']['value']);
        $this->assertSame('down', $stores[0]['direction']);
        $this->assertSame('fact', $stores[0]['class']);

        $expected = $this->deltaOf($facts, static fn (array $row): bool => $row['store'] === 'Точка 05');
        $this->assertEqualsWithDelta($expected, $stores[0]['magnitude']['delta'], 0.5, 'Число изменения магазина совпадает с независимым расчётом по строкам.');
        $this->assertStringContainsString('Точка 05', $stores[0]['statement']);

        $this->assertNotEmpty($stores[0]['drivers']);
        $this->assertSame('category', $stores[0]['drivers'][0]['role']);

        $this->assertSame([], array_values(array_filter($this->findingsOf($result, 'group_change'), static fn (array $finding): bool => $finding['subject']['role'] === 'category')), 'Падение одного магазина не приписано категориям.');
    }

    public function test_contributions_add_up_to_the_total_and_reconciliation_holds(): void
    {
        $facts = $this->facts(5)->scaleStore('Точка 02', 0.5, self::CURRENT_START, self::CURRENT_END);

        $result = $this->explain($facts);

        $total = $this->deltaOf($facts, static fn (): bool => true);
        $this->assertEqualsWithDelta($total, $result['totals']['delta'], 0.5);

        $this->assertTrue($result['reconciliation']['ok']);
        $this->assertLessThanOrEqual(0.5, abs($result['reconciliation']['diff']));
        $this->assertGreaterThanOrEqual(2, count($result['reconciliation']['checks']), 'Сверка — по независимым разрезам: категории против магазинов и раскладка цена-объём-структура.');

        foreach (['store', 'category'] as $role) {
            $listed = array_sum(array_column($result['contributions'][$role]['groups'], 'delta'));
            $this->assertEqualsWithDelta($total, $listed + $result['contributions'][$role]['rest']['delta'], 0.5, 'Сумма вкладов по разрезу «'.$role.'» равна итогу.');
        }

        $effects = array_sum(array_column($result['decomposition'], 'effect'));
        $this->assertEqualsWithDelta($total, $effects, 0.5, 'Сумма эффектов цены, объёма и структуры равна изменению итога.');
    }

    public function test_provenance_carries_checks_query_count_time_and_the_access_hash(): void
    {
        $result = $this->explain($this->facts()->scaleStore('Точка 05', 0.6, self::CURRENT_START, self::CURRENT_END));

        $provenance = $result['provenance'];
        $this->assertSame('insight_engine', $provenance['tool']);
        $this->assertSame('all', $provenance['scope_hash']);
        $this->assertSame('all', $result['scope']['access_hash']);
        $this->assertGreaterThan(0, $provenance['query_count']);
        $this->assertLessThanOrEqual(12, $provenance['query_count']);
        $this->assertIsInt($provenance['time_ms']);
        $this->assertSame($provenance['query_count'], $result['coverage']['queries']);
        $this->assertNotEmpty($provenance['queries']);

        foreach ($provenance['queries'] as $query) {
            $this->assertArrayHasKey('id', $query);
            $this->assertArrayHasKey('purpose', $query);
            $this->assertArrayHasKey('rows', $query);
        }

        $checkIds = array_column($provenance['checks'], 'id');
        $this->assertContains('partial_last_day', array_column($result['data_checks'], 'id'));
        $this->assertContains('stale_mart', $checkIds);
        $this->assertContains('new_store', array_column($result['data_checks'], 'id'));
        $this->assertSame([], $provenance['conclusion_blocked_by']);
        $this->assertFalse($result['coverage']['truncated']);
    }

    public function test_a_category_that_dropped_in_every_store_is_found_as_a_category(): void
    {
        $facts = $this->facts(3)->scaleCategory('Группа C', 0.5, self::CURRENT_START, self::CURRENT_END);

        $result = $this->explain($facts);

        $categories = array_values(array_filter($this->findingsOf($result, 'group_change'), static fn (array $finding): bool => $finding['subject']['role'] === 'category'));
        $this->assertCount(1, $categories);
        $this->assertSame('Группа C', $categories[0]['subject']['value']);
        $this->assertSame('down', $categories[0]['direction']);
        $this->assertEqualsWithDelta(
            $this->deltaOf($facts, static fn (array $row): bool => $row['category'] === 'Группа C'),
            $categories[0]['magnitude']['delta'],
            0.5,
        );
        $this->assertGreaterThan(50, $categories[0]['magnitude']['share_of_change_percent']);

        $this->assertSame([], array_filter($this->findingsOf($result, 'group_change'), static fn (array $finding): bool => $finding['subject']['role'] === 'store'), 'Падение категории во всех магазинах не приписано ни одному магазину.');
        $this->assertSame([], $this->findingsOf($result, 'systemic_change'), 'Категория объясняет изменение, поэтому «общесетевая причина» не добавляется.');
        $this->assertStringContainsString('не локальное', $categories[0]['statement']);
    }

    public function test_a_price_drop_is_found_as_a_price_effect_and_the_decomposition_reconciles(): void
    {
        $facts = $this->facts(9)->scaleAll(0.8, self::CURRENT_START, self::CURRENT_END, 'revenue');

        $result = $this->explain($facts);

        $mix = $this->findingsOf($result, 'price_volume_mix');
        $this->assertCount(1, $mix);
        $this->assertSame('price', $mix[0]['subject']['value']);
        $this->assertSame('down', $mix[0]['direction']);
        $this->assertGreaterThan(80, abs($mix[0]['magnitude']['share_of_change_percent']), 'Объём почти не менялся: изменение — в основном цена.');

        $effects = array_column($result['decomposition'], 'effect', 'factor');
        $this->assertEqualsWithDelta($result['totals']['delta'], array_sum($effects), 0.5);
        $this->assertEqualsWithDelta($effects['price'], $mix[0]['magnitude']['delta'], 0.5);
        $this->assertLessThan(0.0, $effects['price']);
        $this->assertEqualsWithDelta(-0.2 / 0.8 * $result['totals']['current'], $effects['price'], abs(0.2 / 0.8 * $result['totals']['current']) * 0.05, 'Эффект цены близок к внесённому: −20 % цены.');
        $this->assertSame('price', array_keys($effects, min($effects))[0], 'Самый большой по модулю эффект — цена.');
        $this->assertTrue($result['reconciliation']['ok']);

        $this->assertSame([], $this->findingsOf($result, 'group_change'), 'Цена упала везде одинаково: ни один магазин и ни одна категория не выделяются.');
    }

    public function test_a_network_wide_drop_is_a_hypothesis_not_a_fact(): void
    {
        $facts = $this->facts(4)->scaleAll(0.9, self::CURRENT_START, self::CURRENT_END);

        $result = $this->explain($facts);

        $systemic = $this->findingsOf($result, 'systemic_change');
        $this->assertCount(1, $systemic);
        $this->assertSame('hypothesis', $systemic[0]['class']);
        $this->assertGreaterThanOrEqual(0.75, $systemic[0]['systemic']['same_sign_share']);
        $this->assertSame([], $this->findingsOf($result, 'group_change'));

        $this->assertContains('unverifiable', array_column($result['findings'], 'class'), 'Причина вне данных названа как непроверяемая.');

        foreach ($result['recommendations'] as $recommendation) {
            if ($recommendation['finding_id'] === $systemic[0]['id']) {
                $this->assertNull($recommendation['effect'], 'Эффекта без формулы из данных нет: число не придумано.');
            }
        }
    }

    public function test_noise_produces_no_cause_on_twenty_different_seeds(): void
    {
        $falseCauses = [];

        foreach (range(1, 20) as $seed) {
            $result = $this->explain($this->facts($seed));

            if ($this->causes($result) !== []) {
                $falseCauses[$seed] = array_map(static fn (array $finding): string => $finding['kind'].': '.$finding['statement'], $this->causes($result));

                continue;
            }

            $this->assertSame('ok_zero', $result['status'], 'seed '.$seed);
            $this->assertSame('no_significant_cause', $result['empty_reason'], 'seed '.$seed);
            $this->assertSame([], $result['recommendations'], 'seed '.$seed);
            $this->assertStringContainsStringIgnoringCase('значимых причин', $result['summary']);
            $this->assertNotEmpty($result['next_checks']);
        }

        $this->assertSame([], $falseCauses, 'Ложные причины на шуме: '.json_encode($falseCauses, JSON_UNESCAPED_UNICODE));
    }

    public function test_noise_with_heavier_swings_still_produces_no_cause_on_twenty_seeds(): void
    {
        $falseCauses = [];

        foreach (range(21, 40) as $seed) {
            $result = $this->explain($this->facts($seed, 0.09, 0.16, 0.05));

            if ($this->causes($result) !== []) {
                $falseCauses[$seed] = array_map(static fn (array $finding): string => $finding['kind'].': '.$finding['statement'], $this->causes($result));
            }
        }

        $this->assertSame([], $falseCauses, 'Ложные причины на сильном шуме: '.json_encode($falseCauses, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_store_the_user_has_no_rights_to_is_absent_from_the_findings_and_the_totals(): void
    {
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END);
        $allowed = array_values(array_diff(InsightFacts::storeNames(12), ['Точка 05']));

        $result = $this->explain($facts, new AccessScope(null, $allowed));

        $this->assertStringNotContainsString('Точка 05', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->causes($result), 'Падение было только в закрытом магазине: у оставшихся — шум.');
        $this->assertNotSame('all', $result['scope']['access_hash']);
        $this->assertSame($result['scope']['access_hash'], $result['provenance']['scope_hash']);
        $this->assertEqualsWithDelta(
            $this->deltaOf($facts, static fn (array $row): bool => $row['store'] !== 'Точка 05'),
            $result['totals']['delta'],
            0.5,
            'Итог собран только по магазинам области доступа.',
        );
    }

    public function test_asking_about_a_store_outside_the_rights_does_not_widen_them(): void
    {
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END);
        $allowed = array_values(array_diff(InsightFacts::storeNames(12), ['Точка 05']));
        $request = new InsightRequest('revenue', $this->week(), restrict: ['store' => ['Точка 05']]);

        $result = $this->explain($facts, new AccessScope(null, $allowed), $request);

        $this->assertSame('no_data', $result['status']);
        $this->assertSame('no_data', $result['empty_reason']);
        $this->assertSame([], $result['findings']);
        $this->assertSame([], $result['recommendations']);
    }

    public function test_a_category_outside_the_rights_is_absent_too(): void
    {
        $facts = $this->facts(3)->scaleCategory('Группа C', 0.5, self::CURRENT_START, self::CURRENT_END);
        $allowed = array_values(array_diff(InsightFacts::categoryNames(6), ['Группа C']));

        $result = $this->explain($facts, new AccessScope($allowed, null));

        $this->assertStringNotContainsString('Группа C', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->causes($result));
    }

    public function test_the_cache_of_one_scope_is_never_served_to_another(): void
    {
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END);
        $warehouse = new FakeInsightWarehouse($facts);
        $this->app->instance(ClickHouseService::class, $warehouse);
        $cache = new InsightCache;
        $request = new InsightRequest('revenue', $this->week());

        $full = AccessScope::unrestricted();
        $limited = new AccessScope(null, array_values(array_diff(InsightFacts::storeNames(12), ['Точка 05'])));

        $keyFull = $cache->key($request, $full->hash, 'w1');
        $keyLimited = $cache->key($request, $limited->hash, 'w1');
        $this->assertNotSame($keyFull, $keyLimited);
        $this->assertNotSame($cache->key($request, $full->hash, 'w1'), $cache->key($request, $full->hash, 'w2'), 'Новая выгрузка — другой ключ.');

        $cache->put($keyFull, ['scope' => ['access_hash' => $full->hash], 'findings' => ['секрет полной области']], 600);

        $this->assertNull($cache->get($keyLimited, $limited->hash));
        $this->assertNull($cache->get($keyFull, $limited->hash), 'Даже по чужому ключу результат другой области не отдаётся.');
        $this->assertNotNull($cache->get($keyFull, $full->hash));
    }

    public function test_a_store_opened_inside_the_window_is_named_as_an_opening_not_as_a_cause(): void
    {
        $facts = $this->facts(6)->openStore('Точка 12', '2026-12-09');

        $result = $this->explain($facts);

        $opened = $this->findingsOf($result, 'new_store');
        $this->assertCount(1, $opened);
        $this->assertSame('Точка 12', $opened[0]['subject']['value']);
        $this->assertStringContainsString('открытие', $opened[0]['statement']);

        foreach ($this->findingsOf($result, 'group_change') as $finding) {
            $this->assertNotSame('Точка 12', $finding['subject']['value'], 'Открытие не названо падением или ростом магазина.');
        }

        $this->assertSame([], $this->findingsOf($result, 'total_change'), 'Рост итога — открытие магазина, а не «размазанное изменение».');
        $this->assertContains('new_store', array_column($result['data_checks'], 'id'));
    }

    public function test_an_unfinished_last_day_demotes_the_findings_and_removes_recommendations(): void
    {
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END);
        $facts->rows = array_values(array_filter($facts->rows, static fn (array $row): bool => $row['date'] !== self::CURRENT_END || ! in_array($row['store'], ['Точка 10', 'Точка 11', 'Точка 12'], true)));

        $result = $this->explain($facts);

        $partial = array_values(array_filter($result['data_checks'], static fn (array $check): bool => $check['id'] === 'partial_last_day'));
        $this->assertNotEmpty($partial);
        $this->assertSame('fail', $partial[0]['status']);
        $this->assertContains('partial_last_day', $result['provenance']['conclusion_blocked_by']);
        $this->assertTrue($result['period']['is_partial']);

        $artifacts = $this->findingsOf($result, 'data_artifact');
        $this->assertCount(1, $artifacts, 'Недогруженный день назван находкой: сначала данные, потом причина.');
        $this->assertSame('partial_last_day', $artifacts[0]['subject']['value']);

        $store = array_values(array_filter($this->findingsOf($result, 'group_change'), static fn (array $finding): bool => $finding['subject']['value'] === 'Точка 05'));
        $this->assertCount(1, $store, 'Падение магазина всё равно названо.');
        $this->assertSame('hypothesis', $store[0]['class'], 'Но не как факт: данные последнего дня неполны.');
        $this->assertStringStartsWith('Вывод не подтверждён данными', $store[0]['statement'], 'Причина понижения названа прямо в находке.');

        foreach ($result['findings'] as $finding) {
            if (in_array($finding['kind'], self::CAUSAL, true)) {
                $this->assertNotSame('fact', $finding['class'], 'При непройденной проверке данных причина не факт: '.$finding['kind']);
            }
        }

        $this->assertSame([], $result['recommendations']);
        $this->assertStringContainsString('не подтверждён', $result['summary']);
    }

    public function test_an_unfinished_last_day_alone_is_reported_as_a_data_gap_not_as_a_cause(): void
    {
        $facts = $this->facts(7);
        $facts->rows = array_values(array_filter($facts->rows, static fn (array $row): bool => $row['date'] !== self::CURRENT_END || in_array($row['store'], ['Точка 01', 'Точка 02', 'Точка 03'], true)));

        $result = $this->explain($facts);

        $this->assertSame('data_gap', $result['status']);
        $this->assertSame('no_significant_cause', $result['empty_reason']);
        $this->assertSame([], $this->causes($result));
        $this->assertCount(1, $this->findingsOf($result, 'data_artifact'));
        $this->assertSame([], $result['recommendations']);
        $this->assertStringContainsString('неполно загруженный день', mb_strtolower($result['summary']));
    }

    public function test_a_spent_query_budget_is_stated_not_hidden(): void
    {
        config(['semantic-layer.insights.budget.max_queries' => 2]);
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END);

        $result = $this->explain($facts);

        $this->assertTrue($result['coverage']['truncated']);
        $this->assertNotEmpty($result['coverage']['not_checked']);
        $this->assertSame('queries', $result['coverage']['budget']['exhausted_by']);
        $this->assertLessThanOrEqual(2, $result['coverage']['queries']);
        $this->assertStringContainsString('Проверено не всё', $result['summary']);

        foreach ($result['findings'] as $finding) {
            $this->assertNotSame('fact', $finding['class'], 'Без сверки независимых разрезов факта нет.');
        }

        $this->assertSame([], $result['recommendations']);
    }

    public function test_a_spent_time_budget_is_stated_too(): void
    {
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END);
        $calls = 0;

        $result = $this->explain($facts, clock: function () use (&$calls): float {
            return 4.0 * $calls++;
        });

        $this->assertTrue($result['coverage']['truncated']);
        $this->assertSame('time', $result['coverage']['budget']['exhausted_by']);
        $this->assertNotEmpty($result['coverage']['not_checked']);
    }

    public function test_the_number_of_queries_never_exceeds_the_configured_budget(): void
    {
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END)->scaleCategory('Группа B', 0.6, self::CURRENT_START, self::CURRENT_END);

        $result = $this->explain($facts);

        $this->assertLessThanOrEqual(12, $result['coverage']['queries']);
        $this->assertSame($result['coverage']['queries'], $result['provenance']['query_count']);
    }

    public function test_every_recommendation_carries_all_seven_fields_and_points_at_a_real_finding(): void
    {
        $result = $this->explain($this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END));

        $this->assertNotEmpty($result['recommendations']);
        $ids = array_column($result['findings'], 'id');

        foreach ($result['recommendations'] as $recommendation) {
            foreach (['action', 'finding_id', 'evidence', 'effect', 'confidence', 'how_to_verify', 'priority'] as $field) {
                $this->assertArrayHasKey($field, $recommendation);
            }

            $this->assertContains($recommendation['finding_id'], $ids);
            $this->assertNotEmpty($recommendation['evidence']);
            $this->assertArrayHasKey('metric', $recommendation['how_to_verify']);
            $this->assertGreaterThanOrEqual(1, $recommendation['how_to_verify']['within_days']);

            if ($recommendation['effect'] !== null) {
                $this->assertNotEmpty($recommendation['effect']['formula']);
                $this->assertNotEmpty($recommendation['effect']['assumptions']);
                $this->assertLessThanOrEqual($recommendation['effect']['high'], $recommendation['effect']['low']);
            }
        }
    }

    public function test_the_window_too_short_to_judge_is_said_so(): void
    {
        $request = new InsightRequest('revenue', ['start' => '2026-12-12', 'end' => '2026-12-13', 'label' => 'два дня', 'days' => 2]);

        $result = $this->explain($this->facts(7)->scaleStore('Точка 05', 0.5, '2026-12-12', '2026-12-13'), request: $request);

        $this->assertSame('insufficient_data', $result['status']);
        $this->assertSame('window_too_short', $result['empty_reason']);
        $this->assertSame([], $this->causes($result), 'На двух днях значимость не оценить — причина не называется.');
    }

    public function test_a_basis_before_the_first_loaded_day_stops_the_analysis_instead_of_comparing_with_zero(): void
    {
        $request = new InsightRequest('revenue', ['start' => '2026-11-12', 'end' => '2026-11-18', 'label' => 'неделя', 'days' => 7]);
        $facts = InsightFacts::generate(7, '2026-11-12', self::CURRENT_END, 12, 6, 4);

        $result = $this->explain($facts, request: $request);

        $this->assertSame('insufficient_data', $result['status']);
        $this->assertSame('no_basis_data', $result['empty_reason']);
        $this->assertSame([], $result['findings']);
        $this->assertStringContainsString('сравнивать не с чем', $result['summary']);
    }

    public function test_a_stale_mart_is_a_caveat_in_the_answer_but_does_not_block_the_conclusion(): void
    {
        Carbon::setTestNow('2026-12-20 09:00:00');

        $result = $this->explain($this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END));

        $stale = array_values(array_filter($result['data_checks'], static fn (array $check): bool => $check['id'] === 'stale_mart'));
        $this->assertSame('warn', $stale[0]['status']);
        $this->assertCount(1, $result['caveats']);
        $this->assertStringContainsString('Витрина отстаёт', $result['caveats'][0]);
        $this->assertStringContainsString('Оговорка по данным', $result['summary']);

        $stores = array_values(array_filter($this->findingsOf($result, 'group_change'), static fn (array $finding): bool => $finding['subject']['role'] === 'store'));
        $this->assertSame('fact', $stores[0]['class'], 'Отставание витрины — оговорка, а не блокировка: сравнение периодов от него не искажено.');
        $this->assertNotEmpty($result['recommendations']);
    }

    public function test_a_warehouse_that_does_not_answer_is_reported_not_swallowed(): void
    {
        $facts = $this->facts(7);
        $this->app->instance(ClickHouseService::class, new FakeInsightWarehouse($facts));
        $this->app->forgetInstance(DataFreshnessProbe::class);
        $engine = $this->app->make(InsightEngine::class);

        $broken = new class implements InsightDataSource
        {
            public function dailySeries(InsightQuery $query): array
            {
                throw DataSourceUnavailableException::clickHouse('нет связи');
            }

            public function windowTotals(InsightQuery $query): array
            {
                throw DataSourceUnavailableException::clickHouse('нет связи');
            }

            public function itemSums(InsightQuery $query): array
            {
                throw DataSourceUnavailableException::clickHouse('нет связи');
            }
        };

        $result = AccessScope::run(AccessScope::unrestricted(), fn (): array => $engine->explainRequest(new InsightRequest('revenue', $this->week()), static fn (): InsightDataSource => $broken));

        $this->assertSame('source_unavailable', $result['status']);
        $this->assertSame('source_unavailable', $result['empty_reason']);
        $this->assertSame([], $this->causes($result));
        $this->assertSame([], $result['recommendations']);
        $this->assertNotEmpty($result['coverage']['not_checked']);
        $this->assertNull($result['totals']);
    }

    public function test_a_longer_basis_is_reduced_to_the_length_of_the_period_and_the_answer_says_so(): void
    {
        $facts = $this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END);
        $request = new InsightRequest('revenue', $this->week(), ['start' => '2026-11-23', 'end' => '2026-12-06', 'label' => 'две недели', 'days' => 14]);

        $result = $this->explain($facts, request: $request);

        $this->assertSame('named', $result['basis']['type']);
        $this->assertSame('per_day', $result['basis']['normalized_by']);

        $rawBasis = 0.0;

        foreach ($facts->rows() as $row) {
            if ($row['date'] >= '2026-11-23' && $row['date'] <= '2026-12-06') {
                $rawBasis += $row['revenue'];
            }
        }

        $this->assertEqualsWithDelta($rawBasis / 2, $result['totals']['basis'], 0.5, 'База приведена к 7 дням: среднее за день × 7.');
        $this->assertEqualsWithDelta($rawBasis, $result['totals']['basis_raw'], 0.5);
        $this->assertStringContainsString('База приведена к длине периода (14 дн. → 7 дн.', $result['summary']);
        $this->assertTrue($result['reconciliation']['ok']);
        $this->assertSame('Точка 05', $this->findingsOf($result, 'group_change')[0]['subject']['value']);
    }

    public function test_the_request_is_built_from_arguments_and_unknown_measures_are_refused(): void
    {
        $facts = $this->facts();
        $this->app->instance(ClickHouseService::class, new FakeInsightWarehouse($facts));
        $this->app->forgetInstance(DataFreshnessProbe::class);
        $engine = $this->app->make(InsightEngine::class);

        $request = $engine->requestFrom(['stores' => ['Точка 05'], 'categories' => []]);

        $this->assertSame('revenue', $request->metric);
        $this->assertSame(7, $request->current['days']);
        $this->assertSame(['store' => ['Точка 05']], $request->restrict);

        $this->expectException(InvalidAnalyticsQueryException::class);
        $engine->requestFrom(['measure' => 'average_check']);
    }

    public function test_the_result_is_plain_json_without_infinity_or_nan(): void
    {
        $result = $this->explain($this->facts(7)->scaleStore('Точка 05', 0.5, self::CURRENT_START, self::CURRENT_END));

        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->assertIsString($json);
        $this->assertSame(InsightEngine::SCHEMA, json_decode($json, true)['schema']);
    }
}
