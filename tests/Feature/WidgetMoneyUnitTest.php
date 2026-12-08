<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Charts\WidgetBuilder;
use App\Support\Measures;
use Tests\TestCase;

/**
 * Единица измерения на виджетах динамики и разбора изменения.
 *
 * На живых ответах «выручка по месяцам» и «сравни магазины сентябрь и октябрь» ряды
 * шли с единицей «count»: колонки value, change_absolute, current и baseline не
 * называют показатель, а общий список знал только имена вроде «revenue». Деньги
 * выходили без знака валюты, а штуки на тех же осях могли получить «₽».
 */
class WidgetMoneyUnitTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function trendData(string $measure, string $label, string $unit): array
    {
        $values = [100.0, 150.0, 120.0, 180.0];
        $points = [];

        foreach ($values as $i => $value) {
            $points[] = [
                'period' => sprintf('2026-%02d', $i + 1),
                'value' => $value,
                'change_absolute' => $i > 0 ? $value - $values[$i - 1] : null,
                'change_percent' => $i > 0 ? round(($value - $values[$i - 1]) / $values[$i - 1] * 100, 2) : null,
                'moving_average' => null,
            ];
        }

        return [
            'measure' => $measure,
            'measure_label' => $label,
            'unit' => $unit,
            'grain' => 'month',
            'points_count' => 4,
            'points' => $points,
            'summary' => ['total' => 550.0, 'average' => 137.5],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function changeData(string $measure, string $label, string $unit): array
    {
        $growth = [
            ['item' => 'Магазин А', 'current' => 500.0, 'baseline' => 300.0, 'change_absolute' => 200.0, 'change_percent' => 66.67, 'contribution_percent' => 60.0, 'status' => 'рост'],
            ['item' => 'Магазин Б', 'current' => 400.0, 'baseline' => 350.0, 'change_absolute' => 50.0, 'change_percent' => 14.29, 'contribution_percent' => 15.0, 'status' => 'рост'],
        ];
        $decline = [
            ['item' => 'Магазин В', 'current' => 100.0, 'baseline' => 180.0, 'change_absolute' => -80.0, 'change_percent' => -44.44, 'contribution_percent' => -24.0, 'status' => 'снижение'],
            ['item' => 'Магазин Г', 'current' => 90.0, 'baseline' => 100.0, 'change_absolute' => -10.0, 'change_percent' => -10.0, 'contribution_percent' => -3.0, 'status' => 'снижение'],
        ];

        return [
            'measure' => $measure,
            'measure_label' => $label,
            'unit' => $unit,
            'dimension' => 'warehouse',
            'totals' => ['current' => 1090.0, 'baseline' => 930.0, 'change_absolute' => 160.0],
            'top_growth_drivers' => $growth,
            'top_decline_drivers' => $decline,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function panel(string $tool, array $data): array
    {
        return (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: $tool, arguments: [], result: ['success' => true, 'data' => $data]),
        ]);
    }

    /**
     * Единицы всех рядов всех виджетов панели: ряд → набор единиц.
     *
     * @param  array<int, array<string, mixed>>  $panel
     * @return array<string, array<int, string>>
     */
    private function datasetUnits(array $panel): array
    {
        $units = [];

        foreach ($panel as $widget) {
            foreach (($widget['datasets'] ?? []) as $dataset) {
                if (isset($dataset['unit'])) {
                    $units[(string) $dataset['label']][] = (string) $dataset['unit'];
                }
            }
        }

        return $units;
    }

    /**
     * @param  array<int, array<string, mixed>>  $panel
     * @return array<int, string>
     */
    private function allUnits(array $panel): array
    {
        $found = [];

        array_walk_recursive($panel, static function (mixed $value, mixed $key) use (&$found): void {
            if ($key === 'unit' && is_string($value)) {
                $found[] = $value;
            }
        });

        return array_values(array_unique($found));
    }

    public function test_revenue_trend_is_money_in_every_series(): void
    {
        $panel = $this->panel('analyze_trend', $this->trendData('revenue', 'Выручка', 'RUB'));
        $units = $this->datasetUnits($panel);

        $this->assertNotSame([], $units, 'Панель динамики без рядов.');
        $this->assertArrayHasKey('Выручка', $units);

        foreach ($units as $label => $labelUnits) {
            if ($label === 'change_percent') {
                continue;
            }

            $this->assertSame(['money'], array_values(array_unique($labelUnits)), "Ряд «{$label}» должен быть в деньгах.");
        }

        foreach (['stat-summary', 'momentum', 'extremes', 'cumulative'] as $type) {
            $widget = collect($panel)->firstWhere('type', $type);

            $this->assertNotNull($widget, "Нет виджета «{$type}».");
            $this->assertSame('money', $widget['unit'] ?? null, "Виджет «{$type}» должен быть в деньгах.");
        }
    }

    public function test_revenue_trend_is_money_when_no_currency_is_connected(): void
    {
        $panel = $this->panel('analyze_trend', $this->trendData('revenue', 'Выручка', ''));

        $this->assertSame(['money'], array_values(array_unique($this->datasetUnits($panel)['Выручка'])));
    }

    public function test_orders_count_trend_stays_count(): void
    {
        $panel = $this->panel('analyze_trend', $this->trendData('orders_count', 'Чеков', 'шт'));
        $units = $this->datasetUnits($panel);

        $this->assertArrayHasKey('Чеков', $units);

        foreach ($units as $label => $labelUnits) {
            $this->assertNotContains('money', $labelUnits, "Ряд «{$label}» — штуки, а не деньги.");
        }
    }

    public function test_percent_trend_stays_count(): void
    {
        $panel = $this->panel('analyze_trend', $this->trendData('margin_percent', 'Рентабельность', '%'));

        $this->assertNotContains('money', $this->allUnits($panel));
    }

    public function test_revenue_change_explanation_is_money(): void
    {
        $panel = $this->panel('explain_change', $this->changeData('revenue', 'Выручка', 'RUB'));
        $units = $this->datasetUnits($panel);

        foreach (['current', 'baseline', 'change_absolute'] as $series) {
            $this->assertArrayHasKey($series, $units, "Нет ряда «{$series}».");
            $this->assertSame(['money'], array_values(array_unique($units[$series])), "Ряд «{$series}» должен быть в деньгах.");
        }
    }

    public function test_orders_count_change_explanation_stays_count(): void
    {
        $panel = $this->panel('explain_change', $this->changeData('orders_count', 'Чеков', 'шт'));
        $units = $this->datasetUnits($panel);

        $this->assertArrayHasKey('change_absolute', $units);
        $this->assertNotContains('money', $this->allUnits($panel));
    }

    public function test_conflicting_units_for_a_generic_key_are_not_money(): void
    {
        $panel = (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'explain_change', arguments: [], result: ['success' => true, 'data' => $this->changeData('revenue', 'Выручка', 'RUB')]),
            new ToolCall(id: '2', name: 'explain_change', arguments: [], result: ['success' => true, 'data' => $this->changeData('orders_count', 'Чеков', 'шт')]),
        ]);

        $this->assertNotContains('money', $this->allUnits($panel));
    }

    public function test_declared_money_does_not_outlive_the_build(): void
    {
        $this->panel('analyze_trend', $this->trendData('revenue', 'Выручка', 'RUB'));

        $this->assertFalse(Measures::isMoney('value'));
        $this->assertFalse(Measures::isMoney('change_absolute'));
        $this->assertFalse(Measures::isMoney('Выручка'));
    }
}
