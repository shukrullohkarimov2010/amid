<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\HeadlineCards;
use App\Services\Charts\WidgetBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Число, которое текст называет итогом ответа, обязано быть и на панели.
 *
 * Живой разбор: «Итог по показателю «Себестоимость»: 82 012 632,41» при разрезе по товарам, а на панели одни строки;
 * «средний чек 102,11, медиана 41,45» при панели из одних четвертей распределения.
 */
class HeadlineCardsTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function call(string $name, array $data): ToolCall
    {
        return new ToolCall(id: '1', name: $name, arguments: [], result: ['success' => true, 'data' => $data]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ranking(): array
    {
        return [
            'table' => 'sales',
            'measures' => ['cost' => ['label' => 'Себестоимость', 'unit' => '', 'additive' => true]],
            'dimensions' => ['product_name'],
            'rows' => [['product_name' => 'А', 'cost' => 600.0], ['product_name' => 'Б', 'cost' => 300.0]],
            'row_count' => 2,
            'rows_in_selection' => 900,
            'truncated' => true,
            'totals' => ['cost' => 82012632.41],
        ];
    }

    public function test_the_total_of_a_breakdown_gets_its_own_card(): void
    {
        $cards = HeadlineCards::missing([$this->call('run_pivot_query', $this->ranking())], [['type' => 'hbar', 'labels' => ['А', 'Б'], 'datasets' => [['data' => [600.0, 300.0]]]]]);

        $this->assertCount(1, $cards);
        $this->assertSame('kpi', $cards[0]['type']);
        $this->assertSame('Себестоимость', $cards[0]['title']);
        $this->assertSame(82012632.41, $cards[0]['value']);
    }

    public function test_a_total_already_on_the_panel_is_not_repeated(): void
    {
        $cards = HeadlineCards::missing([$this->call('run_pivot_query', $this->ranking())], [['type' => 'kpi', 'title' => 'Себестоимость', 'value' => 82012632.41]]);

        $this->assertSame([], $cards);
    }

    public function test_an_overview_in_totals_is_not_a_measure_total(): void
    {
        $cards = HeadlineCards::missing([$this->call('inventory_analytics', ['totals' => ['positions' => 1505, 'stock_value' => 3738781938.99]])], [['type' => 'top-list', 'items' => []]]);

        $this->assertSame([], $cards);
    }

    public function test_the_headline_numbers_of_an_analysis_become_cards(): void
    {
        $cards = HeadlineCards::missing(
            [$this->call('analyze_average_check', ['headline' => ['average_check' => 102.11, 'median_check' => 41.45, 'baskets' => 1117797]])],
            [['type' => 'kpi', 'title' => 'Чеков', 'value' => 1117797]],
        );

        $this->assertSame(['Средний чек', 'Медианный чек'], array_column($cards, 'title'));
        $this->assertSame([102.11, 41.45], array_column($cards, 'value'));
    }

    public function test_an_empty_answer_stays_empty(): void
    {
        $cards = HeadlineCards::missing([$this->call('run_pivot_query', $this->ranking())], [['type' => 'empty']]);

        $this->assertSame([], $cards);
    }

    public function test_the_builder_puts_the_total_on_the_panel_of_a_ranking(): void
    {
        $panel = (new WidgetBuilder)->build([$this->call('run_pivot_query', $this->ranking())]);
        $kpis = array_values(array_filter($panel, static fn (array $widget): bool => $widget['type'] === 'kpi'));

        $this->assertContains(82012632.41, array_column($kpis, 'value'));
    }
}
