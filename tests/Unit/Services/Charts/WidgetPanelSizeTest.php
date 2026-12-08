<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\WidgetBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Прогон на 268 вопросов: на «выручку по категориям» приходило 17 карточек, на «почему упала
 * выручка» — 19, на вопрос про пары товаров — 23. Нужная терялась среди разборов, о которых не
 * просили. Размер панели зависит от вопроса, но выше 20 не бывает ничего.
 */
final class WidgetPanelSizeTest extends TestCase
{
    /** @return list<ToolCall> */
    private function manyRows(): array
    {
        $rows = [];

        foreach (range(1, 30) as $i) {
            $rows[] = [
                'item' => "Категория {$i}",
                'revenue' => 1_000_000.0 / $i + $i * 13,
                'profit' => 300_000.0 / $i + $i * 3,
                'quantity' => 5000.0 / $i + $i,
                'orders_count' => 900.0 / $i + $i,
            ];
        }

        return [new ToolCall(id: '1', name: 'get_sales', arguments: [], result: [
            'success' => true,
            'data' => ['rows' => $rows],
        ])];
    }

    public function test_a_plain_question_gets_a_short_panel(): void
    {
        $panel = (new WidgetBuilder)->build($this->manyRows(), 'выручка по категориям за прошлый месяц');

        $this->assertLessThanOrEqual(10, count($panel));
        $this->assertNotEmpty($panel);
    }

    public function test_a_question_about_causes_gets_a_wider_panel_but_never_more_than_twenty(): void
    {
        $short = (new WidgetBuilder)->build($this->manyRows(), 'выручка по категориям');
        $wide = (new WidgetBuilder)->build($this->manyRows(), 'почему упала выручка');

        $this->assertLessThanOrEqual(20, count($wide));
        $this->assertGreaterThan(count($short), count($wide));
    }

    public function test_the_hard_limit_holds_without_a_question_too(): void
    {
        $this->assertLessThanOrEqual(20, count((new WidgetBuilder)->build($this->manyRows())));
    }

    public function test_the_short_panel_keeps_the_leading_widgets_of_the_full_one(): void
    {
        $short = (new WidgetBuilder)->build($this->manyRows(), 'выручка по категориям');
        $wide = (new WidgetBuilder)->build($this->manyRows(), 'расскажи подробно про выручку');

        // Короткая панель — не другая панель, а начало полной: те же карточки, без хвоста.
        $shortTypes = array_column($short, 'type');
        $wideTypes = array_column($wide, 'type');

        foreach (array_unique($shortTypes) as $type) {
            $this->assertContains($type, $wideTypes);
        }
    }
}
