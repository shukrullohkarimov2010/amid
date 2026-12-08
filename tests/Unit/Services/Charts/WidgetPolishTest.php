<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\WidgetBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Проверка всех виджетов на живых ответах: что выглядело непрофессионально и вводило в заблуждение.
 *
 * Неполный первый месяц окна («33 млн» при 600 в соседних) становился «худшим периодом» и «выбросом»;
 * даты шли машинной записью «2025-12-01»; сумма «ожидаемых» значений читалась как итог; годы шли
 * в порядке выручки, и линия показывала «снижение с 2025 по 2024»; недельные точки раскладывались
 * календарём «по дням».
 */
final class WidgetPolishTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function panel(array $rows, array $data = [], ?string $question = 'расскажи подробно'): array
    {
        return (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'analyze_trend', arguments: [], result: [
                'success' => true,
                'data' => ['rows' => $rows] + $data,
            ]),
        ], $question);
    }

    /** @return array<int, array<string, mixed>> */
    private function months(): array
    {
        $series = [
            '2025-09-01' => 33_391_037.63, '2025-10-01' => 625_000_000.0, '2025-11-01' => 640_000_000.0,
            '2025-12-01' => 721_000_000.0, '2026-01-01' => 680_000_000.0, '2026-02-01' => 600_000_000.0,
            '2026-03-01' => 645_000_000.0,
        ];

        return array_map(
            static fn (string $date, float $value): array => ['date' => $date, 'revenue' => $value],
            array_keys($series),
            array_values($series),
        );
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

    public function test_an_incomplete_first_month_is_neither_the_worst_period_nor_the_minimum(): void
    {
        $panel = $this->panel($this->months(), ['summary' => ['partial_periods' => ['2025-09-01']]]);

        $extremes = $this->widget($panel, 'extremes');
        $range = $this->widget($panel, 'range');

        $this->assertNotNull($extremes);
        $this->assertNotSame('сентябрь 2025', $extremes['worst']['label']);
        $this->assertGreaterThan(33_391_037.63, $extremes['worst']['value']);
        $this->assertStringContainsString('сентябрь 2025', $extremes['partial_note']);
        $this->assertNotNull($range);
        $this->assertGreaterThan(33_391_037.63, $range['min']);
    }

    public function test_the_chart_marks_the_incomplete_step_instead_of_hiding_it(): void
    {
        $panel = $this->panel($this->months(), ['summary' => ['partial_periods' => ['2025-09-01']]]);

        $chart = $this->widget($panel, 'area') ?? $this->widget($panel, 'line');

        $this->assertNotNull($chart);
        $this->assertSame(['сентябрь 2025'], $chart['partial_labels']);
        $this->assertStringContainsString('неполные периоды', $chart['partial_note']);
        $this->assertContains(33_391_037.63, $chart['datasets'][0]['data'], 'Точка остаётся на графике: данные не выбрасываются.');
    }

    public function test_dates_are_written_in_russian_not_as_in_the_database(): void
    {
        $panel = $this->panel($this->months());

        $text = json_encode($panel, JSON_UNESCAPED_UNICODE);

        $this->assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2}/', (string) $text, 'В виджетах осталась машинная дата.');
        $this->assertStringContainsString('сентябрь 2025', (string) $text);
    }

    public function test_the_sum_of_expected_values_is_not_shown_as_a_total(): void
    {
        $panel = $this->panel([
            ['date' => '2026-09-19', 'revenue' => 100.0, 'expected' => 50.0],
            ['date' => '2026-09-05', 'revenue' => 110.0, 'expected' => 50.0],
            ['date' => '2026-09-26', 'revenue' => 120.0, 'expected' => 50.0],
        ]);

        $titles = array_column(array_filter($panel, static fn (array $widget): bool => str_starts_with($widget['type'], 'kpi')), 'title');

        $this->assertNotContains('Ожидание', $titles);
    }

    public function test_years_are_drawn_in_chronological_order(): void
    {
        $panel = $this->panel([
            ['year' => '2025', 'revenue' => 7_193_926_347.17],
            ['year' => '2026', 'revenue' => 5_458_065_490.73],
            ['year' => '2024', 'revenue' => 1_920_459_512.04],
        ]);

        $chart = $this->widget($panel, 'line') ?? $this->widget($panel, 'area') ?? $this->widget($panel, 'bar');

        $this->assertNotNull($chart, 'Для разреза по годам не построено ни одного графика.');
        $this->assertSame(['2024', '2025', '2026'], $chart['labels']);
    }

    public function test_a_calendar_is_built_only_from_a_daily_series_and_places_cells_by_date(): void
    {
        $weekly = [];

        foreach (range(0, 11) as $week) {
            $weekly[] = ['date' => date('Y-m-d', strtotime('2025-09-29 +'.($week * 7).' days')), 'revenue' => 100.0 + $week];
        }

        $this->assertNull($this->widget($this->panel($weekly), 'calendar-heatmap'), 'Недельные точки разложены календарём «по дням».');

        $daily = [];

        foreach (range(0, 20) as $day) {
            $daily[] = ['date' => date('Y-m-d', strtotime('2026-08-31 +'.$day.' days')), 'revenue' => 100.0 + $day];
        }

        $calendar = $this->widget($this->panel($daily), 'calendar-heatmap');

        $this->assertNotNull($calendar);
        $this->assertSame(0, $calendar['days'][0]['week']);
        $this->assertSame(1, $calendar['days'][7]['week']);
        $this->assertSame(2, $calendar['days'][20]['week']);
    }
}
