<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\ChartSpecBuilder;
use App\Services\Charts\WidgetBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Сборка панели виджетов.
 *
 * Проверяются посчитанные значения, а не только состав панели: KPI и итоги
 * считает этот класс, и ошибка в его арифметике дойдёт до пользователя как
 * достоверный факт — причём нарисованный, а нарисованному верят охотнее.
 */
class WidgetBuilderTest extends TestCase
{
    public function test_calculated_shares_and_zero_checks_survive_widget_assembly(): void
    {
        $builder = new WidgetBuilder;
        $call = static fn (array $data): ToolCall => new ToolCall(id: 'x', name: 'run_pivot_query', arguments: [],
            result: ['success' => true, 'data' => $data]);
        $panel = $builder->build([$call(['rows' => [['revenue' => 40, 'share_of_whole_percent' => 2.45]]])]);
        $this->assertSame(2.45, $panel[0]['value']);
        $this->assertSame('%', $panel[0]['unit']);
        $panel = $builder->build([$call(['stores_checked' => 2, 'category' => 'Мука',
            'rows' => [['warehouse' => 'Магазин', 'orders_count' => 0]]])]);
        $this->assertSame('top-list', $panel[0]['type']);
        $this->assertSame(0, $panel[0]['items'][0]['value']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function panelFor(array $rows): array
    {
        return (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'get_sales', arguments: [], result: [
                'success' => true,
                'data' => ['rows' => $rows],
            ]),
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $panel
     * @return array<int, string>
     */
    private function types(array $panel): array
    {
        return array_column($panel, 'type');
    }

    private function widget(array $panel, string $type): ?array
    {
        foreach ($panel as $widget) {
            if ($widget['type'] === $type) {
                return $widget;
            }
        }

        return null;
    }

    /**
     * Панель по урезанной выдаче.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $extra
     * @return array<int, array<string, mixed>>
     */
    private function panelForSample(array $rows, array $extra): array
    {
        return (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'get_inventory', arguments: [], result: [
                'success' => true,
                'data' => ['products' => $rows] + $extra,
            ]),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function threeProducts(): array
    {
        return [
            ['sku' => 'DRNK-1', 'price' => 100.0, 'total_stock' => 10.0],
            ['sku' => 'DRNK-2', 'price' => 200.0, 'total_stock' => 20.0],
            ['sku' => 'DRNK-3', 'price' => 300.0, 'total_stock' => 30.0],
        ];
    }

    /**
     * Сумма показанных строк не выдаётся за итог совокупности.
     *
     * Наблюдалось так: в ответе «остаток отдела 171 507», а на карточке
     * рядом — «Остаток 7 799 · Итого за период», то есть сумма двадцати
     * показанных позиций из тысячи шестисот. Текст проверяется рубежами,
     * панель — нет, и цифра на карточке выглядит убедительнее фразы.
     */
    public function test_a_truncated_listing_never_shows_its_sum_as_a_total(): void
    {
        $panel = $this->panelForSample($this->threeProducts(), ['total_skus' => 1600]);

        foreach ($panel as $widget) {
            if (($widget['type'] ?? '') !== 'kpi') {
                continue;
            }

            $this->assertNotSame(
                60.0,
                $widget['value'] ?? null,
                'Сумма показанных строк попала на карточку.',
            );
            $this->assertStringNotContainsString('Итого', (string) ($widget['caption'] ?? ''));
        }
    }

    /**
     * Заголовок графика называет выборку выборкой.
     */
    public function test_a_truncated_chart_says_how_much_of_the_whole_it_shows(): void
    {
        $panel = $this->panelForSample($this->threeProducts(), ['total_skus' => 1600]);

        $titles = implode(' | ', array_column($panel, 'title'));

        $this->assertStringContainsString('показано 3 из 1600', $titles);
    }

    /**
     * Выводы о целом на выборке не строятся вовсе: доли, концентрация,
     * распределение и «лидеры» отвечают на вопрос обо всей совокупности.
     */
    public function test_population_level_widgets_are_skipped_for_a_sample(): void
    {
        $types = $this->types($this->panelForSample($this->threeProducts(), ['total_skus' => 1600]));

        foreach (['share-bar', 'top-list', 'pareto', 'concentration', 'treemap', 'histogram', 'outliers'] as $type) {
            $this->assertNotContains($type, $types, "Виджет {$type} построен по выборке.");
        }
    }

    /**
     * Готовый итог инструмента вытесняет сумму по строкам — и подписан
     * так, что относится ко всей совокупности.
     */
    public function test_ready_made_totals_become_the_cards(): void
    {
        $panel = $this->panelForSample($this->threeProducts(), [
            'total_skus' => 1600,
            'totals' => [
                'positions' => 1600,
                'total_stock' => 171507.0,
                'total_available' => 156270.0,
                'stock_value' => 181683901.31,
            ],
        ]);

        $cards = array_values(array_filter(
            $panel,
            static fn (array $widget): bool => ($widget['type'] ?? '') === 'kpi',
        ));

        $values = array_column($cards, 'value');

        $this->assertContains(171507.0, $values, 'Итог отдела не попал на карточку.');
        $this->assertContains(156270.0, $values);
        $this->assertNotContains(60.0, $values, 'Сумма показанных строк осталась на панели.');
    }

    /**
     * Деньги и штуки не изображаются на одном полотне.
     *
     * Прежде для них рисовалась вторая ось: цена 2375 и остаток 19037
     * оказывались столбцами одной высоты, и «связь» между ними задавал
     * подобранный библиотекой масштаб, а не данные. Теперь на каждую единицу
     * измерения приходится свой график с общей осью категорий.
     */
    public function test_money_and_counts_get_separate_charts(): void
    {
        $panel = $this->panelFor([
            ['sku' => 'MILK-1', 'price' => 155.0, 'total_stock' => 2432.0],
            ['sku' => 'MILK-2', 'price' => 2375.53, 'total_stock' => 19037.0],
            ['sku' => 'MILK-3', 'price' => 96.0, 'total_stock' => 2296.0],
        ]);

        $charts = array_values(array_filter(
            $panel,
            static fn (array $widget): bool => isset($widget['datasets']),
        ));

        $this->assertCount(2, $charts, 'Наборы с разными единицами остались на одном графике.');

        foreach ($charts as $chart) {
            $units = array_unique(array_column($chart['datasets'], 'unit'));

            $this->assertCount(1, $units, 'На одном графике оказались разные единицы измерения.');
            // Подписи не должны совпадать: иначе две карточки неразличимы.
            $this->assertNotSame('', $chart['title']);
        }

        $titles = array_column($charts, 'title');

        $this->assertNotSame($titles[0], $titles[1]);
    }

    /**
     * Один показатель — один график: разделение не должно дробить панель
     * там, где делить нечего.
     */
    public function test_a_single_unit_stays_one_chart(): void
    {
        $panel = $this->panelFor([
            ['department' => 'CHEM', 'revenue' => 100.0, 'profit' => 40.0],
            ['department' => 'HOME', 'revenue' => 300.0, 'profit' => 90.0],
            ['department' => 'FOOD', 'revenue' => 200.0, 'profit' => 70.0],
        ]);

        $charts = array_values(array_filter(
            $panel,
            static fn (array $widget): bool => isset($widget['datasets']),
        ));

        $this->assertCount(1, $charts);
        $this->assertCount(2, $charts[0]['datasets']);
    }

    /**
     * На одной оси остаются только сопоставимые показатели.
     *
     * Выручка в десятки миллионов рядом с рангом и числом периодов делала
     * остальные столбцы невидимыми, а ранг вообще не величина. Из графика
     * они уходят, но остаются в таблице всех показателей.
     */
    public function test_a_chart_keeps_only_measures_of_comparable_scale(): void
    {
        $panel = $this->panelFor([
            ['item' => 'A', 'revenue' => 40_000_000.0, 'rank' => 1.0, 'periods_with_sales' => 12.0],
            ['item' => 'B', 'revenue' => 30_000_000.0, 'rank' => 2.0, 'periods_with_sales' => 12.0],
            ['item' => 'C', 'revenue' => 20_000_000.0, 'rank' => 3.0, 'periods_with_sales' => 11.0],
        ]);

        $charts = array_values(array_filter(
            $panel,
            static fn (array $widget): bool => isset($widget['datasets']),
        ));

        $labels = array_merge(...array_map(
            static fn (array $chart): array => array_column($chart['datasets'], 'label'),
            $charts,
        ));

        $this->assertContains('revenue', $labels);
        $this->assertNotContains('rank', $labels, 'Ранг нарисован столбцами — он ничего не измеряет.');

        $table = $this->widget($panel, 'heat-table');
        $this->assertNotNull($table);
        $this->assertContains('periods_with_sales', $table['columns'], 'Отброшенный с графика показатель пропал и из таблицы.');
    }

    /** Показатели одного порядка величин остаются вместе. */
    public function test_measures_of_the_same_order_stay_on_one_chart(): void
    {
        $panel = $this->panelFor([
            ['department' => 'CHEM', 'quantity' => 100.0, 'orders_count' => 40.0],
            ['department' => 'HOME', 'quantity' => 300.0, 'orders_count' => 90.0],
        ]);

        $charts = array_values(array_filter(
            $panel,
            static fn (array $widget): bool => isset($widget['datasets']),
        ));

        $this->assertCount(1, $charts);
        $this->assertCount(2, $charts[0]['datasets']);
    }

    /**
     * Наименование товара идёт рядом с артикулом.
     *
     * Подписью остаётся артикул — он короткий и не повторяется, а название
     * «Пиво тёмное «Хмельной Двор» 0,33 л» на оси не помещается. Но таблица
     * из одних кодов не отвечает на вопрос «что это за товар», поэтому
     * название живёт отдельной колонкой и в подсказке графика.
     */
    public function test_the_product_name_travels_next_to_the_code(): void
    {
        $panel = $this->panelFor([
            ['sku' => 'ALCO-1', 'name' => 'Пиво тёмное 0,33 л', 'price' => 212.43, 'total_stock' => 1561.0],
            ['sku' => 'ALCO-2', 'name' => 'Вино красное 0,75 л', 'price' => 522.83, 'total_stock' => 780.0],
            ['sku' => 'ALCO-3', 'name' => 'Виски 0,5 л', 'price' => 852.63, 'total_stock' => 10.0],
        ]);

        $table = $this->widget($panel, 'heat-table');

        $this->assertNotNull($table);
        $this->assertSame(['sku', 'name', 'price', 'total_stock'], $table['columns']);
        $this->assertSame('Пиво тёмное 0,33 л', $table['rows'][0]['name']);

        // График подписан артикулом, а название уходит в подсказку.
        $chart = null;

        foreach ($panel as $widget) {
            if (isset($widget['label_titles']) && $widget['label_titles'] !== []) {
                $chart = $widget;

                break;
            }
        }

        $this->assertNotNull($chart, 'График остался без названий товаров.');
        $this->assertSame('Виски 0,5 л', $chart['label_titles']['ALCO-3']);
    }

    /**
     * Когда названий нет, лишняя колонка не добавляется.
     */
    public function test_without_names_the_table_keeps_its_columns(): void
    {
        $panel = $this->panelFor([
            ['department' => 'CHEM', 'revenue' => 100.0, 'profit' => 40.0],
            ['department' => 'HOME', 'revenue' => 300.0, 'profit' => 90.0],
            ['department' => 'FOOD', 'revenue' => 200.0, 'profit' => 70.0],
        ]);

        $this->assertSame(['department', 'revenue', 'profit'], $this->widget($panel, 'heat-table')['columns']);
    }

    public function test_a_panel_is_assembled_from_categorical_data(): void
    {
        $panel = $this->panelFor([
            ['department' => 'CHEM', 'revenue' => 100.0, 'profit' => 40.0],
            ['department' => 'HOME', 'revenue' => 300.0, 'profit' => 90.0],
            ['department' => 'FOOD', 'revenue' => 200.0, 'profit' => 70.0],
        ]);

        $types = $this->types($panel);

        $this->assertContains('kpi', $types);
        $this->assertContains('top-list', $types);
        $this->assertContains('share-bar', $types);
        $this->assertContains('heat-table', $types);
    }

    public function test_kpi_sums_every_measure(): void
    {
        $panel = $this->panelFor([
            ['department' => 'CHEM', 'revenue' => 100.5, 'profit' => 40.0],
            ['department' => 'HOME', 'revenue' => 300.25, 'profit' => 90.0],
        ]);

        $kpis = array_values(array_filter($panel, static fn (array $w): bool => $w['type'] === 'kpi'));

        $this->assertSame('Выручка', $kpis[0]['title']);
        $this->assertSame(400.75, $kpis[0]['value']);
        $this->assertSame('Прибыль', $kpis[1]['title']);
        $this->assertSame(130.0, $kpis[1]['value']);
    }

    public function test_the_leading_measure_is_revenue_when_present(): void
    {
        $panel = $this->panelFor([
            ['department' => 'A', 'quantity' => 900.0, 'revenue' => 10.0],
            ['department' => 'B', 'quantity' => 100.0, 'revenue' => 30.0],
            ['department' => 'C', 'quantity' => 500.0, 'revenue' => 20.0],
        ]);

        $top = $this->widget($panel, 'top-list');

        $this->assertSame('Лидеры: Выручка', $top['title']);
        // Порядок по выручке, а не по количеству.
        $this->assertSame(['B', 'C', 'A'], array_column($top['items'], 'label'));
    }

    public function test_the_table_footer_totals_each_column(): void
    {
        $panel = $this->panelFor([
            ['department' => 'A', 'revenue' => 100.0, 'profit' => 25.0],
            ['department' => 'B', 'revenue' => 50.5, 'profit' => 10.25],
        ]);

        $footer = $this->widget($panel, 'heat-table')['footer'];

        $this->assertSame('Итого', $footer['department']);
        $this->assertSame(150.5, $footer['revenue']);
        $this->assertSame(35.25, $footer['profit']);
    }

    /**
     * Много категорий разворачиваются вбок.
     *
     * Вертикальные подписи на десятке отделов налезают друг на друга и
     * становятся нечитаемыми — а название отдела здесь и есть смысл строки.
     */
    public function test_many_categories_become_a_horizontal_bar(): void
    {
        $rows = [];
        foreach (range(1, 10) as $i) {
            $rows[] = ['department' => 'Отдел '.$i, 'revenue' => $i * 100.0];
        }

        $this->assertContains('hbar', $this->types($this->panelFor($rows)));
    }

    public function test_a_time_series_gets_an_area_chart_and_a_range(): void
    {
        $panel = $this->panelFor([
            ['date' => '2026-08-01', 'revenue' => 100.0],
            ['date' => '2026-08-02', 'revenue' => 300.0],
            ['date' => '2026-08-03', 'revenue' => 200.0],
        ]);

        $types = $this->types($panel);

        $this->assertContains('area', $types);
        $this->assertContains('range', $types);
        // Доли по датам смысла не имеют: это не части целого.
        $this->assertNotContains('share-bar', $types);

        $range = $this->widget($panel, 'range');
        $this->assertSame(100.0, $range['min']);
        $this->assertSame(200.0, $range['avg']);
        $this->assertSame(300.0, $range['max']);
    }

    public function test_an_unavailable_source_produces_no_panel(): void
    {
        $panel = (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'get_sales', arguments: [], result: [
                'success' => false,
                'code' => 'data_source_unavailable',
            ]),
        ]);

        $this->assertSame([], $panel, 'По неудачному вызову рисовать нечего.');
    }

    public function test_no_tool_calls_produce_no_panel(): void
    {
        $this->assertSame([], (new WidgetBuilder)->build([]));
    }

    /**
     * Незнакомый показатель не ломает панель.
     *
     * Список переводимых имён — удобство подписи, а не условие работы:
     * 1С уже дважды меняла состав полей, и панель обязана собираться
     * с любым из них.
     */
    /**
     * Цена не складывается.
     *
     * Сумма цен по ассортименту — не деньги: она растёт от одного лишь
     * добавления товара в справочник. На панели такая сумма выглядела как
     * «Цена 6 455 156.94» рядом с настоящей выручкой и читалась как деньги.
     */
    public function test_price_is_shown_as_a_maximum_never_as_a_sum(): void
    {
        $panel = $this->panelFor([
            ['sku' => 'A', 'price' => 100.0, 'revenue' => 10.0],
            ['sku' => 'B', 'price' => 300.0, 'revenue' => 20.0],
            ['sku' => 'C', 'price' => 200.0, 'revenue' => 30.0],
        ]);

        $kpis = array_values(array_filter($panel, static fn (array $w): bool => $w['type'] === 'kpi'));
        $price = array_values(array_filter($kpis, static fn (array $w): bool => $w['title'] === 'Цена'))[0];

        $this->assertSame(300.0, $price['value'], 'Цена просуммирована вместо максимума.');
        $this->assertSame('Максимум', $price['caption']);
    }

    public function test_a_non_additive_column_gets_a_dash_in_the_table_footer(): void
    {
        $panel = $this->panelFor([
            ['sku' => 'A', 'price' => 100.0, 'revenue' => 10.0],
            ['sku' => 'B', 'price' => 300.0, 'revenue' => 20.0],
        ]);

        $footer = $this->widget($panel, 'heat-table')['footer'];

        $this->assertSame('—', $footer['price'], 'В подвале оказалась сумма цен.');
        $this->assertSame(30.0, $footer['revenue']);
    }

    public function test_an_unknown_measure_still_builds_a_panel(): void
    {
        $panel = $this->panelFor([
            ['department' => 'A', 'совсем_новый_показатель' => 5.0],
            ['department' => 'B', 'совсем_новый_показатель' => 7.0],
            ['department' => 'C', 'совсем_новый_показатель' => 9.0],
        ]);

        $this->assertContains('kpi', $this->types($panel));
        $this->assertSame(21.0, $panel[0]['value']);
        $this->assertSame('совсем_новый_показатель', $panel[0]['title']);
    }

    /**
     * «Дни, когда выручка была больше 20 млн» приходят от лучшего дня к худшему. Ось времени идёт слева направо, а динамика,
     * «последний период» и прирост считались по порядку выручки: «последним» оказывался день с наименьшей выручкой.
     */
    public function test_rows_ordered_by_the_measure_are_put_in_chronological_order_before_the_time_widgets(): void
    {
        $panel = $this->panelFor([
            ['date' => '2026-09-26', 'revenue' => 25.0],
            ['date' => '2026-09-27', 'revenue' => 22.0],
            ['date' => '2026-09-25', 'revenue' => 21.0],
            ['date' => '2026-09-24', 'revenue' => 20.0],
        ]);

        $area = $this->widget($panel, 'area');
        $momentum = $this->widget($panel, 'momentum');

        $this->assertSame(['24.09.2026', '25.09.2026', '26.09.2026', '27.09.2026'], $area['labels']);
        $this->assertSame([20.0, 21.0, 25.0, 22.0], $area['datasets'][0]['data']);
        $this->assertSame('27.09.2026', $momentum['last']['label']);
        $this->assertSame(22.0, $momentum['last']['value']);
        $this->assertSame(25.0, $momentum['previous']['value']);
        $this->assertSame(-12.0, $momentum['growth_percent']);
    }

    /**
     * Ряд с пропущенными днями не непрерывен: «прирост к предыдущему», тренд и сглаживание сравнивали бы 6-е с 11-м как соседей.
     */
    public function test_a_series_with_missing_days_gets_no_step_by_step_widgets(): void
    {
        $gapped = $this->types($this->panelFor([
            ['date' => '2026-09-04', 'revenue' => 21.0], ['date' => '2026-09-05', 'revenue' => 25.0],
            ['date' => '2026-09-06', 'revenue' => 23.0], ['date' => '2026-09-11', 'revenue' => 21.0],
            ['date' => '2026-09-12', 'revenue' => 24.0],
        ]));
        $continuous = $this->types($this->panelFor([
            ['date' => '2026-09-04', 'revenue' => 21.0], ['date' => '2026-09-05', 'revenue' => 25.0],
            ['date' => '2026-09-06', 'revenue' => 23.0], ['date' => '2026-09-07', 'revenue' => 21.0],
            ['date' => '2026-09-08', 'revenue' => 24.0],
        ]));

        foreach (['growth-bars', 'momentum', 'trend-line', 'moving-average', 'trend-badge'] as $type) {
            $this->assertNotContains($type, $gapped, $type);
        }

        // Отдельные дни — столбцы: плавная линия через пропуски рисовала бы непрерывность, которой нет.
        $this->assertContains('bar', $gapped, 'Сам ряд показывается столбцами.');
        $this->assertNotContains('area', $gapped);
        $this->assertContains('momentum', $continuous);
        $this->assertContains('growth-bars', $continuous);
    }

    public function test_monthly_and_weekly_series_without_gaps_keep_their_step_widgets(): void
    {
        $months = $this->types($this->panelFor([
            ['month' => '2026-05-01', 'revenue' => 10.0], ['month' => '2026-06-01', 'revenue' => 12.0],
            ['month' => '2026-07-01', 'revenue' => 11.0], ['month' => '2026-08-01', 'revenue' => 13.0],
        ]));

        $this->assertContains('momentum', $months);
    }

    /**
     * «В каком месяце выручка была наибольшей» приходит по убыванию выручки с подписями по-русски: «декабрь 2025, ноябрь 2025,
     * январь 2025…». Ось времени строится по разобранной дате, а не по алфавиту и не по порядку строк.
     */
    public function test_russian_time_labels_are_put_in_chronological_order(): void
    {
        $panel = $this->panelFor([
            ['month' => 'декабрь 2025', 'revenue' => 30.0],
            ['month' => 'ноябрь 2025', 'revenue' => 25.0],
            ['month' => 'январь 2025', 'revenue' => 20.0],
            ['month' => 'октябрь 2025', 'revenue' => 18.0],
        ]);

        $chart = $this->widget($panel, 'area') ?? $this->widget($panel, 'line') ?? $this->widget($panel, 'bar');

        $this->assertSame(['январь 2025', 'октябрь 2025', 'ноябрь 2025', 'декабрь 2025'], $chart['labels']);
        $this->assertSame([20.0, 18.0, 25.0, 30.0], $chart['datasets'][0]['data']);
    }

    public function test_russian_day_labels_with_gaps_get_no_step_widgets(): void
    {
        $types = $this->types($this->panelFor([
            ['day' => '26 сентября 2026', 'revenue' => 25.0], ['day' => '5 сентября 2026', 'revenue' => 24.0],
            ['day' => '6 сентября 2026', 'revenue' => 23.0], ['day' => '12 сентября 2026', 'revenue' => 22.0],
        ]));

        $this->assertNotContains('momentum', $types);
        $this->assertNotContains('growth-bars', $types);
    }

    /**
     * Пять клиентов из девятисот: доли пяти показанных строк в пончике читались как структура целого, а заказы клиентов
     * подписывались словом «Чеков» из общего словаря — название показателя называет сам инструмент.
     */
    public function test_a_sample_is_not_a_doughnut_and_the_measure_keeps_the_name_the_tool_gave_it(): void
    {
        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'run_pivot_query', arguments: [], result: [
            'success' => true,
            'data' => [
                'dimensions' => ['customer_name'],
                'measures' => ['orders_count' => ['label' => 'Количество заказов', 'unit' => 'шт']],
                'rows' => [
                    ['customer_name' => 'А', 'orders_count' => 240], ['customer_name' => 'Б', 'orders_count' => 236],
                    ['customer_name' => 'В', 'orders_count' => 233],
                ],
                'rows_in_selection' => 900, 'truncated' => true, 'totals' => ['orders_count' => 176796],
            ],
        ])]);

