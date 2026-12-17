<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Таблица значений под графиком («Показать данные таблицей»).
 *
 * Названия строк стоят в ячейках-заголовках строки, поэтому у них должны быть те же отступы и линии, что у чисел.
 * Полоска доли и подсветка пика появляются только там, где сравнение имеет смысл, и ничего не достраивают.
 */
class LiveChartTableTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $datasets
     */
    private function render(array $datasets, array $labels = ['пн', 'вт', 'ср']): string
    {
        return Blade::render(
            '<x-page.live-chart title="Запросы" label="Запросы по дням" unit="зап." :labels="$labels" :datasets="$datasets" table-head="День" />',
            ['labels' => $labels, 'datasets' => $datasets],
        );
    }

    public function test_row_names_are_row_headers_of_the_styled_table(): void
    {
        $html = $this->render([['label' => 'Запросов', 'data' => [0, 7, 11], 'color' => 0]]);

        $this->assertStringContainsString('<table class="dt">', $html);
        $this->assertStringContainsString('<th scope="row">пн</th>', $html);
        $this->assertStringContainsString('Показать данные таблицей', $html);
        $this->assertStringContainsString('Скрыть таблицу', $html);
    }

    public function test_the_peak_gets_a_share_bar_and_zeros_are_muted(): void
    {
        $html = $this->render([['label' => 'Запросов', 'data' => [0, 7, 11], 'color' => 0]]);

        $this->assertSame(1, substr_count($html, 'is-peak'));
        $this->assertStringContainsString('width: 100%', $html);
        $this->assertStringContainsString('width: 63.6%', $html);
        $this->assertStringContainsString('width: 0%', $html);
        $this->assertStringContainsString('is-zero', $html);
        $this->assertStringContainsString("0\u{00A0}зап.", $html);
    }

    public function test_equal_values_have_no_bars_because_there_is_nothing_to_compare(): void
    {
        $html = $this->render([['label' => 'Запросов', 'data' => [3, 3, 3], 'color' => 0]]);

        $this->assertStringNotContainsString('dt-bar-fill', $html);
        $this->assertStringNotContainsString('is-peak', $html);
    }

    public function test_several_measures_have_no_bars_and_a_missing_value_stays_missing(): void
    {
        $html = $this->render([
            ['label' => 'А', 'data' => [1, 2, null], 'color' => 0],
            ['label' => 'Б', 'data' => [4, 5, 6], 'color' => 1],
        ]);

        $this->assertStringNotContainsString('dt-bar-fill', $html);
        $this->assertStringContainsString('is-empty', $html);
        $this->assertStringContainsString('нет данных', $html);
    }
}
