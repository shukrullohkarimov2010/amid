<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\AnomalyDetectionTool;
use App\Services\Tools\ChangeExplanationTool;
use App\Services\Tools\DataDictionaryTool;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\TrendAnalysisTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Аналитические инструменты на поддельной витрине.
 *
 * Проверяется не только «инструмент что-то вернул», но и три исхода,
 * от различения которых зависит, соврёт агент или нет:
 * корректный расчёт, недоступность источника и пустой результат.
 */
class AnalyticsToolsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Актуальность витрины кешируется — между тестами кеш обязан
        // сбрасываться, иначе результаты протекают друг в друга.
        Cache::flush();

        // Последняя дата витрины в фикстурах — август 2026, а «прошлый месяц»
        // считается от текущей даты. Без зафиксированного «сегодня» тесты
        // ломаются на каждом переходе месяца: с 1 октября прошлым месяцем
        // стал сентябрь, и данных за него «нет».
        Carbon::setTestNow('2026-08-20 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Подменить ClickHouse: ответ выбирается по содержимому запроса.
     *
     * @param  array<int, array{match: string, rows: array<int, array<string, mixed>>}>  $routes
     */
    private function fakeClickHouse(array $routes): void
    {
        Http::fake(function (Request $request) use ($routes) {
            $sql = $request->body();

            foreach ($routes as $route) {
                if (str_contains($sql, $route['match'])) {
                    return Http::response($this->toJsonEachRow($route['rows']));
                }
            }

            // Незамоканный запрос — пустой результат, а не ошибка:
            // так тест отличает «нет данных» от «источник недоступен».
            return Http::response('');
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function toJsonEachRow(array $rows): string
    {
        return implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        ));
    }

    /**
     * Ответы на запросы актуальности данных — нужны почти каждому инструменту.
     *
     * @return array<int, array{match: string, rows: array<int, array<string, mixed>>}>
     */
    private function freshnessRoutes(string $lastDate = '2026-08-09'): array
    {
        return [
            [
                'match' => 'min(date) AS first_date',
                'rows' => [['first_date' => '2025-01-01', 'last_date' => $lastDate, 'rows' => 120000]],
            ],
            [
                'match' => 'max(updated_at) AS updated_at',
                'rows' => [['updated_at' => $lastDate.' 03:15:00']],
            ],
        ];
    }

    public function test_pivot_query_returns_rows_totals_and_shares(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'GROUP BY d_category',
                'rows' => [
                    ['d_category' => 'Химия', 'm_revenue' => 1500000.0],
                    ['d_category' => 'Бумага', 'm_revenue' => 500000.0],
                ],
            ],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'period' => 'last_month',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['data']['row_count']);
        $this->assertSame(2000000.0, $result['data']['totals']['revenue']);

        // Доли считает инструмент, а не языковая модель.
        $this->assertSame(75.0, $result['data']['rows'][0]['share_percent']);
        $this->assertSame(25.0, $result['data']['rows'][1]['share_percent']);
    }

    /**
     * Средний чек нельзя получить сложением средних по строкам —
     * инструмент обязан пересчитать его отдельным запросом.
     */
    public function test_pivot_query_recomputes_non_additive_totals_separately(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'GROUP BY d_category',
                'rows' => [
                    ['d_category' => 'Химия', 'm_average_check' => 1200.0],
                    ['d_category' => 'Бумага', 'm_average_check' => 800.0],
                ],
            ],
            [
                // Итоговый запрос идёт без группировки.
                'match' => 'AS m_average_check FROM',
                'rows' => [['m_average_check' => 1050.0]],
            ],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['average_check'],
            'dimensions' => ['category'],
            'period' => 'last_month',
        ]);

        $this->assertTrue($result['success']);
        // Не 2000 (сумма) и не 1000 (среднее из средних), а значение из витрины.
        $this->assertSame(1050.0, $result['data']['totals']['average_check']);
        $this->assertFalse($result['data']['measures']['average_check']['additive']);
    }

    /**
     * Оборванный на пределе отбор не даёт итога сложением показанных строк.
     *
     * Наблюдалось на живом чате: вопрос «что там с напитками» отвечался
     * выручкой 7,7 млн вместо 19,3 — суммой пятнадцати показанных позиций,
     * названной выручкой категории. Число происходит из данных и проверку
     * происхождения проходит, поэтому в ответе такую ошибку поймать нечем:
     * правильный итог обязан посчитать сам инструмент.
     */
    public function test_pivot_query_recomputes_totals_when_rows_are_truncated(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'GROUP BY d_product_name',
                'rows' => [
                    ['d_product_name' => 'Лимонад «Аква Лайн»', 'm_revenue' => 300.0],
                    ['d_product_name' => 'Лимонад «Бодрость»', 'm_revenue' => 200.0],
                ],
            ],
            [
                // Итог берётся отдельным запросом без группировки — по всем
                // строкам выборки, а не по двум показанным.
                'match' => 'AS m_revenue FROM',
                'rows' => [['m_revenue' => 1900.0]],
            ],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'],
            'dimensions' => ['product_name'],
            'period' => 'last_month',
            'limit' => 2,
        ]);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['truncated']);
        // Не 500 — сумма показанного, а итог всей выборки.
        $this->assertSame(1900.0, $result['data']['totals']['revenue']);
    }

    /**
     * Пустой результат — достоверный ответ «данных нет», а не ошибка.
     */
    public function test_pivot_query_reports_no_data_as_a_valid_answer(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS available_rows', 'rows' => [['available_rows' => 120000, 'period_rows' => 0]]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'period' => 'last_month',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['data']['row_count']);
        $this->assertSame('no_rows_in_period', $result['data']['diagnosis']);
        $this->assertStringContainsString('данных нет', $result['message']);
        $trend = app(TrendAnalysisTool::class)->execute(['measure' => 'revenue', 'period' => 'last_month']);
        $this->assertTrue($trend['success']);
        $this->assertSame('no_rows_in_period', $trend['data']['diagnosis']);
    }

    /**
     * Недоступность витрины обязана быть явной ошибкой: подменять её
     * пустым результатом означало бы позволить агенту ответить по памяти.
     */
    public function test_pivot_query_fails_loudly_when_the_warehouse_is_down(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'],
            'period' => 'last_month',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('data_source_unavailable', $result['code']);
        $this->assertStringContainsString('недоступна', $result['error']);
    }

    /**
     * Ошибка запроса возвращается модели вместе со списком допустимых
     * значений, чтобы она исправилась, а не начала выдумывать.
     */
    public function test_pivot_query_returns_a_self_correcting_error_for_invented_measures(): void
    {
        $this->fakeClickHouse($this->freshnessRoutes());

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['forecast_next_quarter'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('revenue', $result['error']);
    }

    public function test_describe_data_exposes_real_values_and_coverage(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'SELECT category AS value',
                'rows' => [
                    ['value' => 'Химия бытовая', 'rows' => 5000],
                    ['value' => 'Бумажная продукция', 'rows' => 3000],
                ],
            ],
            [
                'match' => 'SELECT warehouse AS value',
                'rows' => [['value' => 'Основной', 'rows' => 7000]],
            ],
        ]);

        $result = app(DataDictionaryTool::class)->execute(['table' => 'sales']);

        $this->assertTrue($result['success']);
        $this->assertSame(
            ['Химия бытовая', 'Бумажная продукция'],
            $result['data']['tables']['sales']['values']['category'],
        );
        $this->assertSame('2026-08-09', $result['data']['data_coverage']['sales_to']);
        $this->assertContains('revenue', array_keys($result['data']['tables']['sales']['measures']));
    }

    public function test_trend_analysis_computes_growth_and_direction(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'AS bucket',
                'rows' => [
                    ['bucket' => '2026-01-01', 'value' => 100000.0],
                    ['bucket' => '2026-02-01', 'value' => 120000.0],
                    ['bucket' => '2026-03-01', 'value' => 140000.0],
                    ['bucket' => '2026-04-01', 'value' => 160000.0],
                ],
            ],
        ]);

        $result = app(TrendAnalysisTool::class)->execute([
            'measure' => 'revenue',
            'grain' => 'month',
            'period' => 'last_12_months',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(20.0, $result['data']['points'][1]['change_percent']);
        $this->assertSame('рост', $result['data']['summary']['trend_direction']);
        $this->assertSame(60.0, $result['data']['summary']['change_percent_first_to_last']);
        $this->assertSame(520000.0, $result['data']['summary']['total']);
    }

    /**
     * Неполные края ряда не участвуют в сравнении «лучший и худший».
     *
     * Живой прогон на вопрос «как менялась выручка по месяцам за последний
     * год» отвечал «худший месяц — август (14 514 992,21)». Величина
     * настоящая: окно года начинается в конце августа, и в первом шаге ряда
     * пять дней против тридцати одного у остальных. Вывод при этом ложный,
     * и ни один числовой рубеж его не ловит — цифра-то из витрины.
     */
    public function test_partial_edges_are_excluded_from_best_and_worst(): void
    {
        $this->fakeClickHouse([
            // Витрина загружена по 13 августа: последний шаг тоже неполон.
            ...$this->freshnessRoutes('2026-08-13'),
            [
                'match' => 'AS bucket',
                'rows' => [
                    // Пять дней августа прошлого года — начало окна.
                    ['bucket' => '2025-08-01', 'value' => 14_500_000.0],
                    ['bucket' => '2025-09-01', 'value' => 101_000_000.0],
                    ['bucket' => '2025-10-01', 'value' => 99_000_000.0],
                    ['bucket' => '2025-11-01', 'value' => 108_000_000.0],
                    // Тринадцать дней августа текущего — конец окна.
                    ['bucket' => '2026-08-01', 'value' => 45_000_000.0],
                ],
            ],
        ]);

        $result = app(TrendAnalysisTool::class)->execute([
            'measure' => 'revenue',
            'grain' => 'month',
            'period_start' => '2025-08-27',
            'period_end' => '2026-08-27',
        ]);

        $summary = $result['data']['summary'];

        $this->assertSame(['2025-08-01', '2026-08-01'], $summary['partial_periods']);

        // Худший — октябрь среди полных месяцев, а не обрезанный август.
        $this->assertSame('2025-10-01', $summary['worst_period']['period']);
        $this->assertSame('2025-11-01', $summary['best_period']['period']);

        $this->assertStringContainsString('неполные шаги ряда', $result['data']['conclusion']);
        $this->assertStringContainsString('2025-08-01, 2026-08-01', $result['data']['conclusion']);

        // Каждый шаг назван с величиной, неполные — с пометкой: начальный неполный месяц в ответе не пропадает.
        $this->assertStringContainsString('август 2025 — 14 500 000,00 (неполный)', $result['data']['conclusion']);
        $this->assertStringContainsString('сентябрь 2025 — 101 000 000,00;', $result['data']['conclusion']);
        $this->assertStringContainsString('август 2026 — 45 000 000,00 (неполный)', $result['data']['conclusion']);
    }

    /**
     * Недельный ряд «за август»: первая неделя начинается 27 июля, последняя — 31 августа,
     * обе содержат часть дней. Сравнение «первый к последнему» идёт по полным неделям,
     * а не объявляет обрезок спадом на 60 %.
     */
    public function test_a_first_week_before_the_loaded_data_is_not_compared(): void
    {
        // Живой случай: окно «за 12 месяцев», а данные начинаются 6 сентября. Неделя с 31 августа из одного дня
        // считалась полной, и ответ объявлял «рост 581%».
        $this->fakeClickHouse([
            ['match' => 'min(date) AS first_date', 'rows' => [['first_date' => '2026-09-06', 'last_date' => '2026-09-27', 'rows' => 1000]]],
            ['match' => 'max(updated_at) AS updated_at', 'rows' => [['updated_at' => '2026-09-27 03:00:00']]],
            [
                'match' => 'AS bucket',
                'rows' => [
                    ['bucket' => '2026-08-31', 'value' => 345_000.0],
                    ['bucket' => '2026-09-07', 'value' => 2_290_000.0],
                    ['bucket' => '2026-09-14', 'value' => 2_300_000.0],
                    ['bucket' => '2026-09-21', 'value' => 2_355_000.0],
                ],
            ],
        ]);

        $summary = app(TrendAnalysisTool::class)->execute([
            'measure' => 'quantity',
            'grain' => 'week',
            'period_start' => '2025-09-28',
            'period_end' => '2026-09-27',
        ])['data']['summary'];

        $this->assertSame(['2026-08-31'], $summary['partial_periods']);
        $this->assertSame(2_290_000.0, (float) $summary['first_value']);
        $this->assertLessThan(3.0, abs((float) $summary['change_percent_first_to_last']));
    }

    public function test_partial_weeks_do_not_make_a_fake_decline(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes('2026-09-28'),
            [
                'match' => 'AS bucket',
                'rows' => [
                    ['bucket' => '2026-07-27', 'value' => 45_900_000.0],
                    ['bucket' => '2026-08-03', 'value' => 135_600_000.0],
                    ['bucket' => '2026-08-10', 'value' => 136_400_000.0],
                    ['bucket' => '2026-08-17', 'value' => 137_100_000.0],
                    ['bucket' => '2026-08-24', 'value' => 136_800_000.0],
                    ['bucket' => '2026-08-31', 'value' => 17_100_000.0],
                ],
            ],
        ]);

        $result = app(TrendAnalysisTool::class)->execute([
            'measure' => 'revenue',
            'grain' => 'week',
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
        ]);

        $summary = $result['data']['summary'];

        $this->assertSame(['2026-07-27', '2026-08-31'], $summary['partial_periods']);
        $this->assertSame(135_600_000.0, (float) $summary['first_value']);
        $this->assertSame(136_800_000.0, (float) $summary['last_value']);
        $this->assertLessThan(2.0, abs((float) $summary['change_percent_first_to_last']));
        $this->assertStringContainsString('неполные шаги ряда', $result['data']['conclusion']);
    }

    /**
     * Ряд из двух точек не даёт оценить норму — инструмент обязан
     * отказаться, а не объявить одну из точек аномалией.
     */
    public function test_anomaly_detection_refuses_to_judge_a_short_series(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'AS bucket',
                'rows' => [
                    ['bucket' => '2026-08-01', 'value' => 100.0],
                    ['bucket' => '2026-08-02', 'value' => 900.0],
                ],
            ],
        ]);

        $result = app(AnomalyDetectionTool::class)->execute(['measure' => 'revenue', 'grain' => 'day']);

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['data']['anomalies']);
        $this->assertStringContainsString('минимум', $result['data']['conclusion']);
    }

    public function test_anomaly_detection_finds_a_genuine_outlier(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'AS bucket',
                'rows' => [
                    ['bucket' => '2026-08-01', 'value' => 100.0],
                    ['bucket' => '2026-08-02', 'value' => 102.0],
                    ['bucket' => '2026-08-03', 'value' => 98.0],
                    ['bucket' => '2026-08-04', 'value' => 101.0],
                    ['bucket' => '2026-08-05', 'value' => 99.0],
                    ['bucket' => '2026-08-06', 'value' => 400.0],
                ],
            ],
        ]);

        $result = app(AnomalyDetectionTool::class)->execute(['measure' => 'revenue', 'grain' => 'day']);

        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['data']['anomalies']);
        $this->assertSame('2026-08-06', $result['data']['anomalies'][0]['period']);
        $this->assertSame('необычно высокое значение', $result['data']['anomalies'][0]['direction']);
    }

    /**
     * Раскладка изменения обязана сходиться с общим изменением —
     * иначе инструмент честно помечает её как ненадёжную.
     */
    public function test_explain_change_decomposition_reconciles(): void
    {
        Http::fake(function (Request $request) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date) AS first_date')) {
                return Http::response($this->toJsonEachRow([
                    ['first_date' => '2025-01-01', 'last_date' => '2026-08-09', 'rows' => 1000],
                ]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response($this->toJsonEachRow([['updated_at' => '2026-08-09 03:00:00']]));
            }

            // Текущий период: июль. Базовый: июнь.
            if (str_contains($sql, "date >= '2026-07-01'")) {
                return Http::response($this->toJsonEachRow([
                    ['item' => 'Шампунь', 'rev_sum' => 110000.0, 'qty_sum' => 1000.0, 'mrg_sum' => 30000.0],
                    ['item' => 'Мыло', 'rev_sum' => 40000.0, 'qty_sum' => 800.0, 'mrg_sum' => 10000.0],
                    ['item' => 'Новинка', 'rev_sum' => 15000.0, 'qty_sum' => 100.0, 'mrg_sum' => 5000.0],
                ]));
            }

            return Http::response($this->toJsonEachRow([
                ['item' => 'Шампунь', 'rev_sum' => 100000.0, 'qty_sum' => 1000.0, 'mrg_sum' => 28000.0],
                ['item' => 'Мыло', 'rev_sum' => 60000.0, 'qty_sum' => 1200.0, 'mrg_sum' => 15000.0],
                ['item' => 'Снятая', 'rev_sum' => 20000.0, 'qty_sum' => 200.0, 'mrg_sum' => 6000.0],
            ]));
        });

        $result = app(ChangeExplanationTool::class)->execute([
            'measure' => 'revenue',
            'dimension' => 'product_name',
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'compare_to' => 'previous_period',
        ]);

        $this->assertTrue($result['success']);

        $totals = $result['data']['totals'];
        $decomposition = $result['data']['decomposition'];

        // 165 000 против 180 000 — снижение на 15 000.
        $this->assertSame(165000.0, $totals['current']);
        $this->assertSame(180000.0, $totals['baseline']);
        $this->assertSame(-15000.0, $totals['change_absolute']);

        // Сумма эффектов тождественно равна общему изменению.
        $this->assertTrue($decomposition['reconciled']);
        $this->assertSame($totals['change_absolute'], $decomposition['effects_sum']);

        // Новинка и снятая позиция учтены отдельно от цены и объёма.
        $this->assertSame(15000.0, $decomposition['new_items_effect']);
        $this->assertSame(-20000.0, $decomposition['lost_items_effect']);

        // Главный виновник снижения назван по имени.
        $this->assertSame('Мыло', $result['data']['top_decline_drivers'][0]['item']);

        // Все пять составляющих — одной строкой, со знаками.
        $this->assertStringContainsString('Изменение −15 000,00 складывается из пяти составляющих', $decomposition['breakdown_text']);
        $this->assertStringContainsString('новые позиции +15 000,00; выбывшие позиции −20 000,00', $decomposition['breakdown_text']);
    }

    /**
     * «Быстрее всего растёт» — проценты, и позиция с мизерной базой не должна возглавлять рейтинг роста.
     */
    public function test_explain_change_ranks_growth_by_percent_above_a_base_floor(): void
    {
        Http::fake(function (Request $request) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date) AS first_date')) {
                return Http::response($this->toJsonEachRow([
                    ['first_date' => '2025-01-01', 'last_date' => '2026-08-09', 'rows' => 1000],
                ]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response($this->toJsonEachRow([['updated_at' => '2026-08-09 03:00:00']]));
            }

            if (str_contains($sql, "date >= '2026-07-01'")) {
                return Http::response($this->toJsonEachRow([
                    ['item' => 'Крупный', 'rev_sum' => 1100000.0, 'qty_sum' => 1000.0, 'mrg_sum' => 1.0],
                    ['item' => 'Средний', 'rev_sum' => 6000.0, 'qty_sum' => 100.0, 'mrg_sum' => 1.0],
                    ['item' => 'Мизерный', 'rev_sum' => 60.0, 'qty_sum' => 10.0, 'mrg_sum' => 1.0],
                    ['item' => 'Падающий', 'rev_sum' => 1000.0, 'qty_sum' => 10.0, 'mrg_sum' => 1.0],
                ]));
            }

            return Http::response($this->toJsonEachRow([
                ['item' => 'Крупный', 'rev_sum' => 1000000.0, 'qty_sum' => 1000.0, 'mrg_sum' => 1.0],
                ['item' => 'Средний', 'rev_sum' => 2000.0, 'qty_sum' => 100.0, 'mrg_sum' => 1.0],
                ['item' => 'Мизерный', 'rev_sum' => 5.0, 'qty_sum' => 1.0, 'mrg_sum' => 1.0],
                ['item' => 'Падающий', 'rev_sum' => 4000.0, 'qty_sum' => 10.0, 'mrg_sum' => 1.0],
            ]));
        });

        $result = app(ChangeExplanationTool::class)->execute([
            'measure' => 'revenue',
            'dimension' => 'product_name',
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'baseline_start' => '2026-06-01',
            'baseline_end' => '2026-06-30',
            'limit' => 3,
            'list_changes' => 'top_rate_up',
        ]);

        $this->assertTrue($result['success']);

        // Перечень по проценту дописывается готовым: порядок «Средний», затем «Крупный», порог базы назван.
        $appendix = $result['data']['answer_appendix'];
        $this->assertStringContainsString('Быстрее всего выросли, по проценту (2)', $appendix);
        $this->assertLessThan(mb_strpos($appendix, '- Крупный'), mb_strpos($appendix, '- Средний'));
        $this->assertStringNotContainsString('Мизерный', $appendix);
        $this->assertStringContainsString('+200%', $appendix);

        $rates = array_column($result['data']['top_growth_rates'], 'item');

        // По рублям лидирует «Крупный», по проценту — «Средний»; «Мизерный» (+1100%) отсечён порогом базы.
        $this->assertSame('Крупный', $result['data']['top_growth_drivers'][0]['item']);
        $this->assertSame(['Средний', 'Крупный'], $rates);
        $this->assertSame(['Падающий'], array_column($result['data']['top_decline_rates'], 'item'));
        $this->assertGreaterThan(5.0, $result['data']['rate_floor']['baseline_min']);
        $this->assertStringContainsString('top_growth_rates', $result['data']['rate_floor']['note']);
    }

    /**
     * Инструменты обязаны ходить в витрину только читающими запросами.
     */
    public function test_tools_only_issue_read_only_queries(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'GROUP BY d_category', 'rows' => [['d_category' => 'Химия', 'm_revenue' => 1.0]]],
        ]);

        app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'period' => 'last_month',
        ]);

        $guard = new ReadOnlyQueryGuard;

        // Запрос к витрине, зонд актуальности (продажи, время загрузки остатков)
        // и отдельный запрос даты остатков: он отделён, чтобы витрина без этой
        // колонки не лишала зонд остальных сведений. Ещё два запроса — измерение полноты последних дней
        // (DATA-010): в рабочем режиме оно одно на пять минут и кэшируется, а здесь витрина отвечает пусто,
        // удачей это не считается и не запоминается, поэтому оно повторяется при разборе периода и в метаданных.
        Http::assertSentCount(6);

        Http::recorded(function (Request $request) use ($guard) {
            $sql = preg_replace('/\s+FORMAT JSONEachRow$/', '', $request->body());

            $this->assertTrue(
                $guard->isReadOnly((string) $sql),
                'Инструмент отправил запрос, не прошедший проверку read-only: '.$sql,
            );

            // Настройка readonly должна уходить на сторону СУБД.
            $this->assertStringContainsString('readonly=2', $request->url());

            return true;
        });
    }

    public function test_trend_uses_the_period_formula_for_non_additive_metrics_and_keeps_undefined_points(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS bucket', 'rows' => [
                ['bucket' => '2026-01-01', 'value' => 11],
                ['bucket' => '2026-02-01', 'value' => null],
                ['bucket' => '2026-03-01', 'value' => 0],
                ['bucket' => '2026-04-01', 'value' => 15],
            ]],
            ['match' => 'AS period_value', 'rows' => [['period_value' => 13.22]]],
        ]);
        foreach (['average_check', 'margin_percent'] as $metric) {
            $data = app(TrendAnalysisTool::class)->execute(['measure' => $metric, 'grain' => 'month',
                'period_start' => '2026-01-01', 'period_end' => '2026-04-30', 'moving_average_window' => 2])['data'];
            $this->assertEquals(13.22, $data['summary']['total']);
            $this->assertNull($data['points'][1]['value']);
            $this->assertSame(0.0, $data['points'][2]['value']);
            $this->assertNull($data['points'][2]['change_absolute']);
            $this->assertNull($data['points'][2]['moving_average']);
            $this->assertSame(7.5, $data['points'][3]['moving_average']);
            $this->assertStringContainsString('февраль 2026 — не определено', $data['conclusion']);
        }
    }

    public function test_trend_does_not_rank_or_compare_two_partial_months(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS bucket', 'rows' => [
                ['bucket' => '2026-01-01', 'value' => 12],
                ['bucket' => '2026-02-01', 'value' => 123],
            ]],
        ]);
        $data = app(TrendAnalysisTool::class)->execute(['measure' => 'revenue', 'grain' => 'month',
            'period_start' => '2026-01-30', 'period_end' => '2026-02-04'])['data'];
        foreach (['best_period', 'worst_period', 'change_percent_first_to_last', 'last_complete_period', 'first_value'] as $key) {
            $this->assertNull($data['summary'][$key]);
        }
        $this->assertNull($data['points'][1]['change_percent']);
        $this->assertSame(135.0, $data['summary']['total']);
        $this->assertStringContainsString('123,00 (неполный)', $data['conclusion']);
    }

    public function test_a_limited_series_does_not_call_its_subtotal_a_period_total(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS bucket', 'rows' => array_map(static fn (int $day): array => [
                'bucket' => date('Y-m-d', strtotime('2025-01-01 +'.$day.' days')), 'value' => 1,
            ], range(0, 500))],
        ]);
        $data = app(TrendAnalysisTool::class)->execute(['measure' => 'revenue', 'grain' => 'day',
            'period_start' => '2025-01-01', 'period_end' => '2026-06-01'])['data'];
        $this->assertTrue($data['truncated']);
        $this->assertNull($data['summary']['total']);
        $this->assertCount(500, $data['points']);
        $this->assertStringContainsString('первые 500', $data['conclusion']);
    }

    public function test_empty_response_without_diagnostic_counts_is_a_technical_error(): void
    {
        $this->fakeClickHouse($this->freshnessRoutes());
        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_month',
        ]);
        $this->assertFalse($result['success']);
        $this->assertSame('tool_failed', $result['code']);
        $this->assertStringNotContainsString('данных нет', $result['error']);
        $trend = app(TrendAnalysisTool::class)->execute(['measure' => 'revenue', 'period' => 'last_month']);
        $this->assertFalse($trend['success']);
        $this->assertSame('tool_failed', $trend['code']);
    }
}