        $this->assertNotContains('doughnut', $this->types($panel));
        $first = array_values(array_filter($panel, static fn (array $widget): bool => isset($widget['datasets'])))[0];

        $this->assertSame('Количество заказов', $first['datasets'][0]['title']);
        $this->assertStringContainsString('показано 3 из 900', $first['title']);
    }

    /**
     * На «что закончилось» панель не показывает общий обзор запасов (стоимость запаса, позиции, «неликвид»):
     * остаётся перечень позиций под риском.
     */
    public function test_a_stockout_question_does_not_draw_the_whole_stock_overview(): void
    {
        $items = [];

        foreach (range(1, 4) as $i) {
            $items[] = ['sku' => 'SKU-'.$i, 'stock_value' => 1000.0 * $i, 'days_of_stock' => 5.0 + $i];
        }

        $panel = (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'inventory_analytics', arguments: ['action' => 'stockout_risk'], result: [
                'success' => true,
                'data' => [
                    'action' => 'stockout_risk',
                    'totals' => ['positions' => 1505, 'stock_value' => 3738781938.99, 'dead_stock_share_percent' => 0, 'out_of_stock_positions' => 0],
                    'items' => $items,
                    'items_shown' => 4,
                    'items_total' => 4,
                ],
            ]),
        ], 'Какие товары полностью закончились на складах?');

        $this->assertNotContains('kpi', array_column($panel, 'type'));
        $this->assertNotContains('gauge', array_column($panel, 'type'));
    }

    public function test_a_nothing_is_out_of_stock_answer_gets_an_empty_card_not_a_stock_overview(): void
    {
        $panel = (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'inventory_analytics', arguments: ['action' => 'stockout_risk'], result: [
                'success' => true,
                'data' => [
                    'action' => 'stockout_risk',
                    'totals' => ['positions' => 1505, 'stock_value' => 1000.0, 'out_of_stock_positions' => 0],
                    'items' => [['sku' => 'A', 'stock_value' => 1.0, 'days_of_stock' => 5.0], ['sku' => 'B', 'stock_value' => 2.0, 'days_of_stock' => 6.0]],
                ],
            ]),
        ], 'Какие товары полностью закончились на складах?');

        $this->assertSame(['empty'], array_column($panel, 'type'));
    }

    /**
     * Рейтинг по штукам: график и «лидеры» отражают ту же меру, что и сортировка, — количество первым, выручка вторым.
     */
    public function test_a_units_ranking_leads_with_units_and_keeps_revenue_beside_it(): void
    {
        $rows = [
            ['product_name' => 'Шоколад', 'quantity' => 1129.0, 'revenue' => 90000.0],
            ['product_name' => 'Сахар', 'quantity' => 1122.0, 'revenue' => 80000.0],
            ['product_name' => 'Сидр', 'quantity' => 1046.0, 'revenue' => 70000.0],
        ];

        $panel = (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'run_pivot_query', arguments: ['order_by' => 'quantity'], result: [
                'success' => true,
                'data' => ['rows' => $rows],
            ]),
        ]);
        $chart = array_values(array_filter($panel, static fn (array $w): bool => isset($w['datasets'])))[0];
        $top = $this->widget($panel, 'top-list');

        $this->assertSame('quantity', $chart['datasets'][0]['label']);
        $this->assertSame([1129.0, 1122.0, 1046.0], $chart['datasets'][0]['data']);
        $this->assertSame('Шоколад', $chart['labels'][0]);
        $this->assertNotNull($top);
        $this->assertSame('Лидеры: Количество', $top['title']);
    }

    /** Строка с товаром открывает окно «по магазинам»; клиент берёт наименование из поля, названного сервером. */
    public function test_a_table_of_products_marks_the_field_that_holds_the_product_name(): void
    {
        $byName = $this->widget($this->panelFor([
            ['product_name' => 'Гель для стирки Рамис 3л', 'revenue' => 100.0, 'quantity' => 4.0],
            ['product_name' => 'Гель для стирки Рамис 1л', 'revenue' => 60.0, 'quantity' => 3.0],
        ]), 'heat-table');

        $this->assertSame(['kind' => 'product-stores', 'field' => 'product_name'], $byName['drill'] ?? null);

        $bySku = $this->widget($this->panelFor([
            ['sku' => 'ALCO-1', 'name' => 'Пиво тёмное 0,33 л', 'price' => 212.43, 'total_stock' => 1561.0],
            ['sku' => 'ALCO-2', 'name' => 'Вино красное 0,75 л', 'price' => 522.83, 'total_stock' => 780.0],
            ['sku' => 'ALCO-3', 'name' => 'Виски 0,5 л', 'price' => 852.63, 'total_stock' => 10.0],
        ]), 'heat-table');

        $this->assertSame(['kind' => 'product-stores', 'field' => 'name'], $bySku['drill'] ?? null);
    }

    public function test_a_table_of_stores_or_categories_has_no_drill(): void
    {
        foreach (['warehouse', 'category', 'department'] as $dimension) {
            $table = $this->widget($this->panelFor([
                [$dimension => 'А', 'revenue' => 100.0, 'quantity' => 4.0],
                [$dimension => 'Б', 'revenue' => 60.0, 'quantity' => 3.0],
            ]), 'heat-table');

            $this->assertNotNull($table, $dimension);
            $this->assertArrayNotHasKey('drill', $table, $dimension);
        }
    }

    /** Строка магазина в таблице нехватки открывает окно «чего не хватает»; у других таблиц по магазинам окна нет. */
    public function test_the_shortage_table_of_stores_opens_the_what_is_missing_window(): void
    {
        $rows = [
            ['warehouse' => 'Магазин Север', 'shortage_positions' => 5, 'sold_out_positions' => 2, 'stockout_risk_positions' => 3],
            ['warehouse' => 'Магазин Юг', 'shortage_positions' => 3, 'sold_out_positions' => 1, 'stockout_risk_positions' => 2],
        ];

        $panel = (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'inventory_analytics', arguments: ['action' => 'stockout_risk'], result: [
                'success' => true,
                'data' => [
                    'action' => 'stockout_risk',
                    'totals' => ['out_of_stock_positions' => 3, 'stockout_risk_positions' => 5],
                    'shortage_by_store' => $rows,
                    'chart_rows' => 'shortage_by_store',
                    'items' => [],
                ],
            ]),
        ]);

        $table = $this->widget($panel, 'heat-table');

        $this->assertNotNull($table);
        $this->assertSame(['kind' => 'store-shortages', 'field' => 'warehouse'], $table['drill'] ?? null);
        $this->assertSame(['warehouse', 'shortage_positions', 'sold_out_positions', 'stockout_risk_positions'], $table['columns']);
        $this->assertSame('Закончилось', $table['column_titles']['sold_out_positions']);
        $this->assertSame('Скоро закончится', $table['column_titles']['stockout_risk_positions']);
        $this->assertSame('Не хватает всего', $table['column_titles']['shortage_positions']);
        $this->assertEquals(8, $table['footer']['shortage_positions']);
    }

    /** Строка склада в таблице «где лежит залежавшееся» открывает окно «что залежалось». */
    public function test_the_dead_stock_table_of_stores_opens_the_what_lies_there_window(): void
    {
        $panel = (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'inventory_analytics', arguments: ['action' => 'dead_stock'], result: [
                'success' => true,
                'data' => [
                    'action' => 'dead_stock',
                    'totals' => ['dead_stock_positions' => 3],
                    'dead_by_store' => [
                        ['warehouse' => 'Магазин Север', 'dead_stock_positions' => 7, 'dead_stock_quantity' => 120.5],
                        ['warehouse' => 'Центральный склад', 'dead_stock_positions' => 2, 'dead_stock_quantity' => 2500.0],
                    ],
                    'chart_rows' => 'dead_by_store',
                    'items' => [],
                ],
            ]),
        ]);

        $table = $this->widget($panel, 'heat-table');

        $this->assertNotNull($table);
        $this->assertSame(['kind' => 'store-dead-stock', 'field' => 'warehouse'], $table['drill'] ?? null);
        $this->assertSame('Залежавшихся позиций', $table['column_titles']['dead_stock_positions']);
        $this->assertSame('Остаток, ед.', $table['column_titles']['dead_stock_quantity']);
    }

    /**
     * Результат run_pivot_query «сколько чеков с суммой больше 1000 в октябре»: одна строка, одно число, разрезов нет.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, ToolCall>
     */
    private function singleNumberCall(?array $arguments = null): array
    {
        return [new ToolCall(
            id: 'plan_6b12ae00218731.66241327',
            name: 'run_pivot_query',
            arguments: $arguments ?? [
                'filters' => [['value' => 1000, 'column' => 'check_total', 'operator' => 'gt']],
                'measures' => ['orders_count'],
                'period_end' => '2026-10-31',
                'period_start' => '2026-10-01',
            ],
            result: [
                'success' => true,
                'data' => [
                    'rows' => [['orders_count' => 7977]],
                    'table' => 'sales',
                    'period' => ['end' => '2026-10-31', 'days' => 31, 'label' => 'с 2026-10-01 по 2026-10-31', 'start' => '2026-10-01', 'shifted' => false],
                    'totals' => ['orders_count' => 7977],
                    'measures' => ['orders_count' => ['unit' => 'шт', 'label' => 'Количество чеков', 'additive' => false]],
                    'row_count' => 1,
                    'truncated' => false,
                    'dimensions' => [],
                    'rows_in_selection' => 1,
                    'data_last_available_date' => '2026-12-04',
                ],
            ],
        )];
    }

    /**
     * Ответ одним числом оставался без единого виджета, и панель держала показатели прошлого ответа за другой период.
     * Теперь число становится карточкой: значение берётся из результата, условие отбора названо словами.
     */
    public function test_a_single_number_result_becomes_a_kpi_card_with_the_condition_it_was_counted_under(): void
    {
        $panel = (new WidgetBuilder)->build($this->singleNumberCall());

        $this->assertCount(1, $panel);
        $this->assertSame('kpi', $panel[0]['type']);
        $this->assertSame('Количество чеков', $panel[0]['title']);
        $this->assertSame(7977, $panel[0]['value']);
        $this->assertStringContainsString('сумма чека больше 1', $panel[0]['caption']);
        $this->assertStringContainsString('000', $panel[0]['caption']);
    }

    public function test_a_single_number_without_conditions_is_a_plain_total(): void
    {
        $panel = (new WidgetBuilder)->build($this->singleNumberCall(['measures' => ['orders_count'], 'period_start' => '2026-10-01', 'period_end' => '2026-10-31']));

        $this->assertSame('Итого за период', $panel[0]['caption']);
    }

    /** Измерение с единственным значением («только Север») называется в подписи, а не теряется. */
    public function test_a_single_row_with_a_dimension_names_it_in_the_caption(): void
    {
        $calls = [new ToolCall(id: '1', name: 'run_pivot_query', arguments: ['measures' => ['revenue'], 'dimensions' => ['warehouse']], result: [
            'success' => true,
            'data' => [
                'rows' => [['warehouse' => 'Магазин Север', 'revenue' => 1234.5]],
                'measures' => ['revenue' => ['unit' => '', 'label' => 'Выручка', 'additive' => true]],
                'dimensions' => ['warehouse'],
                'row_count' => 1,
            ],
        ])];

        $panel = (new WidgetBuilder)->build($calls);

        $this->assertSame('Выручка', $panel[0]['title']);
        $this->assertSame(1234.5, $panel[0]['value']);
        $this->assertStringContainsString('Магазин: Магазин Север', $panel[0]['caption']);
    }

    /** Число не выдумывается: нет числа в строке — нет и карточки с числом; у ответа остаётся только панель «данных нет». */
    public function test_a_single_row_without_a_numeric_value_makes_no_card(): void
    {
        $calls = $this->singleNumberCall();
        $result = $calls[0]->result;
        $result['data']['rows'] = [['orders_count' => null]];
        $result['data']['totals'] = [];

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'run_pivot_query', arguments: $calls[0]->arguments, result: $result)]);

        $this->assertSame(['empty'], array_column($panel, 'type'), 'вместо числа — панель «данных нет», у каждого ответа по данным есть виджет');
        $this->assertSame('Данных нет', $panel[0]['title']);
    }

    public function test_receipt_counts_include_zero_and_keep_source_order_without_summing_overlaps(): void
    {
        $build = static fn (array $data): array => (new WidgetBuilder)->build([
            new ToolCall('1', 'basket_analysis', [], ['success' => true, 'data' => $data]),
        ]);
        $zero = $build(['rows' => [['receipt_count' => 0]], 'label' => 'Tea without milk']);
        $this->assertSame('kpi', $zero[0]['type']);
        $this->assertSame(0, $zero[0]['value']);
        $this->assertSame('Tea without milk', $zero[0]['caption']);
        $rank = $build(['dimensions' => ['category'], 'rows' => [
            ['category' => 'Coffee', 'receipt_count' => 21], ['category' => 'Fruit', 'receipt_count' => 15],
        ]]);
        $this->assertCount(1, $rank);
        $this->assertSame('top-list', $rank[0]['type']);
        $this->assertSame([['label' => 'Coffee', 'value' => 21], ['label' => 'Fruit', 'value' => 15]], $rank[0]['items']);
    }

    public function test_two_windows_have_their_own_labels_and_zero_is_not_a_missing_baseline(): void
    {
        $builder = new WidgetBuilder;
        $call = static fn (int $month, int $value, array $dimensions = [], array $filters = []): ToolCall => new ToolCall((string) $month, 'run_pivot_query', ['filters' => $filters], ['success' => true, 'data' => [
            'table' => 'sales', 'measures' => ['revenue' => ['label' => 'Выручка']], 'dimensions' => $dimensions,
            'period' => ['start' => "2025-0{$month}-01", 'end' => "2025-0{$month}-28"],
            'rows' => [['revenue' => $value, 'category' => 'Фрукты']],
        ]]);
        foreach ([[$call(1, 0), $call(3, 150)], [$call(3, 150), $call(1, 0)]] as $pair) {
            $panel = $builder->build($pair);
            $this->assertSame(150.0, $panel[0]['value']);
            $this->assertNull($panel[0]['delta_percent']);
            $this->assertArrayNotHasKey('period', $panel[0]);
            $this->assertEquals(0, $panel[1]['before']);
            $this->assertEquals(150, $panel[1]['after']);
        }
        $table = $builder->build([$call(1, 20, ['category']), $call(3, 10, ['category'])])[0];
        $this->assertSame([20, 10], array_column($table['rows'], 'revenue'));
        $this->assertSame(['01.01.2025 — 28.01.2025', '01.03.2025 — 28.03.2025'], array_column($table['rows'], 'period'));
        $different = $builder->build([$call(1, 2), $call(3, 3, [], [['column' => 'category', 'operator' => 'eq', 'value' => 'Фрукты']])]);
        $this->assertNotContains('comparison', array_column($different, 'type'));
    }

    public function test_missing_values_in_a_second_series_never_become_zero_bars(): void
    {
        $call = new ToolCall('x', 'run_pivot_query', [], ['success' => true, 'data' => [
            'rows' => [
                ['category' => 'A', 'revenue' => 2, 'margin' => 1],
                ['category' => 'B', 'revenue' => 3, 'margin' => null],
                ['category' => 'C', 'revenue' => 0, 'margin' => 2],
            ],
        ]]);
        $chart = (new ChartSpecBuilder)->build([$call]);
        $this->assertSame(['revenue'], array_column($chart['datasets'], 'label'));
        $this->assertEquals([2, 3, 0], $chart['datasets'][0]['data']);
    }

    public function test_explicit_table_request_preserves_labels_zero_and_missing_values(): void
    {
        $builder = new WidgetBuilder;
        $call = new ToolCall('single', 'run_pivot_query', [], ['success' => true, 'data' => [
            'measures' => ['revenue' => ['label' => 'Продажи'], 'margin' => ['label' => 'Маржа']],
            'dimensions' => ['warehouse'], 'summary_totals' => ['revenue' => 0],
            'rows' => [['warehouse' => 'А', 'revenue' => 0, 'margin' => null]],
        ]]);
        $panel = $builder->build([$call], 'Покажи таблицей');
        $this->assertSame(['table'], array_column($panel, 'type'));
        $this->assertSame(['warehouse', 'revenue', 'margin'], $panel[0]['columns']);
        $this->assertSame('Продажи', $panel[0]['column_titles']['revenue']);
        $this->assertSame([['warehouse' => 'А', 'revenue' => 0, 'margin' => '—']], $panel[0]['rows']);
        $this->assertNotContains('table', array_column($builder->build([$call], 'Без таблицы'), 'type'));
    }
}
