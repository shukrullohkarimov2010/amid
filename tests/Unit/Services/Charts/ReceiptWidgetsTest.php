<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\WidgetBuilder;
use Tests\TestCase;

/**
 * У ответа «покажи чек» есть виджеты: сумма, число подходящих чеков, состав чека и крупнейшие позиции.
 */
class ReceiptWidgetsTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $receipts
     */
    private function receiptCall(array $receipts, int $matched = 8083, bool $found = true): ToolCall
    {
        return new ToolCall('1', 'show_receipt', ['total_gt' => 1500], ['success' => true, 'data' => ['found' => $found, 'matched_receipts' => $matched, 'receipts' => $receipts, 'conclusion' => 'текст']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(string $id = 'abc-1'): array
    {
        return [
            'document_id' => $id, 'date' => '2026-12-09', 'store' => 'Магазин Амид- 6 (Бунафша)', 'total' => 2400.5, 'lines_count' => 3, 'products_shown' => 2, 'products_total' => 2, 'with_lines' => true,
            'lines' => [
                ['product' => 'Сыр', 'quantity' => 2.0, 'revenue' => 1500.5, 'unit_price' => 750.25],
                ['product' => 'Конфеты весовые', 'quantity' => 35.836, 'revenue' => 900.0, 'unit_price' => 25.11],
            ],
        ];
    }

    public function test_one_receipt_gets_cards_a_table_of_its_lines_and_a_top_list(): void
    {
        $widgets = app(WidgetBuilder::class)->build([$this->receiptCall([$this->receipt()])], 'покажи один чек на сумму больше 1500');

        $this->assertSame(['kpi', 'kpi', 'table', 'top-list'], array_column($widgets, 'type'));
        $this->assertSame(2400.5, $widgets[0]['value']);
        $this->assertSame(8083, $widgets[1]['value']);
        $this->assertCount(2, $widgets[2]['rows']);
        $this->assertSame(35.836, $widgets[2]['rows'][1]['quantity'], 'вес без округления до сотых');
        $this->assertSame('Сыр', $widgets[3]['items'][0]['label']);
    }

    public function test_several_receipts_add_a_table_of_the_receipts(): void
    {
        $widgets = app(WidgetBuilder::class)->build([$this->receiptCall([$this->receipt('abc-1'), $this->receipt('abc-2')])], 'покажи 2 чека больше 1500');
        $types = array_column($widgets, 'type');
        $list = collect($widgets)->last();

        $this->assertSame('table', end($types));
        $this->assertSame('Подходящие чеки', $list['title']);
        $this->assertSame(['abc-1', 'abc-2'], array_column($list['rows'], 'document_id'));
    }

    /**
     * Рейтинг «топ 5 больших чеков»: карточка «Сумма чека» была бы суммой одного первого чека, поэтому для нескольких чеков
     * карточки считают все показанные, а чеки сравниваются списком по сумме.
     */
    public function test_a_ranking_of_receipts_does_not_present_the_first_receipt_as_the_total(): void
    {
        $widgets = app(WidgetBuilder::class)->build([$this->receiptCall([$this->receipt('abc-1'), $this->receipt('abc-2')])], 'покажи топ 2 больших чека');
        $titles = array_column($widgets, 'title');

        $this->assertNotContains('Сумма чека', $titles);
        $this->assertContains('Чеков показано', $titles);
        $this->assertContains('Чеки по сумме', $titles);

        $shown = collect($widgets)->firstWhere('title', 'Чеков показано');
        $this->assertSame(2, $shown['value']);

        $sum = collect($widgets)->firstWhere('title', 'Сумма показанных чеков');
        $this->assertSame(4801.0, (float) $sum['value']);

        $list = collect($widgets)->firstWhere('title', 'Чеки по сумме');
        $this->assertCount(2, $list['items']);
    }

    public function test_no_matching_receipt_still_gets_a_card_not_an_empty_answer(): void
    {
        $widgets = app(WidgetBuilder::class)->build([$this->receiptCall([], 0, false)], 'покажи чек больше 999999');

        $this->assertSame('kpi', $widgets[0]['type']);
        $this->assertSame(0, $widgets[0]['value']);
    }

    public function test_every_successful_data_answer_has_a_widget_even_without_rows(): void
    {
        $builder = app(WidgetBuilder::class);
        $noRows = new ToolCall('1', 'run_pivot_query', ['measures' => ['revenue']], ['success' => true, 'data' => ['rows' => [], 'period' => ['label' => 'ноябрь 2026']]]);
        $notFound = new ToolCall('1', 'run_pivot_query', ['measures' => ['revenue']], ['success' => true, 'data' => ['rows' => [], 'filter_value_not_found' => ['category' => 'Единороги']]]);
        $refusal = new ToolCall('1', 'run_pivot_query', [], ['success' => false, 'error' => 'нет прав']);

        $empty = $builder->build([$noRows]);
        $this->assertSame(['empty'], array_column($empty, 'type'));
        $this->assertNotSame('', (string) $empty[0]['caption']);
        $this->assertSame(['empty'], array_column($builder->build([$notFound]), 'type'));
        $this->assertSame([], $builder->build([$refusal]), 'отказ и уточнение панели не получают');
    }
}
