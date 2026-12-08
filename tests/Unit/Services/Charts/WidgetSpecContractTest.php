<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\WidgetBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Контракт между сервером и клиентом: каждая панель, которую собирает
 * WidgetBuilder, должна быть годна к отрисовке, а значения в ней — те, что
 * вернул инструмент.
 *
 * Данные здесь синтетические и задаются прямо в тесте: ожидаемые значения
 * считаются независимо (array_sum, max и т. п.), а не берутся из самого
 * построителя.
 */
class WidgetSpecContractTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $extra
     * @return array<int, array<string, mixed>>
     */
    private function panel(array $rows, array $extra = [], ?string $question = null, string $tool = 'get_sales'): array
    {
        return (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: $tool, arguments: [], result: [
                'success' => true,
                'data' => ['rows' => $rows] + $extra,
            ]),
        ], $question);
    }

    /**
     * @param  array<int, array<string, mixed>>  $panel
     * @return array<string, mixed>|null
     */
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
     * @return array<int, array<string, mixed>>
     */
    private function categories(int $count): array
    {
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['department' => "Отдел {$i}", 'revenue' => 1000.5 * $i, 'quantity' => 10 * $i, 'profit' => 250.25 * $i];
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function days(int $count, int $step = 1): array
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['date' => date('Y-m-d', strtotime('2026-09-01 +'.($i * $step).' days')), 'revenue' => 5000 + ($i % 7) * 311.37, 'profit' => 900 + $i * 3.5];
        }

        return $rows;
    }

    /**
     * 20+ форм ответа: тип графика, KPI, таблица, сравнение, ранжирование, по датам, по категориям, финансы…
     *
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: ?string, 3: list<string>}>
     */
    public static function shapes(): array
    {
        $self = new self('shapes');

        return [
            'столбцы: 8 категорий, один показатель' => [$self->categories(8), [], null, ['kpi', 'bar']],
            'горизонтальные столбцы: 20 категорий' => [array_map(static fn (array $r): array => ['department' => $r['department'], 'revenue' => $r['revenue']], $self->categories(20)), [], null, ['hbar']],
            'линия: динамика по дням' => [$self->days(30), [], null, ['line']],
            'площадь: динамика по месяцам' => [[['month' => '2026-01', 'revenue' => 100.0], ['month' => '2026-02', 'revenue' => 120.0], ['month' => '2026-03', 'revenue' => 90.0]], [], null, ['area']],
            'круговая/кольцо: три доли' => [[['department' => 'A', 'revenue' => 60.0], ['department' => 'B', 'revenue' => 30.0], ['department' => 'C', 'revenue' => 10.0]], [], null, ['doughnut']],
            'кольцо: пять долей' => [array_slice($self->categories(5), 0, 5), [], null, ['kpi']],
            'сгруппированные столбцы: выручка и прибыль' => [$self->categories(6), [], null, ['grouped-bar']],
            'таблица показателей (heat-table)' => [$self->categories(6), [], null, ['heat-table']],
            'KPI-карточки: выручка, прибыль, количество' => [$self->categories(10), [], null, ['kpi']],
            'карточки с мини-графиком по датам' => [$self->days(14), [], null, ['kpi-sparkline']],
            'рейтинг (топ-лист)' => [$self->categories(12), [], 'топ отделов', ['top-list']],
            'доли одной полосой (share-bar)' => [array_slice($self->categories(5), 0, 5), [], null, ['share-bar']],
            'разброс min/avg/max по датам' => [$self->days(20), [], null, ['range']],
            'сводная статистика' => [$self->categories(9), [], null, ['stat-summary']],
            'прирост к предыдущему (по месяцам)' => [[['month' => '2026-01', 'revenue' => 100.0], ['month' => '2026-02', 'revenue' => 130.0], ['month' => '2026-03', 'revenue' => 110.0], ['month' => '2026-04', 'revenue' => 150.0]], [], 'расскажи подробно', ['growth-bars']],
            'дашборд: широкий вопрос, до 20 виджетов' => [$self->categories(15), [], 'расскажи подробно про выручку, проанализируй', ['kpi']],
            'несколько графиков (выручка/количество разных порядков)' => [$self->categories(7), [], null, ['grouped-bar']],
            'финансы: отрицательная прибыль' => [[['department' => 'A', 'revenue' => 5000.0, 'profit' => -300.0], ['department' => 'B', 'revenue' => 1200.5, 'profit' => 100.0], ['department' => 'C', 'revenue' => 900.0, 'profit' => -50.5]], [], null, ['kpi']],
            'огромные значения' => [[['department' => 'A', 'revenue' => 1.2e12], ['department' => 'B', 'revenue' => 8.5e11], ['department' => 'C', 'revenue' => 3.1e9]], [], null, ['kpi']],
            'малые дроби' => [[['department' => 'A', 'revenue' => 0.004], ['department' => 'B', 'revenue' => 0.0031], ['department' => 'C', 'revenue' => 0.0001]], [], null, ['kpi']],
            'ряд с пропуском (по неделям)' => [$self->days(10, 7), [], null, ['line']],
            '200 строк' => [array_map(static fn (int $i): array => ['sku' => sprintf('SKU-%03d', $i), 'revenue' => 1000.0 + $i * 13.7], range(1, 200)), [], null, ['hbar']],
            'таджикский текст и длинные подписи' => [[['department' => 'Маҳсулоти ширинӣ ва қаннодӣ барои кӯдакон ва ҷавонон — ғизои ҳаррӯза', 'revenue' => 1234.5], ['department' => 'Қаҳва ва чой', 'revenue' => 400.0], ['department' => 'Нон', 'revenue' => 90.0]], [], null, ['kpi']],
            'кавычки, угловые скобки и амперсанд в названиях' => [[['department' => '<b>"A" & \'B\'</b>', 'revenue' => 10.0], ['department' => '</script><img src=x>', 'revenue' => 5.0], ['department' => 'C', 'revenue' => 1.0]], [], null, ['kpi']],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $extra
     * @param  list<string>  $mustContain
     */
    #[DataProvider('shapes')]
    public function test_every_panel_is_a_valid_spec_the_client_can_draw(array $rows, array $extra, ?string $question, array $mustContain): void
    {
        $panel = $this->panel($rows, $extra, $question);

        $this->assertNotSame([], $panel, 'для ответа с данными панель не должна быть пустой');
        $this->assertLessThanOrEqual(20, count($panel), 'панель длиннее предела виджетов');

        $types = array_column($panel, 'type');

        foreach ($mustContain as $expected) {
            $this->assertContains($expected, $types, 'ожидался виджет '.$expected.', есть: '.implode(',', $types));
        }

        foreach ($panel as $index => $widget) {
            $this->assertSame([], WidgetSpecValidator::violations($widget), 'виджет #'.$index.' ('.($widget['type'] ?? '?').') описан неверно');
        }

        $this->assertNotFalse(json_encode($panel, JSON_UNESCAPED_UNICODE), 'панель обязана кодироваться в JSON для потока SSE');
    }

    public function test_every_type_the_server_can_emit_is_known_to_the_client(): void
    {
        $emitted = [];

        foreach (glob(dirname(__DIR__, 4).'/app/Services/Charts/*.php') as $file) {
            if (preg_match_all("/'type' => '([a-z-]+)'/", (string) file_get_contents($file), $matches) > 0) {
                array_push($emitted, ...$matches[1]);
            }
        }

        $unknown = array_values(array_diff(array_unique($emitted), WidgetSpecValidator::clientTypes()));

        $this->assertSame([], $unknown, 'сервер строит виджеты, которых клиент не умеет рисовать (они молча пропадут)');
        $this->assertGreaterThanOrEqual(35, count(WidgetSpecValidator::clientTypes()), 'реестр клиента не разобран');
    }

    public function test_an_empty_result_says_there_is_no_data_instead_of_drawing_a_chart(): void
    {
        $panel = $this->panel([], [], 'выручка по отделам в 2019 году');

        $this->assertSame(['empty'], array_column($panel, 'type'));
        $this->assertNull($this->widget($panel, 'bar'));
        $this->assertNull($this->widget($panel, 'doughnut'));
        $this->assertNull($this->widget($panel, 'kpi'));
    }

    public function test_a_single_row_is_a_number_not_a_chart(): void
    {
        $panel = $this->panel([['department' => 'Молочка', 'revenue' => 100.0]]);

        foreach (['bar', 'hbar', 'line', 'area', 'doughnut', 'pie'] as $chart) {
            $this->assertNull($this->widget($panel, $chart), 'одна точка не образует график: '.$chart);
        }
    }

    public function test_a_chart_of_only_zeros_is_reported_as_empty(): void
    {
        $panel = $this->panel([
            ['department' => 'Молочка', 'revenue' => 0.0],
            ['department' => 'Хлеб', 'revenue' => 0.0],
            ['department' => 'Овощи', 'revenue' => 0.0],
        ]);

        $this->assertSame(['empty'], array_column($panel, 'type'), 'нулевое кольцо и «лидеры» с пустыми полосками — картинка без содержания');
        $this->assertSame([], WidgetSpecValidator::violations($panel[0]));
    }

    public function test_a_missing_value_is_not_drawn_as_zero(): void
    {
        $panel = $this->panel([
            ['date' => '2026-11-01', 'revenue' => 100.0],
            ['date' => '2026-11-02', 'revenue' => null],
            ['date' => '2026-11-03', 'revenue' => 150.0],
            ['date' => '2026-11-04', 'revenue' => 130.0],
        ]);

        // Пропуск в днях делает ряд непрерывным не по всем точкам: линию заменяют столбцы.
        $chart = $this->widget($panel, 'line') ?? $this->widget($panel, 'area') ?? $this->widget($panel, 'stepped') ?? $this->widget($panel, 'bar');

        $this->assertNotNull($chart, 'ряд по датам: '.implode(',', array_column($panel, 'type')));
        $this->assertSame([100.0, 150.0, 130.0], $chart['datasets'][0]['data'], 'день без данных не должен превращаться в нулевую точку');
        $this->assertCount(3, $chart['labels']);

        $summary = $this->widget($panel, 'stat-summary');
        $this->assertEqualsWithDelta((100 + 150 + 130) / 3, $summary['mean'], 0.01, 'среднее считается по известным значениям');
        $this->assertSame(100.0, (float) $summary['min']);
    }

    public function test_a_measure_missing_in_the_first_row_is_still_found(): void
    {
        $panel = $this->panel([
            ['department' => 'A', 'revenue' => null],
            ['department' => 'B', 'revenue' => 40.0],
            ['department' => 'C', 'revenue' => 60.0],
        ]);

        $chart = $this->widget($panel, 'doughnut') ?? $this->widget($panel, 'bar');

        $this->assertNotNull($chart, 'показатель, у которого в первой строке NULL, не опознан — графика нет');
        $this->assertSame(['B', 'C'], $chart['labels']);
        $this->assertSame([40.0, 60.0], $chart['datasets'][0]['data']);
    }

    public function test_the_widget_values_are_exactly_the_tool_values(): void
    {
        $rows = [
            ['department' => 'Молочные продукты', 'revenue' => 125000.75, 'quantity' => 840.0, 'profit' => 31250.2],
            ['department' => 'Хлеб и выпечка', 'revenue' => 98000.5, 'quantity' => 1200.0, 'profit' => 14700.1],
            ['department' => 'Овощи и фрукты', 'revenue' => 76000.0, 'quantity' => 2100.5, 'profit' => 9120.0],
            ['department' => 'Мясо и птица', 'revenue' => 210500.25, 'quantity' => 530.0, 'profit' => 42100.05],
            ['department' => 'Напитки', 'revenue' => 64000.1, 'quantity' => 1800.0, 'profit' => 12800.02],
        ];

        $panel = $this->panel($rows);
        $byLabel = [];

        foreach ($panel as $widget) {
            if (! in_array($widget['type'], ['grouped-bar', 'bar', 'hbar'], true)) {
                continue;
            }

            $this->assertSame(array_column($rows, 'department'), $widget['labels']);

            foreach ($widget['datasets'] as $dataset) {
                $byLabel[$dataset['label']] = $dataset['data'];
            }
        }

        foreach (['revenue', 'quantity', 'profit'] as $measure) {
            $this->assertEqualsWithDelta(array_column($rows, $measure), $byLabel[$measure], 0.0005, "значения «{$measure}» на графике расходятся с инструментом");
        }

        $totalRevenue = array_sum(array_column($rows, 'revenue'));
        $kpi = array_values(array_filter($panel, static fn (array $w): bool => $w['type'] === 'kpi' && $w['title'] === 'Выручка'));
        $this->assertCount(1, $kpi, 'карточка «Выручка»');
        $this->assertEqualsWithDelta($totalRevenue, (float) $kpi[0]['value'], 0.01, 'итог на карточке — сумма значений инструмента');

        $top = $this->widget($panel, 'top-list');
        $expectedOrder = $rows;
        usort($expectedOrder, static fn (array $a, array $b): int => $b['revenue'] <=> $a['revenue']);
        $this->assertSame(array_column($expectedOrder, 'department'), array_column($top['items'], 'label'), 'порядок рейтинга');
        $this->assertEqualsWithDelta(array_column($expectedOrder, 'revenue'), array_column($top['items'], 'value'), 0.01);

        $summary = $this->widget($panel, 'stat-summary');
        $revenues = array_column($rows, 'revenue');

        if ($summary !== null) {
            $this->assertEqualsWithDelta(array_sum($revenues), (float) $summary['sum'], 0.01);
            $this->assertEqualsWithDelta(array_sum($revenues) / count($revenues), (float) $summary['mean'], 0.01);
            $this->assertEqualsWithDelta(min($revenues), (float) $summary['min'], 0.01);
            $this->assertEqualsWithDelta(max($revenues), (float) $summary['max'], 0.01);
        }

        foreach ($panel as $widget) {
            foreach (($widget['labels'] ?? []) as $label) {
                $this->assertContains($label, array_column($rows, 'department'), 'в виджете появилась подпись, которой нет в данных инструмента');
            }
        }
    }

    public function test_a_time_series_keeps_dates_in_order_and_values_with_their_dates(): void
    {
        $rows = [
            ['date' => '2026-09-03', 'revenue' => 300.0],
            ['date' => '2026-09-01', 'revenue' => 100.0],
            ['date' => '2026-09-02', 'revenue' => 200.0],
            ['date' => '2026-09-04', 'revenue' => 400.0],
        ];

        $panel = $this->panel($rows);
        $chart = $this->widget($panel, 'line') ?? $this->widget($panel, 'area') ?? $this->widget($panel, 'stepped');

        $this->assertNotNull($chart, 'ряд по датам: '.implode(',', array_column($panel, 'type')));
        $this->assertSame(['01.09.2026', '02.09.2026', '03.09.2026', '04.09.2026'], $chart['labels']);
        $this->assertSame([100.0, 200.0, 300.0, 400.0], $chart['datasets'][0]['data'], 'значение должно остаться при своей дате после сортировки');
    }

    /**
     * Строки, как их отдаёт живая подключённая база: колонки как есть, GUID записи первым столбцом.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rawSourceRows(): array
    {
        return [
            ['Ref_Key' => '00000014-0000-4000-8000-000001352910', 'Code' => 'MILK-00020', 'Description' => 'Молоко «Молочный Дом» 2,5%', 'Category' => 'Молочные продукты', 'Unit' => 'шт', 'Price' => '853.90', 'IsFolder' => 0],
            ['Ref_Key' => '00000015-0000-4000-8000-000001352911', 'Code' => 'MILK-00021', 'Description' => 'Молоко «Село Родное» 3,2%', 'Category' => 'Молочные продукты', 'Unit' => 'шт', 'Price' => '247.90', 'IsFolder' => 0],
            ['Ref_Key' => '0000001d-0000-4000-8000-000001352919', 'Code' => 'MILK-00029', 'Description' => 'Молоко «Свежий Луг» 200 г', 'Category' => 'Молочные продукты', 'Unit' => 'шт', 'Price' => '77.90', 'IsFolder' => 0],
        ];
    }

    public function test_a_lookup_answer_is_a_table_of_found_records_not_an_analysis_of_prices(): void
    {
        $rows = $this->rawSourceRows();
        $panel = $this->panel($rows, ['found' => 3], 'найди товар молоко', 'search_products_live');

        $this->assertSame(['table'], array_column($panel, 'type'), 'на список найденных товаров не строятся «Итого», Парето и гистограмма цен');

        $table = $panel[0];
        $this->assertSame([], WidgetSpecValidator::violations($table));
        $this->assertSame(['code', 'description', 'category', 'unit', 'price'], $table['columns'], 'GUID записи и флаг IsFolder читателю не нужны');
        $this->assertSame(['MILK-00020', 'MILK-00021', 'MILK-00029'], array_column($table['rows'], 'code'));
        $this->assertSame(['Молоко «Молочный Дом» 2,5%', 'Молоко «Село Родное» 3,2%', 'Молоко «Свежий Луг» 200 г'], array_column($table['rows'], 'description'));
        $this->assertSame([853.9, 247.9, 77.9], array_column($table['rows'], 'price'), 'цены равны значениям инструмента');
        $this->assertSame('Найдено записей: 3', $table['title']);
        $this->assertSame('Цена', $table['column_titles']['price']);
        $this->assertStringNotContainsString('00000014-0000', (string) json_encode($panel), 'GUID записи не должен попасть в виджет');
    }

    public function test_a_lookup_that_returns_only_part_of_the_matches_says_so(): void
    {
        $panel = $this->panel($this->rawSourceRows(), ['total_found' => 16], null, 'search_products_live');

        $this->assertSame('Найдено записей: 16 (показано 3)', $panel[0]['title']);
    }

    public function test_raw_source_columns_do_not_turn_a_guid_into_a_label_or_a_flag_into_a_total(): void
    {
        $panel = $this->panel($this->rawSourceRows(), [], null, 'get_sales');

        $titles = array_column(array_filter($panel, static fn (array $w): bool => $w['type'] === 'kpi'), 'title');
        $this->assertNotContains('IsFolder', $titles);
        $this->assertNotContains('Is_folder', $titles);
        $this->assertNotContains('Price', $titles, 'название показателя должно быть русским («Цена»), а не именем колонки');
        $this->assertSame(['Цена'], array_values($titles));

        foreach ($panel as $widget) {
            $this->assertSame([], WidgetSpecValidator::violations($widget));
        }

        $series = array_values(array_filter($panel, static fn (array $w): bool => isset($w['labels'])));
        $this->assertNotSame([], $series);
        $this->assertSame(['MILK-00020', 'MILK-00021', 'MILK-00029'], $series[0]['labels'], 'подписью точки служит артикул, а не GUID');
        $this->assertStringNotContainsString('00000014-0000', (string) json_encode($panel));
        $this->assertSame(853.9, (float) array_values(array_filter($panel, static fn (array $w): bool => $w['type'] === 'kpi'))[0]['value'], 'цены не складываются в «Итого», показан максимум');
    }

    public function test_hostile_names_from_the_data_are_passed_as_plain_strings(): void
    {
        $evil = '<img src=x onerror="alert(1)">';
        $panel = $this->panel([
            ['department' => $evil, 'revenue' => 30.0],
            ['department' => '"><script>alert(2)</script>', 'revenue' => 20.0],
            ['department' => 'Нормальный', 'revenue' => 10.0],
        ]);

        $json = (string) json_encode($panel, JSON_UNESCAPED_UNICODE);

        // Сервер не «чистит» данные: безопасность держится на том, что клиент выводит
        // их через textContent. Здесь проверяется, что строки доходят без искажений и
        // не склеиваются с разметкой самих виджетов.
        $this->assertStringContainsString(substr((string) json_encode($evil, JSON_UNESCAPED_UNICODE), 1, -1), $json);

        foreach ($panel as $widget) {
            $this->assertSame([], WidgetSpecValidator::violations($widget));
        }
    }

    public function test_the_client_never_builds_markup_from_widget_text(): void
    {
        // Данные из базы недоверенные: клиент обязан выводить их только через textContent.
        // Единственные innerHTML в resources/js — статические значки и подписи «Все · Показатели».
        $allowed = '/innerHTML\s*=\s*(ICON_[A-Z_]+|`\$\{label\}<span>\$\{count\}<\/span>`|`\$\{full \? ICON_COLLAPSE : ICON_EXPAND\}<span>\$\{full \? \'Свернуть\' : \'Во весь экран\'\}<\/span>`|\'<svg[^\']*\'|`\$\{(?:full \? ICON_COLLAPSE : ICON_EXPAND)\}.*`)/u';

        foreach (glob(dirname(__DIR__, 4).'/resources/js/*.js') as $file) {
            foreach (file($file) as $number => $line) {
                if (! str_contains($line, 'innerHTML') && ! str_contains($line, 'insertAdjacentHTML')) {
                    continue;
                }

                // Страница чата (chat-markdown.js) экранирует текст до разметки: это проверяет отдельный тест.
                if (basename($file) === 'chat-markdown.js') {
                    continue;
                }

                $this->assertMatchesRegularExpression($allowed, $line, basename($file).':'.($number + 1).' строит разметку не из статической строки: '.trim($line));
            }
        }
    }

    /**
     * Живая проверка 17.11.2026 (ABC по 1505 товарам, показаны 50): карточка «Место — 50, максимум по показанным»
     * подписывала номер строки как показатель.
     */
    public function test_a_rank_column_never_becomes_a_kpi_card(): void
    {
        $rows = [];

        for ($i = 1; $i <= 12; $i++) {
            $rows[] = ['item' => "Товар {$i}", 'rank' => $i, 'value' => 1000 - $i * 10];
        }

        $panel = $this->panel($rows, ['total_items' => 1505]);

        foreach ($panel as $widget) {
            if (in_array($widget['type'], ['kpi', 'kpi-sparkline'], true)) {
                $this->assertStringNotContainsStringIgnoringCase('место', (string) ($widget['title'] ?? ''));
                $this->assertStringNotContainsStringIgnoringCase('rank', (string) ($widget['title'] ?? ''));
            }
        }

        $this->assertNotEmpty($panel);
    }
}
