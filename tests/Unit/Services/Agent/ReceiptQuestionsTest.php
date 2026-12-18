<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\QueryMeaningGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\TestCase;

/**
 * Просьба показать чек — это чек и его товары, а не число чеков.
 *
 * Найдено живым вопросом «покажи мне один чек на сумму больше 1500, что за товары покупал»: ответом шло «3044».
 * Планировщик отправляет такую просьбу в показ чека, а сторож смысла не пропускает ответ-число на просьбу «покажи, что внутри».
 */
class ReceiptQuestionsTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function showQuestions(): array
    {
        return [
            'исходный вопрос' => ['покажи мне один чек на сумму больше 1500 что за товары покупал', ['total_gt' => 1500, 'limit' => 1]],
            'без суммы' => ['покажи один чек за ноябрь и что в нём было', ['limit' => 1, 'period_start' => '2026-11-01']],
            'что было в чеке' => ['что было в чеке на сумму больше 2000 за ноябрь', ['total_gt' => 2000, 'limit' => 1]],
            'порог снизу' => ['покажи чек дешевле 300', ['total_lt' => 300, 'limit' => 1]],
            'несколько чеков' => ['покажи три чека больше 500', ['total_gt' => 500, 'limit' => 3]],
            'длинный список' => ['покажи 10 чеков на сумму больше 1500', ['total_gt' => 1500, 'limit' => 10]],
            // Живой вопрос: «топ 5 больших чек» отвечался счётчиком чеков и популярными товарами.
            'топ больших чеков' => ['покажи мне топ 5 больших чек и что за товары покупал', ['limit' => 5, 'order' => 'largest']],
            'топ крупных чеков' => ['покажи топ-3 крупных чеков за ноябрь', ['limit' => 3, 'order' => 'largest', 'period_start' => '2026-11-01']],
            'самый большой чек' => ['покажи самый большой чек за ноябрь', ['limit' => 1, 'order' => 'largest']],
            'самые большие чеки' => ['покажи пять самых больших чеков', ['limit' => 5, 'order' => 'largest']],
            'просто топ чеков' => ['покажи топ чеков', ['limit' => 5, 'order' => 'largest']],
            'самый маленький чек' => ['покажи самый маленький чек за ноябрь', ['limit' => 1, 'order' => 'smallest']],
            'самые мелкие чеки' => ['покажи 4 самых мелких чека', ['limit' => 4, 'order' => 'smallest']],
            'топ с порогом' => ['покажи топ 5 больших чеков больше 3000', ['limit' => 5, 'order' => 'largest', 'total_gt' => 3000]],
        ];
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('showQuestions')]
    public function test_a_request_to_show_a_receipt_goes_to_the_receipt_tool(string $question, array $expected): void
    {
        $plans = $this->plannerOn()->planAll($question);

        $this->assertCount(1, $plans);
        $this->assertSame('show_receipt', $plans[0]->tool);

        foreach ($expected as $key => $value) {
            $this->assertEquals($value, $plans[0]->arguments[$key] ?? null, $key);
        }
    }

    /**
     * Найдено живым вопросом «…на магазин 8»: название магазина терялось, и чек выбирался по всей сети (число подходящих
     * чеков не менялось, чек был из другого магазина).
     */
    public function test_a_store_named_in_the_question_filters_the_receipts(): void
    {
        $planner = $this->plannerOn(['Магазин Амид- 5 (19 мкр.)', 'Магазин Амид- 8 (Спутник)', 'Магазин Амид-18 (Ф4 Душанбе7км)']);

        $one = $planner->planAll('покажи мне один чек на сумму больше 1500 что за товары покупал на магазин 8');
        $this->assertSame('show_receipt', $one[0]->tool);
        $this->assertSame('Магазин Амид- 8 (Спутник)', $one[0]->arguments['warehouse'] ?? null);
        $this->assertArrayNotHasKey('warehouses', $one[0]->arguments);

        $two = $planner->planAll('покажи один чек на сумму больше 2000 в магазинах Амид-5 и Амид-8');
        $this->assertSame(['Магазин Амид- 5 (19 мкр.)', 'Магазин Амид- 8 (Спутник)'], $two[0]->arguments['warehouses'] ?? null);
    }

    public function test_a_ranking_of_receipts_in_a_named_store_is_limited_to_that_store(): void
    {
        $plans = $this->plannerOn(['Магазин Амид- 6 (Центр)', 'Магазин Амид- 8 (Спутник)'])->planAll('покажи мне топ 5 больших чек и что за товары покупал на магазин 6');

        $this->assertCount(1, $plans);
        $this->assertSame('show_receipt', $plans[0]->tool);
        $this->assertSame('largest', $plans[0]->arguments['order'] ?? null);
        $this->assertSame(5, $plans[0]->arguments['limit'] ?? null);
        $this->assertSame('Магазин Амид- 6 (Центр)', $plans[0]->arguments['warehouse'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function otherQuestions(): array
    {
        return [
            'сколько чеков' => ['сколько чеков на сумму больше 1500'],
            'количество' => ['покажи количество чеков больше 1500 за ноябрь'],
            'средний чек' => ['покажи средний чек за ноябрь'],
            'по магазинам' => ['покажи чеки по магазинам за ноябрь'],
            'товары без чека' => ['какие товары чаще всего покупают'],
            'топ магазинов по чекам' => ['покажи топ магазинов по количеству чеков'],
            'топ товаров в чеках' => ['покажи топ 5 товаров по чекам'],
            'число больших чеков' => ['сколько больших чеков за ноябрь'],
        ];
    }

    #[DataProvider('otherQuestions')]
    public function test_counts_averages_and_breakdowns_stay_with_their_own_tools(string $question): void
    {
        $plans = $this->plannerOn()->planAll($question);

        $this->assertNotContains('show_receipt', array_map(static fn ($plan): string => $plan->tool, $plans));
    }

    private function countCall(array $arguments = []): ToolCall
    {
        return new ToolCall('1', 'run_pivot_query', $arguments + ['measures' => ['orders_count']], ['success' => true, 'data' => [
            'table' => 'sales', 'measures' => ['orders_count' => ['label' => 'Количество чеков']], 'dimensions' => [], 'rows' => [['orders_count' => 3044]],
        ]]);
    }

    public function test_a_bare_count_is_not_an_answer_to_a_request_to_show_what_is_inside(): void
    {
        $guard = new QueryMeaningGuard;

        foreach (['покажи мне один чек на сумму больше 1500 что за товары покупал', 'какие товары были в чеке на сумму больше 2000', 'выведи состав чека больше 1500'] as $question) {
            $text = $guard->clarification($question, [$this->countCall()]);

            $this->assertNotNull($text, $question);
            $this->assertStringContainsString('посчитано только число', $text);
        }
    }

    public function test_a_count_answers_a_question_that_asks_for_a_count(): void
    {
        $guard = new QueryMeaningGuard;

        foreach (['сколько чеков на сумму больше 1500', 'покажи количество чеков больше 1500', 'покажи, сколько было чеков за ноябрь', 'число чеков больше 1500'] as $question) {
            $this->assertNull($guard->clarification($question, [$this->countCall()]), $question);
        }
    }
}
